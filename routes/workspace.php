<?php
use Illuminate\Support\Facades\{DB,Route};
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use App\LocalNotices;

Route::post('/workspace/{action}',function(Request $r,string $action){
 $u=$r->user();
 $admin=(bool)$u->is_admin;
 $uid=$u->id;
 $scope=fn($q)=>$q->when(!$admin,fn($q)=>$q->where('user_id',$uid));
 if($action==='tickets'){
    return ['rows'=>$scope(DB::table('support_tickets'))->orderByDesc('updated_at')->get()];
 }
 if($action==='new'){
    $d=$r->validate(['subject'=>'required|string|max:120','body'=>'required|string|max:3000']);
    return DB::transaction(function()use($d,$uid){
        $id=DB::table('support_tickets')->insertGetId(['user_id'=>$uid,'subject'=>$d['subject']]);
        DB::table('ticket_posts')->insert(['ticket_id'=>$id,'user_id'=>$uid,'body'=>$d['body']]);
        return ['id'=>$id];
    });
 }
 if(in_array($action,['thread','reply','status'],true)){
    return DB::transaction(function()use($r,$action,$scope,$admin,$uid){
        $ticket=$scope(DB::table('support_tickets'))->where('id',$r->integer('id'))->lockForUpdate()->first();
        abort_unless($ticket,404);
        if($action==='thread')return ['rows'=>DB::table('ticket_posts as t')->join('users as u','t.user_id','=','u.id')->where('ticket_id',$ticket->id)->orderBy('t.id')->get(['t.body','t.created_at','u.name','u.is_admin'])];
        if($action==='status'){
            abort_unless($admin,403);
            $status=$r->validate(['status'=>'required|in:Baru,Diproses,Selesai'])['status'];
        }else{
            abort_if($ticket->status==='Selesai',409,'Tiket telah selesai.');
            $body=$r->validate(['body'=>'required|string|max:3000'])['body'];
            DB::table('ticket_posts')->insert(['ticket_id'=>$ticket->id,'user_id'=>$uid,'body'=>$body]);
            $status=$admin?'Diproses':$ticket->status;
        }
        DB::table('support_tickets')->where('id',$ticket->id)->update(['status'=>$status,'updated_at'=>now()]);
        if($admin)LocalNotices::send($ticket->user_id,(string)Str::uuid(),"Tiket #{$ticket->id} · ".$status.($action==='reply'?' · Balasan baru':''));
        return ['ok'=>true];
    });
 }
 if($action==='notices')return ['rows'=>$scope(DB::table('local_notices'))->orderByDesc('id')->limit(200)->get()];
 if($action==='read')return ['updated'=>DB::table('local_notices')->where('user_id',$uid)->where('id',$r->integer('id'))->update(['read_at'=>now()])];
 if(!$admin){
    abort_unless(app()->environment('local') && in_array($action,['my-lab','my-simulate'],true),403);
    $action=substr($action,3);
 }
 if($action==='points')return ['rows'=>DB::table('gis_points')->orderBy('id')->get(),'services'=>DB::table('subscriptions')->orderBy('location')->get(['id','location'])];
 if($action==='point'){
    $d=$r->validate(['kind'=>'required|in:OLT,ODP,Pelanggan','name'=>'required|string|max:100','lat'=>'required|numeric|between:-85,85','lng'=>'required|numeric|between:-180,180',
        'parent_id'=>'nullable|integer|exists:gis_points,id','subscription_id'=>'nullable|integer|exists:subscriptions,id']);
    $r->validate(['bends'=>'nullable|array|max:300','bends.*'=>'array|size:2','bends.*.0'=>'required|numeric|between:-85,85','bends.*.1'=>'required|numeric|between:-180,180']);
    $d['route_json']=json_encode(array_values(array_map(fn($p)=>[(float)$p[0],(float)$p[1]],$d['kind']==='OLT'?[]:($r->input('bends')??[]))));
    if($d['kind']==='Pelanggan')abort_if(empty($d['subscription_id']),422,'Pilih langganan.');
    else $d['subscription_id']=null;
    if($d['kind']==='OLT')$d['parent_id']=null;
    else abort_unless(DB::table('gis_points')->where('id',$d['parent_id']??null)->where('kind',$d['kind']==='ODP'?'OLT':'ODP')->exists(),422,'Pilih titik asal kabel.');
    try{
        if($r->filled('id')){
            abort_unless(DB::table('gis_points')->where('id',$r->integer('id'))->where('kind',$d['kind'])->update($d),404);
            return ['ok'=>true];
        }
        return ['id'=>DB::table('gis_points')->insertGetId($d)];
    }catch(\Illuminate\Database\UniqueConstraintViolationException){abort(409,'Nama atau langganan sudah dipakai.');}
 }
 abort_unless(app()->environment('local','testing'),404);
 if($action==='remind')return ['count'=>LocalNotices::reminders()];
 if($action==='lab')return ['rows'=>DB::table('subscriptions as s')->leftJoin('qa_scenarios as q','s.id','=','q.subscription_id')->when(!$admin,fn($query)=>$query->where('s.user_id',$uid))->orderBy('s.id')->get(['s.id','s.location','s.plan','s.price','s.due_date','q.dns','q.blocked','q.payment','q.reference','q.amount'])];
 abort_unless($action==='simulate',404);
 return DB::transaction(function()use($r,$uid,$admin){
    $s=DB::table('subscriptions')->where('id',$r->integer('id'))->lockForUpdate()->first();
    abort_unless($s && ($admin || $s->user_id===$uid),404);
    $q=DB::table('qa_scenarios')->where('subscription_id',$s->id);
    $old=$q->first();
    $op=$r->validate(['op'=>'required|in:dns,day1,day2,block,restore,checkout,PAID,FAILED,EXPIRED,reset'])['op'];
    abort_unless($admin || in_array($op,['dns','checkout'],true),403);
    if($op==='reset')return ['count'=>$q->delete()];
    if($op==='dns')$values=$r->validate(['dns'=>'required|in:Resolve only,Adblock,Family']);
    elseif(in_array($op,['day1','day2'],true)){
        abort_unless($s->due_date,422,'Atur jatuh tempo dahulu.');
        $due=\Carbon\CarbonImmutable::parse($s->due_date,'Asia/Jakarta');
        $today=$due->addDays($op==='day1'?1:2);
        $values=['blocked'=>$old?->payment!=='PAID' && $today->gte($due->addDays(2))];
    }
    elseif(in_array($op,['block','restore']))$values=['blocked'=>$op==='block'];
    elseif($op==='checkout'){
        abort_if($old?->payment==='PENDING',409,'Transaksi masih menunggu.');
        $amount=$s->price>0?$s->price:$r->validate(['test_amount'=>'required|integer|min:1|max:999999999999'])['test_amount'];
        $values=['payment'=>'PENDING','reference'=>(string)Str::uuid(),'amount'=>$amount];
    }else{
        abort_unless($old && $old->reference && $old->reference===$r->input('reference') && $r->integer('amount')===$old->amount,409,'Referensi atau nominal berbeda.');
        if($old->payment===$op)return ['ok'=>true];
        abort_unless($old->payment==='PENDING',409,'Transaksi sudah selesai.');
        $values=['payment'=>$op];
        if($op==='PAID')$values['blocked']=false;
    }
    DB::table('qa_scenarios')->updateOrInsert(['subscription_id'=>$s->id],$values+['updated_at'=>now()]);
    return ['ok'=>true];
 });
})->middleware(['auth','throttle:100,1']);
