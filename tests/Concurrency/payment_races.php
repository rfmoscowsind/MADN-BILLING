<?php

use App\Domain\Billing\PaymentCorrections;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\PaymentCorrectionController;
use App\Http\Controllers\PaymentExceptionController;
use App\Http\Controllers\TriPayController;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Direct runner for the isolated CT157 QA PostgreSQL database only:
 * APP_ENV=testing DB_CONNECTION=pgsql DB_DATABASE=madn_test php tests/Concurrency/payment_races.php
 *
 * Uses the real ledger controllers, separate forked connections, and synthetic
 * provider detail. It does not exercise HTTP middleware or contact a gateway.
 */
final class PaymentRaceHarness
{
    private const READY_SECONDS = 10;

    private const CASE_SECONDS = 30;

    private const CONTENTION_SECONDS = 5;

    private const PRIVATE_KEY = 'synthetic-payment-race-private-key';

    private array $organizations = [];

    private array $users = [];

    private array $processes = [];

    private string $directory;

    private ?string $correctionSchema = null;

    public function __construct()
    {
        $this->directory = sys_get_temp_dir().'/madn-payment-races-'.getmypid().'-'.bin2hex(random_bytes(6));
        if (! mkdir($this->directory, 0700)) {
            throw new RuntimeException('Could not create the private race directory.');
        }
    }

    public function run(): array
    {
        $cases = [];
        foreach (['exact_manual_replay', 'different_manual_same_invoice', 'manual_vs_verified_tripay', 'refund_cap_80_plus_80_of_100', 'allocated_refund_vs_reversal_cap'] as $name) {
            try {
                $fixture = $this->fixture($name);
                $result = match ($name) {
                    'exact_manual_replay' => $this->manualCase($fixture, true),
                    'different_manual_same_invoice' => $this->manualCase($fixture, false),
                    'manual_vs_verified_tripay' => $this->gatewayCase($fixture),
                    'refund_cap_80_plus_80_of_100' => $this->refundCase($fixture),
                    'allocated_refund_vs_reversal_cap' => $this->correctionCase($fixture),
                };
                $cases[$name] = ['ok' => ! in_array(false, $result['checks'], true), ...$result];
            } catch (Throwable $e) {
                $cases[$name] = ['ok' => false, 'error' => ['class' => get_class($e), 'message' => $e->getMessage()]];
            }
        }
        $passed = count(array_filter($cases, fn (array $case): bool => $case['ok']));

        return [
            'ok' => $passed === 5, 'scope' => 'synthetic_postgresql_concurrency',
            'gateway_mode' => 'in-process HTTP fake; stray requests prohibited',
            'cases_total' => count($cases), 'cases_passed' => $passed,
            'cases_failed' => count($cases) - $passed, 'cases_skipped' => 0, 'cases' => $cases,
        ];
    }

    private function fixture(string $name): array
    {
        return DB::transaction(function () use ($name): array {
            $stamp = now();
            $today = now('Asia/Jakarta')->toDateString();
            $organization = DB::table('organizations')->insertGetId([
                'name' => 'Synthetic payment race', 'slug' => 'payment-race-'.Str::uuid(),
                'created_at' => $stamp, 'updated_at' => $stamp,
            ]);
            $this->organizations[] = $organization;
            $user = (string) Str::uuid();
            $this->users[] = $user;
            DB::table('users')->insert([
                'id' => $user, 'name' => 'Synthetic payment race owner',
                'phone' => '+628'.str_pad((string) random_int(0, 9999999999), 10, '0', STR_PAD_LEFT),
                'phone_verified_at' => $stamp, 'password' => Hash::make('synthetic-race-fixture-password-only'),
                'created_at' => $stamp, 'updated_at' => $stamp,
            ]);
            DB::table('organization_memberships')->insert([
                'organization_id' => $organization, 'user_id' => $user, 'is_owner' => true,
                'created_at' => $stamp, 'updated_at' => $stamp,
            ]);
            $customer = (string) Str::uuid();
            DB::table('customer_accounts')->insert([
                'id' => $customer, 'organization_id' => $organization, 'name' => 'Synthetic payment race customer',
                'segment' => 'residential', 'version' => 1, 'created_at' => $stamp, 'updated_at' => $stamp,
            ]);
            $location = (string) Str::uuid();
            DB::table('service_locations')->insert([
                'id' => $location, 'organization_id' => $organization, 'customer_id' => $customer,
                'label' => 'Synthetic site', 'address' => 'Synthetic QA fixture only', 'version' => 1,
                'created_at' => $stamp, 'updated_at' => $stamp,
            ]);
            $product = (string) Str::uuid();
            DB::table('products')->insert([
                'id' => $product, 'organization_id' => $organization, 'code' => 'race-'.bin2hex(random_bytes(5)),
                'current_revision' => 1, 'created_at' => $stamp, 'updated_at' => $stamp,
            ]);
            DB::table('product_revisions')->insert([
                'organization_id' => $organization, 'product_id' => $product, 'revision' => 1,
                'name' => 'Synthetic race plan', 'billing_mode' => 'prepaid', 'access_type' => 'pppoe',
                'monthly_price_idr' => 100000, 'download_kbps' => 10000, 'upload_kbps' => 5000,
                'installation_fee_idr' => 100000, 'installation_timing' => 'before_install',
                'available' => true, 'created_at' => $stamp,
            ]);
            $subscription = (string) Str::uuid();
            DB::table('subscriptions')->insert([
                'id' => $subscription, 'organization_id' => $organization, 'customer_id' => $customer,
                'location_id' => $location, 'product_id' => $product, 'product_revision' => 1,
                'request_id' => (string) Str::uuid(), 'status' => 'pending_installation',
                'created_at' => $stamp, 'updated_at' => $stamp,
            ]);
            DB::table('installation_orders')->insert([
                'id' => (string) Str::uuid(), 'organization_id' => $organization, 'subscription_id' => $subscription,
                'installation_fee_idr' => 100000, 'installation_timing' => 'before_install',
                'status' => 'awaiting_installation_payment', 'version' => 2,
                'created_by' => $user, 'approved_by' => $user, 'approved_at' => $stamp,
                'created_at' => $stamp, 'updated_at' => $stamp,
            ]);
            $invoice = (string) Str::uuid();
            DB::table('invoices')->insert([
                'id' => $invoice, 'organization_id' => $organization, 'subscription_id' => $subscription,
                'kind' => 'installation', 'issued_on' => $today, 'due_on' => $today, 'amount_idr' => 100000,
                'created_at' => $stamp, 'updated_at' => $stamp,
            ]);

            return compact('name', 'organization', 'user', 'customer', 'subscription', 'invoice');
        });
    }

    private function manualInput(array $fixture): array
    {
        return [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$fixture['invoice']],
            'method' => 'cash', 'reference' => 'race-'.Str::uuid(), 'amount_idr' => 100000, 'confirmed' => true,
        ];
    }

    private function request(array $fixture, array $input, string $path): Request
    {
        $request = Request::create($path, 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], json_encode($input, JSON_THROW_ON_ERROR));
        $user = User::query()->findOrFail($fixture['user']);
        app()->instance('request', $request);
        // Laravel's request rebinding refreshes the authentication resolver.
        // Attach the synthetic actor afterwards; the real permission checks run.
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    private function manual(array $fixture, array $input): JsonResponse
    {
        return (new BillingController)->verify(
            $this->request($fixture, $input, '/organizations/'.$fixture['organization'].'/payments/verify'),
            $fixture['organization'],
        );
    }

    private function manualCase(array $fixture, bool $same): array
    {
        $first = $this->manualInput($fixture);
        $second = $same ? $first : $this->manualInput($fixture);
        $race = $this->race($fixture, [
            fn () => $this->manual($fixture, $first),
            fn () => $this->manual($fixture, $second),
        ]);
        $organization = $fixture['organization'];
        $payments = DB::table('payments')->where('organization_id', $organization)->get();
        $allocations = DB::table('payment_allocations')->where('organization_id', $organization)->get();
        $invoice = DB::table('invoices')->where('organization_id', $organization)->where('id', $fixture['invoice'])->first();
        $order = DB::table('installation_orders')->where('organization_id', $organization)->first();
        $receipt = $payments->first();
        $statuses = array_column($race['workers'], 'response_status');
        sort($statuses);
        $ids = array_column($race['workers'], 'record_id');
        $checks = [
            'both_workers_healthy' => $this->workersHealthy($race),
            'response_statuses' => $statuses === ($same ? [200, 201] : [201, 409]),
            'one_receipt' => $payments->count() === 1,
            'one_whole_invoice_allocation' => $allocations->count() === 1 && (int) $allocations->sum('amount_idr') === 100000,
            'receipt_unchanged_terms' => $receipt && (int) $receipt->amount_idr === 100000 && (int) $receipt->unallocated_idr === 0
                && $receipt->method === 'cash' && $receipt->verified_by === $fixture['user'],
            'same_replay_receipt' => ! $same || (count(array_unique($ids)) === 1 && ($ids[0] ?? null) === $receipt?->id),
            'invoice_settled_once' => $invoice && $invoice->paid_at !== null && $invoice->waived_at === null
                && (int) $invoice->amount_idr === 100000 && (int) $invoice->net_idr === 100000,
            'commercial_gate_only' => $order && $order->status === 'ready_for_provisioning' && (int) $order->version === 3,
            'one_receipt_audit' => $this->auditCount($organization, 'payment.verified') === 1,
            'one_invoice_audit' => $this->auditCount($organization, 'invoice.paid') === 1,
            'no_network_change' => $this->noNetworkChange($fixture),
            'no_provider_request' => array_sum(array_column($race['workers'], 'http_requests_stubbed')) === 0,
        ];

        return [
            'race' => $race, 'checks' => $checks,
            'ledger' => ['payments' => $payments->count(), 'allocations' => $allocations->count(), 'allocated_idr' => (int) $allocations->sum('amount_idr')],
        ];
    }

    private function gatewayCase(array $fixture): array
    {
        $checkout = (string) Str::uuid();
        $reference = 'QA-RACE-'.Str::uuid();
        DB::table('tripay_checkouts')->insert([
            'id' => $checkout, 'organization_id' => $fixture['organization'], 'customer_id' => $fixture['customer'],
            'request_id' => (string) Str::uuid(), 'channel' => 'BRIVA', 'provider_reference' => $reference,
            'principal_idr' => 100000, 'fee_customer_idr' => 4000, 'total_idr' => 104000,
            'status' => 'unpaid', 'expires_at' => now()->addHour(), 'created_by' => $fixture['user'],
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('tripay_checkout_items')->insert([
            'organization_id' => $fixture['organization'], 'checkout_id' => $checkout,
            'invoice_id' => $fixture['invoice'], 'amount_idr' => 100000,
        ]);
        $provider = [
            'merchant_ref' => $checkout, 'reference' => $reference, 'payment_method' => 'BRIVA', 'status' => 'PAID',
            'amount' => 104000, 'amount_received' => 100000, 'fee_customer' => 4000, 'fee_merchant' => 0,
            'total_fee' => 4000, 'paid_at' => now()->timestamp,
        ];
        $manual = $this->manualInput($fixture);
        $race = $this->race($fixture, [
            fn () => $this->manual($fixture, $manual),
            function () use ($checkout, $reference): JsonResponse {
                $body = json_encode([
                    'merchant_ref' => $checkout, 'reference' => $reference,
                    'status' => 'PAID', 'is_closed_payment' => 1,
                ], JSON_THROW_ON_ERROR);
                $request = Request::create('/callbacks/tripay', 'POST', [], [], [], [
                    'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
                    'HTTP_X_CALLBACK_EVENT' => 'payment_status',
                    'HTTP_X_CALLBACK_SIGNATURE' => hash_hmac('sha256', $body, self::PRIVATE_KEY),
                ], $body);
                app()->instance('request', $request);

                return (new TriPayController)->callback($request);
            },
        ], $provider);
        $organization = $fixture['organization'];
        $payments = DB::table('payments')->where('organization_id', $organization)->get();
        $allocations = DB::table('payment_allocations')->where('organization_id', $organization)->get();
        $gateway = $payments->firstWhere('method', 'tripay');
        $cash = $payments->firstWhere('method', 'cash');
        $row = DB::table('tripay_checkouts')->where('organization_id', $organization)->where('id', $checkout)->first();
        $manualWon = $race['workers'][0]['response_status'] === 201;
        $allocation = $allocations->first();
        $invoice = DB::table('invoices')->where('organization_id', $organization)->where('id', $fixture['invoice'])->first();
        $order = DB::table('installation_orders')->where('organization_id', $organization)->first();
        $checks = [
            'both_workers_healthy' => $this->workersHealthy($race),
            'callback_accepted' => $race['workers'][1]['response_status'] === 200 && $race['workers'][1]['success'] === true,
            'manual_created_or_conflicted' => in_array($race['workers'][0]['response_status'], [201, 409], true),
            'one_verified_provider_receipt' => $payments->where('method', 'tripay')->count() === 1
                && $gateway && (int) $gateway->amount_idr === 100000 && (int) $gateway->gateway_fee_idr === 4000
                && $gateway->verified_by === null && $gateway->reference === $reference,
            'one_whole_invoice_allocation' => $allocations->count() === 1 && (int) $allocations->sum('amount_idr') === 100000,
            'correct_winner_and_exception' => $manualWon
                ? ($payments->count() === 2 && $cash && $allocation?->payment_id === $cash->id
                    && (int) $cash->unallocated_idr === 0 && (int) $gateway?->unallocated_idr === 100000
                    && $row?->status === 'exception' && $row?->review_reason === 'allocation_conflict')
                : ($payments->count() === 1 && $cash === null && $allocation?->payment_id === $gateway?->id
                    && (int) $gateway?->unallocated_idr === 0 && $row?->status === 'paid' && $row?->review_reason === null),
            'checkout_links_receipt' => $gateway && $row?->payment_id === $gateway->id,
            'invoice_immutable_terms' => $invoice && $invoice->paid_at !== null && $invoice->waived_at === null
                && (int) $invoice->amount_idr === 100000 && (int) $invoice->net_idr === 100000,
            'commercial_gate_only' => $order && $order->status === 'ready_for_provisioning' && (int) $order->version === 3,
            'one_provider_audit' => $this->auditCount($organization, 'tripay.receipt_verified') === 1,
            'one_invoice_audit' => $this->auditCount($organization, 'invoice.paid') === 1,
            'no_network_change' => $this->noNetworkChange($fixture),
            'only_one_fake_detail_request' => $race['workers'][0]['http_requests_stubbed'] === 0 && $race['workers'][1]['http_requests_stubbed'] === 1,
        ];

        return [
            'race' => $race, 'checks' => $checks,
            'ledger' => [
                'winner' => $manualWon ? 'manual' : 'tripay', 'payments' => $payments->count(),
                'allocations' => $allocations->count(), 'allocated_idr' => (int) $allocations->sum('amount_idr'),
                'unallocated_idr' => (int) $payments->sum('unallocated_idr'), 'gateway_fee_idr' => (int) $payments->sum('gateway_fee_idr'),
                'checkout_status' => $row?->status,
            ],
        ];
    }

    private function refundCase(array $fixture): array
    {
        $input = [
            'request_id' => (string) Str::uuid(), 'customer_id' => $fixture['customer'], 'method' => 'transfer',
            'reference' => 'receipt-'.Str::uuid(), 'amount_idr' => 100, 'reason' => 'Synthetic unmatched receipt', 'confirmed' => true,
        ];
        $receipt = (new PaymentExceptionController)->record(
            $this->request($fixture, $input, '/organizations/'.$fixture['organization'].'/payments/exceptions'),
            $fixture['organization'],
        );
        if ($receipt->getStatusCode() !== 201) {
            throw new RuntimeException('Synthetic unmatched receipt was not created.');
        }
        $payment = $receipt->getData(true)['data']['id'];
        $returnedOn = now('Asia/Jakarta')->toDateString();
        $actions = [];
        for ($index = 0; $index < 2; $index++) {
            $refund = [
                'amount_idr' => 80, 'reference' => 'return-'.Str::uuid(), 'reason' => 'Synthetic competing return',
                'returned_on' => $returnedOn, 'confirmed' => true,
            ];
            $actions[] = fn () => (new PaymentExceptionController)->refund(
                $this->request($fixture, $refund, '/organizations/'.$fixture['organization'].'/payments/'.$payment.'/refund'),
                $fixture['organization'], $payment,
            );
        }
        $race = $this->race($fixture, $actions);
        $organization = $fixture['organization'];
        $refunds = DB::table('payment_refunds')->where('organization_id', $organization)->get();
        $original = DB::table('payments')->where('organization_id', $organization)->where('id', $payment)->first();
        $invoice = DB::table('invoices')->where('organization_id', $organization)->where('id', $fixture['invoice'])->first();
        $order = DB::table('installation_orders')->where('organization_id', $organization)->first();
        $statuses = array_column($race['workers'], 'response_status');
        sort($statuses);
        $checks = [
            'both_workers_healthy' => $this->workersHealthy($race),
            'one_accepted_one_conflict' => $statuses === [201, 409],
            'one_return_of_80' => $refunds->count() === 1 && (int) $refunds->sum('amount_idr') === 80,
            'original_receipt_immutable' => $original && (int) $original->amount_idr === 100 && (int) $original->unallocated_idr === 100
                && $original->reference === $input['reference'] && $original->exception_reason === $input['reason']
                && DB::table('payments')->where('organization_id', $organization)->count() === 1,
            'remaining_20' => (int) $original?->unallocated_idr - (int) $refunds->sum('amount_idr') === 20,
            'no_invoice_allocation' => DB::table('payment_allocations')->where('organization_id', $organization)->count() === 0
                && $invoice && $invoice->paid_at === null && $invoice->waived_at === null,
            'commercial_gate_unchanged' => $order && $order->status === 'awaiting_installation_payment' && (int) $order->version === 2,
            'one_return_audit' => $this->auditCount($organization, 'payment.manual_refund_recorded') === 1,
            'no_network_change' => $this->noNetworkChange($fixture),
            'no_provider_request' => array_sum(array_column($race['workers'], 'http_requests_stubbed')) === 0,
        ];

        return [
            'race' => $race, 'checks' => $checks,
            'ledger' => ['refunds' => $refunds->count(), 'refunded_idr' => (int) $refunds->sum('amount_idr'), 'remaining_idr' => (int) $original?->unallocated_idr - (int) $refunds->sum('amount_idr')],
        ];
    }

    private function auditCount(int $organization, string $event): int
    {
        return DB::table('audit_events')->where('organization_id', $organization)->where('event', $event)->count();
    }

    private function correctionCase(array $fixture): array
    {
        $receipt = $this->manual($fixture, $this->manualInput($fixture));
        if ($receipt->getStatusCode() !== 201) {
            throw new RuntimeException('Synthetic allocated receipt was not created.');
        }
        $organization = $fixture['organization'];
        $payment = $receipt->getData(true)['data']['id'];
        $originalReceipt = DB::table('payments')->where('id', $payment)->first();
        $originalInvoice = DB::table('invoices')->where('id', $fixture['invoice'])->first();
        $originalAllocation = DB::table('payment_allocations')->where('payment_id', $payment)->first();
        // Preserve every production-style immutability trigger. The actual migration
        // creates correction tables in a disposable, uniquely owned QA schema, while
        // foreign keys still reference this invocation's synthetic public fixtures.
        // Each fork inherits search_path and acquires an independent PG connection.
        $this->correctionSchema = 'madn_qa_correction_'.getmypid().'_'.bin2hex(random_bytes(6));
        DB::statement('CREATE SCHEMA "'.$this->correctionSchema.'"');
        config(['database.connections.pgsql.search_path' => $this->correctionSchema.',public']);
        DB::purge('pgsql');
        try {
            if (DB::selectOne('SELECT current_schema() AS name')->name !== $this->correctionSchema) {
                throw new RuntimeException('Correction race schema was not isolated.');
            }
            $migration = require __DIR__.'/../../database/migrations/2026_12_20_000034_create_manual_payment_corrections.php';
            $migration->up();
            $date = now('Asia/Jakarta')->toDateString();
            $actions = [];
            foreach (['refund', 'reversal'] as $kind) {
                $input = ['request_id' => (string) Str::uuid(), 'kind' => $kind,
                    'items' => [['invoice_id' => $fixture['invoice'], 'amount_idr' => 80000]], 'unallocated_idr' => 0, 'gateway_fee_idr' => 0,
                    'evidence_reference' => 'correction-race-'.Str::uuid(), 'occurred_on' => $date,
                    'recovery_due_on' => $kind === 'reversal' ? $date : null, 'reason' => 'Synthetic competing allocated return',
                    'external_funds_verified' => true, 'approved' => true];
                $actions[] = fn () => (new PaymentCorrectionController)->store(
                    $this->request($fixture, $input, '/organizations/'.$organization.'/payments/'.$payment.'/corrections'), $organization, $payment,
                );
            }
            $race = $this->race($fixture, $actions);
            $rows = DB::table('payment_corrections')->where('organization_id', $organization)->get();
            $items = DB::table('payment_correction_items')->where('organization_id', $organization)->get();
            $winner = $rows->first();
            $recovery = DB::table('invoices')->where('organization_id', $organization)->where('kind', 'manual_recovery')->get();
            $statuses = array_column($race['workers'], 'response_status');
            sort($statuses);
            $headerImmutable = $itemImmutable = false;
            if ($winner) {
                try {
                    DB::transaction(fn () => DB::table('payment_corrections')->where('id', $winner->id)->update(['reason' => 'Rejected test mutation']));
                } catch (QueryException $error) {
                    $headerImmutable = ($error->errorInfo[0] ?? null) === '55000';
                }
                try {
                    DB::transaction(fn () => DB::table('payment_correction_items')->where('correction_id', $winner->id)->delete());
                } catch (QueryException $error) {
                    $itemImmutable = ($error->errorInfo[0] ?? null) === '55000';
                }
            }
            $checks = [
                'both_workers_healthy' => $this->workersHealthy($race),
                'one_accepted_one_conflict' => $statuses === [201, 409],
                'one_return_of_80000' => $rows->count() === 1 && (int) $rows->sum('principal_idr') === 80000,
                'one_exact_return_item' => $items->count() === 1 && (int) $items->sum('amount_idr') === 80000,
                'principal_cap_remaining_20000' => PaymentCorrections::balances($originalReceipt)['principal_remaining_idr'] === 20000,
                'invoice_cap_remaining_20000' => PaymentCorrections::invoiceRemaining($organization, $fixture['invoice'], 100000) === 20000,
                'original_receipt_immutable' => $originalReceipt == DB::table('payments')->where('id', $payment)->first(),
                'original_invoice_immutable' => $originalInvoice == DB::table('invoices')->where('id', $fixture['invoice'])->first(),
                'original_allocation_immutable' => $originalAllocation == DB::table('payment_allocations')->where('payment_id', $payment)->first(),
                'correction_header_and_items_immutable' => $headerImmutable && $itemImmutable,
                'recovery_only_for_winning_reversal' => $winner && ($winner->kind === 'reversal'
                    ? $recovery->count() === 1 && (int) $recovery->sum('amount_idr') === 80000 && $items->first()?->recovery_invoice_id === $recovery->first()?->id
                    : $recovery->isEmpty() && $items->first()?->recovery_invoice_id === null),
                'one_correction_audit' => $this->auditCount($organization, 'payment.manual_correction_recorded') === 1,
                'no_network_change' => $this->noNetworkChange($fixture),
                'no_provider_request' => array_sum(array_column($race['workers'], 'http_requests_stubbed')) === 0,
            ];

            return ['race' => $race, 'checks' => $checks, 'ledger' => ['winner' => $winner?->kind,
                'returned_idr' => (int) $rows->sum('principal_idr'), 'remaining_idr' => 100000 - (int) $rows->sum('principal_idr'),
                'recovery_idr' => (int) $recovery->sum('amount_idr'), 'schema_isolation' => true]];
        } finally {
            $this->dropCorrectionSchema();
        }
    }

    private function dropCorrectionSchema(): void
    {
        if ($this->correctionSchema === null) {
            return;
        }
        if (! preg_match('/^madn_qa_correction_[0-9]+_[a-f0-9]{12}$/D', $this->correctionSchema)) {
            throw new RuntimeException('Unexpected correction race schema identity.');
        }
        config(['database.connections.pgsql.search_path' => 'public']);
        DB::purge('pgsql');
        // Never disable immutable triggers or delete unrelated financial rows.
        // Only the schema created by this invocation is removed after workers stop.
        DB::statement('DROP SCHEMA "'.$this->correctionSchema.'" CASCADE');
        $this->correctionSchema = null;
    }

    private function noNetworkChange(array $fixture): bool
    {
        $sub = DB::table('subscriptions')->where('organization_id', $fixture['organization'])->where('id', $fixture['subscription'])->first();

        return $sub && $sub->status === 'pending_installation' && $sub->activated_at === null && $sub->activation_intent_id === null
            && DB::table('provisioning_outbox')->where('organization_id', $fixture['organization'])->count() === 0
            && DB::table('network_intents')->where('organization_id', $fixture['organization'])->count() === 0;
    }

    private function workersHealthy(array $race): bool
    {
        return count($race['workers']) === 2 && $race['observed_waiting_workers'] === 2
            && count(array_unique(array_column($race['workers'], 'pg_backend_pid'))) === 2
            && array_all($race['workers'], fn (array $worker): bool => $worker['ok'] && $worker['exit_code'] === 0);
    }

    private function race(array $fixture, array $actions, ?array $provider = null): array
    {
        $prefix = $this->directory.'/'.$fixture['name'];
        $deadline = $this->clock() + self::CASE_SECONDS;
        $started = $this->clock();
        $pids = [];
        $statuses = [];
        // Never fork an open PDO socket. Each child reconnects; the coordinator
        // reconnects only after both forks and therefore has its own backend too.
        DB::purge('pgsql');
        try {
            foreach ($actions as $index => $action) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    throw new RuntimeException('Could not fork a payment worker.');
                }
                if ($pid === 0) {
                    $this->worker($fixture, $index, $prefix, $action, $provider);
                }
                $pids[$index] = $pid;
                $this->processes[$pid] = true;
            }
            $readyDeadline = min($deadline, $this->clock() + self::READY_SECONDS);
            while (! is_file($prefix.'-ready-0.json') || ! is_file($prefix.'-ready-1.json')) {
                $this->reap($pids, $statuses);
                $this->requireRunning($statuses, $prefix);
                if ($this->clock() >= $readyDeadline) {
                    throw new RuntimeException('Worker readiness deadline exceeded.');
                }
                usleep(10000);
            }
            $ready = [$this->read($prefix.'-ready-0.json'), $this->read($prefix.'-ready-1.json')];
            $backendPids = array_column($ready, 'pg_backend_pid');
            if (count(array_unique($backendPids)) !== 2 || min($backendPids) <= 0) {
                throw new RuntimeException('Workers did not acquire independent PostgreSQL backends.');
            }
            DB::statement("SET statement_timeout = '10s'");
            DB::statement("SET lock_timeout = '8s'");
            DB::beginTransaction();
            $coordinator = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
            if (in_array($coordinator, $backendPids, true)) {
                throw new RuntimeException('Coordinator connection was inherited by a worker.');
            }
            DB::table('organizations')->where('id', $fixture['organization'])->lockForUpdate()->first();
            $this->write($prefix.'-start.json', ['start' => true]);
            $contentionDeadline = min($deadline, $this->clock() + self::CONTENTION_SECONDS);
            do {
                $this->reap($pids, $statuses);
                $this->requireRunning($statuses, $prefix);
                // A start barrier alone does not prove overlap. Both real worker
                // transactions must be observed waiting on the organization lock.
                $waiting = DB::select(
                    'SELECT pid, cardinality(pg_blocking_pids(pid)) AS blockers FROM unnest(ARRAY[?, ?]::integer[]) AS workers(pid)',
                    $backendPids,
                );
                $blocked = count(array_filter($waiting, fn ($row): bool => (int) $row->blockers > 0));
                if ($blocked === 2) {
                    break;
                }
                if ($this->clock() >= $contentionDeadline) {
                    throw new RuntimeException('Both workers were not observed concurrently waiting for the ledger lock.');
                }
                usleep(10000);
            } while (true);
            DB::commit();
            while (count($statuses) !== 2) {
                $this->reap($pids, $statuses);
                if (count($statuses) === 2) {
                    break;
                }
                if ($this->clock() >= $deadline) {
                    throw new RuntimeException('Worker completion deadline exceeded.');
                }
                usleep(10000);
            }
            $workers = [];
            foreach ($pids as $index => $pid) {
                $workers[$index] = [
                    ...$this->read($prefix.'-result-'.$index.'.json'),
                    'exit_code' => pcntl_wifexited($statuses[$index]) ? pcntl_wexitstatus($statuses[$index]) : null,
                ];
                if ($workers[$index]['process_pid'] !== $pid || $workers[$index]['pg_backend_pid'] !== $backendPids[$index]) {
                    throw new RuntimeException('Worker process or PostgreSQL backend identity changed unexpectedly.');
                }
            }

            return [
                'coordinator_pg_backend_pid' => $coordinator, 'observed_waiting_workers' => $blocked,
                'duration_ms' => (int) round(($this->clock() - $started) * 1000), 'workers' => $workers,
            ];
        } finally {
            try {
                if (DB::connection()->transactionLevel() > 0) {
                    DB::rollBack();
                }
            } finally {
                $errors = $this->stopWorkers(array_values($pids));
                if ($errors !== []) {
                    throw new RuntimeException(implode('; ', $errors));
                }
            }
        }
    }

    private function clock(): float
    {
        return hrtime(true) / 1e9;
    }

    private function worker(array $fixture, int $index, string $prefix, callable $action, ?array $provider): never
    {
        $backend = null;
        $stubbed = 0;
        $result = [];
        $exit = 1;
        try {
            pcntl_async_signals(true);
            pcntl_signal(SIGALRM, function (): void {
                throw new RuntimeException('Worker alarm deadline exceeded.');
            });
            pcntl_alarm(self::CASE_SECONDS + 5);
            DB::purge('pgsql');
            DB::statement("SET statement_timeout = '15s'");
            DB::statement("SET lock_timeout = '12s'");
            DB::statement("SET idle_in_transaction_session_timeout = '20s'");
            $backend = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
            config([
                'tripay.enabled' => $provider !== null, 'tripay.sandbox' => true,
                'tripay.organization_id' => $fixture['organization'], 'tripay.merchant_code' => 'SYNTHETIC-QA',
                'tripay.api_key' => 'synthetic-race-api-key', 'tripay.private_key' => self::PRIVATE_KEY,
                'tripay.channels' => ['BRIVA'], 'tripay.callback_url' => null,
            ]);
            Http::preventStrayRequests();
            Http::fake(function (ClientRequest $request) use ($provider, &$stubbed) {
                $url = parse_url($request->url());
                parse_str($url['query'] ?? '', $query);
                if ($provider === null || $request->method() !== 'GET'
                    || ($url['scheme'] ?? '') !== 'https' || ($url['host'] ?? '') !== 'tripay.co.id'
                    || ($url['path'] ?? '') !== '/api-sandbox/transaction/detail'
                    || ($query['reference'] ?? null) !== $provider['reference']) {
                    throw new RuntimeException('Unexpected HTTP request in the synthetic race.');
                }
                $stubbed++;

                return Http::response(['success' => true, 'data' => $provider]);
            });
            $this->write($prefix.'-ready-'.$index.'.json', ['process_pid' => getmypid(), 'pg_backend_pid' => $backend]);
            $startDeadline = $this->clock() + self::READY_SECONDS;
            while (! is_file($prefix.'-start.json')) {
                if ($this->clock() >= $startDeadline) {
                    throw new RuntimeException('Worker start barrier deadline exceeded.');
                }
                usleep(10000);
            }
            try {
                $response = $action();
                $body = $response->getData(true);
                $result = [
                    'ok' => true, 'response_status' => $response->getStatusCode(),
                    'record_id' => $body['data']['id'] ?? null, 'success' => $body['success'] ?? null,
                ];
            } catch (HttpExceptionInterface $e) {
                $result = ['ok' => true, 'response_status' => $e->getStatusCode(), 'record_id' => null, 'success' => null];
            } catch (ValidationException $e) {
                $result = ['ok' => true, 'response_status' => 422, 'record_id' => null, 'success' => null, 'validation_errors' => $e->errors()];
            }
            $exit = 0;
        } catch (Throwable $e) {
            $result = [
                'ok' => false, 'response_status' => null, 'record_id' => null, 'success' => null,
                'error' => ['class' => get_class($e), 'message' => $e->getMessage()],
            ];
        } finally {
            pcntl_alarm(0);
            DB::disconnect('pgsql');
        }
        $this->write($prefix.'-result-'.$index.'.json', [
            'process_pid' => getmypid(), 'pg_backend_pid' => $backend, 'http_requests_stubbed' => $stubbed, ...$result,
        ]);
        exit($exit);
    }

    private function reap(array $pids, array &$statuses): void
    {
        foreach ($pids as $index => $pid) {
            if (array_key_exists($index, $statuses)) {
                continue;
            }
            $waited = pcntl_waitpid($pid, $status, WNOHANG);
            if ($waited === $pid) {
                $statuses[$index] = $status;
                unset($this->processes[$pid]);
            } elseif ($waited === -1) {
                throw new RuntimeException('Could not observe payment worker '.$pid.'.');
            }
        }
    }

    private function requireRunning(array $statuses, string $prefix): void
    {
        if ($statuses !== []) {
            $index = array_key_first($statuses);
            $path = $prefix.'-result-'.$index.'.json';
            $detail = is_file($path) ? $this->read($path) : [];
            throw new RuntimeException('Worker exited before concurrent lock observation: '.json_encode($detail, JSON_THROW_ON_ERROR));
        }
    }

    private function stopWorkers(array $pids): array
    {
        $remaining = array_values(array_filter($pids, fn (int $pid): bool => isset($this->processes[$pid])));
        foreach ([SIGTERM, SIGKILL] as $signal) {
            foreach ($remaining as $pid) {
                posix_kill($pid, $signal);
            }
            $deadline = $this->clock() + 2;
            while ($remaining !== [] && $this->clock() < $deadline) {
                foreach ($remaining as $index => $pid) {
                    $waited = pcntl_waitpid($pid, $status, WNOHANG);
                    if ($waited === $pid || $waited === -1) {
                        unset($remaining[$index], $this->processes[$pid]);
                    }
                }
                if ($remaining !== []) {
                    usleep(10000);
                }
            }
        }

        return array_map(fn (int $pid): string => 'Worker could not be reaped within the termination deadline: '.$pid, $remaining);
    }

    private function write(string $path, array $data): void
    {
        $temporary = $path.'.tmp-'.getmypid();
        if (file_put_contents($temporary, json_encode($data, JSON_THROW_ON_ERROR), LOCK_EX) === false || ! rename($temporary, $path)) {
            throw new RuntimeException('Could not persist a race barrier or result.');
        }
    }

    private function read(string $path): array
    {
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Could not read a race barrier or result.');
        }

        return json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    }

    public function cleanup(): array
    {
        $errors = $this->stopWorkers(array_keys($this->processes));
        try {
            $this->dropCorrectionSchema();
        } catch (Throwable $error) {
            $errors[] = 'Correction race schema cleanup failed: '.$error->getMessage();
        }
        foreach ($this->organizations as $organization) {
            try {
                DB::transaction(function () use ($organization): void {
                    // Only IDs created by this invocation are touched; never truncate.
                    foreach (['tripay_checkout_items', 'tripay_checkouts', 'payment_refunds', 'payment_allocations', 'payments',
                        'invoices', 'installation_orders', 'audit_events', 'subscriptions', 'product_revisions', 'products',
                        'service_locations', 'customer_accounts', 'organization_memberships'] as $table) {
                        DB::table($table)->where('organization_id', $organization)->delete();
                    }
                    DB::table('organizations')->where('id', $organization)->delete();
                });
            } catch (Throwable $e) {
                $errors[] = 'Organization '.$organization.': '.$e->getMessage();
            }
        }
        foreach ($this->users as $user) {
            try {
                DB::table('users')->where('id', $user)->delete();
            } catch (Throwable $e) {
                $errors[] = 'User '.$user.': '.$e->getMessage();
            }
        }
        foreach (glob($this->directory.'/*') ?: [] as $path) {
            if (! unlink($path)) {
                $errors[] = 'Could not remove temporary file '.$path;
            }
        }
        if (! rmdir($this->directory)) {
            $errors[] = 'Could not remove temporary directory '.$this->directory;
        }
        try {
            if (DB::table('organizations')->whereIn('id', $this->organizations)->exists()
                || DB::table('users')->whereIn('id', $this->users)->exists()) {
                $errors[] = 'Synthetic organization or user records remain.';
            }
        } catch (Throwable $e) {
            $errors[] = 'Could not verify fixture removal: '.$e->getMessage();
        }

        return ['ok' => $errors === [], 'organizations_created' => count($this->organizations), 'users_created' => count($this->users), 'errors' => $errors];
    }
}

$harness = null;
$output = ['ok' => false, 'scope' => 'synthetic_postgresql_concurrency'];
try {
    require __DIR__.'/../../vendor/autoload.php';
    $app = require __DIR__.'/../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    if (! $app->environment('testing') || config('database.default') !== 'pgsql'
        || DB::connection()->getDriverName() !== 'pgsql' || DB::connection()->getDatabaseName() !== 'madn_test'
        || DB::selectOne('SELECT current_database() AS name')->name !== 'madn_test') {
        throw new RuntimeException('Refusing to run outside APP_ENV=testing and PostgreSQL madn_test.');
    }
    foreach (['pcntl_fork', 'pcntl_waitpid', 'pcntl_async_signals', 'pcntl_signal', 'pcntl_alarm', 'posix_kill'] as $function) {
        if (! function_exists($function)) {
            throw new RuntimeException('Required process-control function unavailable: '.$function);
        }
    }
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT] as $signal) {
        pcntl_signal($signal, function (int $caught): void {
            throw new RuntimeException('Payment race interrupted by signal '.$caught.'.');
        });
    }
    Http::preventStrayRequests();
    DB::statement("SET statement_timeout = '15s'");
    DB::statement("SET lock_timeout = '8s'");
    $harness = new PaymentRaceHarness;
    $output = $harness->run();
} catch (Throwable $e) {
    $output['ok'] = false;
    $output['error'] = ['class' => get_class($e), 'message' => $e->getMessage()];
} finally {
    if ($harness !== null) {
        try {
            $output['cleanup'] = $harness->cleanup();
            $output['ok'] = $output['ok'] && $output['cleanup']['ok'];
        } catch (Throwable $e) {
            $output['ok'] = false;
            $output['cleanup'] = ['ok' => false, 'error' => $e->getMessage()];
        }
    }
}

echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
exit($output['ok'] ? 0 : 1);
