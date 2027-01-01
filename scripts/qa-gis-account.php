<?php
require __DIR__.'/../vendor/autoload.php';
use App\GisAccount;

$point=(object)['legacy_id'=>1,'lat'=>-6.5,'lng'=>110.25,'serial'=>'TEST001'];
$fixture=['coords'=>'-6.5,110.25','serial'=>'TEST001','unique_serial'=>true];
$check=function($v){ if (!$v) throw new RuntimeException('Invalid GIS identity handling'); };
$check(GisAccount::match($point,[])===null);
$check(GisAccount::match($point,[1=>$fixture])['serial']==='TEST001');
$check(GisAccount::match($point,[1=>['coords'=>'-6.6,110.25']+$fixture])===null);
foreach ([['serial'=>'OTHER'],['unique_serial'=>false]] as $change) {
    $result=GisAccount::match($point,[1=>$change+$fixture]);
    $check($result['conflict'] && $result['serial']===null);
}
$lease=['status'=>'bound','active-address'=>'192.0.2.1','active-mac-address'=>'02:00:00:00:00:01'];
$verify=fn($rows)=>GisAccount::checkLease($rows,'192.0.2.1','02:00:00:00:00:01');
$check($verify([$lease])==='verified');
$check($verify([])==='unknown');
$check($verify([$lease,$lease])==='unknown');
$check($verify([['active-address'=>'192.0.2.2']+$lease])==='changed');
$check($verify([$lease,['active-mac-address'=>'02:00:00:00:00:02']+$lease])==='unknown');
$check(GisAccount::hostIp('192.0.2.1/32')==='192.0.2.1');
$check(GisAccount::hostIp('192.0.2.1/24')===null);
$check($verify([['active-mac-address'=>'02:00:00:00:00:02']+$lease])==='other');
echo "GIS account identity checks passed\n";
