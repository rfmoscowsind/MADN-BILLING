<?php
use App\Isolation;
use App\QaCycle;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

chdir(dirname(__DIR__));
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db=DB::connection()->getDatabaseName();
if(!preg_match('/^qa_p01_[a-z0-9_]+$/D',$db))exit(2);
config(['billing.simulation'=>true]);
function checkIsolation(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);echo "PASS $message\n";}
function actionRequest(string $action):Request{return Request::create('/admin/isolation/1','POST',['action'=>$action]);}
DB::beginTransaction();
try{
 $admin=DB::table('users')->insertGetId(['name'=>'QA admin fixture','phone'=>'0800'.random_int(10000000,99999999),'password'=>bcrypt(bin2hex(random_bytes(12))),'is_admin'=>true,'created_at'=>now()]);
 $user=DB::table('users')->insertGetId(['name'=>'QA isolation fixture','phone'=>'0800'.random_int(10000000,99999999),'password'=>bcrypt(bin2hex(random_bytes(12))),'created_at'=>now()]);
 $due=CarbonImmutable::today('Asia/Jakarta')->subDays(2);
 $sid=DB::table('subscriptions')->insertGetId(['user_id'=>$user,'location'=>'QA isolation','plan'=>'Fixture 10 Mbps','price'=>100000,'due_date'=>$due->toDateString(),'due_day_anchor'=>$due->day,'period_start'=>$due->subDays(30)->toDateString(),'period_end'=>$due->toDateString()]);
 DB::table('devices')->insert(['subscription_id'=>$sid,'model'=>'QA fixture','serial'=>'QAISOL'.bin2hex(random_bytes(5)),'method'=>'PPPoE','identity'=>'qa-isolation-'.bin2hex(random_bytes(5)),'wan_ip'=>'192.0.2.10/32','bound_at'=>now(),'bound_by'=>$admin]);
 DB::table('invoices')->insert(['subscription_id'=>$sid,'user_id'=>$user,'due_date'=>$due->toDateString(),'plan'=>'Fixture 10 Mbps','location'=>'QA isolation','amount'=>100000,'period_start'=>$due->subDays(30)->toDateString(),'period_end'=>$due->toDateString()]);
 config(['billing.isolation_test_subscription_id'=>$sid]);
 $eventsBefore=0;$invoiceCount=DB::table('invoices')->count();$paymentCount=DB::table('manual_payments')->count();$dueBefore=$due->toDateString();
 $page=Isolation::dashboard();$row=collect($page['rows'])->firstWhere('id',$sid);
 checkIsolation($row && $row->test_account && $row->can_isolate,'one test service is actionable');
 try{Isolation::act(actionRequest('simulate_h2'),$sid+1,$admin);throw new RuntimeException('other service allowed');}
 catch(HttpExceptionInterface $e){checkIsolation($e->getStatusCode()===403,'other service is denied');}
 $result=Isolation::act(actionRequest('simulate_h2'),$sid,$admin);
 $scenario=DB::table('qa_scenarios')->where('subscription_id',$sid)->first();
 checkIsolation($result['ok']&&$scenario->scheduled&&$scenario->blocked,'H+2 creates QA isolation');
 checkIsolation($scenario->clock_date===$due->addDays(2)->toDateString(),'isolation starts at due plus two');
 checkIsolation(DB::table('subscriptions')->where('id',$sid)->value('due_date')===$dueBefore,'subscription due date unchanged');
 checkIsolation(DB::table('invoices')->count()===$invoiceCount&&DB::table('manual_payments')->count()===$paymentCount,'billing ledger unchanged');
 Isolation::act(actionRequest('simulate_payment'),$sid,$admin);
 $scenario=DB::table('qa_scenarios')->where('subscription_id',$sid)->first();
 checkIsolation($scenario->payment==='PENDING','QA payment queued');
 $body=json_encode(['reference'=>$scenario->reference,'amount'=>(int)$scenario->amount,'status'=>'PAID'],JSON_THROW_ON_ERROR);
 $req=Request::create('/api/v1/qa/tripay','POST',[],[],[],['CONTENT_TYPE'=>'application/json','HTTP_X_CALLBACK_SIGNATURE'=>QaCycle::signature($body)],$body);
 $reply=QaCycle::callback($req);
 $scenario=DB::table('qa_scenarios')->where('subscription_id',$sid)->first();
 checkIsolation(($reply['success']??false)&&$scenario->payment==='PAID'&&!$scenario->blocked,'verified test payment restores QA access');
 checkIsolation(DB::table('subscriptions')->where('id',$sid)->value('due_date')===$dueBefore,'payment simulation keeps due date unchanged');
 $events=DB::table('qa_isolation_events')->where('subscription_id',$sid)->orderBy('id')->pluck('event')->all();
 checkIsolation(array_slice($events,-3)===['simulated_isolation','payment_queued','simulated_restore'],'isolation audit records lifecycle');
 Isolation::act(actionRequest('reset'),$sid,$admin);
 checkIsolation(!DB::table('qa_scenarios')->where('subscription_id',$sid)->exists(),'QA simulation reset');
 checkIsolation(DB::table('qa_isolation_events')->where('subscription_id',$sid)->count()===$eventsBefore+4,'audit remains after reset');
}finally{DB::rollBack();}
echo "DONE\n";
