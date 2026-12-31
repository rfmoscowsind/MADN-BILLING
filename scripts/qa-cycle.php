<?php
chdir(dirname(__DIR__));
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(!app()->environment('local') || Illuminate\Support\Facades\DB::connection()->getDatabaseName()!=='madn_billing_m0_1_qa_20261230')exit(2);
set_exception_handler(function(Throwable $e){fwrite(STDERR,get_class($e).' '.$e->getCode().PHP_EOL);exit(1);});
App\QaCycle::tick();
