<?php

namespace App\Domain\Billing;

use App\Domain\Identity\Audit;
use App\Domain\Identity\MembershipScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PaymentCorrections
{
    public static function requireReceipt(User $actor, int $organization, string $payment): object
    {
        $row = DB::table('payments')->where('organization_id', $organization)->where('id', $payment)->first();
        abort_unless($row, 404);
        if (! MembershipScope::all($actor, $organization)) {
            $allocations = DB::table('payment_allocations as a')->join('invoices as i', function ($join): void {
                $join->on('i.organization_id', '=', 'a.organization_id')->on('i.id', '=', 'a.invoice_id');
            })->where('a.organization_id', $organization)->where('a.payment_id', $payment)->pluck('i.subscription_id');
            abort_if($row->unallocated_idr > 0 || $allocations->isEmpty(), 403);
            foreach ($allocations as $subscription) {
                MembershipScope::requireResource($actor, $organization, 'subscription', $subscription);
            }
        }

        return $row;
    }

    public static function balances(object $receipt): array
    {
        $organization = $receipt->organization_id;
        $payment = $receipt->id;
        $manual = DB::table('payment_corrections')->where('organization_id', $organization)->where('payment_id', $payment);
        $invoiceRefunds = (int) DB::table('invoice_adjustments as a')->join('payment_allocations as p', function ($join): void {
            $join->on('p.organization_id', '=', 'a.organization_id')->on('p.invoice_id', '=', 'a.invoice_id');
        })->where('a.organization_id', $organization)->where('p.payment_id', $payment)->where('a.kind', 'refund')->sum('a.amount_idr');
        $unallocated = (int) DB::table('payment_refunds')->where('organization_id', $organization)->where('payment_id', $payment)->sum('amount_idr');
        $cancellations = (int) DB::table('installation_cancellation_refunds')->where('organization_id', $organization)->where('payment_id', $payment)->sum('amount_idr');
        $provider = DB::table('tripay_reversals')->where('organization_id', $organization)->where('payment_id', $payment)->first();

        return [
            'principal_remaining_idr' => max(0, (int) $receipt->amount_idr - (int) (clone $manual)->sum('principal_idr') - $invoiceRefunds - $unallocated - $cancellations - (int) ($provider?->principal_idr ?? 0)),
            'unallocated_remaining_idr' => max(0, (int) $receipt->unallocated_idr - $unallocated - (int) (clone $manual)->sum('unallocated_idr') - (int) ($provider?->unallocated_idr ?? 0)),
            'gateway_fee_remaining_idr' => max(0, (int) $receipt->gateway_fee_idr - (int) (clone $manual)->sum('gateway_fee_idr')),
        ];
    }

    public static function invoiceRemaining(int $organization, string $invoice, int $allocated): int
    {
        $returned = (int) DB::table('payment_correction_items')->where('organization_id', $organization)->where('invoice_id', $invoice)->sum('amount_idr')
            + (int) DB::table('invoice_adjustments')->where('organization_id', $organization)->where('invoice_id', $invoice)->where('kind', 'refund')->sum('amount_idr')
            + (int) DB::table('installation_cancellation_refunds')->where('organization_id', $organization)->where('invoice_id', $invoice)->sum('amount_idr');
        if (DB::table('tripay_reversal_items')->where('organization_id', $organization)->where('original_invoice_id', $invoice)->exists()) {
            $returned += $allocated;
        }

        return max(0, $allocated - $returned);
    }

    public static function referenceUsed(int $organization, string $reference): bool
    {
        foreach (['payment_refunds' => 'reference', 'invoice_adjustments' => 'reference', 'installation_cancellation_refunds' => 'reference',
            'tripay_reversals' => 'evidence_reference', 'payment_corrections' => 'evidence_reference'] as $table => $column) {
            if (DB::table($table)->where('organization_id', $organization)->where($column, $reference)->exists()) {
                return true;
            }
        }

        return false;
    }

    public static function record(User $actor, int $organization, string $payment, array $input): array
    {
        return DB::transaction(function () use ($actor, $organization, $payment, $input): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $receipt = self::requireReceipt($actor, $organization, $payment);
            DB::table('payments')->where('organization_id', $organization)->where('id', $payment)->lockForUpdate()->first();
            $prior = DB::table('payment_corrections')->where('organization_id', $organization)->where('request_id', $input['request_id'])->first();
            $items = $input['items'];
            usort($items, fn ($a, $b) => strcmp($a['invoice_id'], $b['invoice_id']));
            if ($prior) {
                $saved = DB::table('payment_correction_items')->where('organization_id', $organization)->where('correction_id', $prior->id)->orderBy('invoice_id')
                    ->get(['invoice_id', 'amount_idr'])->map(fn ($row) => (array) $row)->all();
                abort_unless($prior->payment_id === $payment && $prior->kind === $input['kind'] && $prior->evidence_reference === $input['evidence_reference']
                    && $prior->unallocated_idr === (int) $input['unallocated_idr'] && $prior->gateway_fee_idr === (int) $input['gateway_fee_idr']
                    && $prior->occurred_on === $input['occurred_on'] && $prior->recovery_due_on === ($input['recovery_due_on'] ?? null)
                    && $prior->reason === $input['reason'] && $saved === $items, 409);

                return [self::dto($organization, $prior->id), false];
            }
            abort_if(self::referenceUsed($organization, $input['evidence_reference']), 409);
            $today = now('Asia/Jakarta')->toDateString();
            abort_unless($input['occurred_on'] <= $today && $input['occurred_on'] >= CarbonImmutable::parse($receipt->verified_at)->setTimezone('Asia/Jakarta')->toDateString(), 422);
            $due = $input['recovery_due_on'] ?? null;
            abort_unless($input['kind'] === 'reversal' && $items !== [] ? ($due && $due >= $today) : $due === null, 422);
            $principal = (int) $input['unallocated_idr'] + array_sum(array_column($items, 'amount_idr'));
            abort_unless($principal + (int) $input['gateway_fee_idr'] > 0, 422);
            $remaining = self::balances($receipt);
            abort_unless($principal <= $remaining['principal_remaining_idr'] && (int) $input['unallocated_idr'] <= $remaining['unallocated_remaining_idr']
                && (int) $input['gateway_fee_idr'] <= $remaining['gateway_fee_remaining_idr'], 409, 'The proposed return exceeds the unreconciled receipt.');
            $invoices = [];
            foreach ($items as $item) {
                $invoice = DB::table('invoices')->where('organization_id', $organization)->where('id', $item['invoice_id'])->lockForUpdate()->first();
                $allocated = DB::table('payment_allocations')->where('organization_id', $organization)->where('payment_id', $payment)->where('invoice_id', $item['invoice_id'])->value('amount_idr');
                abort_unless($invoice && $invoice->paid_at && $allocated, 404);
                abort_if(DB::table('billing_review_items')->where('organization_id', $organization)->where('invoice_id', $invoice->id)->whereNull('resolved_at')->exists(),
                    409, 'Resolve the invoice correction before recording a separate return.');
                abort_unless((int) $item['amount_idr'] <= self::invoiceRemaining($organization, $invoice->id, $allocated), 409, 'Invoice funds were already returned.');
                $invoices[$invoice->id] = $invoice;
            }
            $id = (string) Str::uuid();
            DB::table('payment_corrections')->insert([
                'id' => $id, 'organization_id' => $organization, 'payment_id' => $payment, 'request_id' => $input['request_id'],
                'kind' => $input['kind'], 'principal_idr' => $principal, 'unallocated_idr' => $input['unallocated_idr'], 'gateway_fee_idr' => $input['gateway_fee_idr'],
                'evidence_reference' => $input['evidence_reference'], 'occurred_on' => $input['occurred_on'], 'recovery_due_on' => $due,
                'reason' => $input['reason'], 'recorded_by' => $actor->id, 'created_at' => now(),
            ]);
            foreach ($items as $item) {
                $invoice = $invoices[$item['invoice_id']];
                $recovery = null;
                if ($input['kind'] === 'reversal') {
                    $recovery = (string) Str::uuid();
                    DB::table('invoices')->insert(['id' => $recovery, 'organization_id' => $organization, 'subscription_id' => $invoice->subscription_id,
                        'kind' => 'manual_recovery', 'amount_idr' => $item['amount_idr'], 'issued_on' => $today, 'due_on' => $due, 'created_at' => now(), 'updated_at' => now()]);
                }
                DB::table('payment_correction_items')->insert(['organization_id' => $organization, 'correction_id' => $id, 'invoice_id' => $invoice->id,
                    'amount_idr' => $item['amount_idr'], 'recovery_invoice_id' => $recovery]);
            }
            Audit::record('payment.manual_correction_recorded', $actor->id, $organization, $id,
                ['kind' => $input['kind'], 'principal_idr' => $principal, 'gateway_fee_idr' => (int) $input['gateway_fee_idr'], 'provider_transfer' => false]);

            return [self::dto($organization, $id), true];
        });
    }

    public static function dto(int $organization, string $id): array
    {
        $row = DB::table('payment_corrections')->where('organization_id', $organization)->where('id', $id)->first();
        abort_unless($row, 404);

        return [...(array) $row, 'items' => DB::table('payment_correction_items')->where('organization_id', $organization)->where('correction_id', $id)->orderBy('invoice_id')->get(),
            'provider_transfer_performed' => false, 'automatic_network_change' => false];
    }
}
