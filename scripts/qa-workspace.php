<?php
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use App\LocalNotices;
chdir(dirname(__DIR__));
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(!app()->environment('local','testing')||!str_contains(DB::connection()->getDatabaseName(),'qa'))exit(2);
set_exception_handler(static function (Throwable $error): void {
    file_put_contents("php://stderr", get_class($error).": ".$error->getMessage().PHP_EOL);
    exit(1);
});
function checkQA($value,$msg){if(!$value)throw new RuntimeException($msg);}
DB::beginTransaction();
try {
$u=DB::table('users')->insertGetId(['name'=>'Fixture','phone'=>'0800'.random_int(10000000,99999999),'password'=>bcrypt(bin2hex(random_bytes(12)))]);
$s=DB::table('subscriptions')->insertGetId(['user_id'=>$u,'location'=>'QA','plan'=>'Test','price'=>100000]);
$call=function($act,$data=[],$admin=true,$id=null)use($u){
 $r=Request::create('/workspace/'.$act,'POST',$data);
 $r->setUserResolver(fn()=>(object)['id'=>$id??$u,'is_admin'=>$admin]);
 return (app('router')->getRoutes()->match($r)->getAction('uses'))($r,$act);
};
$reject=function($fn,$code){
 try{$fn();throw new RuntimeException('unexpected access');}
 catch(Symfony\Component\HttpKernel\Exception\HttpException $e){checkQA($e->getStatusCode()===$code,'wrong denial');}
};
foreach(['simulate','lab','points','point','remind'] as $a)$reject(fn()=>$call($a,[],false),403);
$id=$call('new',['subject'=>'Test','body'=>'one'],false)['id'];
$reject(fn()=>$call('thread',['id'=>$id],false,-1),404);
$call('reply',['id'=>$id,'body'=>'two']);
$call('status',['id'=>$id,'status'=>'Selesai']);
$reject(fn()=>$call('reply',['id'=>$id,'body'=>'three'],false),409);
checkQA(count($call('thread',['id'=>$id],false)['rows'])===2,'ticket');
echo "PASS ticket and scope\n";
foreach([-7,-3,2] as $day)DB::table('invoices')->insert(['subscription_id'=>$s,'user_id'=>$u,'plan'=>'Test','location'=>'QA','amount'=>100000,'due_date'=>now('Asia/Jakarta')->subDays($day)->toDateString()]);
LocalNotices::reminders();
checkQA(LocalNotices::reminders()===0,'duplicates');
checkQA(DB::table('local_notices')->where('user_id',$u)->where('event_key','like','invoice:%')->count()===3,'notice schedule');
echo "PASS reminders and replay\n";
$parent=null;
foreach(['OLT','ODP','Pelanggan'] as $index=>$kind){
 $parent=$call('point',['name'=>'QA-'.$s,'kind'=>$kind,'parent_id'=>$parent,'subscription_id'=>$s,'lat'=>-6.0-$index/100,'lng'=>110.0+$index/100])['id'];
}
checkQA(DB::table('gis_points')->where('subscription_id',$s)->value('id')===$parent,'map');
echo "PASS GIS topology\n";
$sim=fn($op,$extra=[])=>$call('simulate',['id'=>$s,'op'=>$op]+$extra);
$get=fn()=>DB::table('qa_scenarios')->where('subscription_id',$s)->first();
$choose=function($uid,$profile)use($s){
 $r=Request::create('/api/v1/mobile/dns','POST',['subscription_id'=>$s,'dns'=>$profile]);
 $r->setUserResolver(fn()=>(object)['id'=>$uid,'is_admin'=>false]);
 return App\MobilePortal::handle($r,'dns',$uid);
};
$reject(fn()=>$choose(-1,'Family'),404);
try { $choose($u,'Invalid'); throw new RuntimeException('Invalid DNS accepted'); }
catch (Illuminate\Validation\ValidationException) {}
$tick=fn()=>App\QaCycle::tick(false);
foreach(App\SmartDns::PROFILES as $profile){
 checkQA($choose($u,$profile)['simulation']===true,'mobile DNS');$tick();
 checkQA($get()->dns21===$profile && $get()->dns23===$profile,'DNS profile');
}
$sim('toggle23');
$sim('dns',['dns'=>'Adblock']);$tick();
$sim('dns',['dns'=>'Family']);$tick();
checkQA($get()->dns21==='Family' && $get()->dns23==='Full recursion','Partial DNS');
$sim('toggle23');$tick();
checkQA($get()->dns23==='Family','Latest DNS');
$sim('block');$tick();
checkQA($get()->dns21==='Isolir' && $get()->dns23==='Isolir','Blocked priority');
foreach(['FAILED','EXPIRED','PAID'] as $status){
 $sim('checkout');
 $data=['reference'=>$get()->reference,'amount'=>100000];
 $reject(fn()=>$sim('PAID',['amount'=>1]+$data),409);
 $sim($status,$data);$sim($status,$data);
 checkQA($get()->blocked===($status!=='PAID') && $get()->dns==='Family','isolation');
}
$tick();
checkQA($get()->dns21==='Family' && $get()->dns23==='Family','Restore DNS after payment');
checkQA(DB::table('subscriptions')->where('id',$s)->value('due_date')===null,'subscription mutated');
$sim('reset');
checkQA(!$get(),'reset');
echo "PASS local checkout, DNS, isolation, reset\n";
} finally {DB::rollBack();echo "rolled back\n";}
