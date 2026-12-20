<?php

namespace App\Domain\Migration;

use App\Domain\Identity\Registration;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

final class BillingNewReadiness
{
    /** Review incomplete, whitelisted source data without inventing missing values. */
    public function review(array $snapshot): array
    {
        if (array_diff(array_keys($snapshot), ['format', 'request_id', 'source', 'cutoff_on', 'expected_totals', 'product_map', 'customers', 'invoices'])) {
            throw new InvalidArgumentException('Unexpected snapshot fields. Export only approved noncredential fields.');
        }
        $rules = BillingNewBatchPlanner::rules(5000, 10000, 5000);
        $rules['product_map'] = ['present', 'array', 'list', 'max:5000'];
        $rules['customers.*.access_type'] = ['required', 'in:pppoe,ipoe,static'];
        $rules['customers.*.segment'] = ['sometimes', 'nullable', 'in:residential,business'];
        $rules['customers.*.site_label'] = ['sometimes', 'nullable', 'string', 'max:100'];
        $rules['customers.*.site_address'] = ['sometimes', 'nullable', 'string', 'max:1000'];
        $rules['customers.*.email'] = ['present', 'nullable', 'string', 'max:128'];
        $rules['customers.*.id'] = ['required', 'integer', 'min:1', 'max:4294967295'];
        $rules['invoices.*.id'] = ['required', 'integer', 'min:1', 'max:4294967295'];
        $rules['invoices.*.active_paid_count'] = ['required', 'integer', 'min:0', 'max:2147483647'];
        foreach (['customers', 'locations', 'services', 'open_items', 'opening_idr'] as $field) {
            $rules['expected_totals.'.$field] = ['required', 'integer', 'min:0', 'max:1000000000000000'];
        }
        $data = Validator::make($snapshot, $rules)->validate();
        if ($data['cutoff_on'] > now('Asia/Jakarta')->toDateString()) {
            throw new InvalidArgumentException('Cutoff cannot be in the future.');
        }
        $maps = [];
        $global = [];
        foreach ($data['product_map'] as $map) {
            $key = $map['paket_id'].':'.$map['access_type'];
            if (isset($maps[$key])) {
                $global[] = 'duplicate_product_mapping';
            }
            $maps[$key] = true;
        }
        $counts = array_count_values(array_map(fn ($row) => (int) $row['id'], $data['customers']));
        $invoiceCounts = array_count_values(array_map(fn ($row) => (int) $row['id'], $data['invoices']));
        $invoiceIssues = [];
        $serviceInvoiceIssues = [];
        $opening = 0;
        foreach ($data['invoices'] as $invoice) {
            $opening += (int) $invoice['amount'];
            $issues = [];
            if ($invoiceCounts[(int) $invoice['id']] > 1) {
                $issues[] = 'duplicate_invoice';
            }
            if (! isset($counts[(int) $invoice['customer_id']])) {
                $issues[] = 'unlinked_invoice';
            }
            if ((int) $invoice['active_paid_count'] !== 0) {
                $issues[] = 'receipt_reconciliation_required';
            }
            if ($invoice['issued_on'] > $data['cutoff_on'] || $invoice['due_date'] < $invoice['issued_on']) {
                $issues[] = 'invoice_date_review';
            }
            if ($issues !== []) {
                $invoiceIssues[] = ['invoice_id' => (int) $invoice['id'], 'customer_id' => (int) $invoice['customer_id'], 'blockers' => $issues];
                $serviceInvoiceIssues[(int) $invoice['customer_id']] = true;
            }
        }
        $rows = [];
        $blockerCounts = [];
        $enrichment = [];
        foreach ($data['customers'] as $index => $customer) {
            $issues = [];
            $missing = [];
            if ($counts[(int) $customer['id']] > 1) {
                $issues[] = 'duplicate_service';
            }
            if ($customer['deleted_at'] !== null) {
                $issues[] = 'deleted_service';
            }
            if ($customer['access_type'] === 'static') {
                $issues[] = 'static_adoption_review';
            } elseif (! isset($maps[$customer['paket_id'].':'.$customer['access_type']])) {
                $issues[] = 'product_mapping_required';
            }
            foreach (['segment', 'site_label', 'site_address'] as $field) {
                if (! isset($customer[$field]) || trim($customer[$field]) === '') {
                    $issues[] = $field.'_required';
                    $missing[$field] = null;
                }
            }
            $phone = Registration::normalizePhone($customer['nomor_hpwa']);
            if ($phone !== null && ! preg_match('/^\+[1-9][0-9]{7,14}$/D', $phone)) {
                $issues[] = 'contact_phone_review';
            }
            if ($customer['email'] !== null && Validator::make(['email' => $customer['email']], ['email' => ['email:rfc', 'max:128']])->fails()) {
                $issues[] = 'contact_email_review';
            }
            if (isset($serviceInvoiceIssues[(int) $customer['id']])) {
                $issues[] = 'opening_invoice_review';
            }
            foreach ($issues as $issue) {
                $blockerCounts[$issue] = ($blockerCounts[$issue] ?? 0) + 1;
            }
            $rows[] = ['row' => $index + 1, 'customer_id' => (int) $customer['id'], 'paket_id' => (int) $customer['paket_id'],
                'access_type' => $customer['access_type'], 'blockers' => $issues];
            if ($missing !== []) {
                $enrichment[] = ['customer_id' => (int) $customer['id'], 'fields' => $missing];
            }
        }
        $totals = ['customers' => count($rows), 'locations' => count($rows), 'services' => count($rows),
            'open_items' => count($data['invoices']), 'opening_idr' => $opening];
        $match = $totals == array_map('intval', $data['expected_totals']);
        if (! $match) {
            $global[] = 'independent_totals_mismatch';
        }
        $bytes = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ready = $global === [] && $blockerCounts === [] && $invoiceIssues === [];
        ksort($blockerCounts);

        return [
            'format' => 'billingnew-readiness-v1', 'source' => $data['source'], 'cutoff_on' => $data['cutoff_on'],
            'source_digest' => hash('sha256', $bytes), 'status' => $ready ? 'ready_for_planning' : 'review_required',
            'ready_for_planning' => $ready, 'target_validation_performed' => false,
            'needs_batching' => count($rows) > 100 || count($data['invoices']) > 200 || strlen($bytes) > 524288,
            'source_totals' => $totals, 'expected_totals' => array_map('intval', $data['expected_totals']),
            'independent_totals_match' => $match, 'product_mapping_count' => count($maps),
            'blocked_services' => count(array_filter($rows, fn ($row) => $row['blockers'] !== [])),
            'blocker_counts' => array_map(fn ($code) => ['code' => $code, 'services' => $blockerCounts[$code]], array_keys($blockerCounts)),
            'global_blockers' => array_values(array_unique($global)),
            'services' => $rows, 'invoice_issues' => $invoiceIssues, 'enrichment_required' => $enrichment,
        ];
    }
}
