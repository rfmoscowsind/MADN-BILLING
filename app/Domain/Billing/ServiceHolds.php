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
        Audit::record('service.hold_requested', $actor, $organization, $id, ['kind' => $kind]);
        self::desired($organization, $sub);

        return true;
    }

    public static function releaseFinancialIfSettled(int $organization, object $sub): void
    {
        $today = now('Asia/Jakarta')->toDateString();
        if (DB::table('invoices')->where('organization_id', $organization)->where('subscription_id', $sub->id)
            ->where('kind', 'recurring')->whereNull('paid_at')->where('due_on', '<', $today)->exists()) {
            return;
        }
        $count = self::open($organization, $sub->id)->where('kind', 'financial')
            ->update(['released_at' => now(), 'release_reason' => 'Arrears settled']);
        if ($count) {
            Audit::record('service.financial_hold_released', null, $organization, $sub->id);
            self::desired($organization, $sub);
        }
    }

    public static function desired(int $organization, object $sub): void
    {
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
            // Preserve already-issued prepaid invoices and explicitly flag their potential credits for review.
            $terms = DB::table('subscriptions as s')->join('product_revisions as r', function ($join): void {
                $join->on('r.organization_id', '=', 's.organization_id')->on('r.product_id', '=', 's.product_id')->on('r.revision', '=', 's.product_revision');
            })->where('s.organization_id', $organization)->where('s.id', $subscription)->value('r.billing_mode');
            if ($terms === 'prepaid') {
                $invoices = DB::table('invoices')->where('organization_id', $organization)->where('subscription_id', $subscription)
                    ->where('kind', 'recurring')->where('period_end', '>', $today->toDateString())->get();
                foreach ($invoices as $invoice) {
                    DB::table('billing_review_items')->insertOrIgnore([
                        'id' => (string) Str::uuid(), 'organization_id' => $organization, 'subscription_id' => $subscription,
                        'invoice_id' => $invoice->id, 'reason' => 'prepaid_period_interrupted', 'created_at' => now(),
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
            // Rolling schedules may overlap previously invoiced periods; block automatic issuance for explicit reconciliation.
            if ($account && $account->resume_mode === 'rolling') {
                $last = DB::table('invoices')->where('organization_id', $organization)->where('subscription_id', $subscription)
                    ->where('kind', 'recurring')->orderByDesc('period_end')->first();
                if ($last) {
                    DB::table('billing_review_items')->insertOrIgnore([
                        'id' => (string) Str::uuid(), 'organization_id' => $organization, 'subscription_id' => $subscription,
                        'invoice_id' => $last->id, 'reason' => 'rolling_resume_review', 'created_at' => now(),
                    ]);
                } else {
                    $mode = DB::table('subscriptions as s')->join('product_revisions as r', function ($join): void {
                        $join->on('r.organization_id', '=', 's.organization_id')->on('r.product_id', '=', 's.product_id')->on('r.revision', '=', 's.product_revision');
                    })->where('s.organization_id', $organization)->where('s.id', $subscription)->value('r.billing_mode');
                    $month = $mode === 'postpaid' ? $today->addMonthNoOverflow()->startOfMonth() : $today->startOfMonth();
                    DB::table('billing_accounts')->where('organization_id', $organization)->where('subscription_id', $subscription)
                        ->update(['anchor_day' => $today->day, 'activated_on' => $today->toDateString(), 'next_cycle_month' => $month->toDateString(), 'updated_at' => now()]);
                }
            }
            $pauses->update(['end_on' => $end->toDateString()]);
            Audit::record('service.reconnect_verified', null, $organization, $subscription);
        }
    }
}
