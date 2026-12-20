<?php

namespace App\Domain\Billing;

use App\Domain\Identity\Audit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class InvoiceSettlement
{
    // Caller holds the organization lock and all invoice row locks.
    public static function eligible(int $organization, Collection $invoices, ?string $exceptCheckout = null): bool
    {
        foreach ($invoices as $invoice) {
            if ($invoice->paid_at !== null || $invoice->waived_at !== null || $invoice->net_idr <= 0 || TriPay::disputedInvoice($organization, $invoice->id, $exceptCheckout)) {
                return false;
            }
            $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $invoice->subscription_id)->first();
            if (! $sub) {
                return false;
            }
            if ($invoice->kind === 'installation') {
                $order = DB::table('installation_orders')->where('organization_id', $organization)->where('subscription_id', $sub->id)->first();
                $before = $sub->status === 'pending_installation' && $order && $order->status === 'awaiting_installation_payment';
                $after = $sub->status === 'active' && $order && $order->status === 'ready_for_provisioning' && $order->installation_timing === 'after_install';
                $cancelledCost = $sub->status === 'cancelled' && $order && $order->status === 'cancelled'
                    && DB::table('installation_cancellations')->where('organization_id', $organization)->where('invoice_id', $invoice->id)
                        ->where('installation_cost_idr', $invoice->net_idr)->where('installation_cost_idr', '>', 0)->exists();
                if ((! $before && ! $after && ! $cancelledCost) || $order->installation_fee_idr !== $invoice->amount_idr) {
                    return false;
                }
            } elseif ($invoice->kind === 'reversal_recovery') {
                if ($exceptCheckout !== null || $sub->status === 'cancelled' || ! DB::table('tripay_reversal_items')
                    ->where('organization_id', $organization)->where('replacement_invoice_id', $invoice->id)->exists()) {
                    return false;
                }
            } elseif ($invoice->kind === 'legacy_opening') {
                if (! in_array($sub->status, ['legacy_unbound', 'active', 'terminating', 'terminated'], true)) {
                    return false;
                }
            } elseif ($invoice->kind === 'plan_change') {
                $change = DB::table('subscription_plan_changes')->where('organization_id', $organization)->where('invoice_id', $invoice->id)->first();
                if (! $change || ! in_array($change->status, ['awaiting_payment', 'applied'], true)
                    || ($change->status === 'awaiting_payment' && ($sub->status !== 'active' || $change->period_end <= now('Asia/Jakarta')->toDateString()))) {
                    return false;
                }
            } elseif ($invoice->kind === 'manual_recovery') {
                if (! DB::table('payment_correction_items')->where('organization_id', $organization)->where('recovery_invoice_id', $invoice->id)->exists()) {
                    return false;
                }
            } elseif ($invoice->kind !== 'recurring' || ! in_array($sub->status, ['active', 'terminating', 'terminated'], true)) {
                return false;
            }
        }

        return true;
    }

    public static function allocate(int $organization, string $payment, Collection $invoices, ?string $actor): void
    {
        $now = now();
        foreach ($invoices as $invoice) {
            DB::table('payment_allocations')->insert([
                'organization_id' => $organization, 'payment_id' => $payment, 'invoice_id' => $invoice->id, 'amount_idr' => $invoice->net_idr,
            ]);
            DB::table('invoices')->where('organization_id', $organization)->where('id', $invoice->id)
                ->update(['paid_at' => $now, 'updated_at' => $now]);
            if ($invoice->kind === 'installation') {
                DB::table('installation_orders')->where('organization_id', $organization)->where('subscription_id', $invoice->subscription_id)->where('status', 'awaiting_installation_payment')
                    ->update(['status' => 'ready_for_provisioning', 'version' => 3, 'updated_at' => $now]);
            } elseif ($invoice->kind === 'plan_change') {
                SubscriptionChanges::paid($organization, $invoice->id);
            }
            Audit::record('invoice.paid', $actor, $organization, $invoice->id, ['payment_id' => $payment]);
        }
        $ids = $invoices->where('kind', 'recurring')->pluck('subscription_id')->unique();
        foreach (DB::table('subscriptions')->where('organization_id', $organization)->whereIn('id', $ids)->get() as $sub) {
            ServiceHolds::releaseFinancialIfSettled($organization, $sub);
        }
    }
}
