<?php

namespace App\Domain\Billing;

use Carbon\CarbonImmutable;

final class BillingCalendar
{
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
        $chargeable = 0;
        foreach (range(0, $days - 1) as $offset) {
            $day = $start->addDays($offset)->toDateString();
            if ($day < $activation->toDateString()) {
                continue;
            }
            foreach ($input['excluded_intervals'] as $hold) {
                if ($day >= $hold['start'] && $day < $hold['end']) {
                    continue 2;
                }
            }
            $chargeable++;
        }

        $round = fn (int $numerator, int $denominator) => intdiv($numerator + ($input['rounding'] === 'half_up' ? intdiv($denominator, 2) : 0), $denominator);
        $subtotal = $round((int) $input['monthly_price_idr'] * $chargeable, $days);
        $discount = $input['discount_kind'] === 'percent_bps'
            ? $round($subtotal * (int) $input['discount_value'], 10000)
            : (int) $input['discount_value'];
        $discount = min($discount, $subtotal);
        $issue = $due->subDays((int) $input['lead_days']);
        // Postpaid advance issuance may not precede the service period it bills.
        if ($input['billing_mode'] === 'postpaid' && $issue->lt($start)) {
            $issue = $start;
        }

        return [
            'period_start' => $start->toDateString(),
            'period_end_exclusive' => $end->toDateString(),
            'issue_on' => $issue->toDateString(),
            'due_on' => $due->toDateString(),
            'isolation_eligible_on' => $due->addDays((int) $input['grace_days'] + 1)->toDateString(),
            'period_days' => $days, 'chargeable_days' => $chargeable,
            'subtotal_idr' => $subtotal, 'discount_idr' => $discount, 'total_idr' => $subtotal - $discount,
            'preview_only' => true,
        ];
    }
}
