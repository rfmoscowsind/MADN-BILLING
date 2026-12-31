<?php
use App\Invoices;
chdir(dirname(__DIR__));
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function(Throwable $error):void {
    fwrite(STDERR,get_class($error).' '. $error->getCode().PHP_EOL);
    exit(1);
});
echo 'issued=',Invoices::issue(),PHP_EOL;

echo 'local notices=',\App\LocalNotices::reminders(),PHP_EOL;
