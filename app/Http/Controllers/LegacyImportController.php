<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\OrganizationAccess as Access;
use App\Domain\Identity\Registration;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class LegacyImportController
{
    public function index(Request $request, int $organization): JsonResponse
    {
        $this->authorize($request, $organization);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);

        return response()->json(['data' => $this->imports($organization)->orderByDesc('created_at')->orderBy('id')
            ->paginate(50, ['id', 'source', 'cutoff_on', 'digest', 'totals', 'created_at', 'committed_at', 'commit_note'])
            ->through(function ($row) {
                $row->totals = json_decode($row->totals, true, 512, JSON_THROW_ON_ERROR);

                return $row;
            })]);
    }

    public function stageBillingNew(Request $request, int $organization): JsonResponse
    {
        $this->authorize($request, $organization, true);
        abort_if(strlen($request->getContent()) > 524288, 413);
        $input = $request->validate([
            'format' => ['required', 'in:billingnew-v1'],
            'request_id' => ['required', 'uuid'],
            'source' => ['required', 'string', 'max:80', 'regex:/^billingnew(?:[._-][a-z0-9]+)*$/D'],
            'cutoff_on' => ['required', 'date_format:Y-m-d'],
            'expected_totals' => ['required', 'array:customers,locations,services,open_items,opening_idr'],
            'product_map' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'product_map.*' => ['required', 'array:paket_id,access_type,product_id,product_revision'],
            'product_map.*.paket_id' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'product_map.*.access_type' => ['required', 'in:pppoe,ipoe'],
            'product_map.*.product_id' => ['required', 'uuid'],
            'product_map.*.product_revision' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'customers' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'customers.*' => ['required', 'array:id,nama,nomor_hpwa,email,paket_id,access_type,deleted_at,segment,site_label,site_address'],
            'customers.*.id' => ['required', 'integer', 'distinct', 'min:1', 'max:4294967295'],
            'customers.*.nama' => ['required', 'string', 'max:128'],
            'customers.*.nomor_hpwa' => ['present', 'nullable', 'string', 'max:32'],
            'customers.*.email' => ['present', 'nullable', 'email:rfc', 'max:128'],
            'customers.*.paket_id' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'customers.*.access_type' => ['required', 'in:pppoe,ipoe'],
            'customers.*.deleted_at' => ['present', 'nullable'],
            'customers.*.segment' => ['required', 'in:residential,business'],
            'customers.*.site_label' => ['required', 'string', 'max:100'],
            'customers.*.site_address' => ['required', 'string', 'max:1000'],
            'invoices' => ['present', 'array', 'list', 'max:200'],
            'invoices.*' => ['required', 'array:id,customer_id,status,issued_on,due_date,amount,active_paid_count'],
            'invoices.*.id' => ['required', 'integer', 'distinct', 'min:1', 'max:4294967295'],
            'invoices.*.customer_id' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'invoices.*.status' => ['required', 'in:pending'],
            'invoices.*.issued_on' => ['required', 'date_format:Y-m-d'],
            'invoices.*.due_date' => ['required', 'date_format:Y-m-d'],
            'invoices.*.amount' => ['required', 'string', 'regex:/^[1-9][0-9]{0,9}(?:\.0{1,2})?$/D'],
            'invoices.*.active_paid_count' => ['required', 'integer', 'in:0'],
        ]);
        $mapping = [];
        foreach ($input['product_map'] as $product) {
            $key = (int) $product['paket_id'].':'.$product['access_type'];
            abort_if(isset($mapping[$key]), 422, 'Duplicate legacy product mapping.');
            abort_unless(DB::table('product_revisions')->where('organization_id', $organization)
                ->where('product_id', $product['product_id'])->where('revision', $product['product_revision'])
                ->where('access_type', $product['access_type'])->exists(), 422, 'Product revision or access type mismatch.');
            $mapping[$key] = $product;
        }
        $customers = [];
        foreach ($input['customers'] as $customer) {
            $id = (int) $customer['id'];
            $product = $mapping[(int) $customer['paket_id'].':'.$customer['access_type']] ?? null;
            abort_unless($customer['deleted_at'] === null && $product && ! isset($customers[$id]), 422, 'Deleted, duplicate or unmapped service.');
            // Preserve independent source service identity until account grouping is verified.
            $customers[$id] = [
                'legacy_id' => 'customer-'.$id, 'name' => $customer['nama'], 'segment' => $customer['segment'],
                'phone' => Registration::normalizePhone($customer['nomor_hpwa']), 'email' => $customer['email'],
                'locations' => [[
                    'legacy_id' => 'location-'.$id, 'label' => $customer['site_label'], 'address' => $customer['site_address'],
                    'services' => [[
                        'legacy_id' => 'service-'.$id, 'product_id' => $product['product_id'],
                        'product_revision' => (int) $product['product_revision'], 'open_items' => [],
                    ]],
                ]],
            ];
        }
        foreach ($input['invoices'] as $invoice) {
            $customer = (int) $invoice['customer_id'];
            abort_unless(isset($customers[$customer]), 422, 'Opening invoice is not linked to an exported service.');
            $customers[$customer]['locations'][0]['services'][0]['open_items'][] = [
                'legacy_id' => 'invoice-'.(int) $invoice['id'], 'issued_on' => $invoice['issued_on'],
                'due_on' => $invoice['due_date'], 'outstanding_idr' => (int) explode('.', $invoice['amount'])[0],
            ];
        }
        // Reuse the exact control-total, digest and atomic commit path.
        $request->replace([
            'request_id' => $input['request_id'], 'source' => $input['source'], 'cutoff_on' => $input['cutoff_on'],
            'expected_totals' => $input['expected_totals'], 'customers' => array_values($customers),
        ]);

        return $this->stage($request, $organization);
    }

    public function stage(Request $request, int $organization): JsonResponse
    {
        $this->authorize($request, $organization, true);
        abort_if(strlen($request->getContent()) > 524288, 413);
        $input = $this->input($request);
        $totals = $this->totals($input['customers']);
        abort_unless($totals == $input['expected_totals'], 422, 'Source control totals do not match the supplied rows.');
        $payload = $input['customers'];
        $digest = $this->digest($input['source'], $input['cutoff_on'], $payload);
        [$id, $created] = DB::transaction(function () use ($request, $organization, $input, $totals, $payload, $digest): array {
            $this->lock($organization);
            $old = $this->imports($organization)->where('request_id', strtolower($input['request_id']))->first();
            if ($old) {
                abort_unless($old->digest === $digest, 409);

                return [$old->id, false];
            }
            $id = (string) Str::uuid();
            DB::table('legacy_imports')->insert([
                'id' => $id, 'organization_id' => $organization, 'request_id' => strtolower($input['request_id']),
                'source' => $input['source'], 'cutoff_on' => $input['cutoff_on'], 'digest' => $digest,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'totals' => json_encode($totals, JSON_THROW_ON_ERROR),
                'created_by' => $request->user()->id, 'created_at' => now(),
            ]);
            Audit::record('legacy.import_staged', $request->user()->id, $organization, $id, $totals);

            return [$id, true];
        });

        return response()->json(['data' => $this->detail($organization, $id)], $created ? 201 : 200);
    }

    public function show(Request $request, int $organization, string $batch): JsonResponse
    {
        $this->authorize($request, $organization);

        return response()->json(['data' => $this->detail($organization, $batch)]);
    }

    public function commit(Request $request, int $organization, string $batch): JsonResponse
    {
        $this->authorize($request, $organization, true);
        $input = $request->validate([
            'expected_digest' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'note' => ['required', 'string', 'max:500'],
            'confirmed' => ['required', 'accepted'],
        ]);
        DB::transaction(function () use ($request, $organization, $batch, $input): void {
            $this->lock($organization);
            $row = $this->imports($organization)->where('id', $batch)->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_unless(hash_equals($row->digest, $input['expected_digest']), 409);
            if ($row->committed_at) {
                abort_unless($row->commit_note === $input['note'], 409);

                return;
            }
            $customers = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);
            abort_unless(hash_equals($row->digest, $this->digest($row->source, $row->cutoff_on, $customers))
                && $this->totals($customers) == json_decode($row->totals, true, 512, JSON_THROW_ON_ERROR), 409);
            abort_unless($this->conflicts($organization, $row->source, $customers) === [], 409, 'Recheck import conflicts before commit.');
            $now = now();
            foreach ($customers as $customer) {
                $customerId = $this->key($row, 'customer', $customer['legacy_id']);
                DB::table('customer_accounts')->insert([
                    'id' => $customerId, 'organization_id' => $organization, 'name' => $customer['name'], 'segment' => $customer['segment'],
                    'phone' => $customer['phone'], 'email' => $customer['email'], 'created_at' => $now, 'updated_at' => $now,
                ]);
                foreach ($customer['locations'] as $location) {
                    $locationId = $this->key($row, 'location', $location['legacy_id']);
                    DB::table('service_locations')->insert([
                        'id' => $locationId, 'organization_id' => $organization, 'customer_id' => $customerId,
                        'label' => $location['label'], 'address' => $location['address'], 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    foreach ($location['services'] as $service) {
                        $subscriptionId = $this->key($row, 'subscription', $service['legacy_id']);
                        DB::table('subscriptions')->insert([
                            'id' => $subscriptionId, 'organization_id' => $organization, 'customer_id' => $customerId, 'location_id' => $locationId,
                            'product_id' => $service['product_id'], 'product_revision' => $service['product_revision'],
                            'request_id' => $subscriptionId, 'status' => 'legacy_unbound', 'created_at' => $now, 'updated_at' => $now,
                        ]);
                        foreach ($service['open_items'] as $item) {
                            $invoiceId = $this->key($row, 'invoice', $item['legacy_id']);
                            DB::table('invoices')->insert([
                                'id' => $invoiceId, 'organization_id' => $organization, 'subscription_id' => $subscriptionId,
                                'kind' => 'legacy_opening', 'amount_idr' => $item['outstanding_idr'],
                                'issued_on' => $item['issued_on'], 'due_on' => $item['due_on'], 'created_at' => $now, 'updated_at' => $now,
                            ]);
                        }
                    }
                }
            }
            $this->imports($organization)->where('id', $batch)->update([
                'committed_by' => $request->user()->id, 'committed_at' => $now, 'commit_note' => $input['note'],
            ]);
            Audit::record('legacy.import_committed', $request->user()->id, $organization, $batch, json_decode($row->totals, true, 512, JSON_THROW_ON_ERROR));
        });

        return response()->json(['data' => $this->detail($organization, $batch)]);
    }

    private function input(Request $request): array
    {
        $key = ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9._:-]*$/D'];
        $input = $request->validate([
            'request_id' => ['required', 'uuid'],
            'source' => ['required', 'string', 'max:80', 'regex:/^[a-z0-9][a-z0-9._-]*$/D'],
            'cutoff_on' => ['required', 'date_format:Y-m-d'],
            'expected_totals' => ['required', 'array:customers,locations,services,open_items,opening_idr'],
            'expected_totals.customers' => ['required', 'integer', 'min:1', 'max:100'],
            'expected_totals.locations' => ['required', 'integer', 'min:1', 'max:100'],
            'expected_totals.services' => ['required', 'integer', 'min:1', 'max:100'],
            'expected_totals.open_items' => ['required', 'integer', 'min:0', 'max:200'],
            'expected_totals.opening_idr' => ['required', 'integer', 'min:0', 'max:200000000000000'],
            'customers' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'customers.*' => ['required', 'array:legacy_id,name,segment,phone,email,locations'],
            'customers.*.legacy_id' => $key,
            'customers.*.name' => ['required', 'string', 'max:160'],
            'customers.*.segment' => ['required', 'in:residential,business'],
            'customers.*.phone' => ['nullable', 'string', 'max:16'],
            'customers.*.email' => ['nullable', 'email:rfc', 'max:254'],
            'customers.*.locations' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'customers.*.locations.*' => ['required', 'array:legacy_id,label,address,services'],
            'customers.*.locations.*.legacy_id' => $key,
            'customers.*.locations.*.label' => ['required', 'string', 'max:100'],
            'customers.*.locations.*.address' => ['required', 'string', 'max:1000'],
            'customers.*.locations.*.services' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'customers.*.locations.*.services.*' => ['required', 'array:legacy_id,product_id,product_revision,open_items'],
            'customers.*.locations.*.services.*.legacy_id' => $key,
            'customers.*.locations.*.services.*.product_id' => ['required', 'uuid'],
            'customers.*.locations.*.services.*.product_revision' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'customers.*.locations.*.services.*.open_items' => ['present', 'array', 'list', 'max:200'],
            'customers.*.locations.*.services.*.open_items.*' => ['required', 'array:legacy_id,issued_on,due_on,outstanding_idr'],
            'customers.*.locations.*.services.*.open_items.*.legacy_id' => $key,
            'customers.*.locations.*.services.*.open_items.*.issued_on' => ['required', 'date_format:Y-m-d'],
            'customers.*.locations.*.services.*.open_items.*.due_on' => ['required', 'date_format:Y-m-d'],
            'customers.*.locations.*.services.*.open_items.*.outstanding_idr' => ['required', 'integer', 'min:1', 'max:1000000000000'],
        ]);
        abort_if($input['cutoff_on'] > now('Asia/Jakarta')->toDateString(), 422);
        foreach ($input['customers'] as &$customer) {
            $customer['phone'] = Registration::normalizePhone($customer['phone'] ?? null);
            $customer['email'] = isset($customer['email']) ? strtolower($customer['email']) : null;
            abort_if($customer['phone'] !== null && ! preg_match('/^\+[1-9][0-9]{7,14}$/D', $customer['phone']), 422);
            foreach ($customer['locations'] as &$location) {
                foreach ($location['services'] as &$service) {
                    $service['product_id'] = strtolower($service['product_id']);
                    $service['product_revision'] = (int) $service['product_revision'];
                    foreach ($service['open_items'] as &$item) {
                        abort_if($item['issued_on'] > $input['cutoff_on'] || $item['due_on'] < $item['issued_on'], 422);
                        $item['outstanding_idr'] = (int) $item['outstanding_idr'];
                    }
                    unset($item);
                }
                unset($service);
            }
            unset($location);
        }
        unset($customer);
        $input['expected_totals'] = array_map('intval', $input['expected_totals']);

        return $input;
    }

    private function digest(string $source, string $cutoff, array $customers): string
    {
        $sort = function (array $value) use (&$sort): array {
            if (! array_is_list($value)) {
                ksort($value);
            }
            foreach ($value as &$item) {
                if (is_array($item)) {
                    $item = $sort($item);
                }
            }

            return $value;
        };

        return hash('sha256', json_encode([$source, $cutoff, $sort($customers)], JSON_THROW_ON_ERROR));
    }

    private function totals(array $customers): array
    {
        $totals = ['customers' => count($customers), 'locations' => 0, 'services' => 0, 'open_items' => 0, 'opening_idr' => 0];
        foreach ($customers as $customer) {
            foreach ($customer['locations'] as $location) {
                $totals['locations']++;
                foreach ($location['services'] as $service) {
                    $totals['services']++;
                    foreach ($service['open_items'] as $item) {
                        $totals['open_items']++;
                        $totals['opening_idr'] += $item['outstanding_idr'];
                    }
                }
            }
        }
        abort_if($totals['locations'] > 100 || $totals['services'] > 100 || $totals['open_items'] > 200, 422);

        return $totals;
    }

    private function conflicts(int $organization, string $source, array $customers): array
    {
        $keys = ['customer' => [], 'location' => [], 'subscription' => [], 'invoice' => []];
        $revisions = [];
        $errors = [];
        foreach ($customers as $customer) {
            $keys['customer'][] = $customer['legacy_id'];
            foreach ($customer['locations'] as $location) {
                $keys['location'][] = $location['legacy_id'];
                foreach ($location['services'] as $service) {
                    $keys['subscription'][] = $service['legacy_id'];
                    $revisions[$service['product_id'].':'.$service['product_revision']] = [$service['product_id'], $service['product_revision']];
                    foreach ($service['open_items'] as $item) {
                        $keys['invoice'][] = $item['legacy_id'];
                    }
                }
            }
        }
        $billingNew = preg_match('/^billingnew(?:[._-][a-z0-9]+)*$/D', $source) === 1;
        foreach ($keys as $kind => $values) {
            foreach (array_count_values($values) as $key => $count) {
                if ($count > 1) {
                    $errors[] = ['kind' => $kind, 'key' => (string) $key, 'reason' => 'duplicate_source_key_in_batch'];
                }
            }
            $existing = DB::table('legacy_import_keys')->where('organization_id', $organization)->where('source', $source)->where('kind', $kind)
                ->whereIn('external_id', $values)->pluck('external_id');
            foreach ($existing as $key) {
                $errors[] = ['kind' => $kind, 'key' => $key, 'reason' => 'already_imported'];
            }
            if ($billingNew) {
                // One organization is one BILLINGNEW system; another billingnew-* label must not reopen the same identities.
                $overlaps = DB::table('legacy_import_keys')->where('organization_id', $organization)->where('kind', $kind)
                    ->whereIn('external_id', $values)->where('source', '<>', $source)
                    ->whereRaw("source ~ '^billingnew([._-][a-z0-9]+)*$'")
                    ->orderBy('source')->orderBy('external_id')->get(['source', 'external_id']);
                foreach ($overlaps as $overlap) {
                    $errors[] = ['kind' => $kind, 'key' => $overlap->external_id, 'source' => $overlap->source,
                        'reason' => 'overlapping_billingnew_source_identity'];
                }
            }
        }
        foreach ($revisions as $key => [$product, $revision]) {
            if (! DB::table('product_revisions')->where('organization_id', $organization)->where('product_id', $product)->where('revision', $revision)->exists()) {
                $errors[] = ['kind' => 'product_revision', 'key' => $key, 'reason' => 'mapping_not_found'];
            }
        }

        return $errors;
    }

    public function reconciliation(Request $request, int $organization, string $batch): JsonResponse
    {
        $this->authorize($request, $organization);

        return response()->json(['data' => DB::transaction(function () use ($organization, $batch): array {
            $this->lock($organization);
            $row = $this->imports($organization)->where('id', $batch)->first();
            abort_unless($row, 404);
            abort_unless($row->committed_at, 409, 'Commit the reviewed snapshot before reconciliation.');
            $customers = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);
            $totals = $this->totals($customers);
            abort_unless(hash_equals($row->digest, $this->digest($row->source, $row->cutoff_on, $customers))
                && $totals == json_decode($row->totals, true, 512, JSON_THROW_ON_ERROR), 409, 'Snapshot integrity failed.');

            $keys = DB::table('legacy_import_keys')->where('organization_id', $organization)
                ->where('import_id', $batch)->where('source', $row->source)->get()->groupBy('kind');
            $map = fn (string $kind) => ($keys->get($kind) ?? collect())->pluck('entity_id', 'external_id');
            $scoped = fn (string $table) => DB::table($table)->where('organization_id', $organization);
            $customerKeys = $map('customer');
            $locationKeys = $map('location');
            $serviceKeys = $map('subscription');
            $invoiceKeys = $map('invoice');
            $customerRows = $scoped('customer_accounts')->whereIn('id', $customerKeys->values())->get()->keyBy('id');
            $locations = $scoped('service_locations')->whereIn('id', $locationKeys->values())->get()->keyBy('id');
            $subs = $scoped('subscriptions')->whereIn('id', $serviceKeys->values())->get()->keyBy('id');
            $invoices = $scoped('invoices')->whereIn('id', $invoiceKeys->values())->get()->keyBy('id');
            $reversals = $scoped('tripay_reversal_items')->whereIn('original_invoice_id', $invoiceKeys->values())->get()->keyBy('original_invoice_id');
            $recoveries = $scoped('invoices')->whereIn('id', $reversals->pluck('replacement_invoice_id'))->get()->keyBy('id');
            $allInvoiceIds = $invoices->keys()->merge($recoveries->keys());
            $allocations = $scoped('payment_allocations')->whereIn('invoice_id', $allInvoiceIds)->get()->keyBy('invoice_id');
            $reviews = DB::table('tripay_checkout_items as i')->join('tripay_checkouts as c', function ($join): void {
                $join->on('c.organization_id', '=', 'i.organization_id')->on('c.id', '=', 'i.checkout_id');
            })->where('i.organization_id', $organization)->whereIn('i.invoice_id', $allInvoiceIds)
                ->whereIn('c.status', ['creating', 'review_required'])->distinct()->pluck('i.invoice_id')->flip();
            $bindings = $scoped('observed_network_bindings')->whereIn('subscription_id', $subs->keys())
                ->whereNull('released_at')->get()->keyBy('subscription_id');
            $revisions = $scoped('product_revisions')->whereIn('product_id', $subs->pluck('product_id')->unique())
                ->get(['product_id', 'revision', 'access_type'])->keyBy(fn ($r) => $r->product_id.':'.$r->revision);
            $errors = [];
            $matched = 0;
            $outstanding = 0;
            $recoveryOpen = 0;
            $services = [];
            $checkInvoice = function (?object $invoice, string $kind, ?string $subscription, int $amount) use ($allocations): bool {
                if (! $invoice || $invoice->kind !== $kind || $invoice->subscription_id !== $subscription
                    || (int) $invoice->amount_idr !== $amount || (int) $invoice->net_idr !== $amount || $invoice->waived_at !== null) {
                    return false;
                }
                $allocation = $allocations->get($invoice->id);

                return $invoice->paid_at === null ? $allocation === null : ($allocation && (int) $allocation->amount_idr === $amount);
            };
            foreach (['customers' => $customerKeys, 'locations' => $locationKeys, 'services' => $serviceKeys, 'open_items' => $invoiceKeys] as $kind => $mapping) {
                if ($mapping->count() !== $totals[$kind]) {
                    $errors[] = ['kind' => $kind, 'key' => '', 'reason' => 'mapping_count_mismatch'];
                }
            }
            foreach ($customers as $customer) {
                $customerId = $customerKeys->get($customer['legacy_id']);
                if (! $customerRows->has($customerId)) {
                    $errors[] = ['kind' => 'customer', 'key' => $customer['legacy_id'], 'reason' => 'mapped_customer_missing'];
                }
                foreach ($customer['locations'] as $location) {
                    $locationId = $locationKeys->get($location['legacy_id']);
                    $loc = $locations->get($locationId);
                    if (! $loc || $loc->customer_id !== $customerId) {
                        $errors[] = ['kind' => 'location', 'key' => $location['legacy_id'], 'reason' => 'mapped_location_mismatch'];
                    }
                    foreach ($location['services'] as $service) {
                        $key = $service['legacy_id'];
                        $id = $serviceKeys->get($key);
                        $sub = $subs->get($id);
                        $terms = $sub ? $revisions->get($sub->product_id.':'.$sub->product_revision) : null;
                        $valid = $sub && $terms && $sub->customer_id === $customerId && $sub->location_id === $locationId
                            && $sub->product_id === $service['product_id'] && (int) $sub->product_revision === (int) $service['product_revision'];
                        if (! $valid) {
                            $errors[] = ['kind' => 'subscription', 'key' => $key, 'reason' => 'mapped_subscription_mismatch'];
                        }
                        $binding = $bindings->get($id);
                        $stamp = $binding ? strtotime($binding->observed_at) : false;
                        $state = ! $binding ? 'none' : ($stamp !== false && $stamp <= now()->timestamp && $stamp >= now()->timestamp - 900 ? 'recent_record' : 'stale_record');
                        $blockers = [];
                        if (! $valid) {
                            $blockers[] = 'mapping_integrity';
                        }
                        if (($terms->access_type ?? null) !== 'pppoe') {
                            $blockers[] = 'trusted_ipoe_adapter_unverified';
                        } elseif ($state !== 'recent_record') {
                            $blockers[] = 'fresh_binding_required';
                        }
                        if (($sub->status ?? null) !== 'legacy_unbound') {
                            $blockers[] = 'subscription_state_review';
                        }
                        $serviceOpen = 0;
                        $serviceRecovery = 0;
                        $sourceAmount = 0;
                        $ledgerValid = true;
                        foreach ($service['open_items'] as $item) {
                            $amount = (int) $item['outstanding_idr'];
                            $sourceAmount += $amount;
                            $invoice = $invoices->get($invoiceKeys->get($item['legacy_id']));
                            if (! $checkInvoice($invoice, 'legacy_opening', $id, $amount)
                                || $invoice->issued_on !== $item['issued_on'] || $invoice->due_on !== $item['due_on']) {
                                $errors[] = ['kind' => 'invoice', 'key' => $item['legacy_id'], 'reason' => 'opening_invoice_mismatch'];
                                $ledgerValid = false;

                                continue;
                            }
                            $matched += $amount;
                            if ($reviews->has($invoice->id)) {
                                $blockers[] = 'provider_review';
                            }
                            if ($invoice->paid_at === null) {
                                $serviceOpen += $amount;
                            }
                            if ($link = $reversals->get($invoice->id)) {
                                $replacement = $recoveries->get($link->replacement_invoice_id);
                                if (! $invoice->paid_at || ! $checkInvoice($replacement, 'reversal_recovery', $id, $amount)) {
                                    $errors[] = ['kind' => 'invoice', 'key' => $item['legacy_id'], 'reason' => 'recovery_invoice_mismatch'];
                                    $ledgerValid = false;

                                    continue;
                                }
                                if ($replacement->paid_at === null) {
                                    $serviceRecovery += $amount;
                                }
                                if ($reviews->has($replacement->id)) {
                                    $blockers[] = 'provider_review';
                                }
                            }
                        }
                        if (! $ledgerValid) {
                            $blockers[] = 'opening_ledger_integrity';
                        }
                        if ($serviceOpen + $serviceRecovery > 0) {
                            $blockers[] = 'opening_debt_review';
                        }
                        $outstanding += $serviceOpen;
                        $recoveryOpen += $serviceRecovery;
                        // This report never permits or performs adoption. The recorded binding is not current live proof.
                        $blockers[] = 'operator_cutover_and_live_verification_required';
                        $services[] = [
                            'service_key' => $key, 'subscription_id' => $id, 'status' => $sub->status ?? null,
                            'access_type' => $terms->access_type ?? null, 'binding_state' => $state,
                            'binding_id' => $binding->id ?? null, 'observed_at' => $binding->observed_at ?? null,
                            'opening_idr' => $sourceAmount, 'open_original_idr' => $ledgerValid ? $serviceOpen : null,
                            'open_recovery_idr' => $ledgerValid ? $serviceRecovery : null, 'blockers' => array_values(array_unique($blockers)),
                        ];
                    }
                }
            }

            return ['batch_id' => $batch, 'cutoff_on' => $row->cutoff_on, 'inventory_only' => true,
                'integrity_ok' => $errors === [] && $matched === $totals['opening_idr'],
                'source_totals' => $totals, 'matched_opening_idr' => $matched,
                'open_original_idr' => $errors === [] ? $outstanding : null,
                'open_recovery_idr' => $errors === [] ? $recoveryOpen : null,
                'conflicts' => $errors, 'services' => $services];
        })]);
    }

    private function detail(int $organization, string $id): array
    {
        $row = $this->imports($organization)->where('id', $id)->first();
        abort_unless($row, 404);
        $customers = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);

        $services = [];
        foreach ($customers as $customer) {
            foreach ($customer['locations'] as $location) {
                foreach ($location['services'] as $service) {
                    $services[] = [
                        'customer_key' => $customer['legacy_id'], 'location_key' => $location['legacy_id'],
                        'service_key' => $service['legacy_id'], 'product_id' => $service['product_id'],
                        'product_revision' => $service['product_revision'], 'opening_idr' => array_sum(array_column($service['open_items'], 'outstanding_idr')),
                    ];
                }
            }
        }

        return [
            'id' => $row->id, 'source' => $row->source, 'cutoff_on' => $row->cutoff_on, 'digest' => $row->digest,
            'totals' => json_decode($row->totals, true, 512, JSON_THROW_ON_ERROR), 'created_at' => $row->created_at,
            'committed_at' => $row->committed_at, 'commit_note' => $row->commit_note,
            'services' => $services,
            'conflicts' => $row->committed_at ? [] : $this->conflicts($organization, $row->source, $customers),
            'mapping' => $row->committed_at ? DB::table('legacy_import_keys')->where('organization_id', $organization)->where('import_id', $id)
                ->orderBy('kind')->orderBy('external_id')->get(['kind', 'external_id', 'entity_id']) : [],
        ];
    }

    private function key(object $row, string $kind, string $externalId): string
    {
        $id = (string) Str::uuid();
        DB::table('legacy_import_keys')->insert([
            'organization_id' => $row->organization_id, 'import_id' => $row->id, 'source' => $row->source,
            'kind' => $kind, 'external_id' => $externalId, 'entity_id' => $id,
        ]);

        return $id;
    }

    private function imports(int $organization): Builder
    {
        return DB::table('legacy_imports')->where('organization_id', $organization);
    }

    private function lock(int $organization): void
    {
        DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
    }

    private function authorize(Request $request, int $organization, bool $write = false): void
    {
        foreach (['customers.read', 'subscriptions.read', 'catalog.read', 'billing.read', 'network.read'] as $permission) {
            Access::requirePermission($request->user(), $organization, $permission);
        }
        if ($write) {
            foreach (['customers.manage', 'subscriptions.manage', 'billing.issue', 'network.manage', 'network.review', 'migration.import'] as $permission) {
                Access::requirePermission($request->user(), $organization, $permission);
            }
        }
    }
}
