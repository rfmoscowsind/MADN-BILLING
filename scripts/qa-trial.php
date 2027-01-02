<?php

declare(strict_types=1);

use App\Invoices;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

$database = getenv('DB_DATABASE') ?: '';
if (!preg_match('/^qa_p01_[a-z0-9_]+$/D', $database)) exit(2);
$environment = [
    'APP_ENV' => 'testing',
    'APP_DEBUG' => 'true',
    'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
    'MAIL_MAILER' => 'log',
    'DB_CONNECTION' => 'pgsql',
    'DB_HOST' => '/var/run/postgresql',
    'DB_PORT' => '5432',
    'DB_DATABASE' => $database,
    'DB_USERNAME' => 'madnqa',
    'DB_PASSWORD' => '',
];
foreach ($environment as $key => $value) {
    putenv("$key=$value");
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

$base = dirname(__DIR__);
if (is_file($base.'/bootstrap/cache/config.php')) {
    throw new RuntimeException('QA copy must not use a config cache.');
}
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, get_class($e).': '.$e->getMessage().PHP_EOL);
    exit(1);
});


function qaUser(bool $admin, string $token): int
{
    return DB::table('users')->insertGetId([
        'name' => 'QA invoice '.$token,
        'phone' => '+628'.random_int(1000000000, 9999999999),
        'password' => bcrypt('synthetic-only'),
        'is_admin' => $admin,
        'created_at' => now(),
    ]);
}

function qaSubscription(int $userId, string $due, string $label): int
{
    $row = [
        'user_id' => $userId,
        'location' => 'QA synthetic '.$label,
        'plan' => 'QA synthetic plan',
        'price' => 123456,
        'due_date' => $due,
    ];
    if (Schema::hasColumn('subscriptions', 'due_day_anchor')) {
        $row['due_day_anchor'] = (int) CarbonImmutable::parse($due, 'Asia/Jakarta')->day;
    }

    return DB::table('subscriptions')->insertGetId($row);
}

if (DB::selectOne('select current_database() db')->db !== $database) exit(2);
DB::beginTransaction();
try {
    $id = qaSubscription(qaUser(false,'trial'), '2027-01-07', 'trial');
    $check = function ($when, $expected) use ($id) {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($when,'Asia/Jakarta'));
        $row = collect(App\Trial::preview()['rows'])->firstWhere('id',$id);
        if ($row->action !== $expected || !in_array('Periksa binding',$row->hold))
            throw new RuntimeException($when.' '.$row->action);
        echo "PASS $when $expected".PHP_EOL;
    };
    $check('2026-12-31','Menunggu periode');
    Invoices::issue();
    $check('2026-12-31','Email H−7');
    $check('2027-01-04','WA H−3');
    $check('2027-01-07','Jatuh tempo');
    $check('2027-01-08 23:59:59','Tenggang');
    $check('2027-01-09 00:00:00','Isolir');
    $bill = DB::table('invoices')->where('subscription_id',$id)->value('id');
    Invoices::pay($bill,123456,'QA-TRIAL-TEST',qaUser(true,'actor'),'cash');
    $check('2027-01-09','Menunggu periode');
    if (DB::table('subscriptions')->where('id',$id)->value('due_date')!=='2027-02-08')
        throw new RuntimeException('renewal');
} finally {
    DB::rollBack();
    CarbonImmutable::setTestNow();
}
