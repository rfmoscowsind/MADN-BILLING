<?php
namespace App;

use Carbon\CarbonImmutable as Day;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class QaCycle
{
    public static function signature(string $body): string
    {
        return hash_hmac('sha256', $body, hash_hmac('sha256', 'madn-local-gateway-v1', app('encrypter')->getKey(), true));
    }

    public static function callback(Request $r): array
    {
        abort_unless(app()->environment('local','testing'),404);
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
            return ['success'=>true];
        });
    }

    public static function renew($s,$row): array
    {
        $today=Day::parse($row->clock_date??'today','Asia/Jakarta');
        $due=Day::parse($s->due_date??'today','Asia/Jakarta');
        $base=$today->gt($due)?$today:$due;
        $anchor=$today->gt($due)?$today->day:($s->due_day_anchor?:$due->day);
        $next=$base->startOfMonth()->addMonth();
        return ['blocked'=>false,'dispatch_at'=>null,'next_due'=>$next->setDay(min($anchor,$next->daysInMonth))->toDateString()];
    }

    public static function tick(bool $dispatch=true): void
    {
        abort_unless(app()->environment('local','testing'),404);
        DB::update("UPDATE qa_scenarios q SET blocked=(q.payment <> 'PAID' AND
            COALESCE(q.clock_date,(now() AT TIME ZONE 'Asia/Jakarta')::date)>=s.due_date+2)
            FROM subscriptions s WHERE q.subscription_id=s.id AND q.scheduled AND s.due_date IS NOT NULL
            AND q.blocked IS DISTINCT FROM (q.payment <> 'PAID' AND COALESCE(q.clock_date,(now() AT TIME ZONE 'Asia/Jakarta')::date)>=s.due_date+2)");
        foreach([21,23] as $node){
            DB::update("UPDATE qa_scenarios SET dns$node=dns WHERE NOT down$node AND dns$node<>dns");
        }
        if(!$dispatch)return;
        foreach(DB::table('qa_scenarios')->where('payment','PENDING')->where('dispatch_at','<=',now())->get() as $q){
            $body=json_encode(['reference'=>$q->reference,'amount'=>$q->amount,'status'=>'PAID'],JSON_THROW_ON_ERROR);
            Http::withoutRedirecting()->timeout(3)->withHeaders(['X-Callback-Signature'=>self::signature($body)])
                ->withBody($body,'application/json')->post('http://127.0.0.1:18080/api/v1/qa/tripay')->throw();
        }
    }
}
