<?php
use App\Telemetry;
require dirname(__DIR__).'/app/Telemetry.php';

$now=new DateTimeImmutable('2027-01-01T12:00:00Z');
$at=fn($minutes)=>$now->modify("$minutes minutes")->format(DATE_ATOM);
$sources=[
    'olt_global'=>['last_success_at'=>$at(-1),'last_error_code'=>null],
    'olt_hsgq'=>['last_success_at'=>$at(-1),'last_error_code'=>null],
];
$row=fn($olt,$onu,$serial,$status,$minutes=-1,$reason=null,$rx=null)=>[
    'olt'=>$olt,'pon'=>1,'onu'=>$onu,'serial'=>$serial,'status'=>$status,'quality'=>'ok','reason'=>$reason,
    'rx'=>$rx,'tx'=>null,'upstream'=>null,'time'=>$at($minutes),'optical_time'=>$rx!==null?$at($minutes):null,
];
$check=function($c,$m){if(!$c)throw new RuntimeException($m);};
$rows=Telemetry::reconcileOnus([
    $row('GLOBAL',1,' demo0001 ','offline',-1,'Power Off'),
    $row('HSGQ',1,'DEMO0001','online',-1,null,-19),
    $row('GLOBAL',2,'DEMO0002','online',-1,null,-20),
    $row('HSGQ',2,'DEMO0002','online',-1,null,-21),
    $row('GLOBAL',3,'DEMO0003','offline',-1,'Power Off'),
    $row('GLOBAL',4,'DEMO0004','offline',-20,'Power Off'),
    $row('GLOBAL',5,null,'unknown'),
    $row('GLOBAL',6,'DEMO0006','online',-1,'Power Off',-24),
],$sources,$now);
$check($rows[0]['reconciliation']==='duplicate_registration' && !$rows[0]['counted'] && $rows[0]['reason']===null,'stale registration counted offline');
$check($rows[1]['status']==='Online' && $rows[1]['counted'] && $rows[1]['rx']===-19,'fresh canonical ONU lost');
$check($rows[2]['reconciliation']==='identity_conflict' && $rows[3]['reconciliation']==='identity_conflict' && $rows[2]['rx']===null && count(array_filter([$rows[2]['counted'],$rows[3]['counted']]))===1,'competing online entries not conflict');
$check($rows[4]['status']==='Offline' && $rows[4]['reason']==='Power Off','single fresh offline cause lost');
$check($rows[5]['status']==='Unknown' && $rows[5]['reason']===null,'stale data reported offline');
$check($rows[6]['reconciliation']==='unidentified' && $rows[6]['status']==='Unknown','unregistered row false outage');
$check($rows[7]['status']==='Online' && $rows[7]['reason']===null && $rows[7]['last_reason']==='Power Off','historical reason treated as ongoing');
$failed=$sources; $failed['olt_global']['last_error_code']='source_unavailable';
$r=Telemetry::reconcileOnus([$row('GLOBAL',1,'DEMO0007','offline',-1,'Power Off')],$failed,$now);
$check($r[0]['status']==='Unknown' && $r[0]['reason']===null,'failed poll became outage');
$r=Telemetry::reconcileOnus([$row('GLOBAL',1,'DEMO0008','offline',-1,'Power Off'),$row('HSGQ',1,'DEMO0008','online',-20,null,-19)],$sources,$now);
$check($r[0]['status']==='Unknown' && $r[1]['status']==='Unknown','stale alternative registration falsely diagnosed');
$r=Telemetry::reconcileOnus([array_replace($row('GLOBAL',1,'DEMO0009','online',-1,null,-19),['optical_time'=>$at(-16)])],$sources,$now);
$check($r[0]['status']==='Online' && $r[0]['rx']===null,'stale optical overwrote fresh status');
$rx=Telemetry::resolveOpticalRx([['id'=>1,'serial'=>'DEMO0001']],[
    ['serial'=>'DEMO0001','status'=>'offline','quality'=>'ok','rx_onu_dbm'=>null,'sampled_at'=>$at(-1)],
    ['serial'=>'DEMO0001','status'=>'online','quality'=>'ok','rx_onu_dbm'=>-19,'sampled_at'=>$at(-1),'optical_sampled_at'=>$at(-5)],
],$now);
$check(($rx[1]['rx']??null)===-19.0 && $rx[1]['sampled_at']===$at(-5),'GIS did not use current serial or inflated optical time');
echo "PASS duplicate registration, competing serial, unknown/stale/failed, historical reason, optical age, GIS matching\n";
