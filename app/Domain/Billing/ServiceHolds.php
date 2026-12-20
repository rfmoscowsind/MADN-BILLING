<?php

namespace App\Domain\Billing;

use App\Domain\Identity\Audit;
use App\Domain\Network\Provisioning;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ServiceHolds
{
    public static function open(int $organization, string $subscription): Builder
    {
        return DB::table('service_holds')->where('organization_id', $organization)->where('subscription_id', $subscription)->whereNull('released_at');
    }

    public static function financialIsolationExempt(int $organization, string $subscription, ?string $asOf = null): bool
    {
        $today = $asOf ?? now('Asia/Jakarta')->toDateString();

        return DB::table('billing_isolation_exceptions')->where('organization_id', $organization)
            ->where('subscription_id', $subscription)->where('enabled', true)
            ->where(fn ($query) => $query->whereNull('expires_on')->orWhere('expires_on', '>=', $today))->exists();
    }

    // Caller holds organization and subscription locks.
    public static function add(int $organization, object $sub, string $kind, string $reason, ?string $actor): bool
    {
        if (self::open($organization, $sub->id)->where('kind', $kind)->exists()) {
            return false;
        }
        $id = (string) Str::uuid();
        DB::table('service_holds')->insert([
            'id' => $id, 'organization_id' => $organization, 'subscription_id' => $sub->id,
            'kind' => $kind, 'reason' => $reason, 'created_by' => $actor, 'created_at' => now(),
        ]);
        if ($kind === 'financial') {
            $ids = self::unreviewedDebt($organization, $sub->id)->where('due_on', '<', now('Asia/Jakarta')->toDateString())->pluck('id');
            foreach ($ids as $invoice) {
                DB::table('financial_hold_debts')->insert(['organization_id' => $organization, 'hold_id' => $id, 'invoice_id' => $invoice]);
            }
        }
        Audit::record('service.hold_requested', $actor, $organization, $id, ['kind' => $kind]);
        self::desired($organization, $sub);

        return true;
    }

    public static function releaseFinancialIfSettled(int $organization, object $sub): void
    {
        $hold = self::open($organization, $sub->id)->where('kind', 'financial')->first();
        if (! $hold || DB::table('financial_hold_debts as d')->join('invoices as i', function ($join): void {
            $join->on('i.organization_id', '=', 'd.organization_id')->on('i.id', '=', 'd.invoice_id');
        })->where('d.organization_id', $organization)->where('d.hold_id', $hold->id)->whereNull('i.paid_at')->whereNull('i.waived_at')->exists()) {
            return;
        }
        $count = self::open($organization, $sub->id)->where('id', $hold->id)
            ->update(['released_at' => now(), 'release_reason' => 'Original arrears settled']);
        if ($count) {
            Audit::record('service.financial_hold_released', null, $organization, $sub->id);
            self::desired($organization, $sub);
        }
    }

    public static function unreviewedDebt(int $organization, string $subscription): Builder
    {
        return DB::table('invoices')->where('organization_id', $organization)->where('subscription_id', $subscription)
            ->where(function ($query): void {
                $query->where('kind', 'recurring')->orWhere(function ($query): void {
                    $query->where('kind', 'plan_change')->whereExists(function ($query): void {
                        $query->selectRaw('1')->from('subscription_plan_changes as c')->whereColumn('c.organization_id', 'invoices.organization_id')
                            ->whereColumn('c.invoice_id', 'invoices.id')->where('c.status', 'applied');
                    });
                });
            })->whereNull('paid_at')->whereNull('waived_at')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('billing_review_items')->whereColumn('billing_review_items.organization_id', 'invoices.organization_id')
                    ->whereColumn('billing_review_items.invoice_id', 'invoices.id')->whereNull('resolved_at');
            });
    }

    public static function overdueDebt(int $organization, string $subscription, string $on): Builder
    {
        return self::unreviewedDebt($organization, $subscription)->where(function ($query) use ($on): void {
            $query->where('isolation_eligible_on', '<=', $on)->orWhere(function ($query) use ($on): void {
                $query->where('kind', 'plan_change')->whereExists(function ($query) use ($on): void {
                    $query->selectRaw('1')->from('billing_accounts as a')->whereColumn('a.organization_id', 'invoices.organization_id')
                        ->whereColumn('a.subscription_id', 'invoices.subscription_id')
                        ->whereRaw('invoices.due_on + a.grace_days + 1 <= CAST(? AS date)', [$on]);
                });
            });
        });
    }

    public static function desired(int $organization, object $sub): void
    {
        // Debt collection may continue after termination; payment never reopens it.
        if ($sub->status !== 'active') {
            return;
        }
        $intent = DB::table('network_intents')->where('organization_id', $organization)->where('id', $sub->activation_intent_id)->lockForUpdate()->first();
        abort_unless($intent && $intent->activation_verified_at, 409);
        $state = self::open($organization, $sub->id)->exists() ? 'restricted' : 'enabled';
        if ($intent->desired_state === $state) {
            return;
        }
        $intent->version++;
        $intent->desired_state = $state;
        DB::table('network_intents')->where('organization_id', $organization)->where('id', $intent->id)
            ->update(['version' => $intent->version, 'desired_state' => $state]);
        Provisioning::queue($intent);
    }

    public static function applied(object $intent): void
    {
        $organization = $intent->organization_id;
        $subscription = $intent->subscription_id;
        $today = CarbonImmutable::now('Asia/Jakarta')->startOfDay();
        $pauses = DB::table('billing_pauses')->where('organization_id', $organization)->where('subscription_id', $subscription)->whereNull('end_on');
        if ($intent->desired_state === 'restricted' && ! (clone $pauses)->exists()) {
            DB::table('billing_pauses')->insert([
                'id' => (string) Str::uuid(), 'organization_id' => $organization, 'subscription_id' => $subscription,
                'start_on' => $today->toDateString(), 'created_at' => now(),
            ]);
            SubscriptionChanges::interrupted($organization, $subscription, $today->toDateString());
            // Preserve already-issued prepaid invoices and explicitly flag their potential credits for review.
            $terms = DB::table('subscriptions as s')->join('product_revisions as r', function ($join): void {
                $join->on('r.organization_id', '=', 's.organization_id')->on('r.product_id', '=', 's.product_id')->on('r.revision', '=', 's.product_revision');
            })->where('s.organization_id', $organization)->where('s.id', $subscription)->value('r.billing_mode');
            if ($terms === 'prepaid' || $terms === 'postpaid') {
                $query = DB::table('invoices')->where('organization_id', $organization)->where('subscription_id', $subscription)
                    ->where('kind', 'recurring')->where('period_end', '>', $today->toDateString())->where('net_idr', '>', 0)
                    ->whereExists(function ($query) use ($today): void {
                        $query->selectRaw('1')->from('billing_cycles')->whereColumn('billing_cycles.organization_id', 'invoices.organization_id')
                            ->whereColumn('billing_cycles.invoice_id', 'invoices.id')
                            ->where(fn ($q) => $q->whereNull('cutoff_on')->orWhere('cutoff_on', '>', $today->toDateString()));
                    });
                if ($terms === 'postpaid') {
                    $query->where('issuance_basis', 'postpaid_lead');
                }
                $reason = $terms === 'prepaid' ? 'prepaid_period_interrupted' : 'postpaid_period_interrupted';
                foreach ($query->get() as $invoice) {
                    DB::table('billing_review_items')->insertOrIgnore([
                        'id' => (string) Str::uuid(), 'organization_id' => $organization, 'subscription_id' => $subscription,
                        'invoice_id' => $invoice->id, 'reason' => $reason, 'created_at' => now(),
                    ]);
                }
            }
        }
    }

    // Caller has verified a fresh enabled PPP session after the projection.
    public static function restored(object $intent): void
    {
        $organization = $intent->organization_id;
        $subscription = $intent->subscription_id;
        $today = CarbonImmutable::now('Asia/Jakarta')->startOfDay();
        $pauses = DB::table('billing_pauses')->where('organization_id', $organization)->where('subscription_id', $subscription)->whereNull('end_on');
        if ($intent->desired_state === 'enabled' && (clone $pauses)->exists()) {
            $account = DB::table('billing_accounts')->where('organization_id', $organization)->where('subscription_id', $subscription)->first();
            $end = $today;
            if ($account && $account->resume_mode === 'fixed_free') {
                $anchor = RecurringBilling::anchor($today, $account->anchor_day);
                $end = $today->lte($anchor) ? $anchor : RecurringBilling::anchor($today->addMonthNoOverflow(), $account->anchor_day);
            }
            if ($account && $account->resume_mode === 'rolling') {
                // Date-only policy: one rollover per subscription/day. A repeated same-day restore cannot
                // reset the calendar again; cutting the already-restarted cycle at its period start would
                // credit the whole replacement invoice without scheduling another one.
                $inserted = DB::table('billing_rollovers')->insertOrIgnore([
                    'id' => (string) Str::uuid(), 'organization_id' => $organization, 'subscription_id' => $subscription,
                    'restored_on' => $today->toDateString(), 'created_at' => now(),
                ]);
                if ($inserted > 0) {
                    // Existing issued periods must be corrected before the new calendar can issue overlapping service days.
                    $cycles = DB::table('billing_cycles')->where('organization_id', $organization)->where('subscription_id', $subscription)
                        ->where('period_end', '>', $today->toDateString())
                        ->where(fn ($query) => $query->whereNull('cutoff_on')->orWhere('cutoff_on', '>', $today->toDateString()));
                    foreach ((clone $cycles)->get() as $cycle) {
                        if ($cycle->invoice_id) {
                            DB::table('billing_review_items')->insertOrIgnore([
                                'id' => (string) Str::uuid(), 'organization_id' => $organization, 'subscription_id' => $subscription,
                                'invoice_id' => $cycle->invoice_id, 'reason' => 'rolling_resume_review', 'created_at' => now(),
                            ]);
                        }
                    }
                    $cycles->update(['cutoff_on' => $today->toDateString()]);
                }
            }
            $pauses->update(['end_on' => $end->toDateString()]);
            Audit::record('service.reconnect_verified', null, $organization, $subscription);
        }
    }
}
