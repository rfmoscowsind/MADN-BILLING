<?php

namespace App;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class Invoices
{
    public static function boundary(CarbonImmutable $start,int $anchor):CarbonImmutable {
        $month=$start->startOfMonth()->addMonth();
        return $month->setDay(min($anchor,$month->daysInMonth));
    }

    public static function issue(): int
    {
        $until = CarbonImmutable::now('Asia/Jakarta')->addDays(7)->toDateString();

        return DB::transaction(function () use ($until) {
            // ponytail: one global issue lock; shard only if measured scheduling contention requires it.
            DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['madn-billing-invoice-issue']);

            $today=CarbonImmutable::today('Asia/Jakarta')->toDateString();
            $issued=0;
            foreach(DB::table('subscriptions')->where('billing_mode','postpaid')->where('price','>',0)
                ->where('period_end','<=',$today)->orderBy('id')->lockForUpdate()->get() as $s){
                while($s->period_end<=$today){
                    $added=collect(json_decode($s->extras))->sum('amount');
                    DB::table('invoices')->insert(['subscription_id'=>$s->id,'user_id'=>$s->user_id,'plan'=>$s->plan,
                        'location'=>$s->location,'amount'=>$s->price+$added,'extras'=>$s->extras,'billing_mode'=>'postpaid',
                        'terms_days'=>$s->terms_days,'period_start'=>$s->period_start,'period_end'=>$s->period_end,'due_date'=>$s->due_date]);
                    $issued++;
                    $s->period_start=$s->period_end;
                    $end=self::boundary(CarbonImmutable::parse($s->period_start,'Asia/Jakarta'),$s->due_day_anchor);
                    $s->period_end=$end->toDateString();
                    $s->due_date=$end->addDays($s->terms_days)->toDateString();
                    DB::table('subscriptions')->where('id',$s->id)->update(['period_start'=>$s->period_start,
                        'period_end'=>$s->period_end,'due_date'=>$s->due_date]);
                }
            }
            return $issued+DB::affectingStatement('INSERT INTO invoices(subscription_id,user_id,due_date,plan,location,amount,extras)
                SELECT s.id,s.user_id,s.due_date,s.plan,s.location,s.price+COALESCE((SELECT SUM((x->>\'amount\')::bigint) FROM jsonb_array_elements(s.extras) x),0),s.extras FROM subscriptions s
                JOIN users u ON u.id=s.user_id WHERE NOT u.is_admin AND s.billing_mode=\'prepaid\' AND s.due_date<=? AND s.price>0
                ON CONFLICT(subscription_id,due_date) DO NOTHING', [$until]);
        });
    }

    public static function pay(int $id, int $amount, string $ref, int $actor, string $method = 'transfer'): void
    {
        DB::transaction(function () use ($id, $amount, $ref, $actor, $method) {
            $bill = DB::table('invoices')->where('id', $id)->lockForUpdate()->first();
            abort_unless($bill, 404);
            abort_unless((int) $bill->amount === $amount, 422, 'Nominal harus sesuai tagihan.');
            $payment = DB::table('manual_payments')->where('invoice_id', $id)->first();
            if ($payment) {
                abort_unless($payment->reference === $ref && (!$payment->method || $payment->method === $method), 409, 'Tagihan sudah lunas.');

                return;
            }
            abort_if(DB::table('transfer_proofs')->where('invoice_id',$id)->whereNull('reviewed_at')->exists(),409,'Verifikasi bukti transfer terlebih dahulu.');
            $s = DB::table('subscriptions')->where('id', $bill->subscription_id)->lockForUpdate()->first();
            if($bill->billing_mode==='postpaid'){
                abort_unless($s && $s->user_id===$bill->user_id,409);
                DB::table('manual_payments')->insert(['method'=>$method, 'invoice_id'=>$id,'amount'=>$amount,'reference'=>$ref,
                    'verified_by'=>$actor,'next_due'=>$s->due_date]);
                return;
            }
            abort_unless($s && (int) $s->user_id === (int) $bill->user_id && $s->due_date === $bill->due_date, 409, 'Periksa perubahan langganan.');
            $today = CarbonImmutable::now('Asia/Jakarta')->startOfDay();
            $due = CarbonImmutable::parse($bill->due_date, 'Asia/Jakarta');
            $late = $today->gt($due);
            $anchor = $late ? $today->day : ((int) ($s->due_day_anchor ?: $due->day));
            $next = ($late ? $today : $due)->startOfMonth()->addMonthNoOverflow();
            $next = $next->setDay(min($anchor, $next->daysInMonth))->toDateString();
            DB::table('manual_payments')->insert(['method'=>$method, 'invoice_id' => $id, 'amount' => $amount, 'reference' => $ref,
                'verified_by' => $actor, 'next_due' => $next]);
            DB::table('subscriptions')->where('id', $s->id)->update(['due_date' => $next, 'due_day_anchor' => $anchor]);
        });
    }
}
