<?php

namespace App\Domain\Billing;

use Carbon\CarbonImmutable;

final class BillingCalendar
{
    public static function chargeableDays(array $input, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $activation = CarbonImmutable::parse($input['activation_date'], 'Asia/Jakarta')->startOfDay();
        $count = 0;
        for ($day = $from->startOfDay(); $day->lt($to); $day = $day->addDay()) {
            $date = $day->toDateString();
            if ($date < $activation->toDateString()) {
                continue;
            }
            foreach ($input['excluded_intervals'] as $hold) {
                if ($date >= $hold['start'] && $date < $hold['end']) {
                    continue 2;
                }
            }
            $count++;
        }

        return $count;
    }

    public static function issueDate(CarbonImmutable $start, CarbonImmutable $due, CarbonImmutable $activation, string $billingMode, int $leadDays, string $postpaidIssuance = 'earned'): CarbonImmutable
    {
        if ($billingMode === 'prepaid') {
            return $due->subDays($leadDays);
        }
        $issue = $postpaidIssuance === 'lead' ? $due->subDays($leadDays) : $due;
        if ($postpaidIssuance === 'lead' && $issue->lt($start)) {
            $issue = $start;
        }
        if ($issue->lt($activation)) {
            $issue = $activation;
        }

        return $issue;
    }

    public static function preview(array $input): array
    {
        $month = CarbonImmutable::createFromFormat('!Y-m', $input['cycle_month'], 'Asia/Jakarta');
        $anchor = (int) $input['anchor_day'];
        $date = fn (CarbonImmutable $m) => $m->startOfMonth()->addDays(min($anchor, $m->daysInMonth) - 1);
        $due = $date($month);
        $start = $input['billing_mode'] === 'prepaid' ? $due : $date($month->subMonthNoOverflow());
        $end = $input['billing_mode'] === 'prepaid' ? $date($month->addMonthNoOverflow()) : $due;
        $activation = CarbonImmutable::parse($input['activation_date'], 'Asia/Jakarta')->startOfDay();
        $days = (int) $start->diffInDays($end);
        $chargeable = self::chargeableDays($input, $start, $end);

        $round = fn (int $numerator, int $denominator) => intdiv($numerator + ($input['rounding'] === 'half_up' ? intdiv($denominator, 2) : 0), $denominator);
        $subtotal = max(0, $round((int) $input['monthly_price_idr'] * $chargeable, $days) - (int) ($input['plan_reduction_idr'] ?? 0));
        $discount = $input['discount_kind'] === 'percent_bps'
            ? $round($subtotal * (int) $input['discount_value'], 10000)
            : (int) $input['discount_value'];
        $discount = min($discount, $subtotal);
        $compensation = min($subtotal - $discount, (int) ($input['compensation_idr'] ?? 0));
        $issue = self::issueDate($start, $due, $activation, $input['billing_mode'], (int) $input['lead_days'], $input['postpaid_issuance'] ?? 'earned');

        return [
            'period_start' => $start->toDateString(),
            'period_end_exclusive' => $end->toDateString(),
            'issue_on' => $issue->toDateString(),
            'due_on' => $due->toDateString(),
            'isolation_eligible_on' => $due->addDays((int) $input['grace_days'] + 1)->toDateString(),
            'period_days' => $days, 'chargeable_days' => $chargeable,
            'subtotal_idr' => $subtotal, 'discount_idr' => $discount, 'total_idr' => $subtotal - $discount - $compensation,
            'preview_only' => true,
        ];
    }
}
