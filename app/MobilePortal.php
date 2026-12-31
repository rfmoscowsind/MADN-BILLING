<?php
namespace App;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PDO;

final class MobilePortal
{
    public static function handle(Request $r,string $action,int $id):array
    {
        $r->validate(['page'=>'sometimes|integer|min:1|max:10000','limit'=>'sometimes|integer|min:1|max:100']);
        $page=$r->integer('page',1);
        $limit=$r->integer('limit',25);
        $subscriptions=DB::table('subscriptions')->where('user_id',$id);
        $invoices=DB::table('invoices as i')->where('i.user_id',$id);
        if($action==='profile')return ['data'=>DB::table('users')->find($id,['id','name','phone','email'])];
        if(in_array($action,['thread','reply','read'],true))return Workspace::handle($r,$action);
        if(in_array($action,['dns','checkout','payment-status','usage'],true)){
            $r->validate(['subscription_id'=>'required|integer|min:1']);
            $s=$subscriptions->find($r->integer('subscription_id'));
            abort_unless($s,404);
            if($action==='usage')return self::usage($s->id,$page,$limit);
            if($action!=='payment-status'){
                abort_if($action==='checkout' && $s->price<=0,422);
                $r->merge(['id'=>$s->id,'op'=>$action]);
                Workspace::handle($r,'my-simulate');
            }
            return ['simulation'=>true,'data'=>DB::table('qa_scenarios')->where('subscription_id',$s->id)
                ->first(['payment','blocked','dns','dns21','dns23','down21','down23','reference','amount','next_due'])];
        }
        $q=match($action){
            'subscriptions'=>$subscriptions->select('id','location','plan','speed','upload_speed','price','due_date','access_medium','extras','billing_mode','period_start','period_end','terms_days'),
            'packages'=>DB::table('plans')->where('active',true)->select('id','name','speed','upload_speed','price','billing_mode','terms_days'),
            'devices'=>DB::table('devices')->whereIn('subscription_id',$subscriptions->select('id'))->select('id','subscription_id','serial','method'),
            'invoices'=>$invoices->leftJoin('manual_payments as p','p.invoice_id','=','i.id')
                ->select('i.id','i.subscription_id','i.amount','i.due_date','i.plan','i.extras','i.period_start','i.period_end','i.billing_mode',DB::raw('p.invoice_id IS NOT NULL AS paid')),
            'payments'=>$invoices->join('manual_payments as p','p.invoice_id','=','i.id')
                ->select('i.id','i.subscription_id','p.amount','p.next_due','i.extras','i.billing_mode'),
            'tickets'=>DB::table('support_tickets')->where('user_id',$id)->select('id','status','subject','updated_at'),
            'notifications'=>DB::table('local_notices')->where('user_id',$id)->select('id','body','created_at','read_at'),
            default=>abort(404),
        };
        $rows=$q->orderByDesc(in_array($action,['payments','invoices'],true)?'i.id':'id')
            ->offset(($page-1)*$limit)->limit($limit+1)->get();
        foreach($rows as $row)if(isset($row->extras)){
            $row->addons=json_decode($row->extras,true);
            $row->addons_total=array_sum(array_column($row->addons,'amount'));
            unset($row->extras);
        }
        return ['page'=>$page,'more'=>$rows->count()>$limit,'data'=>$rows->take($limit)->values()];
    }

    private static function usage(int $subscription,int $page,int $limit):array
    {
        $device=DB::table('devices')->where('subscription_id',$subscription)->whereNotNull('identity')->whereNotNull('method')->first();
        if(!$device)return ['page'=>$page,'more'=>false,'data'=>[]];
        $key=($device->method==='PPPoE'?'router:pppoe:':'router:ip:').$device->identity;
        try {
            $db=new PDO(trim(file_get_contents('/etc/madn-telemetry/dsn')));
            $db->exec("SET statement_timeout='3s'");
            $stmt=$db->prepare("SELECT sampled_at, tx_bps AS up_bps, rx_bps AS down_bps, tx_delta AS up_bytes, rx_delta AS down_bytes,quality
                FROM traffic_samples WHERE source_key=? AND sampled_at>now()-interval '24 hours'
                AND sampled_at>=coalesce(?::timestamptz,now()) ORDER BY sampled_at DESC LIMIT ? OFFSET ?");
            $stmt->execute([$key,$device->bound_at,$limit+1,($page-1)*$limit]);
            $rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
            return ['page'=>$page,'more'=>count($rows)>$limit,'data'=>array_slice($rows,0,$limit)];
        } catch(\Throwable){abort(503,'Telemetri belum tersedia.');}
    }
}
