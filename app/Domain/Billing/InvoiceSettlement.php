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
            if ($invoice->paid_at !== null || $invoice->waived_at !== null || $invoice->net_idr <= 0 || TriPay::disputedInvoice($organization, $invoice->id, $exceptCheckout)
                || self::reviewBlocksSettlement($organization, $invoice)) {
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
            } elseif ($invoice->kind === 'booster') {
                if ($sub->status !== 'active' || ! DB::table('booster_orders')->where('organization_id', $organization)->where('invoice_id', $invoice->id)
                    ->where('status', 'awaiting_payment')->where('price_idr', $invoice->amount_idr)->exists()) {
                    return false;
                }
            } elseif ($invoice->kind !== 'recurring' || ! in_array($sub->status, ['active', 'terminating', 'terminated'], true)) {
                return false;
            }
        }

        return true;
    }

    private static function reviewBlocksSettlement(int $organization, object $invoice): bool
    {
        $reviews = DB::table('billing_review_items')->where('organization_id', $organization)->where('invoice_id', $invoice->id)->whereNull('resolved_at');
        if (! (clone $reviews)->exists()) {
            return false;
        }
        if (! in_array($invoice->kind, ['recurring', 'plan_change'], true)
            || (clone $reviews)->whereNotIn('reason', ['prepaid_period_interrupted', 'postpaid_period_interrupted', 'plan_change_interrupted'])->exists()) {
            return true;
        }
        // Original arrears must remain payable while their own verified
        // financial restriction is still pausing service. Otherwise settlement
        // waits for a final pause calculation while restoration waits for that
        // settlement. Collect the unchanged snapshot and retain the review for
        // an explicit refund after the actual pause closes. Final compensation,
        // delivery, downgrade and termination reviews never use this exception.
        $originalArrears = DB::table('financial_hold_debts as d')->join('service_holds as h', function ($join): void {
            $join->on('h.organization_id', '=', 'd.organization_id')->on('h.id', '=', 'd.hold_id');
        })->where('d.organization_id', $organization)->where('d.invoice_id', $invoice->id)
            ->where('h.subscription_id', $invoice->subscription_id)->where('h.kind', 'financial')->whereNull('h.released_at')->exists();
        if (! $originalArrears || ! DB::table('billing_pauses')->where('organization_id', $organization)
            ->where('subscription_id', $invoice->subscription_id)->whereNull('end_on')->exists()) {
            return true;
        }

        return ! DB::table('subscriptions as s')->join('network_intents as n', function ($join): void {
            $join->on('n.organization_id', '=', 's.organization_id')->on('n.id', '=', 's.activation_intent_id');
        })->where('s.organization_id', $organization)->where('s.id', $invoice->subscription_id)->where('s.status', 'active')
            ->where('n.desired_state', 'restricted')->where('n.applied_state', 'restricted')->whereColumn('n.applied_version', 'n.version')->exists();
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
            } elseif ($invoice->kind === 'booster') {
                Boosters::paid($organization, $invoice->id);
            }
            Audit::record('invoice.paid', $actor, $organization, $invoice->id, ['payment_id' => $payment,
                'interruption_review_pending' => DB::table('billing_review_items')->where('organization_id', $organization)
                    ->where('invoice_id', $invoice->id)->whereNull('resolved_at')->exists()]);
        }
        $ids = $invoices->whereIn('kind', ['recurring', 'plan_change'])->pluck('subscription_id')->unique();
        foreach (DB::table('subscriptions')->where('organization_id', $organization)->whereIn('id', $ids)->get() as $sub) {
            ServiceHolds::releaseFinancialIfSettled($organization, $sub);
        }
    }
}
