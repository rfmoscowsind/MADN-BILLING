<?php
require __DIR__.'/../vendor/autoload.php';
use App\WanDashboard;
$base=['rx'=>0,'tx'=>0,'running'=>true];
$next=['rx'=>15000000,'tx'=>1875000,'running'=>true];
$check=static function($ok){if(!$ok)throw new RuntimeException('Invalid WAN counter delta');};
$check(WanDashboard::rate($base,$next,15)===['rx'=>8.0,'tx'=>1.0]);
$check(WanDashboard::rate($next,$base,15)===null);
$check(WanDashboard::rate($base,$next,42)===null);
$check(WanDashboard::rate($base,['running'=>false]+$next,15)===null);
$check(WanDashboard::rate([],$next,15)===null);
echo "WAN counter tests passed\n";
