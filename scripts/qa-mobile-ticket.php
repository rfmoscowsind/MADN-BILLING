<?php
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use App\Workspace;
use App\QaCycle;
chdir(dirname(__DIR__));
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(!app()->environment('local')||!str_contains(DB::connection()->getDatabaseName(),'qa'))exit(2);
set_exception_handler(function(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);});
DB::beginTransaction();
try{
    $user=DB::table('users')->insertGetId(['name'=>'QA quote','phone'=>'0800'.random_int(10000000,99999999),'password'=>bcrypt(bin2hex(random_bytes(12)))]);
    $sid=DB::table('subscriptions')->insertGetId(['user_id'=>$user,'location'=>'QA','plan'=>'QA','price'=>100000,'extras'=>'[{"name":"QA","amount":25000}]']);
    $quote=fn()=>QaCycle::quotes()->where('sub.id',$sid)->first();
    if((int)$quote()->price!==125000)throw new Exception('Add-on calculation');
    foreach([8,2] as $n)DB::table('invoices')->insert(['subscription_id'=>$sid,'user_id'=>$user,'plan'=>'QA','location'=>'QA','amount'=>100000+$n,'due_date'=>"2031-01-0$n"]);
    if((int)$quote()->price!==100002)throw new Exception('Oldest invoice');
    $ticket=DB::table('support_tickets')->insertGetId(['user_id'=>$user,'subject'=>'QA']);
    $post=DB::table('ticket_posts')->insertGetId(['ticket_id'=>$ticket,'user_id'=>$user,'body'=>'QA','attachment'=>'YQ==','image_type'=>'image/png']);
    foreach(['attachment'=>404,'assign'=>403] as $action=>$status){
        $r=Request::create('/workspace/'.$action,'POST',['id'=>$ticket,'post'=>$post,'assignee_id'=>null]);
        $r->setUserResolver(fn()=>(object)['id'=>$action==='attachment'?-1:$user,'is_admin'=>false]);
        try{Workspace::handle($r,$action);throw new Exception('Permission check');}
        catch(Symfony\Component\HttpKernel\Exception\HttpException $e){if($e->getStatusCode()!==$status)throw $e;}
    }
    echo "PASS quote, oldest invoice, private attachment scope, staff assignment scope\n";
} finally {DB::rollBack();}
