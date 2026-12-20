<?php

namespace App\Domain\Billing;

use Illuminate\Support\Facades\DB;

final class InvoiceCorrection
{
    // Recompute from the original issued cycle, never from a client-supplied discount or price.
    public static function preview(int $organization, object $invoice): array
    {
        if ($invoice->kind === 'plan_change') {
            return SubscriptionChanges::correction($organization, $invoice);
        }
        $cycle = DB::table('billing_cycles')->where('organization_id', $organization)->where('invoice_id', $invoice->id)->first();
        abort_unless($invoice->kind === 'recurring' && $cycle && $cycle->amount_idr === $invoice->amount_idr, 409);
        $pauses = DB::table('billing_pauses')->where('organization_id', $organization)->where('subscription_id', $invoice->subscription_id);
        abort_if((clone $pauses)->whereNull('end_on')->exists(), 409, 'Wait for verified service restoration.');
        $saved = json_decode($cycle->calculation, true, 512, JSON_THROW_ON_ERROR);
        $inputs = $saved['inputs'] ?? null;
        if ($inputs === null) {
            // Older alpha cycles predate input snapshots; accept only a provable zero-discount, pinned-price calculation.
            $account = DB::table('billing_accounts')->where('organization_id', $organization)->where('subscription_id', $invoice->subscription_id)->first();
            $terms = DB::table('subscriptions as s')->join('product_revisions as r', function ($join): void {
                $join->on('r.organization_id', '=', 's.organization_id')->on('r.product_id', '=', 's.product_id')->on('r.revision', '=', 's.product_revision');
            })->where('s.organization_id', $organization)->where('s.id', $invoice->subscription_id)->first(['r.monthly_price_idr', 'r.billing_mode']);
            abort_unless($account && $terms && $account->schedule_revision === $cycle->schedule_revision
                && ($saved['discount_idr'] ?? null) === 0 && ($saved['period_days'] ?? 0) > 0
                && isset($saved['due_on'], $saved['chargeable_days'], $saved['subtotal_idr']), 409, 'Historical inputs require reconciliation.');
            $days = (int) $saved['period_days'];
            $original = intdiv($terms->monthly_price_idr * (int) $saved['chargeable_days'] + ($account->rounding === 'half_up' ? intdiv($days, 2) : 0), $days);
            abort_unless($original === $invoice->amount_idr && $original === $saved['subtotal_idr'], 409, 'Historical terms do not match.');
            $inputs = [
                'cycle_month' => substr($saved['due_on'], 0, 7), 'anchor_day' => $account->anchor_day,
                'billing_mode' => $terms->billing_mode, 'activation_date' => $account->charge_from ?? $account->activated_on,
                'monthly_price_idr' => $terms->monthly_price_idr, 'lead_days' => $account->lead_days, 'grace_days' => $account->grace_days,
                'rounding' => $account->rounding, 'excluded_intervals' => [], 'discount_kind' => 'nominal', 'discount_value' => 0,
            ];
        } else {
            $original = BillingCalendar::preview($inputs);
            abort_unless($original['total_idr'] === $invoice->amount_idr
                && $original['period_start'] === $cycle->period_start && $original['period_end_exclusive'] === $cycle->period_end, 409);
        }
        // Historical cycle snapshots predate postpaid_issuance; derive the mode from the immutable invoice label.
        $inputs['postpaid_issuance'] ??= ($invoice->issuance_basis === 'postpaid_lead' ? 'lead' : 'earned');
        $inputs['excluded_intervals'] = array_merge($inputs['excluded_intervals'], (clone $pauses)
            ->where('start_on', '<', $cycle->period_end)->where('end_on', '>', $cycle->period_start)->get()
            ->map(fn ($row) => ['start' => $row->start_on, 'end' => $row->end_on])->all());
        if ($cycle->cutoff_on !== null) {
            $inputs['excluded_intervals'][] = ['start' => $cycle->cutoff_on, 'end' => $cycle->period_end];
        }
        // A verified downgrade may occur after the advance invoice was issued.
        // Keep that invoice's face value and snapshot; calculate its credit from
        // the applied history and the actual remaining service days.
        $subscription = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $invoice->subscription_id)->first();
        $terms = SubscriptionChanges::termsAt($organization, $subscription, $cycle->period_start);
        $inputs['monthly_price_idr'] = min((int) $inputs['monthly_price_idr'], (int) $terms->monthly_price_idr);
        $inputs['plan_reduction_idr'] = SubscriptionChanges::downgradeReduction($organization, $invoice->subscription_id,
            $cycle->period_start, $cycle->period_end, $inputs['rounding'], $inputs);
        $inputs['compensation_idr'] = (int) ($inputs['compensation_idr'] ?? 0) + Compensation::reconciledAmount($organization, $invoice->id);
        $new = BillingCalendar::preview($inputs);
        $compensations = Compensation::reconciliation($organization, $invoice->id, $new['total_idr'],
            (int) $inputs['monthly_price_idr'], $new['period_days'], $new['chargeable_days'], $inputs['rounding']);
        $inputs['compensation_idr'] += array_sum(array_column($compensations, 'amount_idr'));
        $new = BillingCalendar::preview($inputs);
        abort_unless($new['period_start'] === $cycle->period_start && $new['period_end_exclusive'] === $cycle->period_end
            && $new['total_idr'] <= $invoice->net_idr, 409, 'Correction would increase an issued amount.');
        // Preserve original historical snapshot dates and issuance metadata; only amounts are recomputed.
        foreach (['issue_on', 'due_on'] as $field) {
            if (isset($saved[$field])) {
                $new[$field] = $saved[$field];
            }
        }
        $new['issuance_basis'] = $invoice->issuance_basis ?? 'standard';
        $new['lead_issued'] = array_key_exists('lead_issued', $saved)
            ? (bool) $saved['lead_issued']
            : ($new['issuance_basis'] === 'postpaid_lead');
        $new['unearned_days_at_issuance'] = (int) ($saved['unearned_days_at_issuance'] ?? 0);
        foreach (['scheduled_issue_on', 'scheduled_due_on', 'actual_issue_on', 'actual_due_on'] as $field) {
            if (array_key_exists($field, $saved)) {
                $new[$field] = $saved[$field];
            }
        }
        $delta = $invoice->net_idr - $new['total_idr'];

        return [
            'invoice_id' => $invoice->id, 'original_idr' => $invoice->amount_idr, 'credited_idr' => $invoice->credited_idr,
            'current_net_idr' => $invoice->net_idr, 'corrected_idr' => $new['total_idr'], 'delta_idr' => $delta,
            'issuance_basis' => $new['issuance_basis'],
            'kind' => $delta === 0 ? 'no_change' : ($invoice->paid_at ? 'refund' : 'credit'),
            'calculation' => $new, 'compensations' => $compensations,
        ];
    }
}
