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
echo "GIS account identity checks passed\n";
