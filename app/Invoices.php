<?php
namespace App;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class Invoices
{
    public static function issue(): int
    {
        $until=CarbonImmutable::now('Asia/Jakarta')->addDays(7)->toDateString();
        return DB::affectingStatement("INSERT INTO invoices(subscription_id,user_id,due_date,plan,location,amount)
            SELECT s.id,s.user_id,s.due_date,s.plan,s.location,s.price FROM subscriptions s
            JOIN users u ON u.id=s.user_id WHERE NOT u.is_admin AND s.due_date<=? AND s.price>0
            ON CONFLICT(subscription_id,due_date) DO NOTHING",[$until]);
    }

    public static function pay(int $id,int $amount,string $ref,int $actor): void
    {
        DB::transaction(function() use($id,$amount,$ref,$actor){
            $bill=DB::table('invoices')->where('id',$id)->lockForUpdate()->first();
            abort_unless($bill,404);
            abort_unless((int)$bill->amount===$amount,422,'Nominal harus sesuai tagihan.');
            $payment=DB::table('manual_payments')->where('invoice_id',$id)->first();
            if($payment){
                abort_unless($payment->reference===$ref,409,'Tagihan sudah lunas.');
                return;
            }
            $s=DB::table('subscriptions')->where('id',$bill->subscription_id)->lockForUpdate()->first();
            abort_unless($s && $s->user_id===$bill->user_id && $s->due_date===$bill->due_date,409,'Periksa perubahan langganan.');
            $today=CarbonImmutable::now('Asia/Jakarta')->startOfDay();
            $due=CarbonImmutable::parse($bill->due_date,'Asia/Jakarta');
            $next=($today->gt($due)?$today:$due)->addMonthNoOverflow()->toDateString();
            DB::table('manual_payments')->insert(['invoice_id'=>$id,'amount'=>$amount,'reference'=>$ref,
                'verified_by'=>$actor,'next_due'=>$next]);
            DB::table('subscriptions')->where('id',$s->id)->update(['due_date'=>$next]);
        });
    }
}
