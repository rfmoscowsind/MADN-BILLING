<?php

namespace App\Domain\Billing;

use App\Domain\Identity\Audit;
use App\Domain\Network\Provisioning;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SubscriptionChanges
{
    public static function quote(int $organization, string $subscription, array $input): array
    {
        $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $subscription)->first();
        abort_unless($sub, 404);
        abort_unless($sub->status === 'active' && $sub->activation_intent_id, 409, 'An active service is required.');
        $account = DB::table('billing_accounts')->where('organization_id', $organization)->where('subscription_id', $subscription)->first();
        $intent = DB::table('network_intents')->where('organization_id', $organization)->where('id', $sub->activation_intent_id)->first();
        abort_unless($account && $intent && $intent->activation_verified_at && $intent->desired_state === 'enabled'
            && $intent->applied_state === 'enabled' && $intent->applied_version === $intent->version, 409, 'Wait for verified current service state.');
        abort_if(ServiceHolds::open($organization, $subscription)->exists() || TriPay::disputed($organization, $subscription)
            || DB::table('billing_pauses')->where('organization_id', $organization)->where('subscription_id', $subscription)->whereNull('end_on')->exists()
            || DB::table('billing_review_items')->where('organization_id', $organization)->where('subscription_id', $subscription)->whereNull('resolved_at')->exists(), 409);
        $old = self::terms($organization, $sub->product_id, $sub->product_revision);
        $new = self::terms($organization, $input['product_id'], (int) $input['product_revision']);
        abort_unless($new && $new->available, 409, 'The target product revision is unavailable.');
        abort_unless($old && $old->access_type === $new->access_type && $old->billing_mode === $new->billing_mode, 422, 'Access and billing mode changes require a new service.');
        abort_if($sub->product_id === $new->product_id && $sub->product_revision === $new->revision, 422);
        $mapping = DB::table('network_profile_mappings')->where('organization_id', $organization)->where('nas_id', $intent->nas_id)
            ->where('id', $input['mapping_id'])->where('product_id', $new->product_id)->where('product_revision', $new->revision)->first();
        abort_unless($mapping, 404);
        $difference = $new->monthly_price_idr - $old->monthly_price_idr;
        $direction = $difference > 0 ? 'upgrade' : ($difference < 0 ? 'downgrade' : 'lateral');
        $mode = $input['mode'] ?? ($direction === 'upgrade' ? $old->upgrade_mode : 'next_period');
        abort_unless($direction === 'upgrade' || $mode === 'next_period', 422, 'Downgrades start in the next period.');
        $today = CarbonImmutable::now('Asia/Jakarta')->startOfDay();
        [$start, $end] = self::period($account, $today);
        $scheduled = $mode === 'next_period' ? $end : $today;
        if ($mode === 'next_period') {
            $start = $end;
            $end = RecurringBilling::anchor($end->addMonthNoOverflow(), $account->anchor_day);
        }
        $days = (int) $start->diffInDays($end);
        $remaining = (int) $scheduled->diffInDays($end);
        $charge = $direction === 'upgrade' ? self::prorate($difference, $remaining, $days, $account->rounding) : 0;
        $future = self::futureCycles($organization, $subscription, $end->toDateString(), (int) $old->monthly_price_idr, (int) $new->monthly_price_idr);
        $futureCharge = array_sum(array_column($future, 'supplement_idr'));
        abort_if($charge + $futureCharge > 1000000000000, 422, 'The combined upgrade supplement exceeds the invoice limit.');

        return [
            'subscription_id' => $subscription, 'intent_id' => $intent->id, 'intent_version' => $intent->version,
            'from_product_id' => $old->product_id, 'from_product_revision' => $old->revision, 'from_mapping_id' => $intent->mapping_id,
            'product_id' => $new->product_id, 'product_revision' => $new->revision, 'mapping_id' => $mapping->id,
            'mode' => $mode, 'direction' => $direction, 'quoted_on' => $today->toDateString(),
            'period_start' => $start->toDateString(), 'period_end' => $end->toDateString(),
            'scheduled_on' => $scheduled->toDateString(), 'recurring_effective_on' => $end->toDateString(),
            'old_monthly_idr' => (int) $old->monthly_price_idr, 'new_monthly_idr' => (int) $new->monthly_price_idr,
            'monthly_difference_idr' => $difference, 'period_days' => $days, 'remaining_days' => $remaining,
            'rounding' => $account->rounding, 'quoted_charge_idr' => $charge + $futureCharge,
            'current_charge_idr' => $charge, 'future_charge_idr' => $futureCharge, 'future_cycles' => $future,
            'billing_mode' => $old->billing_mode,
            'payment_required_before_network' => $mode === 'pay_first' && $charge + $futureCharge > 0,
            'anchor_day' => $account->anchor_day, 'network_verified' => false,
        ];
    }

    public static function request(int $organization, string $subscription, array $input, string $actor): array
    {
        return DB::transaction(function () use ($organization, $subscription, $input, $actor): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            DB::table('subscriptions')->where('organization_id', $organization)->where('id', $subscription)->lockForUpdate()->first();
            $prior = DB::table('subscription_plan_changes')->where('organization_id', $organization)->where('request_id', $input['request_id'])->first();
            if ($prior) {
                $savedQuote = json_decode($prior->quote, true, 512, JSON_THROW_ON_ERROR);
                abort_unless($prior->subscription_id === $subscription && $prior->product_id === $input['product_id']
                    && $prior->product_revision === (int) $input['product_revision'] && $prior->mapping_id === $input['mapping_id']
                    && (! isset($input['mode']) || $prior->mode === $input['mode']) && $prior->reason === $input['reason']
                    && $prior->quoted_charge_idr === (int) $input['expected_charge_idr']
                    && $savedQuote['intent_version'] === (int) $input['expected_intent_version'], 409);

                return [self::record($organization, $prior->id), false];
            }
            abort_if(DB::table('subscription_plan_changes')->where('organization_id', $organization)->where('subscription_id', $subscription)
                ->whereIn('status', ['awaiting_payment', 'scheduled', 'network_pending', 'rollback_pending', 'review_required'])->exists(), 409, 'A change is already pending.');
            $quote = self::quote($organization, $subscription, $input);
            abort_unless($quote['quoted_charge_idr'] === (int) $input['expected_charge_idr'] && $quote['intent_version'] === (int) $input['expected_intent_version'], 409, 'Review the current quote.');
            $id = (string) Str::uuid();
            $status = $quote['payment_required_before_network'] ? 'awaiting_payment' : 'scheduled';
            $invoice = $quote['payment_required_before_network'] ? self::invoice($organization, $subscription, $quote['quoted_charge_idr'], $quote['quoted_on']) : null;
            DB::table('subscription_plan_changes')->insert([
                'id' => $id, 'organization_id' => $organization, 'subscription_id' => $subscription, 'request_id' => $input['request_id'],
                'intent_id' => $quote['intent_id'], 'from_product_id' => $quote['from_product_id'], 'from_product_revision' => $quote['from_product_revision'],
                'product_id' => $quote['product_id'], 'product_revision' => $quote['product_revision'], 'mapping_id' => $quote['mapping_id'],
                'mode' => $quote['mode'], 'direction' => $quote['direction'], 'status' => $status, 'quoted_on' => $quote['quoted_on'],
                'period_start' => $quote['period_start'], 'period_end' => $quote['period_end'], 'scheduled_on' => $quote['scheduled_on'],
                'recurring_effective_on' => $quote['recurring_effective_on'], 'quoted_charge_idr' => $quote['quoted_charge_idr'],
                'invoice_id' => $invoice, 'quote' => json_encode($quote, JSON_THROW_ON_ERROR), 'reason' => $input['reason'],
                'created_by' => $actor, 'created_at' => now(), 'updated_at' => now(),
            ]);
            Audit::record('subscription.plan_change_requested', $actor, $organization, $id, ['mode' => $quote['mode'], 'direction' => $quote['direction'], 'charge_idr' => $quote['quoted_charge_idr']]);
            if ($status === 'scheduled' && $quote['scheduled_on'] <= $quote['quoted_on']) {
                self::queue($organization, $id);
            }

            return [self::record($organization, $id), true];
        });
    }

    public static function processDue(int $organization, int $limit = 100): array
    {
        $ids = DB::table('subscription_plan_changes')->where('organization_id', $organization)->where('status', 'scheduled')
            ->where('scheduled_on', '<=', now('Asia/Jakarta')->toDateString())->orderBy('scheduled_on')->limit($limit)->pluck('id');
        $counts = ['queued' => 0, 'blocked' => 0];
        foreach ($ids as $id) {
            DB::transaction(function () use ($organization, $id, &$counts): void {
                DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
                $counts[self::queue($organization, $id) ? 'queued' : 'blocked']++;
            });
        }

        return $counts;
    }

    public static function cancel(int $organization, string $subscription, string $id, string $reason, string $actor): array
    {
        return DB::transaction(function () use ($organization, $subscription, $id, $reason, $actor): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $row = DB::table('subscription_plan_changes')->where('organization_id', $organization)->where('subscription_id', $subscription)->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 404);
            if ($row->status === 'cancelled') {
                abort_unless($row->cancellation_reason === $reason, 409);

                return self::record($organization, $id);
            }
            abort_unless(in_array($row->status, ['awaiting_payment', 'scheduled', 'review_required'], true) && $row->intent_version === null, 409, 'Already dispatched changes require a verified network reversal.');
            $refundDue = 0;
            if ($row->invoice_id) {
                $invoice = DB::table('invoices')->where('organization_id', $organization)->where('id', $row->invoice_id)->lockForUpdate()->first();
                abort_unless($invoice && ! TriPay::disputedInvoice($organization, $invoice->id), 409, 'Reconcile the receipt before cancellation.');
                abort_if(DB::table('tripay_checkout_items as i')->join('tripay_checkouts as c', function ($join): void {
                    $join->on('c.organization_id', '=', 'i.organization_id')->on('c.id', '=', 'i.checkout_id');
                })->where('i.organization_id', $organization)->where('i.invoice_id', $invoice->id)->whereIn('c.status', ['creating', 'unpaid', 'review_required'])->exists(), 409, 'Reconcile the outstanding gateway checkout.');
                if ($invoice->paid_at !== null) {
                    $refundDue = (int) $invoice->net_idr;
                    self::review($organization, $subscription, $invoice->id, 'plan_change_cancelled_before_dispatch');
                } else {
                    $adjustment = (string) Str::uuid();
                    DB::table('invoice_adjustments')->insert(['id' => $adjustment, 'organization_id' => $organization, 'invoice_id' => $invoice->id,
                        'kind' => 'credit', 'amount_idr' => $invoice->net_idr, 'note' => $reason, 'calculation' => json_encode(['plan_change_id' => $id, 'reason' => 'cancelled_before_dispatch'], JSON_THROW_ON_ERROR),
                        'recorded_by' => $actor, 'created_at' => now()]);
                    DB::table('invoices')->where('id', $invoice->id)->update(['credited_idr' => $invoice->amount_idr, 'waived_at' => now(), 'updated_at' => now()]);
                    DB::table('billing_review_items')->where('organization_id', $organization)->where('invoice_id', $invoice->id)->whereNull('resolved_at')
                        ->update(['resolved_at' => now(), 'adjustment_id' => $adjustment]);
                }
            }
            DB::table('subscription_plan_changes')->where('id', $id)->update(['status' => 'cancelled', 'cancellation_reason' => $reason,
                'actual_charge_idr' => 0, 'refund_due_idr' => $refundDue, 'updated_at' => now()]);
            Audit::record('subscription.plan_change_cancelled', $actor, $organization, $id, ['reason' => $reason]);

            return self::record($organization, $id);
        });
    }

    public static function rollback(int $organization, string $subscription, string $id, array $input, string $actor): array
    {
        return DB::transaction(function () use ($organization, $subscription, $id, $input, $actor): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $subscription)->lockForUpdate()->first();
            $row = DB::table('subscription_plan_changes')->where('organization_id', $organization)->where('subscription_id', $subscription)->where('id', $id)->lockForUpdate()->first();
            abort_unless($row && $sub, 404);
            if ($row->rollback_request_id !== null) {
                abort_unless($row->rollback_request_id === $input['request_id'] && $row->rollback_reason === $input['reason']
                    && $row->rollback_intent_version === (int) $input['expected_intent_version'] + 1
                    && (! isset($input['original_mapping_id']) || $row->rollback_mapping_id === $input['original_mapping_id']), 409);

                return [self::record($organization, $id), false];
            }
            abort_if(DB::table('subscription_plan_changes')->where('organization_id', $organization)->where('rollback_request_id', $input['request_id'])->exists(), 409);
            abort_unless(in_array($row->status, ['network_pending', 'review_required'], true) && $row->intent_version !== null
                && $sub->status === 'active' && $sub->activation_intent_id === $row->intent_id
                && $sub->product_id === $row->from_product_id && $sub->product_revision === $row->from_product_revision,
                409, 'Rollback requires a change whose commercial terms have not been applied to the original active service.');
            $intent = DB::table('network_intents')->where('organization_id', $organization)->where('id', $row->intent_id)->lockForUpdate()->first();
            abort_unless($intent && $intent->version === (int) $input['expected_intent_version'] && $intent->version < 2147483647
                && $intent->mapping_id === $row->mapping_id && $intent->desired_state === 'enabled' && $intent->activation_verified_at
                && $intent->released_at === null, 409, 'Refresh the current intent before requesting rollback.');
            abort_if(ServiceHolds::open($organization, $subscription)->exists() || TriPay::disputed($organization, $subscription),
                409, 'Resolve the service hold or payment dispute before rollback.');
            $quote = json_decode($row->quote, true, 512, JSON_THROW_ON_ERROR);
            $mapping = $quote['from_mapping_id'] ?? null;
            $candidates = DB::table('network_profile_mappings')->where('organization_id', $organization)->where('nas_id', $intent->nas_id)
                ->where('product_id', $row->from_product_id)->where('product_revision', $row->from_product_revision);
            if ($mapping === null) {
                abort_unless(isset($input['original_mapping_id']) && (clone $candidates)->count() === 1
                    && (clone $candidates)->value('id') === $input['original_mapping_id'],
                    409, 'The historical request has no source mapping snapshot. Verify and explicitly select the unique mapping for the original product revision on this NAS. Reconcile ambiguous mappings first.');
                $mapping = $input['original_mapping_id'];
            } else {
                abort_unless(! isset($input['original_mapping_id']) || $input['original_mapping_id'] === $mapping, 409);
            }
            abort_unless((clone $candidates)->where('id', $mapping)->exists(), 409, 'The original mapping is unavailable; reconcile its pinned product revision before rollback.');
            $intent->version++;
            $intent->mapping_id = $mapping;
            DB::table('network_intents')->where('organization_id', $organization)->where('id', $intent->id)
                ->update(['version' => $intent->version, 'mapping_id' => $mapping]);
            DB::table('subscription_plan_changes')->where('organization_id', $organization)->where('id', $id)->update([
                'status' => 'rollback_pending', 'rollback_request_id' => $input['request_id'], 'rollback_intent_version' => $intent->version,
                'rollback_mapping_id' => $mapping, 'rollback_reason' => $input['reason'], 'rollback_requested_at' => now(), 'updated_at' => now(),
            ]);
            Provisioning::queue($intent);
            Audit::record('subscription.plan_change_rollback_requested', $actor, $organization, $id,
                ['intent_version' => $intent->version, 'mapping_id' => $mapping, 'historical_mapping_verified' => ! isset($quote['from_mapping_id'])]);

            return [self::record($organization, $id), true];
        });
    }

    // The provisioner calls verified() only after adapter readback and a fresh
    // owned session. A rollback never grants the proposed commercial product.
    private static function rollbackVerified(object $intent): bool
    {
        $row = DB::table('subscription_plan_changes')->where('organization_id', $intent->organization_id)->where('intent_id', $intent->id)
            ->where('status', 'rollback_pending')->where('rollback_intent_version', '<=', $intent->version)->lockForUpdate()->first();
        if (! $row) {
            return false;
        }
        $sub = DB::table('subscriptions')->where('organization_id', $intent->organization_id)->where('id', $row->subscription_id)->lockForUpdate()->first();
        if ($intent->desired_state !== 'enabled' || $intent->applied_state !== 'enabled' || $intent->applied_version !== $intent->version
            || $intent->mapping_id !== $row->rollback_mapping_id || ! $sub || $sub->status !== 'active'
            || $sub->product_id !== $row->from_product_id || $sub->product_revision !== $row->from_product_revision
            || ServiceHolds::open($intent->organization_id, $sub->id)->exists()) {
            return true;
        }
        $refund = $row->invoice_id ? (int) DB::table('invoices')->where('organization_id', $intent->organization_id)
            ->where('id', $row->invoice_id)->whereNotNull('paid_at')->value('net_idr') : 0;
        DB::table('subscription_plan_changes')->where('organization_id', $intent->organization_id)->where('id', $row->id)->update([
            'status' => 'cancelled', 'rollback_verified_at' => now(), 'cancellation_reason' => $row->rollback_reason,
            'actual_charge_idr' => 0, 'refund_due_idr' => $refund, 'updated_at' => now(),
        ]);
        if ($row->invoice_id) {
            self::review($intent->organization_id, $sub->id, $row->invoice_id, 'plan_change_rollback_verified');
        }
        Audit::record('subscription.plan_change_rollback_verified', null, $intent->organization_id, $row->id,
            ['intent_version' => $intent->version, 'refund_due_idr' => $refund]);

        return true;
    }

    // Caller holds the organization lock. Payment allocation is the only pay-first admission.
    public static function paid(int $organization, string $invoice): void
    {
        $row = DB::table('subscription_plan_changes')->where('organization_id', $organization)->where('invoice_id', $invoice)->first();
        if (! $row || $row->status !== 'awaiting_payment') {
            return;
        }
        DB::table('subscription_plan_changes')->where('id', $row->id)->update(['status' => 'scheduled', 'updated_at' => now()]);
        self::queue($organization, $row->id);
    }

    private static function queue(int $organization, string $id): bool
    {
        $change = DB::table('subscription_plan_changes')->where('organization_id', $organization)->where('id', $id)->lockForUpdate()->first();
        if (! $change || $change->status !== 'scheduled') {
            return false;
        }
        $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $change->subscription_id)->lockForUpdate()->first();
        $intent = DB::table('network_intents')->where('organization_id', $organization)->where('id', $change->intent_id)->lockForUpdate()->first();
        if (! $sub || $sub->status !== 'active' || ! $intent || ! $intent->activation_verified_at || $intent->desired_state !== 'enabled'
            || $intent->applied_state !== 'enabled' || $intent->applied_version !== $intent->version
            || ServiceHolds::open($organization, $sub->id)->exists() || TriPay::disputed($organization, $sub->id)) {
            return false;
        }
        if ($change->period_end <= now('Asia/Jakarta')->toDateString() || $sub->product_id !== $change->from_product_id || $sub->product_revision !== $change->from_product_revision) {
            DB::table('subscription_plan_changes')->where('id', $id)->update(['status' => 'review_required', 'updated_at' => now()]);

            return false;
        }
        if ($change->mode === 'pay_first' && $change->quoted_charge_idr > 0
            && ! DB::table('invoices')->where('organization_id', $organization)->where('id', $change->invoice_id)->whereNotNull('paid_at')->exists()) {
            return false;
        }
        $intent->version++;
        $intent->mapping_id = $change->mapping_id;
        DB::table('network_intents')->where('organization_id', $organization)->where('id', $intent->id)
            ->update(['mapping_id' => $intent->mapping_id, 'version' => $intent->version]);
        Provisioning::queue($intent);
        DB::table('subscription_plan_changes')->where('id', $id)->update(['status' => 'network_pending', 'intent_version' => $intent->version, 'updated_at' => now()]);
        Audit::record('subscription.plan_change_queued', null, $organization, $id, ['intent_version' => $intent->version]);

        return true;
    }

    // Called only after adapter readback AND the current session have been verified.
    public static function verified(object $intent): void
    {
        $organization = $intent->organization_id;
        if (self::rollbackVerified($intent)) {
            return;
        }
        $row = DB::table('subscription_plan_changes')->where('organization_id', $organization)->where('intent_id', $intent->id)
            ->where('status', 'network_pending')->where('intent_version', '<=', $intent->version)->lockForUpdate()->first();
        if (! $row || $intent->applied_version !== $intent->version || $intent->applied_state !== 'enabled' || $intent->desired_state !== 'enabled' || $intent->mapping_id !== $row->mapping_id) {
            return;
        }
        $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $row->subscription_id)->lockForUpdate()->first();
        if (! $sub || $sub->status !== 'active' || ServiceHolds::open($organization, $sub->id)->exists()) {
            return;
        }
        $today = now('Asia/Jakarta')->toDateString();
        if ($today >= $row->period_end) {
            // A delay crossing the quoted period needs a new explicit reconciliation.
            DB::table('subscription_plan_changes')->where('id', $row->id)->update(['status' => 'review_required', 'updated_at' => now()]);
            Audit::record('subscription.plan_change_late_review', null, $organization, $row->id);

            return;
        }
        $quote = json_decode($row->quote, true, 512, JSON_THROW_ON_ERROR);
        $days = (int) CarbonImmutable::parse(max($today, $row->period_start), 'Asia/Jakarta')->diffInDays(CarbonImmutable::parse($row->period_end, 'Asia/Jakarta'));
        $actual = $row->direction === 'upgrade' ? self::prorate($quote['monthly_difference_idr'], $days, $quote['period_days'], $quote['rounding']) : 0;
        $actual += array_sum(array_column($quote['future_cycles'] ?? [], 'supplement_idr'));
        $invoice = $row->invoice_id;
        if ($actual > 0 && $invoice === null) {
            $due = $row->mode === 'next_period' && ($quote['billing_mode'] ?? null) === 'prepaid' ? max($today, $row->scheduled_on) : $row->period_end;
            $invoice = self::invoice($organization, $row->subscription_id, $actual, $due);
        }
        $refundDue = $row->mode === 'pay_first' ? max(0, $row->quoted_charge_idr - $actual) : 0;
        DB::table('subscriptions')->where('organization_id', $organization)->where('id', $row->subscription_id)
            ->update(['product_id' => $row->product_id, 'product_revision' => $row->product_revision, 'updated_at' => now()]);
        DB::table('subscription_plan_changes')->where('id', $row->id)->update([
            'status' => 'applied', 'applied_on' => $today, 'actual_charge_idr' => $actual, 'refund_due_idr' => $refundDue,
            'invoice_id' => $invoice, 'updated_at' => now(),
        ]);
        if ($refundDue > 0 && $invoice !== null) {
            self::review($organization, $row->subscription_id, $invoice, 'plan_change_delivery');
        }
        if ($row->direction === 'downgrade') {
            foreach (DB::table('invoices')->where('organization_id', $organization)->where('subscription_id', $row->subscription_id)
                ->where('kind', 'recurring')->where('period_end', '>', $today)->where('net_idr', '>', 0)->get() as $issued) {
                self::review($organization, $row->subscription_id, $issued->id, 'plan_change_delivery');
            }
        }
        Audit::record('subscription.plan_change_verified', null, $organization, $row->id, ['applied_on' => $today, 'actual_charge_idr' => $actual, 'refund_due_idr' => $refundDue]);
    }

    public static function blocksCycle(int $organization, string $subscription, string $start): bool
    {
        return DB::table('subscription_plan_changes')->where('organization_id', $organization)->where('subscription_id', $subscription)
            ->where(function ($query) use ($start): void {
                $query->whereIn('status', ['scheduled', 'network_pending', 'rollback_pending', 'review_required'])->where('period_start', '<=', $start)
                    ->orWhere(fn ($query) => $query->where('status', 'awaiting_payment')->where('recurring_effective_on', '<=', $start));
            })->exists();
    }

    public static function termsAt(int $organization, object $subscription, string $start): object
    {
        $changes = DB::table('subscription_plan_changes')->where('organization_id', $organization)->where('subscription_id', $subscription->id)
            ->where('status', 'applied')->orderBy('recurring_effective_on')->orderBy('created_at')->orderBy('id')->get();
        $product = $subscription->product_id;
        $revision = $subscription->product_revision;
        foreach ($changes as $change) {
            if ($change->recurring_effective_on > $start) {
                $product = $change->from_product_id;
                $revision = $change->from_product_revision;
                break;
            }
            $product = $change->product_id;
            $revision = $change->product_revision;
        }

        return self::terms($organization, $product, $revision);
    }

    public static function downgradeReduction(int $organization, string $subscription, string $start, string $end, string $rounding, ?array $inputs = null): int
    {
        $sum = 0;
        foreach (DB::table('subscription_plan_changes')->where('organization_id', $organization)->where('subscription_id', $subscription)
            ->where('status', 'applied')->where('direction', 'downgrade')->where('applied_on', '>=', $start)->where('applied_on', '<', $end)->get() as $change) {
            $quote = json_decode($change->quote, true, 512, JSON_THROW_ON_ERROR);
            $from = CarbonImmutable::parse($change->applied_on, 'Asia/Jakarta');
            $to = CarbonImmutable::parse($end, 'Asia/Jakarta');
            $days = $inputs === null ? (int) $from->diffInDays($to) : BillingCalendar::chargeableDays($inputs, $from, $to);
            $sum += self::prorate(-$quote['monthly_difference_idr'], $days, (int) CarbonImmutable::parse($start, 'Asia/Jakarta')->diffInDays($to), $rounding);
        }

        return $sum;
    }

    public static function interrupted(int $organization, string $subscription, string $on): void
    {
        foreach (DB::table('subscription_plan_changes')->where('organization_id', $organization)->where('subscription_id', $subscription)
            ->where('status', 'applied')->whereNotNull('invoice_id')->get() as $row) {
            $quote = json_decode($row->quote, true, 512, JSON_THROW_ON_ERROR);
            $ends = [$row->period_end, ...array_column($quote['future_cycles'] ?? [], 'period_end')];
            if (max($ends) > $on && DB::table('invoices')->where('organization_id', $organization)->where('id', $row->invoice_id)->where('net_idr', '>', 0)->exists()) {
                self::review($organization, $subscription, $row->invoice_id, 'plan_change_interrupted');
            }
        }
    }

    public static function terminated(int $organization, string $subscription, string $on): void
    {
        self::interrupted($organization, $subscription, $on);
        foreach (DB::table('subscription_plan_changes')->where('organization_id', $organization)->where('subscription_id', $subscription)
            ->whereIn('status', ['awaiting_payment', 'scheduled', 'network_pending', 'rollback_pending', 'review_required'])->get() as $row) {
            DB::table('subscription_plan_changes')->where('organization_id', $organization)->where('id', $row->id)
                ->update(['status' => 'review_required', 'updated_at' => now()]);
            if ($row->invoice_id) {
                self::review($organization, $subscription, $row->invoice_id, 'plan_change_terminated');
            }
        }
    }

    public static function correction(int $organization, object $invoice): array
    {
        $row = DB::table('subscription_plan_changes')->where('organization_id', $organization)->where('invoice_id', $invoice->id)->first();
        abort_unless($row, 409);
        $terminal = DB::table('service_terminations')->where('organization_id', $organization)->where('subscription_id', $row->subscription_id)
            ->where('status', 'terminated')->first();
        abort_unless($row->status === 'applied' || ($row->status === 'cancelled' && ($row->rollback_verified_at !== null || $row->intent_version === null))
            || ($terminal && in_array($row->status, ['review_required', 'cancelled'], true)), 409, 'Wait for verified delivery, rollback, or service termination.');
        $pauses = DB::table('billing_pauses')->where('organization_id', $organization)->where('subscription_id', $row->subscription_id);
        abort_if($row->status === 'applied' && (clone $pauses)->whereNull('end_on')->exists(), 409, 'Wait for verified service restoration or termination.');
        $quote = json_decode($row->quote, true, 512, JSON_THROW_ON_ERROR);
        $exclusions = (clone $pauses)->get()->map(fn ($pause) => ['start' => $pause->start_on, 'end' => $pause->end_on])->all();
        $cutoff = $terminal ? CarbonImmutable::parse($terminal->terminated_at)->setTimezone('Asia/Jakarta')->toDateString() : null;
        $amount = 0;
        $components = [];
        if ($row->status === 'applied') {
            $current = ['cycle_month' => substr($row->period_start, 0, 7), 'anchor_day' => $quote['anchor_day'], 'billing_mode' => 'prepaid',
                'activation_date' => max($row->scheduled_on, $row->applied_on), 'monthly_price_idr' => max(0, $quote['monthly_difference_idr']),
                'lead_days' => 0, 'grace_days' => 0, 'rounding' => $quote['rounding'], 'excluded_intervals' => $exclusions,
                'discount_kind' => 'nominal', 'discount_value' => 0];
            if ($cutoff !== null && $cutoff < $row->period_end) {
                $current['excluded_intervals'][] = ['start' => $cutoff, 'end' => $row->period_end];
            }
            $currentAmount = BillingCalendar::preview($current)['total_idr'];
            $currentAmount = min((int) ($quote['current_charge_idr'] ?? $row->quoted_charge_idr), $currentAmount);
            $amount += $currentAmount;
            $components[] = ['period_start' => $row->period_start, 'period_end' => $row->period_end, 'amount_idr' => $currentAmount];
            foreach ($quote['future_cycles'] ?? [] as $future) {
                $cycle = DB::table('billing_cycles')->where('organization_id', $organization)->where('subscription_id', $row->subscription_id)->where('id', $future['cycle_id'])->first();
                abort_unless($cycle && $cycle->amount_idr === $future['original_amount_idr'], 409, 'The historical supplement requires reconciliation.');
                $saved = json_decode($cycle->calculation, true, 512, JSON_THROW_ON_ERROR);
                $old = $saved['inputs'];
                $old['excluded_intervals'] = [...$old['excluded_intervals'], ...$exclusions];
                $end = $cycle->period_end;
                $endOn = $cycle->cutoff_on;
                if ($cutoff !== null) {
                    $endOn = $endOn === null ? $cutoff : min($cutoff, $endOn);
                }
                if ($endOn !== null && $endOn < $end) {
                    $old['excluded_intervals'][] = ['start' => $endOn, 'end' => $end];
                }
                $new = [...$old, 'monthly_price_idr' => $quote['new_monthly_idr']];
                $difference = max(0, BillingCalendar::preview($new)['total_idr'] - BillingCalendar::preview($old)['total_idr']);
                $difference = min($future['supplement_idr'], $difference);
                $amount += $difference;
                $components[] = ['period_start' => $cycle->period_start, 'period_end' => $end, 'amount_idr' => $difference];
            }
        }
        $amount = min($invoice->amount_idr, $amount);
        abort_unless($amount <= $invoice->net_idr, 409, 'Correction would increase an issued amount.');
        $delta = $invoice->net_idr - $amount;

        return ['invoice_id' => $invoice->id, 'original_idr' => $invoice->amount_idr, 'credited_idr' => $invoice->credited_idr,
            'current_net_idr' => $invoice->net_idr, 'corrected_idr' => $amount, 'delta_idr' => $delta, 'issuance_basis' => 'standard',
            'kind' => $delta === 0 ? 'no_change' : ($invoice->paid_at ? 'refund' : 'credit'), 'compensations' => [],
            'calculation' => ['plan_change_id' => $row->id, 'applied_on' => $row->applied_on, 'termination_cutoff_on' => $cutoff,
                'components' => $components, 'total_idr' => $amount]];
    }

    private static function futureCycles(int $organization, string $subscription, string $from, int $oldPrice, int $newPrice): array
    {
        $cycles = DB::table('billing_cycles')->where('organization_id', $organization)->where('subscription_id', $subscription)
            ->where('period_start', '>=', $from)->orderBy('period_start')->limit(13)->get();
        abort_if($cycles->count() > 12, 409, 'Reconcile the existing advance cycles before changing the plan.');
        $items = [];
        foreach ($cycles as $cycle) {
            $saved = json_decode($cycle->calculation, true, 512, JSON_THROW_ON_ERROR);
            $inputs = $saved['inputs'] ?? null;
            abort_unless($inputs && $inputs['monthly_price_idr'] === $oldPrice && $cycle->cutoff_on === null
                && BillingCalendar::preview($inputs)['total_idr'] === $cycle->amount_idr, 409, 'The issued future period requires reconciliation.');
            if ($cycle->invoice_id) {
                $invoice = DB::table('invoices')->where('organization_id', $organization)->where('id', $cycle->invoice_id)->first();
                abort_unless($invoice && $invoice->amount_idr === $cycle->amount_idr && $invoice->credited_idr === 0, 409);
            }
            $target = BillingCalendar::preview([...$inputs, 'monthly_price_idr' => $newPrice]);
            $items[] = ['cycle_id' => $cycle->id, 'invoice_id' => $cycle->invoice_id, 'period_start' => $cycle->period_start, 'period_end' => $cycle->period_end,
                'original_amount_idr' => $cycle->amount_idr, 'target_amount_idr' => $target['total_idr'], 'supplement_idr' => max(0, $target['total_idr'] - $cycle->amount_idr)];
        }

        return $items;
    }

    private static function review(int $organization, string $subscription, string $invoice, string $reason): void
    {
        DB::table('billing_review_items')->insertOrIgnore(['id' => (string) Str::uuid(), 'organization_id' => $organization,
            'subscription_id' => $subscription, 'invoice_id' => $invoice, 'reason' => $reason, 'created_at' => now()]);
    }

    public static function record(int $organization, string $id): array
    {
        $row = DB::table('subscription_plan_changes')->where('organization_id', $organization)->where('id', $id)->first();
        abort_unless($row, 404);
        $refunds = $row->invoice_id ? (int) DB::table('payment_correction_items as i')->join('payment_corrections as c', 'c.id', '=', 'i.correction_id')
            ->where('i.organization_id', $organization)->where('i.invoice_id', $row->invoice_id)->where('c.kind', 'refund')->sum('i.amount_idr') : 0;
        if ($row->invoice_id) {
            $refunds += (int) DB::table('invoice_adjustments')->where('organization_id', $organization)->where('invoice_id', $row->invoice_id)->where('kind', 'refund')->sum('amount_idr');
        }

        return [...(array) $row, 'quote' => json_decode($row->quote, true, 512, JSON_THROW_ON_ERROR),
            'current_intent_version' => DB::table('network_intents')->where('organization_id', $organization)->where('id', $row->intent_id)->value('version'),
            'network_verified' => $row->status === 'applied', 'refund_outstanding_idr' => max(0, $row->refund_due_idr - $refunds)];
    }

    private static function invoice(int $organization, string $subscription, int $amount, string $due): string
    {
        $id = (string) Str::uuid();
        DB::table('invoices')->insert(['id' => $id, 'organization_id' => $organization, 'subscription_id' => $subscription,
            'kind' => 'plan_change', 'issued_on' => now('Asia/Jakarta')->toDateString(), 'due_on' => $due,
            'amount_idr' => $amount, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private static function terms(int $organization, string $product, int $revision): ?object
    {
        return DB::table('product_revisions')->where('organization_id', $organization)->where('product_id', $product)->where('revision', $revision)->first();
    }

    private static function period(object $account, CarbonImmutable $today): array
    {
        $start = RecurringBilling::anchor($today, $account->anchor_day);
        if ($start->gt($today)) {
            $start = RecurringBilling::anchor($today->subMonthNoOverflow(), $account->anchor_day);
        }

        return [$start, RecurringBilling::anchor($start->addMonthNoOverflow(), $account->anchor_day)];
    }

    private static function prorate(int $monthly, int $days, int $periodDays, string $rounding): int
    {
        return intdiv($monthly * $days + ($rounding === 'half_up' ? intdiv($periodDays, 2) : 0), $periodDays);
    }
}
