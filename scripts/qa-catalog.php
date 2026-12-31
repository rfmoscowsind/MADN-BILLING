<?php

use App\WanLookup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

chdir(dirname(__DIR__));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$database = 'madn_m0_1_qa_restore_m0a_20261231T051448Z_189558';
if (!app()->environment('testing') || DB::connection()->getDatabaseName() !== $database) {
    fwrite(STDERR, "Refusing: requires testing environment and exact scratch database.\n");
    exit(2);
}

function catalogCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

DB::beginTransaction();
try {
    $admin = DB::table('users')->insertGetId([
        'name' => 'Catalog QA Admin',
        'phone' => '0800'.random_int(10000000, 99999999),
        'password' => bcrypt(bin2hex(random_bytes(16))),
        'is_admin' => true,
    ]);
    $customer = DB::table('users')->insertGetId([
        'name' => 'Catalog QA Customer',
        'phone' => '0800'.random_int(10000000, 99999999),
        'password' => bcrypt(bin2hex(random_bytes(16))),
        'is_admin' => false,
    ]);
    $plan = DB::table('plans')->insertGetId([
        'name' => 'Catalog QA Plan', 'speed' => 300, 'upload_speed' => 50,
        'price' => 125000, 'profile' => 'qa-profile', 'active' => true,
    ]);
    $inactivePlan = DB::table('plans')->insertGetId([
        'name' => 'Catalog QA Inactive', 'speed' => 100, 'upload_speed' => null,
        'price' => 90000, 'profile' => 'qa-profile', 'active' => false,
    ]);

    $subscribe = function (array $input) use ($admin) {
        $request = Request::create('/admin/customers/subscribe', 'POST', $input);
        $request->setUserResolver(fn () => (object) ['id' => $admin, 'is_admin' => true]);
        $route = app('router')->getRoutes()->match($request);

        return ($route->getAction('uses'))($request, 'subscribe', app(WanLookup::class));
    };

    $planRouter = new class extends \App\BillingNetwork
    {
        public function profiles(): array
        {
            return ['qa-profile'];
        }
    };
    app()->instance(\App\BillingNetwork::class, $planRouter);
    $savePlan = function (array $input) use ($admin) {
        $request = Request::create('/admin/operations/save', 'POST', $input);
        $request->setUserResolver(fn () => (object) ['id' => $admin, 'is_admin' => true]);
        $route = app('router')->getRoutes()->match($request);

        return ($route->getAction('uses'))($request, 'save', app(\App\BillingNetwork::class));
    };

    $uploadPlanIds = [];
    foreach ([null, 1, 100000] as $uploadSpeed) {
        $name = 'Catalog QA Upload '.($uploadSpeed ?? 'null');
        $savePlan([
            'name' => $name, 'speed' => 300, 'upload_speed' => $uploadSpeed,
            'price' => 125000, 'profile' => 'qa-profile',
        ]);
        $savedPlan = DB::table('plans')->where('name', $name)->first();
        catalogCheck($savedPlan !== null, 'Plan with allowed upload speed was not saved.');
        catalogCheck($uploadSpeed === null
            ? $savedPlan->upload_speed === null
            : (int) $savedPlan->upload_speed === $uploadSpeed, 'Allowed upload speed was not saved.');
        $uploadPlanIds[$uploadSpeed ?? 'null'] = (int) $savedPlan->id;
    }

    foreach ([0, 100001] as $uploadSpeed) {
        try {
            $savePlan([
                'name' => 'Catalog QA Invalid Upload '.$uploadSpeed, 'speed' => 300,
                'upload_speed' => $uploadSpeed, 'price' => 125000, 'profile' => 'qa-profile',
            ]);
            throw new RuntimeException('Invalid upload speed was accepted.');
        } catch (ValidationException $exception) {
            catalogCheck(isset($exception->errors()['upload_speed']), 'Wrong invalid-upload validation error.');
        }
    }

    $savePlan([
        'id' => $uploadPlanIds[100000], 'name' => 'Catalog QA Upload 100000',
        'speed' => 300, 'price' => 130000, 'profile' => 'qa-profile',
    ]);
    catalogCheck((int) DB::table('plans')->where('id', $uploadPlanIds[100000])->value('upload_speed') === 100000,
        'Omitted upload speed did not preserve the existing value.');

    echo "PASS upload speed null/1/100000, invalid bounds, omitted-update preservation\n";

    $nullResponse = $subscribe([
        'user_id' => $customer, 'location' => 'QA-null', 'plan_id' => $plan,
        'access_medium' => null,
    ]);
    $nullId = $nullResponse['subscription'];
    $validResponse = $subscribe([
        'user_id' => $customer, 'location' => 'QA-valid', 'plan_id' => $plan,
        'access_medium' => 'gpon',
    ]);
    $validId = $validResponse['subscription'];
    $mediaIds = ['gpon' => $validId];
    foreach (['ethernet', 'wireless', 'other'] as $medium) {
        $response = $subscribe([
            'user_id' => $customer, 'location' => 'QA-'.$medium, 'plan_id' => $plan,
            'access_medium' => $medium,
        ]);
        $mediaIds[$medium] = $response['subscription'];
    }

    try {
        $subscribe([
            'user_id' => $customer, 'location' => 'QA-invalid', 'plan_id' => $plan,
            'access_medium' => 'satellite',
        ]);
        throw new RuntimeException('Invalid access medium was accepted.');
    } catch (ValidationException $exception) {
        catalogCheck(isset($exception->errors()['access_medium']), 'Wrong invalid-medium validation error.');
    }

    $inactiveResponse = $subscribe([
        'user_id' => $customer, 'location' => 'QA-inactive', 'plan_id' => $inactivePlan,
        'access_medium' => 'ethernet',
    ]);
    catalogCheck($inactiveResponse instanceof Symfony\Component\HttpFoundation\Response
        && $inactiveResponse->getStatusCode() === 422, 'Inactive plan was not rejected.');

    $subscriptionIds = array_merge([$nullId], array_values($mediaIds));
    $before = DB::table('subscriptions')->whereIn('id', $subscriptionIds)->orderBy('id')->get();
    catalogCheck($before->count() === count($subscriptionIds), 'Rejected request created a subscription.');
    $mediumRows = $before->keyBy('id');
    catalogCheck($mediumRows->get($nullId)->access_medium === null, 'Null access medium was not saved.');
    foreach ($mediaIds as $medium => $id) {
        catalogCheck($mediumRows->get($id)->access_medium === $medium, 'Access-medium value was not saved: '.$medium);
    }
    foreach ($before as $snapshot) {
        catalogCheck((int) $snapshot->upload_speed === 50, 'Plan upload speed was not snapshotted.');
    }

    DB::table('plans')->where('id', $plan)->update([
        'price' => 250000, 'speed' => 600, 'upload_speed' => 100,
    ]);
    $after = DB::table('subscriptions')->whereIn('id', $subscriptionIds)->orderBy('id')->get();
    catalogCheck($after->count() === count($subscriptionIds), 'Subscription count changed after plan edit.');
    foreach ($after as $snapshot) {
        catalogCheck((int) $snapshot->price === 125000, 'Plan price edit rewrote subscription snapshot.');
        catalogCheck((int) $snapshot->speed === 300, 'Plan download-speed edit rewrote subscription snapshot.');
        catalogCheck((int) $snapshot->upload_speed === 50, 'Plan upload-speed edit rewrote subscription snapshot.');
    }

    echo "PASS all access media, invalid medium, inactive rejection, immutable snapshots\n";
} finally {
    DB::rollBack();
    echo "rolled back\n";
}
