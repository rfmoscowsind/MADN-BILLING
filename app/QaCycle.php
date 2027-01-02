<?php
namespace App;

use Carbon\CarbonImmutable as Day;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class QaCycle
{
    // Use the oldest open invoice snapshot, even if the current plan has since changed.
    public static function quotes()
    {
        $open=DB::table('invoices as i')->leftJoin('manual_payments as p','p.invoice_id','=','i.id')
            ->whereNull('p.invoice_id')->selectRaw('DISTINCT ON (i.subscription_id) i.subscription_id, i.id AS invoice_id, i.amount, i.due_date')
            ->orderBy('i.subscription_id')->orderBy('i.due_date')->orderBy('i.id');
        return DB::table('subscriptions as sub')->leftJoinSub($open,'bill','bill.subscription_id','=','sub.id')
            ->selectRaw("sub.id,bill.invoice_id,coalesce(bill.due_date,sub.due_date) as due_date,
                coalesce(bill.amount,case when sub.billing_mode='postpaid' then 0 else sub.price+
                coalesce((select sum((e->>'amount')::bigint) from jsonb_array_elements(sub.extras) e),0) end) as price");
    }

    public static function signature(string $body): string
    {
        return hash_hmac('sha256', $body, hash_hmac('sha256', 'madn-local-gateway-v1', app('encrypter')->getKey(), true));
    }

    public static function callback(Request $r): array
    {
        abort_unless(BillingMode::simulator(),404);
        abort_unless(hash_equals(self::signature($r->getContent()), (string)$r->header('X-Callback-Signature')),403);
        $data=$r->json()->all();
        abort_unless(is_string($data['reference']??null) && \Illuminate\Support\Str::isUuid($data['reference'])
            && is_int($data['amount']??null) && in_array($data['status']??null,['PAID','EXPIRED','FAILED'],true),422);
        return DB::transaction(function() use($data){
            $row=DB::table('qa_scenarios')->where('reference',$data['reference'])->lockForUpdate()->first();
            abort_unless($row,404);
            abort_unless($row->amount===$data['amount'],409);
            if($row->payment===$data['status'])return ['success'=>true,'replay'=>true];
            abort_unless($row->payment==='PENDING',409);
            $changes=['payment'=>$data['status'],'dispatch_at'=>null,'updated_at'=>now()];
            if($data['status']==='PAID'){
                $s=DB::table('subscriptions')->find($row->subscription_id);
                $changes+=self::renew($s,$row);
            }
            DB::table('qa_scenarios')->where('reference',$row->reference)->update($changes);
            if($data['status']==='PAID' && $row->blocked
                && DB::getSchemaBuilder()->hasTable('qa_isolation_events')){
                DB::table('qa_isolation_events')->insert([
                    'subscription_id'=>$row->subscription_id,
                    'event'=>'simulated_restore',
                    'due_date'=>DB::table('subscriptions')->where('id',$row->subscription_id)->value('due_date'),
                    'source'=>'qa_simulation',
                    'occurred_at'=>now(),
                ]);
            }
            return ['success'=>true];
        });
    }

    public static function renew($s,$row): array
    {
        if($s->billing_mode==='postpaid')return ['blocked'=>false,'dispatch_at'=>null,'next_due'=>$s->due_date];
        $today=Day::parse($row->clock_date??'today','Asia/Jakarta');
        $due=Day::parse($s->due_date??'today','Asia/Jakarta');
        return ['blocked'=>false,'dispatch_at'=>null,'next_due'=>Invoices::renewal($due,$today)->toDateString()];
    }

    public static function tick(bool $dispatch=true): void
    {
        abort_unless(BillingMode::simulator(),404);
        $quotes=self::quotes()->toSql();
        DB::update("UPDATE qa_scenarios q SET blocked=(q.payment <> 'PAID' AND
            COALESCE(q.clock_date,(now() AT TIME ZONE 'Asia/Jakarta')::date)>=s.due_date+2)
            FROM ($quotes) s WHERE q.subscription_id=s.id AND q.scheduled AND s.due_date IS NOT NULL
            AND q.blocked IS DISTINCT FROM (q.payment <> 'PAID' AND COALESCE(q.clock_date,(now() AT TIME ZONE 'Asia/Jakarta')::date)>=s.due_date+2)");
        foreach([21,23] as $node){
            DB::update("UPDATE qa_scenarios SET dns$node=CASE WHEN blocked THEN 'Isolir' ELSE dns END WHERE NOT down$node AND dns$node IS DISTINCT FROM CASE WHEN blocked THEN 'Isolir' ELSE dns END");
        }
        if(!$dispatch)return;
        foreach(DB::table('qa_scenarios')->where('payment','PENDING')->where('dispatch_at','<=',now())->get() as $q){
            $body=json_encode(['reference'=>$q->reference,'amount'=>$q->amount,'status'=>'PAID'],JSON_THROW_ON_ERROR);
            Http::withoutRedirecting()->timeout(3)->withHeaders(['X-Callback-Signature'=>self::signature($body)])
                ->withBody($body,'application/json')->post('http://127.0.0.1:18080/api/v1/qa/tripay')->throw();
        }
    }
}
