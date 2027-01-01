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

    $admin=DB::table('users')->insertGetId(['name'=>'QA operator','is_admin'=>true,'phone'=>'0800'.random_int(10000000,99999999),'password'=>bcrypt(bin2hex(random_bytes(16)))]);
    $call=function($path,$op,$data)use($admin){
        $r=Request::create($path.$op,'POST',$data);
        $r->setUserResolver(fn()=>(object)['id'=>$admin,'is_admin'=>true]);
        return (app('router')->getRoutes()->match($r)->getAction('uses'))($r,$op,app(App\WanLookup::class));
    };
    $plan=DB::table('plans')->insertGetId(['name'=>'QA-'.bin2hex(random_bytes(4)),'price'=>100000,'speed'=>5,'profile'=>'qa','active'=>true,'terms_days'=>7,'billing_mode'=>'postpaid']);
    $s=$call('/admin/customers/','subscribe',['user_id'=>$u,'plan_id'=>$plan,'location'=>'QA postpaid','due_date'=>'2027-01-31'])['subscription'];
    $call('/billing/','extras',['id'=>$s,'items'=>[['name'=>'QA','amount'=>12000]]]);
    $bills=fn()=>DB::table('invoices')->where('subscription_id',$s)->orderBy('id')->get();
    Carbon\CarbonImmutable::setTestNow('2027-02-27 01:00:00 UTC');
    Invoices::issue();ensureQA($bills()->isEmpty());
    Carbon\CarbonImmutable::setTestNow('2027-02-28 01:00:00 UTC');
    Invoices::issue();Invoices::issue();
    $bill=$bills()->sole();
    ensureQA($bill->amount===112000 && $bill->due_date==='2027-03-07');
    Carbon\CarbonImmutable::setTestNow('2027-03-31 01:00:00 UTC');
    Invoices::issue();
    ensureQA($bills()->count()===2 && $bills()->last()->period_end==='2027-03-31');
    $api=App\MobilePortal::handle(Request::create('/'),'invoices',$u);
    ensureQA($api['data'][0]->addons_total===12000 && $api['data'][0]->addons[0]['name']==='QA');
    $payload=['id'=>$bill->id,'amount'=>112000,'reference'=>'QA-'.$s,'method'=>'cash'];
    $call('/billing/','pay',$payload);
    $call('/billing/','pay',$payload);
    $paid=DB::table('manual_payments')->where('invoice_id',$bill->id)->sole();
    ensureQA($paid->method==='cash');
    $month=Carbon\CarbonImmutable::parse($paid->paid_at)->setTimezone('Asia/Jakarta')->format('Y-m');
    $cash=$call('/billing/','report',['month'=>$month]);
    ensureQA($cash['receipts']->sum('amount')==$cash['summary']->received);
    ensureQA($cash['receipts']->where('method','cash')->sum('amount')>=112000);
    echo "PASS cash retry and receipt reconciliation\n";
    ensureQA(DB::table('subscriptions')->find($s)->period_start==='2027-03-31');
    echo "PASS postpaid Jan31-Feb28-Mar31, outstanding carry, payment and mobile addons\n";
    $expense=['spent_on'=>'2027-03-01','category'=>'QA','description'=>'Expense QA','amount'=>31000,'reference'=>'QA-'.$s];
    $call('/billing/','expense',$expense);
    $report=$call('/billing/','report',['month'=>'2027-03']);
    ensureQA($report['summary']->spent>=31000);
    ob_start();$call('/billing/','export',['month'=>'2027-03'])->sendContent();$csv=ob_get_clean();
    ensureQA(str_contains($csv,'Expense QA')&&str_contains($csv,'31000'));
    echo "PASS expense + CSV\n";
    $node=DB::table('gis_points')->where('kind','ODP')->first();
    if($node){
        $out=[['port'=>1,'percent'=>20,'target'=>0],['port'=>2,'percent'=>50],['port'=>3,'percent'=>30]];
        $call('/workspace/','optics',['id'=>$node->id,'outputs'=>$out]);
        ensureQA(count(json_decode(DB::table('gis_points')->find($node->id)->optical)->outputs)===3);
        $out[2]['percent']=29;
        try{$call('/workspace/','optics',['id'=>$node->id,'outputs'=>$out]);ensureQA(false);}
        catch(Symfony\Component\HttpKernel\Exception\HttpException $e){ensureQA($e->getStatusCode()===422);}
        echo "PASS custom 3 outputs and reject 99%\n";
    }
}finally{Carbon\CarbonImmutable::setTestNow();DB::rollBack();}
