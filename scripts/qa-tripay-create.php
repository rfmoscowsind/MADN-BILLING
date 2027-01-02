<?php
if (PHP_SAPI !== 'cli') exit(1);
chdir(dirname(__DIR__));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if ($argc !== 3 || !ctype_digit($argv[2])) exit(2);
try {
    echo json_encode(App\TripaySandbox::create($argv[1], (int)$argv[2]), JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, "Sandbox checkout failed. Inspect QA records before retrying.\n");
    exit(1);
}
