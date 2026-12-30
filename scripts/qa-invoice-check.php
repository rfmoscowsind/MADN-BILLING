<?php
use Illuminate\Support\Facades\DB;
use App\Invoices;
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!app()->environment('local','testing') || !str_contains(DB::connection()->getDatabaseName(),'qa')) exit(2);
DB::beginTransaction();
try{
$s=DB::table('subscriptions')->first();
$admin=DB::table('users')->where('is_admin',true)->value('id');
$today=Carbon\CarbonImmutable::now('Asia/Jakarta');
DB::table('subscriptions')->where('id',$s->id)->update(['due_date'=>$today->subDays(4)->toDateString(),'price'=>123456]);
Invoices::issue();
if(Invoices::issue()!==0)throw new Exception("duplicate");
$id=DB::table('invoices')->where('subscription_id',$s->id)->value('id');
foreach([123,123456,123456] as $a){
try {Invoices::pay($id,$a,'TEST-REF',$admin);if($a===123)throw new Exception('amount');}
catch(Symfony\Component\HttpKernel\Exception\HttpException $e){if($e->getStatusCode()!==422 || $a!==123)throw $e;}
}
if(DB::table('manual_payments')->where('invoice_id',$id)->count()!==1 || DB::table('subscriptions')->where('id',$s->id)->value('due_date')!==$today->addMonthNoOverflow()->toDateString())throw new Exception('payment');
foreach(['list','pay','issue'] as $action){
$r=Illuminate\Http\Request::create('/billing/'.$action,'POST');
$r->setUserResolver(fn()=>(object)['is_admin'=>false,'id'=>-1]);
try{$result=(app('router')->getRoutes()->match($r)->getAction('uses'))($r,$action);if($action!=='list'||$result->getData()->total!==0)throw new Exception('scope');}
catch(Symfony\Component\HttpKernel\Exception\HttpException $e){if($action==='list'||$e->getStatusCode()!==403)throw $e;}
}
echo 'PASS duplicate, amount, replay, rolling, scope';
}finally{DB::rollBack();echo ' rolled back';}