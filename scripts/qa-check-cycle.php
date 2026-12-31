<?php
use App\QaCycle;
use App\Invoices;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

chdir(dirname(__DIR__));
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(!app()->environment('local','testing') || !str_contains(DB::connection()->getDatabaseName(),'qa'))exit(2);
set_exception_handler(function(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);});
function verifyCycle($ok){if(!$ok)throw new RuntimeException('QA assertion failed at '.debug_backtrace()[0]['line']);}
DB::beginTransaction();
try {
    $user=DB::table('users')->insertGetId(['name'=>'Cycle QA','phone'=>'0800'.random_int(10000000,99999999),'password'=>bcrypt(bin2hex(random_bytes(24)))]);
    $today=now('Asia/Jakarta')->startOfDay();
    foreach([-7,-3,1,2] as $day){
        $id=DB::table('subscriptions')->insertGetId(['user_id'=>$user,'location'=>'QA','plan'=>'QA','price'=>100000,'due_date'=>$today->copy()->subDays($day)->toDateString()]);
        DB::table('qa_scenarios')->insert(['subscription_id'=>$id,'scheduled'=>true]);
    }
    Invoices::issue();
    Invoices::issue();
    App\LocalNotices::reminders();
    App\LocalNotices::reminders();
    verifyCycle(DB::table('invoices')->where('user_id',$user)->count()===4);
    verifyCycle(DB::table('local_notices')->where('user_id',$user)->count()===3);
    QaCycle::tick(false);
    $q=DB::table('qa_scenarios')->where('subscription_id',$id);
    verifyCycle((clone $q)->value('blocked')===true);
    echo "PASS invoice issuance, reminders, replay, H+2\n";
    $ref=(string)Illuminate\Support\Str::uuid();
    (clone $q)->update(['payment'=>'PENDING','reference'=>$ref,'amount'=>100000]);
    $send=function($amount,$valid,$code)use($ref){
        $body=json_encode(['reference'=>$ref,'amount'=>$amount,'status'=>'PAID']);
        $r=Request::create('/api/v1/qa/tripay','POST',[],[],[],[],$body);
        $r->headers->set('X-Callback-Signature',$valid?QaCycle::signature($body):'invalid');
        try{$res=QaCycle::callback($r);verifyCycle($code===200);return $res;}
        catch(HttpExceptionInterface $e){verifyCycle($e->getStatusCode()===$code);}
    };
    $send(100000,false,403);
    $send(1,true,409);
    verifyCycle((clone $q)->value('blocked')===true);
    $send(100000,true,200);
    verifyCycle($send(100000,true,200)['replay']);
    verifyCycle(!(clone $q)->value('blocked') && (clone $q)->value('next_due')===$today->copy()->addMonthNoOverflow()->toDateString());
    echo "PASS signature, amount, replay, restoration, renewal\n";
} finally {DB::rollBack();}
