<?php

namespace App\Domain\Migration;

use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;

final class BillingNewBatchPlanner
{
    public const MAX_INPUT_BYTES = 8388608;

    private const BATCH_BYTES = 524288;

    public static function rules(int $customerLimit = 100, int $invoiceLimit = 200, int $mappingLimit = 100): array
    {
        return [
            'format' => ['required', 'in:billingnew-v1'],
            'request_id' => ['required', 'uuid'],
            'source' => ['required', 'string', 'max:80', 'regex:/^billingnew(?:[._-][a-z0-9]+)*$/D'],
            'cutoff_on' => ['required', 'date_format:Y-m-d'],
            'expected_totals' => ['required', 'array:customers,locations,services,open_items,opening_idr'],
            'product_map' => ['required', 'array', 'list', 'min:1', 'max:'.$mappingLimit],
            'product_map.*' => ['required', 'array:paket_id,access_type,product_id,product_revision'],
            'product_map.*.paket_id' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'product_map.*.access_type' => ['required', 'in:pppoe,ipoe'],
            'product_map.*.product_id' => ['required', 'uuid'],
            'product_map.*.product_revision' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'customers' => ['required', 'array', 'list', 'min:1', 'max:'.$customerLimit],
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
            'invoices' => ['present', 'array', 'list', 'max:'.$invoiceLimit],
            'invoices.*' => ['required', 'array:id,customer_id,status,issued_on,due_date,amount,active_paid_count'],
            'invoices.*.id' => ['required', 'integer', 'distinct', 'min:1', 'max:4294967295'],
            'invoices.*.customer_id' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'invoices.*.status' => ['required', 'in:pending'],
            'invoices.*.issued_on' => ['required', 'date_format:Y-m-d'],
            'invoices.*.due_date' => ['required', 'date_format:Y-m-d'],
            'invoices.*.amount' => ['required', 'string', 'regex:/^[1-9][0-9]{0,9}(?:\.0{1,2})?$/D'],
            'invoices.*.active_paid_count' => ['required', 'integer', 'in:0'],
        ];
    }

    /**
     * Pure offline preparation. Server-side revision, identity and ledger checks still apply.
     * The operator supplies independent totals for the exact approved snapshot, not inferred totals.
     */
    public function plan(array $snapshot): array
    {
        $rules = self::rules(5000, 10000, 5000);
        foreach (['customers', 'locations', 'services', 'open_items', 'opening_idr'] as $field) {
            $rules['expected_totals.'.$field] = ['required', 'integer', 'min:0', 'max:1000000000000000'];
        }
        if (array_diff(array_keys($snapshot), ['format', 'request_id', 'source', 'cutoff_on', 'expected_totals', 'product_map', 'customers', 'invoices'])) {
            throw new InvalidArgumentException('Unexpected snapshot fields. Export only approved noncredential fields.');
        }
        $data = Validator::make($snapshot, $rules)->validate();
        if ($data['cutoff_on'] > now('Asia/Jakarta')->toDateString()) {
            throw new InvalidArgumentException('Cutoff cannot be in the future.');
        }

        $maps = [];
        foreach ($data['product_map'] as $map) {
            $map['paket_id'] = (int) $map['paket_id'];
            $map['product_id'] = strtolower($map['product_id']);
            $map['product_revision'] = (int) $map['product_revision'];
            $key = $this->mapKey($map);
            if (isset($maps[$key])) {
                throw new InvalidArgumentException('Duplicate product mapping.');
            }
            $maps[$key] = $map;
        }
        $customers = [];
        foreach ($data['customers'] as $customer) {
            $customer['id'] = (int) $customer['id'];
            $customer['paket_id'] = (int) $customer['paket_id'];
            if ($customer['deleted_at'] !== null || isset($customers[$customer['id']]) || ! isset($maps[$this->mapKey($customer)])) {
                throw new InvalidArgumentException('Deleted, duplicate or unmapped service in approved snapshot.');
            }
            $customers[$customer['id']] = $customer;
        }
        ksort($customers, SORT_NUMERIC);
        $invoices = [];
        $invoiceIds = [];
        $opening = 0;
        foreach ($data['invoices'] as $invoice) {
            $invoice['id'] = (int) $invoice['id'];
            $invoice['customer_id'] = (int) $invoice['customer_id'];
            $invoice['active_paid_count'] = (int) $invoice['active_paid_count'];
            if (isset($invoiceIds[$invoice['id']]) || ! isset($customers[$invoice['customer_id']])
                || $invoice['issued_on'] > $data['cutoff_on'] || $invoice['due_date'] < $invoice['issued_on']) {
                throw new InvalidArgumentException('Duplicate, unlinked or invalid-date opening invoice.');
            }
            $invoiceIds[$invoice['id']] = true;
            $opening += (int) $invoice['amount'];
            $invoices[$invoice['customer_id']][$invoice['id']] = $invoice;
        }
        foreach ($invoices as &$group) {
            ksort($group, SORT_NUMERIC);
        }
        unset($group);
        $totals = $this->totals(count($customers), count($invoiceIds), $opening);
        if ($totals != array_map('intval', $data['expected_totals'])) {
            throw new InvalidArgumentException('Independent source control totals do not match the approved rows.');
        }

        $batches = [];
        $current = [];
        foreach ($customers as $customer) {
            $candidate = [...$current, $customer];
            $batch = $this->batch($data, $candidate, $maps, $invoices, count($batches) + 1);
            if ($this->fits($batch)) {
                $current = $candidate;

                continue;
            }
            if ($current === []) {
                throw new InvalidArgumentException('One service exceeds the indivisible batch limit.');
            }
            $batches[] = $this->batch($data, $current, $maps, $invoices, count($batches) + 1);
            $current = [$customer];
            if (! $this->fits($this->batch($data, $current, $maps, $invoices, count($batches) + 1))) {
                throw new InvalidArgumentException('One service exceeds the indivisible batch limit.');
            }
        }
        if ($current !== []) {
            $batches[] = $this->batch($data, $current, $maps, $invoices, count($batches) + 1);
        }
        $manifest = [
            'format' => 'billingnew-batch-manifest-v1', 'source' => $data['source'],
            'cutoff_on' => $data['cutoff_on'], 'plan_id' => strtolower($data['request_id']),
            'source_totals' => $totals, 'batch_count' => count($batches),
            'batches' => array_map(fn ($b) => [
                'file' => $b['file'], 'request_id' => $b['payload']['request_id'],
                'sha256' => hash('sha256', $b['bytes']), 'bytes' => strlen($b['bytes']),
                'expected_totals' => $b['payload']['expected_totals'],
            ], $batches),
        ];

        return ['manifest' => $manifest, 'batches' => $batches];
    }

    private function batch(array $data, array $customers, array $maps, array $invoices, int $number): array
    {
        $usedMaps = [];
        $items = [];
        $opening = 0;
        foreach ($customers as $customer) {
            $key = $this->mapKey($customer);
            $usedMaps[$key] = $maps[$key];
            foreach ($invoices[$customer['id']] ?? [] as $invoice) {
                $items[] = $invoice;
                $opening += (int) $invoice['amount'];
            }
        }
        ksort($usedMaps, SORT_STRING);
        $payload = [
            'format' => 'billingnew-v1', 'source' => $data['source'], 'cutoff_on' => $data['cutoff_on'],
            'expected_totals' => $this->totals(count($customers), count($items), $opening),
            'product_map' => array_values($usedMaps), 'customers' => array_values($customers), 'invoices' => $items,
        ];
        $payload['request_id'] = Uuid::uuid5($data['request_id'], 'billingnew-batch:'.$number.':'.hash('sha256', $this->json($payload)))->toString();

        return ['file' => sprintf('batch-%03d.json', $number), 'payload' => $payload, 'bytes' => $this->json($payload)];
    }

    private function fits(array $batch): bool
    {
        $totals = $batch['payload']['expected_totals'];

        return $totals['customers'] <= 100 && $totals['open_items'] <= 200
            && strlen($batch['bytes']) <= self::BATCH_BYTES;
    }

    private function totals(int $services, int $items, int $opening): array
    {
        return ['customers' => $services, 'locations' => $services, 'services' => $services,
            'open_items' => $items, 'opening_idr' => $opening];
    }

    private function mapKey(array $row): string
    {
        return (int) $row['paket_id'].':'.$row['access_type'];
    }

    private function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
    }
}
