<?php

declare(strict_types=1);

use App\Invoices;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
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

function qaCheck(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function qaHttpStatus(int $expected, callable $action, string $message): void
{
    try {
        $action();
    } catch (ValidationException|HttpExceptionInterface $e) {
        $status = $e instanceof ValidationException ? $e->status : $e->getStatusCode();
        qaCheck($status === $expected, "$message: expected HTTP $expected, got $status");

        return;
    }
    throw new RuntimeException("$message: expected HTTP $expected");
}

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

function qaRouteAction(string $action, array $input, object $user): mixed
{
    $request = Request::create('/admin/customers/'.$action, 'POST', $input);
    $request->setUserResolver(static fn () => $user);
    $route = app('router')->getRoutes()->match($request);

    return app()->call($route->getAction('uses'), ['request' => $request, 'action' => $action]);
}

function qaInvoiceLockIntegration(): void
{
    $originalDefaultConnection = DB::getDefaultConnection();
    $connectionConfig = config('database.connections.pgsql');
    config([
        'database.connections.qa_invoice_issue' => $connectionConfig,
        'database.connections.qa_invoice_probe' => $connectionConfig,
    ]);
    DB::purge('qa_invoice_issue');
    DB::purge('qa_invoice_probe');
    $issueConnection = DB::connection('qa_invoice_issue');
    $probeConnection = DB::connection('qa_invoice_probe');
    qaCheck(
        (int) $issueConnection->selectOne('SELECT pg_backend_pid() AS pid')->pid !== (int) $probeConnection->selectOne('SELECT pg_backend_pid() AS pid')->pid,
        'invoice issue and admin handler did not use independent PostgreSQL connections',
    );

    $probeConnection->beginTransaction();
    $issueConnection->beginTransaction();
    try {
        DB::setDefaultConnection('qa_invoice_probe');
        $adminId=qaUser(true,'lock');
        $testId=qaSubscription(qaUser(false,'lock'), '2035-02-01', 'lock');
        $target=$probeConnection->table('subscriptions')->find($testId);
        $dueDate = CarbonImmutable::parse($target->due_date, 'Asia/Jakarta')->addDay()->toDateString();

        // Keep Invoices::issue()'s real advisory xact lock held by this outer transaction.
        DB::setDefaultConnection('qa_invoice_issue');
        Invoices::issue();
        qaCheck($issueConnection->transactionLevel() === 1, 'Invoices::issue did not preserve the lock-holding transaction');
        DB::setDefaultConnection('qa_invoice_probe');
        $probeConnection->beginTransaction();
        try {
            $probeConnection->statement("SET LOCAL lock_timeout = '150ms'");
            $lockState = null;
            try {
                qaRouteAction('due-date', ['id' => (int) $target->id, 'due_date' => $dueDate], (object) ['id' => (int) $adminId, 'is_admin' => true]);
            } catch (QueryException $e) {
                $lockState = (string) $e->getCode();
            }
            qaCheck($lockState === '55P03', 'admin due-date handler did not fail with lock-timeout SQLSTATE 55P03; got '.var_export($lockState, true));
            qaCheck($probeConnection->table('subscriptions')->where('id', $target->id)->value('due_date') === $target->due_date, 'contended handler changed the subscription');
            qaCheck(! $probeConnection->table('subscription_due_date_audits')->where('subscription_id', $target->id)->where('new_due_date', $dueDate)->exists(), 'contended handler wrote an audit row');
        } finally {
            if ($probeConnection->transactionLevel() > 0) {
                $probeConnection->rollBack();
            }
        }

        DB::setDefaultConnection('qa_invoice_issue');
        $issueConnection->rollBack();
        DB::setDefaultConnection('qa_invoice_probe');
        $probeConnection->beginTransaction();
        try {
            $result = qaRouteAction('due-date', ['id' => (int) $target->id, 'due_date' => $dueDate], (object) ['id' => (int) $adminId, 'is_admin' => true]);
            qaCheck(is_array($result) && ($result['updated'] ?? false) === true, 'admin due-date handler did not succeed after invoice lock release');
            qaCheck($probeConnection->table('subscriptions')->where('id', $target->id)->value('due_date') === $dueDate, 'admin handler success did not update due date');
            qaCheck($probeConnection->table('subscription_due_date_audits')->where('subscription_id', $target->id)->where('new_due_date', $dueDate)->exists(), 'admin handler success did not write its audit');
        } finally {
            if ($probeConnection->transactionLevel() > 0) {
                $probeConnection->rollBack();
            }
        }
        echo 'PASS two-connection invoice/admin advisory-lock contention (SQLSTATE 55P03), release and retry; ROLLBACK'.PHP_EOL;
    } finally {
        DB::setDefaultConnection($originalDefaultConnection);
        if ($probeConnection->transactionLevel() > 0) {
            $probeConnection->rollBack();
        }
        if ($issueConnection->transactionLevel() > 0) {
            $issueConnection->rollBack();
        }
        DB::purge('qa_invoice_issue');
        DB::purge('qa_invoice_probe');
    }
}

function qaIssuePay(int $subscription, string $date, string $reference, int $actor, bool $badAmount = false): object
{
    Invoices::issue();
    $invoice = DB::table('invoices')->where('subscription_id', $subscription)->where('due_date', $date)->first();
    qaCheck($invoice !== null, "invoice not issued for synthetic subscription on $date");
    qaCheck(Invoices::issue() === 0, "duplicate invoice issue on $date");

    if ($badAmount) {
        qaHttpStatus(422, fn () => Invoices::pay($invoice->id, $invoice->amount - 1, $reference.'-BAD', $actor), 'amount mismatch');
        qaCheck(! DB::table('manual_payments')->where('invoice_id', $invoice->id)->exists(), 'amount mismatch wrote a payment');
    }
    Invoices::pay($invoice->id, $invoice->amount, $reference, $actor);
    Invoices::pay($invoice->id, $invoice->amount, $reference, $actor);
    qaCheck(DB::table('manual_payments')->where('invoice_id', $invoice->id)->count() === 1, 'same-reference replay was not idempotent');
    qaHttpStatus(409, fn () => Invoices::pay($invoice->id, $invoice->amount, $reference.'-OTHER', $actor), 'different-reference replay');

    return $invoice;
}

$actualDatabase = DB::connection()->getDatabaseName();
$actualUser = DB::selectOne('select current_user as name')->name;
qaCheck(app()->environment('testing'), 'APP_ENV is not testing');
qaCheck($actualDatabase === $database && $actualUser === 'madnqa', 'refusing unexpected database or role');
qaCheck(config('database.default') === 'pgsql' && config('database.connections.pgsql.host') === '/var/run/postgresql', 'refusing non-socket database connection');
qaCheck(config('mail.default') === 'log', 'mail must use the log driver');

$originalClock = CarbonImmutable::getTestNow();
$originalDueDates = DB::table('subscriptions')->whereNotNull('due_date')->pluck('due_date', 'id')->all();
$trackedTables = ['users', 'subscriptions', 'invoices', 'manual_payments', 'subscription_due_date_audits', 'plans'];
$baselineCounts = [];
foreach ($trackedTables as $table) {
    $baselineCounts[$table] = DB::table($table)->count();
}
DB::beginTransaction();
try {
    $token = bin2hex(random_bytes(6));
    qaInvoiceLockIntegration();
    $existingSubscriptionIds = DB::table('subscriptions')->pluck('id')->all();
    if ($existingSubscriptionIds) {
        DB::table('subscriptions')->whereIn('id', $existingSubscriptionIds)->whereNotNull('due_date')->update(['due_date' => '2099-12-31']);
    }
    $customer = qaUser(false, $token);
    $admin = qaUser(true, $token);
    $subscriber = qaSubscription($customer, '2027-01-31', 'non-leap');

    // A year boundary and February never clamp a paid service period.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-30 12:00:00', 'Asia/Jakarta'));
    $first = qaIssuePay($subscriber, '2027-01-31', 'QA-'.$token.'-A', $admin, true);
    qaCheck(DB::table('subscriptions')->find($subscriber)->due_date === '2027-03-02', 'early renewal lost prepaid days');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-03-02 00:00:00', 'Asia/Jakarta'));
    qaIssuePay($subscriber, '2027-03-02', 'QA-'.$token.'-B', $admin);
    qaCheck(DB::table('subscriptions')->find($subscriber)->due_date === '2027-04-01', 'second period drift');
    $leap = qaSubscription($customer, '2028-01-31', 'leap');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2028-01-31 12:00:00', 'Asia/Jakarta'));
    qaIssuePay($leap, '2028-01-31', 'QA-'.$token.'-C', $admin);
    qaCheck(DB::table('subscriptions')->find($leap)->due_date === '2028-03-01', 'leap day drift');

    $late = qaSubscription($customer, '2027-07-10', 'late');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-07-12 12:00:00', 'Asia/Jakarta'));
    $lateInvoice = qaIssuePay($late, '2027-07-10', 'QA-'.$token.'-L', $admin);
    $lateSubscription = DB::table('subscriptions')->where('id', $late)->first();
    qaCheck($lateSubscription->due_date === '2027-08-11', 'late payment must reset next due date from payment day');
    // Exercise the actual admin route closure with synthetic identities only.
    $plan = DB::table('plans')->insertGetId([
        'name' => 'QA synthetic '.$token,
        'speed' => 12345,
        'price' => 123456,
        'profile' => 'qa-synthetic-'.$token,
        'active' => true,
        'created_at' => now(),
    ]);
    $subscribed = qaRouteAction('subscribe', [
        'user_id' => $customer,
        'location' => 'QA subscribe '.$token,
        'plan_id' => $plan,
        'due_date' => '2027-10-31',
    ], (object) ['id' => $admin, 'is_admin' => true]);
    $subscribedId = (int) $subscribed['subscription'];
    $subscribedRow = DB::table('subscriptions')->where('id', $subscribedId)->first();
    qaCheck($subscribedRow->due_date === '2027-10-31' && (int) $subscribedRow->due_day_anchor === 31, 'subscribe did not set due-day anchor');
    $noDue = qaRouteAction('subscribe', [
        'user_id' => $customer,
        'location' => 'QA subscribe no date '.$token,
        'plan_id' => $plan,
    ], (object) ['id' => $admin, 'is_admin' => true]);
    $noDueRow = DB::table('subscriptions')->where('id', (int) $noDue['subscription'])->first();
    qaCheck($noDueRow->due_date === '2027-08-11', 'activation must default to 30 days');

    $override = qaSubscription($customer, '2027-09-01', 'override');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-06-15 12:34:56', 'Asia/Jakarta'));
    qaRouteAction('due-date', ['id' => $override, 'due_date' => '2027-09-30'], (object) ['id' => $admin, 'is_admin' => true]);
    $overridden = DB::table('subscriptions')->where('id', $override)->first();
    $audit = DB::table('subscription_due_date_audits')->where('subscription_id', $override)->first();
    qaCheck($overridden->due_date === '2027-09-30' && (int) $overridden->due_day_anchor === 30, 'admin override did not change due date and anchor');
    try {
        DB::transaction(static fn () => DB::table('subscriptions')->where('id', $override)->update(['due_day_anchor' => 32]));
        throw new RuntimeException('anchor check accepted day 32');
    } catch (QueryException) {
        qaCheck((int) DB::table('subscriptions')->where('id', $override)->value('due_day_anchor') === 30, 'invalid anchor changed subscription state');
    }
    qaCheck($audit && $audit->old_due_date === '2027-09-01' && $audit->new_due_date === '2027-09-30' && (int) $audit->admin_id === $admin, 'admin override audit lacks old/new/admin');
    qaCheck(CarbonImmutable::parse($audit->changed_at)->equalTo(CarbonImmutable::parse('2027-06-15 12:34:56', 'Asia/Jakarta')), 'admin override audit time is wrong');
    qaHttpStatus(422, fn () => qaRouteAction('due-date', ['id' => $override], (object) ['id' => $admin, 'is_admin' => true]), 'missing due date');
    qaHttpStatus(422, fn () => qaRouteAction('due-date', ['id' => $override, 'due_date' => '2027-9-30'], (object) ['id' => $admin, 'is_admin' => true]), 'invalid date format');
    qaHttpStatus(403, fn () => qaRouteAction('due-date', ['id' => $override, 'due_date' => '2027-10-30'], (object) ['id' => $customer, 'is_admin' => false]), 'non-admin override');

    qaHttpStatus(409, fn () => qaRouteAction('due-date', ['id' => $late, 'due_date' => '2027-07-10'], (object) ['id' => $admin, 'is_admin' => true]), 'already invoiced date');
    $open = qaSubscription($customer, '2028-05-03', 'open-invoice');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2028-05-03 12:00:00', 'Asia/Jakarta'));
    Invoices::issue();
    qaHttpStatus(409, fn () => qaRouteAction('due-date', ['id' => $open, 'due_date' => '2028-05-22'], (object) ['id' => $admin, 'is_admin' => true]), 'open invoice override');

    foreach ($originalDueDates as $existingId => $originalDueDate) {
        $actualAnchor = (int) DB::table('subscriptions')->where('id', $existingId)->value('due_day_anchor');
        qaCheck($actualAnchor === (int) CarbonImmutable::parse($originalDueDate, 'Asia/Jakarta')->day, 'migration did not initialize existing due dates to their anchor');
    }
    $anchorConstraint = DB::table('pg_constraint')->where('conname', 'subscriptions_due_day_anchor_check')->count();
    qaCheck($anchorConstraint === 1, 'due-day anchor range constraint is missing');
    qaCheck(DB::table('manual_payments')->where('invoice_id', $first->id)->count() === 1, 'first payment fixture missing');
    // Combined settlement: two services, overpayment, replay and credit consumption.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-12-25 00:00:00', 'Asia/Jakarta'));
    $one=qaSubscription($customer,'2028-01-01','bundle-a');
    $two=qaSubscription($customer,'2028-01-01','bundle-b');
    $three=qaSubscription($customer,'2028-01-02','credit');
    Invoices::issue();
    $ids=DB::table('invoices')->whereIn('subscription_id',[$one,$two])->orderBy('id')->pluck('id')->all();
    qaCheck(count($ids)===2 && !DB::table('invoices')->where('subscription_id',$three)->exists(),'H-7 boundary');
    $settle=static function(array $ids,int $cash,int $credit,string $reference) use($admin){
        $r=Request::create('/billing/settle','POST',compact('ids','credit','reference')+['amount'=>$cash,'method'=>'cash']);
        $r->setUserResolver(fn()=>(object)['id'=>$admin,'is_admin'=>true]);
        return (app('router')->getRoutes()->match($r)->getAction('uses'))($r);
    };
    $receipt=$settle($ids,247912,0,'MULTI-'.$token);
    qaCheck($receipt===$settle($ids,247912,0,'MULTI-'.$token),'multi replay');
    qaCheck(DB::table('subscriptions')->whereIn('id',[$one,$two])->where('due_date','2028-01-31')->count()===2,'renewal mismatch');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-12-26 00:00:00','Asia/Jakarta'));
    Invoices::issue();
    $last=[DB::table('invoices')->where('subscription_id',$three)->value('id')];
    qaHttpStatus(422,fn()=>$settle($last,122455,1001,'OVER-'.$token),'insufficient credit');
    $settle($last,122456,1000,'CREDIT-'.$token);
    qaCheck((int) DB::table('settlements')->where('user_id',$customer)->sum('delta')===0,'deposit mismatch');
    echo "PASS H-7, combined settlement, deposit and replay\n";
    echo 'PASS synthetic invoices, duplicate/replay, 30-day periods, late reset, subscribe anchor, admin override/audit/denials; ROLLBACK'.PHP_EOL;
} finally {
    DB::rollBack();
    CarbonImmutable::setTestNow($originalClock);
}
foreach ($trackedTables as $table) {
    qaCheck(DB::table($table)->count() === $baselineCounts[$table], "$table fixture rows escaped rollback");
}
echo 'Verified rollback row counts: '.json_encode($baselineCounts, JSON_THROW_ON_ERROR).PHP_EOL;
