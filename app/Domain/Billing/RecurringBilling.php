<?php

namespace App\Domain\Billing;

use App\Domain\Identity\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class RecurringBilling
{
    public static function enroll(object $subscription, object $intent): void
    {
        $organization = $subscription->organization_id;
        $policy = DB::table('billing_policies as p')->leftJoin('customer_billing_overrides as o', function ($join) use ($subscription): void {
            $join->on('o.organization_id', '=', 'p.organization_id')->where('o.customer_id', $subscription->customer_id);
        })->where('p.organization_id', $organization)->first(['p.*', 'o.anchor_day as override_anchor', 'o.resume_mode as override_resume']);
        if (! $policy || ! in_array($intent->first_period, ['prorata', 'free_until_anchor'], true)) {
            throw new RuntimeException('billing_policy_not_configured');
        }
        $terms = DB::table('product_revisions')->where('organization_id', $organization)->where('product_id', $subscription->product_id)
            ->where('revision', $subscription->product_revision)->first();
        $date = CarbonImmutable::now('Asia/Jakarta')->startOfDay();
        $initial = self::initialAnchor($policy, $date);
        $anchor = $initial['anchor_day'];
        $month = $date->startOfMonth();
        $boundary = self::anchor($month, $anchor);
        if ($date->lt($boundary)) {
            $month = $month->subMonthNoOverflow();
        }
        if ($terms->billing_mode === 'postpaid') {
            $month = $month->addMonthNoOverflow();
        }
        DB::table('billing_accounts')->insert([
            'organization_id' => $organization, 'subscription_id' => $subscription->id,
            'anchor_day' => $anchor, 'anchor_source' => $initial['anchor_source'],
            'lead_days' => $policy->lead_days, 'grace_days' => $policy->grace_days,
            'rounding' => $policy->rounding, 'resume_mode' => $policy->override_resume ?? $terms->resume_mode ?? $policy->resume_mode,
            'postpaid_issuance' => $terms->postpaid_issuance ?? $policy->postpaid_issuance,
            'first_period' => $intent->first_period, 'activated_on' => $date->toDateString(),
            'next_cycle_month' => $month->toDateString(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // Resolve an initial calendar only. Existing accounts retain their pinned
    // anchor; an ordinary reconnect does not call enrollment again.
    public static function initialAnchor(object $policy, CarbonImmutable $activation): array
    {
        $mode = $policy->anchor_mode ?? 'configured';
        if (! in_array($mode, ['configured', 'activation_day'], true)) {
            throw new RuntimeException('invalid_billing_anchor_mode');
        }
        if (($policy->override_anchor ?? null) !== null) {
            return ['anchor_day' => (int) $policy->override_anchor, 'anchor_source' => 'customer_override'];
        }

        return $mode === 'activation_day'
            ? ['anchor_day' => $activation->setTimezone('Asia/Jakarta')->day, 'anchor_source' => 'activation_day']
            : ['anchor_day' => (int) $policy->anchor_day, 'anchor_source' => 'configured'];
    }

    public static function anchor(CarbonImmutable $month, int $anchor): CarbonImmutable
    {
        return $month->startOfMonth()->addDays(min($anchor, $month->daysInMonth) - 1);
    }

    private static function calculateCycle(int $organization, string $id, object $account, object $terms, CarbonImmutable $month, CarbonImmutable $start, CarbonImmutable $end, ?string $cutoff): array
    {
        $pauses = DB::table('billing_pauses')->where('organization_id', $organization)->where('subscription_id', $id)
            ->where('start_on', '<', $end->toDateString())->where(fn ($q) => $q->whereNull('end_on')->orWhere('end_on', '>', $start->toDateString()))
            ->get()->map(fn ($row) => ['start' => $row->start_on, 'end' => $row->end_on ?? $end->toDateString()])->all();
        if ($cutoff !== null) {
            $pauses[] = ['start' => $cutoff, 'end' => $end->toDateString()];
        }
        if ($account->first_cycle && $account->first_period === 'free_until_anchor' && $account->activated_on > $start->toDateString()) {
            $pauses[] = ['start' => $start->toDateString(), 'end' => $end->toDateString()];
        }
        $discounts = DB::table('billing_discounts')->where('organization_id', $organization)->where('subscription_id', $id);
        $discount = (clone $discounts)->whereNull('closed_at')->where('starts_on', '<=', $start->toDateString())->first();
        $inputs = [
            'cycle_month' => $month->format('Y-m'), 'anchor_day' => $account->anchor_day,
            'billing_mode' => $terms->billing_mode, 'activation_date' => $account->charge_from ?? $account->activated_on,
            'monthly_price_idr' => $terms->monthly_price_idr, 'lead_days' => $account->lead_days,
            'grace_days' => $account->grace_days, 'rounding' => $account->rounding, 'postpaid_issuance' => $account->postpaid_issuance ?? 'earned',
            'excluded_intervals' => $pauses, 'discount_kind' => $discount?->kind ?? 'nominal', 'discount_value' => $discount?->value ?? 0,
        ];
        $inputs['plan_reduction_idr'] = SubscriptionChanges::downgradeReduction($organization, $id, $start->toDateString(), $end->toDateString(), $account->rounding, $inputs);
        $calculation = BillingCalendar::preview($inputs);
        $compensations = Compensation::deductions($organization, $id, $start->toDateString(), $calculation['total_idr'],
            (int) $terms->monthly_price_idr, $calculation['period_days'], $calculation['chargeable_days'], $account->rounding);
        $inputs['compensation_idr'] = array_sum(array_column($compensations, 'amount_idr'));
        $calculation = BillingCalendar::preview($inputs);
        unset($calculation['preview_only']);
        $calculation['inputs'] = $inputs;
        $calculation['discount_grant_id'] = $calculation['discount_idr'] > 0 ? $discount?->id : null;
        $calculation['compensations'] = $compensations;

        return [$calculation, $discount];
    }

    public function postpaidForecast(int $organization, string $id): array
    {
        return DB::transaction(function () use ($organization, $id): array {
            // Use the same organization lock protocol as the ledger writers for a consistent read.
            DB::table('organizations')->where('id', $organization)->sharedLock()->first();
            $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $id)->first();
            abort_unless($sub, 404);
            $terms = DB::table('product_revisions')->where('organization_id', $organization)->where('product_id', $sub->product_id)
                ->where('revision', $sub->product_revision)->first();
            $account = DB::table('billing_accounts')->where('organization_id', $organization)->where('subscription_id', $id)->first();
            $empty = fn (string $status) => ['status' => $status, 'forecast' => null];
            if ($sub->status !== 'active' || $terms?->billing_mode !== 'postpaid' || ! $account || ! $sub->activation_intent_id) {
                return $empty('not_applicable');
            }
            $today = CarbonImmutable::now('Asia/Jakarta')->startOfDay();
            $month = CarbonImmutable::parse($account->next_cycle_month, 'Asia/Jakarta');
            $due = self::anchor($month, $account->anchor_day);
            $forecastOn = $due->subDays($account->lead_days);
            $intent = DB::table('network_intents')->where('organization_id', $organization)->where('id', $sub->activation_intent_id)->first();
            if (! $intent || ! $intent->activation_verified_at || $intent->applied_state !== 'enabled' || $intent->applied_version !== $intent->version
                || ServiceHolds::open($organization, $id)->exists()
                || (! ServiceHolds::financialIsolationExempt($organization, $id, $today->toDateString())
                    && ServiceHolds::overdueDebt($organization, $id, $today->toDateString())->exists())
                || DB::table('billing_pauses')->where('organization_id', $organization)->where('subscription_id', $id)->whereNull('end_on')->exists()
                || DB::table('billing_review_items')->where('organization_id', $organization)->where('subscription_id', $id)->whereNull('resolved_at')->exists()
                || DB::table('billing_rollovers')->where('organization_id', $organization)->where('subscription_id', $id)->whereNull('processed_at')->exists()) {
                return $empty('blocked');
            }
            if ($today->gte($due)) {
                return $empty('awaiting_finalization');
            }
            $start = self::anchor($month->subMonthNoOverflow(), $account->anchor_day);
            $terms = SubscriptionChanges::termsAt($organization, $sub, $start->toDateString());
            $activation = CarbonImmutable::parse($account->charge_from ?? $account->activated_on, 'Asia/Jakarta')->startOfDay();
            $postpaidIssuance = $account->postpaid_issuance ?? 'earned';
            if ($postpaidIssuance === 'lead') {
                $forecastOn = BillingCalendar::issueDate($start, $due, $activation, 'postpaid', (int) $account->lead_days, 'lead');
            }
            if ($today->lt($forecastOn)) {
                return $empty('not_due');
            }
            [$calculation] = self::calculateCycle($organization, $id, $account, $terms, $month, $start, $due, null);
            if ((int) $calculation['total_idr'] <= 0) {
                return $empty('not_due');
            }
            if ($postpaidIssuance === 'lead') {
                return ['status' => 'lead_issuance', 'forecast' => null];
            }

            return ['status' => 'available', 'forecast' => [
                'as_of' => $today->toDateString(), 'forecast_on' => $forecastOn->toDateString(),
                'period_start' => $start->toDateString(), 'period_end_exclusive' => $due->toDateString(),
                'final_invoice_not_before' => $due->toDateString(),
                'estimated_chargeable_days' => $calculation['chargeable_days'],
                'period_days' => $calculation['period_days'], 'estimated_discount_idr' => $calculation['discount_idr'],
                'estimated_total_idr' => $calculation['total_idr'], 'payable' => false,
            ]];
        });
    }

    // Caller holds the organization/subscription locks and has verified the
    // disabled projection. The actual shutdown date is an exclusive cutoff.
    public static function finalizeTermination(int $organization, object $sub, string $on): array
    {
        $today = CarbonImmutable::now('Asia/Jakarta')->startOfDay();
        abort_unless($sub->organization_id === $organization && in_array($sub->status, ['terminating', 'terminated'], true)
            && $on <= $today->toDateString(), 409);
        $counts = ['issued' => 0, 'reviewed' => 0, 'zero_cycles' => 0];
        $account = DB::table('billing_accounts')->where('organization_id', $organization)->where('subscription_id', $sub->id)->lockForUpdate()->first();
        if (! $account) {
            return $counts;
        }
        $intent = DB::table('network_intents')->where('organization_id', $organization)->where('id', $sub->activation_intent_id)->first();
        abort_unless($intent && $intent->desired_state === 'disabled' && $intent->applied_state === 'disabled'
            && $intent->applied_version === $intent->version && $intent->applied_version > 0, 409, 'Final billing requires verified service shutdown.');
        DB::update('UPDATE billing_pauses SET end_on = greatest(start_on, CAST(? AS date)) WHERE organization_id = ? AND subscription_id = ? AND end_on IS NULL',
            [$on, $organization, $sub->id]);
        $cycles = DB::table('billing_cycles')->where('organization_id', $organization)->where('subscription_id', $sub->id)
            ->where('period_end', '>', $on)->where(fn ($query) => $query->whereNull('cutoff_on')->orWhere('cutoff_on', '>', $on));
        foreach ((clone $cycles)->get() as $cycle) {
            if ($cycle->invoice_id) {
                $counts['reviewed'] += DB::table('billing_review_items')->insertOrIgnore([
                    'id' => (string) Str::uuid(), 'organization_id' => $organization, 'subscription_id' => $sub->id,
                    'invoice_id' => $cycle->invoice_id, 'reason' => 'service_terminated', 'created_at' => now(),
                ]);
            }
        }
        $cycles->update(['cutoff_on' => $on]);
        SubscriptionChanges::terminated($organization, $sub->id, $on);
        $current = DB::table('product_revisions')->where('organization_id', $organization)->where('product_id', $sub->product_id)
            ->where('revision', $sub->product_revision)->first();
        abort_unless($current, 409);
        // Once retired, the account is intentionally excluded from the ordinary
        // scheduler. Finalize every earned unissued period before retirement.
        for ($index = 0; $index < 36; $index++) {
            $month = CarbonImmutable::parse($account->next_cycle_month, 'Asia/Jakarta');
            $due = self::anchor($month, $account->anchor_day);
            $start = $current->billing_mode === 'prepaid' ? $due : self::anchor($month->subMonthNoOverflow(), $account->anchor_day);
            $end = $current->billing_mode === 'prepaid' ? self::anchor($month->addMonthNoOverflow(), $account->anchor_day) : $due;
            if ($start->toDateString() >= $on) {
                Audit::record('billing.termination_finalized', null, $organization, $sub->id, ['cutoff_on' => $on, ...$counts]);

                return $counts;
            }
            $rollover = DB::table('billing_rollovers')->where('organization_id', $organization)->where('subscription_id', $sub->id)
                ->whereNull('processed_at')->where('restored_on', '<', $on)->orderBy('restored_on')->first();
            if ($rollover && $start->toDateString() >= $rollover->restored_on) {
                $reset = CarbonImmutable::parse($rollover->restored_on, 'Asia/Jakarta');
                $schedule = ['schedule_revision' => $account->schedule_revision + 1, 'anchor_day' => $reset->day,
                    'charge_from' => $reset->toDateString(), 'first_cycle' => false,
                    'next_cycle_month' => ($current->billing_mode === 'prepaid' ? $reset->startOfMonth() : $reset->addMonthNoOverflow()->startOfMonth())->toDateString()];
                DB::table('billing_accounts')->where('organization_id', $organization)->where('subscription_id', $sub->id)->update([...$schedule, 'updated_at' => now()]);
                foreach ($schedule as $key => $value) {
                    $account->$key = $value;
                }
                DB::table('billing_rollovers')->where('id', $rollover->id)->update(['processed_at' => now()]);
                Audit::record('billing.rolling_anchor_reset', null, $organization, $sub->id, ['restored_on' => $rollover->restored_on, 'revision' => $account->schedule_revision]);

                continue;
            }
            $terms = SubscriptionChanges::termsAt($organization, $sub, $start->toDateString());
            $cutoff = $end->toDateString() > $on ? $on : null;
            if ($rollover && $rollover->restored_on < $end->toDateString()) {
                $cutoff = $cutoff === null ? $rollover->restored_on : min($cutoff, $rollover->restored_on);
            }
            [$calculation, $discount] = self::calculateCycle($organization, $sub->id, $account, $terms, $month, $start, $end, $cutoff);
            $calculation += ['product_id' => $terms->product_id, 'product_revision' => $terms->revision,
                'issuance_basis' => 'standard', 'lead_issued' => false, 'unearned_days_at_issuance' => 0,
                'scheduled_issue_on' => $calculation['issue_on'], 'scheduled_due_on' => $calculation['due_on'],
                'actual_issue_on' => $today->toDateString(), 'actual_due_on' => $today->toDateString(), 'termination_cutoff_on' => $on];
            $invoice = null;
            if ($calculation['total_idr'] > 0) {
                $invoice = (string) Str::uuid();
                DB::table('invoices')->insert(['id' => $invoice, 'organization_id' => $organization, 'subscription_id' => $sub->id, 'kind' => 'recurring',
                    'issued_on' => $today->toDateString(), 'due_on' => $today->toDateString(), 'period_start' => $start->toDateString(), 'period_end' => $end->toDateString(),
                    'schedule_revision' => $account->schedule_revision, 'issuance_basis' => 'standard', 'isolation_eligible_on' => $today->addDays($account->grace_days + 1)->toDateString(),
                    'amount_idr' => $calculation['total_idr'], 'created_at' => now(), 'updated_at' => now()]);
                $counts['issued']++;
                Audit::record('invoice.termination_issued', null, $organization, $invoice, ['amount_idr' => $calculation['total_idr'], 'cutoff_on' => $on]);
            } else {
                $counts['zero_cycles']++;
            }
            if ($discount && $calculation['discount_grant_id'] === $discount->id) {
                $used = $discount->cycles_used + 1;
                $closed = $discount->cycle_limit !== null && $used >= $discount->cycle_limit;
                DB::table('billing_discounts')->where('organization_id', $organization)->where('id', $discount->id)
                    ->update(['cycles_used' => $used, 'closed_at' => $closed ? now() : null, 'close_reason' => $closed ? 'Cycle limit reached' : null]);
            }
            $cycleId = (string) Str::uuid();
            DB::table('billing_cycles')->insert(['id' => $cycleId, 'organization_id' => $organization, 'subscription_id' => $sub->id,
                'period_start' => $start->toDateString(), 'period_end' => $end->toDateString(), 'amount_idr' => $calculation['total_idr'], 'schedule_revision' => $account->schedule_revision,
                'cutoff_on' => $cutoff, 'invoice_id' => $invoice, 'calculation' => json_encode($calculation, JSON_THROW_ON_ERROR), 'created_at' => now()]);
            Compensation::consume($organization, $cycleId, $calculation['compensations']);
            $account->next_cycle_month = $month->addMonthNoOverflow()->toDateString();
            $account->first_cycle = false;
            DB::table('billing_accounts')->where('organization_id', $organization)->where('subscription_id', $sub->id)
                ->update(['next_cycle_month' => $account->next_cycle_month, 'first_cycle' => false, 'updated_at' => now()]);
        }
        abort(409, 'More than 36 unissued billing periods require reconciliation before termination.');
    }

    public function run(int $organization, int $limit = 100): array
    {
        SubscriptionChanges::processDue($organization, $limit);
        $today = CarbonImmutable::now('Asia/Jakarta')->startOfDay();
        $ids = DB::table('billing_accounts')->where('organization_id', $organization)
            ->select('subscription_id')->lazyById($limit, 'subscription_id');
        $counts = ['issued' => 0, 'zero_cycles' => 0, 'holds_requested' => 0, 'blocked' => 0];
        foreach ($ids as $record) {
            $id = $record->subscription_id;
            DB::transaction(function () use ($organization, $id, $today, &$counts): void {
                DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
                $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $id)->lockForUpdate()->first();
                if (! $sub || $sub->status !== 'active' || $sub->activation_intent_id === null) {
                    return;
                }
                $account = DB::table('billing_accounts')->where('organization_id', $organization)->where('subscription_id', $id)->lockForUpdate()->first();
                $intent = DB::table('network_intents')->where('organization_id', $organization)->where('id', $sub->activation_intent_id)->first();
                if (! $intent || ! $intent->activation_verified_at) {
                    $counts['blocked']++;

                    return;
                }
                if (! ServiceHolds::financialIsolationExempt($organization, $id, $today->toDateString())
                    && ServiceHolds::overdueDebt($organization, $id, $today->toDateString())->exists()) {
                    if (ServiceHolds::add($organization, $sub, 'financial', 'Recurring invoice exceeded grace period', null)) {
                        $counts['holds_requested']++;
                    }
                }
                if (ServiceHolds::open($organization, $id)->exists() || $intent->applied_state !== 'enabled' || $intent->applied_version !== $intent->version) {
                    $counts['blocked']++;

                    return;
                }
                if (DB::table('billing_pauses')->where('organization_id', $organization)->where('subscription_id', $id)->whereNull('end_on')->exists()) {
                    $counts['blocked']++;

                    return;
                }
                if (DB::table('billing_review_items')->where('organization_id', $organization)->where('subscription_id', $id)->whereNull('resolved_at')->exists()) {
                    $counts['blocked']++;

                    return;
                }
                $terms = DB::table('product_revisions')->where('organization_id', $organization)->where('product_id', $sub->product_id)
                    ->where('revision', $sub->product_revision)->first();
                // At most twelve catch-up cycles per account in one scheduler pass.
                for ($i = 0; $i < 12; $i++) {
                    $month = CarbonImmutable::parse($account->next_cycle_month, 'Asia/Jakarta');
                    $due = self::anchor($month, $account->anchor_day);
                    $start = $terms->billing_mode === 'prepaid' ? $due : self::anchor($month->subMonthNoOverflow(), $account->anchor_day);
                    $end = $terms->billing_mode === 'prepaid' ? self::anchor($month->addMonthNoOverflow(), $account->anchor_day) : $due;
                    if (SubscriptionChanges::blocksCycle($organization, $id, $start->toDateString())) {
                        $counts['blocked']++;
                        break;
                    }
                    $terms = SubscriptionChanges::termsAt($organization, $sub, $start->toDateString());
                    $rollover = DB::table('billing_rollovers')->where('organization_id', $organization)->where('subscription_id', $id)
                        ->whereNull('processed_at')->orderBy('restored_on')->first();
                    if ($rollover && $start->toDateString() >= $rollover->restored_on) {
                        $reset = CarbonImmutable::parse($rollover->restored_on, 'Asia/Jakarta');
                        $newMonth = $terms->billing_mode === 'prepaid' ? $reset->startOfMonth() : $reset->addMonthNoOverflow()->startOfMonth();
                        $newSchedule = [
                            'schedule_revision' => $account->schedule_revision + 1, 'anchor_day' => $reset->day,
                            'charge_from' => $reset->toDateString(), 'next_cycle_month' => $newMonth->toDateString(), 'first_cycle' => false,
                        ];
                        DB::table('billing_accounts')->where('organization_id', $organization)->where('subscription_id', $id)->update([...$newSchedule, 'updated_at' => now()]);
                        foreach ($newSchedule as $key => $value) {
                            $account->$key = $value;
                        }
                        DB::table('billing_rollovers')->where('id', $rollover->id)->update(['processed_at' => now()]);
                        Audit::record('billing.rolling_anchor_reset', null, $organization, $id, ['restored_on' => $rollover->restored_on, 'revision' => $account->schedule_revision]);

                        continue;
                    }
                    // Complete an old calendar's final stub at rollover, but only charge eligible historical days.
                    $cutoff = $rollover && $end->toDateString() > $rollover->restored_on ? $rollover->restored_on : null;
                    // Postpaid defaults to earned-period issuance; explicit lead mode issues a payable H-lead advance invoice.
                    $postpaidLead = $terms->billing_mode === 'postpaid' && ($account->postpaid_issuance ?? 'earned') === 'lead';
                    $activation = CarbonImmutable::parse($account->charge_from ?? $account->activated_on, 'Asia/Jakarta')->startOfDay();
                    $issue = BillingCalendar::issueDate($start, $due, $activation, $terms->billing_mode, (int) $account->lead_days, $account->postpaid_issuance ?? 'earned');
                    if ($today->lt($issue) && $cutoff === null) {
                        break;
                    }
                    [$calculation, $discount] = self::calculateCycle($organization, $id, $account, $terms, $month, $start, $end, $cutoff);
                    $amount = $calculation['total_idr'];
                    $payDue = $cutoff !== null || $due->lt($today) ? $today : $due;
                    // A cutoff stub or an issuance on/after the due date is earned, not a lead advance.
                    $leadIssued = $postpaidLead && $cutoff === null && $today->lt($due) && $amount > 0;
                    $issuanceBasis = $leadIssued ? 'postpaid_lead' : 'standard';
                    $calculation['issuance_basis'] = $issuanceBasis;
                    $calculation['lead_issued'] = $leadIssued;
                    $calculation['unearned_days_at_issuance'] = $leadIssued
                        ? BillingCalendar::chargeableDays($calculation['inputs'], $today, $due)
                        : 0;
                    $calculation['scheduled_issue_on'] = $calculation['issue_on'];
                    $calculation['scheduled_due_on'] = $calculation['due_on'];
                    $calculation['actual_issue_on'] = $today->toDateString();
                    $calculation['actual_due_on'] = $payDue->toDateString();
                    $discounts = DB::table('billing_discounts')->where('organization_id', $organization)->where('subscription_id', $id);
                    if ($discount && $calculation['discount_idr'] > 0) {
                        $used = $discount->cycles_used + 1;
                        $closed = $discount->cycle_limit !== null && $used >= $discount->cycle_limit;
                        (clone $discounts)->where('id', $discount->id)->update([
                            'cycles_used' => $used, 'closed_at' => $closed ? now() : null,
                            'close_reason' => $closed ? 'Cycle limit reached' : null,
                        ]);
                        if ($closed) {
                            Audit::record('billing.discount_exhausted', null, $organization, $discount->id);
                        }
                    }
                    $invoice = null;
                    if ($amount > 0) {
                        // Late issuance must not immediately isolate a customer before an actual grace interval.
                        // A rolling cutoff stub closes an old calendar at reconnect; its retired future anchor is not a due date.
                        $invoice = (string) Str::uuid();
                        DB::table('invoices')->insert([
                            'id' => $invoice, 'organization_id' => $organization, 'subscription_id' => $id,
                            'kind' => 'recurring', 'issued_on' => $today->toDateString(), 'due_on' => $payDue->toDateString(),
                            'period_start' => $start->toDateString(), 'period_end' => $end->toDateString(),
                            'schedule_revision' => $account->schedule_revision, 'issuance_basis' => $issuanceBasis,
                            'isolation_eligible_on' => $payDue->addDays($account->grace_days + 1)->toDateString(),
                            'amount_idr' => $amount, 'created_at' => now(), 'updated_at' => now(),
                        ]);
                        Audit::record('invoice.recurring_issued', null, $organization, $invoice, ['amount_idr' => $amount, 'issuance_basis' => $issuanceBasis]);
                        $counts['issued']++;
                    } else {
                        $counts['zero_cycles']++;
                    }
                    $cycleId = (string) Str::uuid();
                    DB::table('billing_cycles')->insert([
                        'id' => $cycleId, 'organization_id' => $organization, 'subscription_id' => $id,
                        'period_start' => $start->toDateString(), 'period_end' => $end->toDateString(), 'amount_idr' => $amount,
                        'schedule_revision' => $account->schedule_revision, 'cutoff_on' => $cutoff,
                        'invoice_id' => $invoice, 'calculation' => json_encode($calculation, JSON_THROW_ON_ERROR), 'created_at' => now(),
                    ]);
                    Compensation::consume($organization, $cycleId, $calculation['compensations']);
                    $account->next_cycle_month = $month->addMonthNoOverflow()->toDateString();
                    $account->first_cycle = false;
                    DB::table('billing_accounts')->where('organization_id', $organization)->where('subscription_id', $id)
                        ->update(['next_cycle_month' => $account->next_cycle_month, 'first_cycle' => false, 'updated_at' => now()]);
                }
            });
        }

        return $counts;
    }
}
