<?php
use App\SmartDns;
require dirname(__DIR__).'/vendor/autoload.php';

function expectDns($ok) {
    if (!$ok) throw new RuntimeException('Failed DNS check at '.debug_backtrace()[0]['line']);
}
$d=(object)['subscription_id'=>7,'identity'=>'test','method'=>'PPPoE','wan_ip'=>'10.0.0.1'];
$a=['PPPoE · test','10.0.0.2'];
$b=['PPPoE · other','10.0.0.2'];
$c=['PPPoE · test','10.0.0.3'];
expectDns(SmartDns::targets([$d],[$a])[7]==='10.0.0.2/32');
foreach ([null,[],[$a,$b],[$a,$c],[['PPPoE · test','::1']],[['PPPoE · test','127.0.0.1']]] as $rows)
    expectDns(!str_ends_with(SmartDns::targets([$d],$rows)[7],'/32'));
$static=(object)['subscription_id'=>8,'identity'=>'other','method'=>'Statik','wan_ip'=>'10.0.0.2/32'];
expectDns(SmartDns::targets([$d,$static],[$a])[7]==='Konflik IP');
$cfg=['enableBlocking'=>true,'groups'=>[['name'=>'Family'],['name'=>'Adblock']],
      'networkGroupMap'=>['0.0.0.0/0'=>'Default','10.0.0.2/32'=>'Family']];
$old=['10.0.0.2/32'=>'Family'];
$new=['10.0.0.3/32'=>'Adblock'];
$next=SmartDns::reconcile($cfg,$old,$new);
expectDns($next['networkGroupMap']===['0.0.0.0/0'=>'Default']+$new);
expectDns(SmartDns::reconcile($next,$new,$new)===$next);
expectDns(SmartDns::reconcile($next,$new,$old)===$cfg);
foreach ([[[],$old],[$new,$old],[$old,['10.0.0.4/32'=>'missing']],[$old,['0.0.0.0/0'=>'Family']]] as [$from,$to]) {
    try { SmartDns::reconcile($cfg,$from,$to); throw new RuntimeException('Unsafe edit'); }
    catch (DomainException) {}
}
echo "PASS DNS dynamic IP, collision, stale, unmanaged, retry and rollback".PHP_EOL;
