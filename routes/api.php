<?php
use App\Http\Controllers\ReadinessController;
use Illuminate\Support\Facades\{Route,DB,Cache,Hash};
use Illuminate\Http\Request;
Route::get('/v1/health/ready', ReadinessController::class);

Illuminate\Support\Facades\RateLimiter::for('qa-mobile',function(Request $r){
    $token=(string)$r->bearerToken();
    $uid=$token!==''?Cache::get('mobile:'.hash('sha256',$token)):null;
    $limit=Illuminate\Cache\RateLimiting\Limit::class;
    if($r->route('action')==='login')return $limit::perMinute(10)->by('login:'.$r->ip());
    if(!$uid)return $limit::perMinute(30)->by('anonymous:'.$r->ip());
    $action=$r->route('action');
    if($action==='logout')return $limit::perMinute(10)->by('logout:'.$uid);
    if(in_array($action,['ticket','reply','checkout','dns','read'],true))return $limit::perMinute(30)->by('write:'.$uid);
    return $limit::perMinute(120)->by('read:'.$uid);
});

if (\App\BillingMode::simulator()) {
Route::post('/v1/mobile/{action}', function(Request $r,string $action){
 abort_unless(app()->environment('local','testing'),404);
 if($action==='login'){
    $r->validate(['phone'=>'required|string|max:32','password'=>'required|string|max:255']);
    $u=DB::table('users')->where('phone',$r->phone)->where('is_admin',false)->first();
    abort_unless($u&&Hash::check($r->password,$u->password),401);
    $token=bin2hex(random_bytes(32));
    Cache::put('mobile:'.hash('sha256',$token),$u->id,3600);
    return response()->json(['token'=>$token])->header('Cache-Control','no-store');
 }
 $key='mobile:'.hash('sha256',(string)$r->bearerToken());
 $id=Cache::get($key);
 abort_unless($id&&DB::table('users')->where('id',$id)->where('is_admin',false)->exists(),401);
 if(!in_array($action,['home','logout','ticket'],true)){
    $r->setUserResolver(fn()=>(object)['id'=>$id,'is_admin'=>false]);
    return response()->json(\App\MobilePortal::handle($r,$action,$id))->header('Cache-Control','no-store');
 }
 if($action==='logout'){Cache::forget($key);return ['ok'=>true];}
 if($action==='ticket'){
    $d=$r->validate(['subject'=>'required|string|max:120','body'=>'required|string|max:3000']);
    return DB::transaction(function()use($id,$d){
        $ticket=DB::table('support_tickets')->insertGetId(['user_id'=>$id,'subject'=>$d['subject']]);
        DB::table('ticket_posts')->insert(['ticket_id'=>$ticket,'user_id'=>$id,'body'=>$d['body']]);
        return ['id'=>$ticket];
    });
 }
 return response()->json([
 'Langganan'=>DB::table('subscriptions as s')->joinSub(\App\QaCycle::quotes(),'quote','quote.id','=','s.id')->leftJoin('qa_scenarios as q','q.subscription_id','=','s.id')->where('s.user_id',$id)->get(['s.id','s.location','s.plan','quote.due_date','s.extras','s.billing_mode','quote.price','quote.invoice_id','q.payment','q.blocked','q.dns21','q.dns23','q.next_due'])->map(fn($s)=>['id'=>$s->id,'checkout_amount'=>(int)$s->price,'invoice_id'=>$s->invoice_id,'simulation'=>['payment'=>$s->payment,'blocked'=>$s->blocked,'next_due'=>$s->next_due,'dns21'=>$s->dns21,'dns23'=>$s->dns23],'location'=>$s->location,'plan'=>$s->plan,'due_date'=>$s->due_date,'billing_mode'=>$s->billing_mode,'addons'=>json_decode($s->extras)]),
 'Tagihan'=>DB::table('invoices as i')->leftJoin('manual_payments as p','p.invoice_id','=','i.id')->where('i.user_id',$id)->orderByDesc('i.id')->limit(50)->get(['i.location','i.amount','i.due_date','i.extras','i.billing_mode',DB::raw("CASE WHEN p.invoice_id IS NULL THEN 'Belum lunas' ELSE 'Lunas' END AS status")])->map(function($i){$i->addons=json_decode($i->extras);unset($i->extras);return $i;}),
 'Tiket'=>DB::table('support_tickets as t')->where('t.user_id',$id)->orderByDesc('updated_at')->limit(50)->get(['subject','status',DB::raw('(SELECT body FROM ticket_posts WHERE ticket_id=t.id ORDER BY id DESC LIMIT 1) AS message')]),
 'Notifikasi'=>DB::table('local_notices')->where('user_id',$id)->orderByDesc('id')->limit(50)->get(['body','created_at'])
 ])->header('Cache-Control','no-store');
})->whereIn('action',['login','logout','ticket','home','profile','subscriptions','packages','invoices','payments','devices','usage','tickets','thread','reply','notifications','read','dns','checkout','payment-status'])->middleware('throttle:qa-mobile');
Route::post('/v1/qa/tripay', fn(Request $r)=>\App\QaCycle::callback($r));

}
if (app()->environment('local','testing') && config('tripay_sandbox.enabled') === true) {
    Route::post('/v1/qa/tripay-sandbox', [\App\TripaySandbox::class, 'callback'])->middleware('throttle:30,1');
}
