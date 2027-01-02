<?php
use App\TripaySandbox;
use Illuminate\Support\Facades\{Http,DB};
use Illuminate\Http\Request;
chdir(dirname(__DIR__));
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$kernel=$app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
if (!app()->environment('testing') || !str_starts_with(DB::selectOne('select current_database() as db')->db,'qa_')) exit(2);
function check($ok,$what){if(!$ok)throw new RuntimeException($what);echo "PASS $what\n";}
$key=bin2hex(random_bytes(24));
$state='PAID';
$base='https://tripay.co.id/api-sandbox/transaction/';
Http::preventStrayRequests();
Http::fake([$base.'*'=>function($r)use(&$state,&$data,$key,$base){
 if($r->url()===$base.'create'){
  $id=$r['merchant_ref'];
  check(hash_equals(hash_hmac('sha256','DEMO'.$id.'100000',$key),$r['signature']),'checkout signature');
  $data=['reference'=>'T'.bin2hex(random_bytes(8)),'merchant_ref'=>$id,'payment_method'=>'BRIVA','amount'=>103000,'fee_customer'=>3000,'fee_merchant'=>0,'total_fee'=>3000,'amount_received'=>100000];
  return Http::response(['success'=>true,'data'=>$data+['status'=>'UNPAID']]);
 }
 if(!str_starts_with($r->url(),$base.'detail?reference='.$data['reference'])) throw new RuntimeException('unexpected URL');
 return Http::response(['success'=>true,'data'=>$data+['status'=>$state]]);
}]);

$send=function($code,$name,$override=[],$valid=true,$event='payment_status')use(&$body,$kernel,$key){
 $raw=json_encode($override+($body??[]),JSON_PRETTY_PRINT);
 $req=Request::create('/api/v1/qa/tripay-sandbox','POST',[],[],[],['CONTENT_TYPE'=>'application/json','HTTP_ACCEPT'=>'application/json','HTTP_X_CALLBACK_SIGNATURE'=>$valid?hash_hmac('sha256',$raw,$key):'bad','HTTP_X_CALLBACK_EVENT'=>$event],$raw);
 $res=$kernel->handle($req);
 check($res->getStatusCode()===$code && ($code!==200 || $res->getData(true)['success']===true),$name.' '.$res->getStatusCode());
 return json_decode($res->getContent(),true);
};
DB::beginTransaction();
try {
 config(['tripay_sandbox.enabled'=>false]);
 $send(404,'disabled');
 config(['tripay_sandbox'=>['enabled'=>true,'private'=>$key,'merchant'=>'DEMO','key'=>'dummy','callback'=>'https://example.invalid/api/v1/qa/tripay-sandbox']]);
 foreach(['PAID','FAILED','EXPIRED'] as $target){
  TripaySandbox::create('BRIVA',100000);
  $body=['status'=>$target,'is_closed_payment'=>1,'payment_method_code'=>'BRIVA','total_amount'=>103000]+$data;
  if($target==='PAID'){
   $send(403,'bad signature',[],false);
   $send(422,'bad event',[],true,'wrong');
   $send(409,'amount',['total_amount'=>100000]);
   $send(404,'reference',['reference'=>'Tunknown']);
   $send(409,'fee mismatch',['fee_merchant'=>1000]);
   $send(409,'method mismatch',['payment_method_code'=>'BCAVA']);
   $send(404,'merchant ref mismatch',['merchant_ref'=>'other']);
   $send(422,'open payment',['is_closed_payment'=>0]);
   $send(422,'unknown status',['status'=>'BOGUS']);
   $state='UNPAID';$send(503,'detail pending');
  }
  $state=$target;
  $send(200,$target);
  check(DB::table('qa_tripay_sandbox')->where('reference',$data['reference'])->value('status')===$target,'persisted '.$target);
  check($send(200,'duplicate')['replay']??false,'replay');
  $state=$target==='PAID'?'REFUND':'PAID';
  $send($target==='PAID'?200:409,'transition '.$target.' -> '.$state,['status'=>$state]);
 }
} finally {DB::rollBack();}
echo "DONE\n";
