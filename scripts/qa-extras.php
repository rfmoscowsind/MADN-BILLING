<?php
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use App\Workspace;
use App\Invoices;

chdir(dirname(__DIR__));
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(!app()->environment('local','testing')||!str_contains(DB::connection()->getDatabaseName(),'qa'))exit(2);
set_exception_handler(function(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);});
function ensureQA($ok){if(!$ok)throw new RuntimeException('QA check failed at '.debug_backtrace()[0]['line']);}
DB::beginTransaction();
try {
    $u=DB::table('users')->insertGetId(['name'=>'QA extras','phone'=>'0800'.random_int(10000000,99999999),'password'=>bcrypt(bin2hex(random_bytes(20)))]);
    $s=DB::table('subscriptions')->insertGetId(['user_id'=>$u,'location'=>'Test','plan'=>'Test','price'=>100000,'due_date'=>now('Asia/Jakarta')->toDateString()]);
    $update=function($amount)use($s){
        $r=Request::create('/billing/extras','POST',['id'=>$s,'items'=>[['name'=>'IP tambahan','amount'=>$amount]]]);
        $r->setUserResolver(fn()=>(object)['is_admin'=>true]);
        (app('router')->getRoutes()->match($r)->getAction('uses'))($r,'extras');
    };
    $update(15000);
    Invoices::issue();
    $update(25000);
    Invoices::issue();
    $bill=DB::table('invoices')->where('subscription_id',$s)->sole();
    ensureQA($bill->amount===115000 && json_decode($bill->extras)[0]->amount===15000);
    echo "PASS monthly extras, immutable open invoice, repeat issue\n";
    $node=DB::table('gis_points')->where('kind','ODP')->first();
    if($node){
        $r=Request::create('/workspace/optics','POST',['id'=>$node->id,'local'=>100]);
        $r->setUserResolver(fn()=>(object)['is_admin'=>true,'id'=>$u]);
        try{Workspace::handle($r,'optics');ensureQA(false);}catch(Illuminate\Validation\ValidationException $e){}
        $r->setUserResolver(fn()=>(object)['is_admin'=>false,'id'=>$u]);
        try{Workspace::handle($r,'optics');ensureQA(false);}catch(Symfony\Component\HttpKernel\Exception\HttpException $e){ensureQA($e->getStatusCode()===403);}
        echo "PASS invalid split rejected and customer denied\n";
    }
}finally{DB::rollBack();}
