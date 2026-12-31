<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

chdir(dirname(__DIR__));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$database = 'madn_m0_1_qa_restore_m0a_20261231T051448Z_189558';
if (!app()->environment('testing') || DB::connection()->getDatabaseName() !== $database
    || DB::connection()->getConfig('host') !== '/var/run/postgresql') {
    fwrite(STDERR, "Refusing: requires testing environment and exact scratch database.\n");
    exit(2);
}

function gisCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

DB::beginTransaction();
try {
    $tag = bin2hex(random_bytes(4));
    $admin = DB::table('users')->insertGetId([
        'name' => 'GIS QA Admin', 'phone' => '0800'.random_int(10000000, 99999999),
        'password' => bcrypt(bin2hex(random_bytes(16))), 'is_admin' => true,
    ]);
    $customer = DB::table('users')->insertGetId([
        'name' => 'GIS QA Customer', 'phone' => '0800'.random_int(10000000, 99999999),
        'password' => bcrypt(bin2hex(random_bytes(16))), 'is_admin' => false,
    ]);
    $subscription = DB::table('subscriptions')->insertGetId([
        'user_id' => $customer, 'location' => 'GIS QA '.$tag, 'plan' => 'GIS QA', 'price' => 125000,
    ]);

    $call = function (string $action, array $data = [], bool $isAdmin = true, ?int $userId = null) use ($admin) {
        $request = Request::create('/workspace/'.$action, 'POST', $data);
        $request->setUserResolver(fn () => (object) [
            'id' => $userId ?? $admin, 'is_admin' => $isAdmin,
        ]);
        $route = app('router')->getRoutes()->match($request);

        return ($route->getAction('uses'))($request, $action);
    };
    $create = function (array $data) use ($call): int {
        $result = $call('point', $data);
        gisCheck(isset($result['id']), 'Point handler did not return an id.');

        return (int) $result['id'];
    };
    $rejectHttp = function (callable $operation, int $status, string $label): void {
        try {
            $operation();
        } catch (HttpException $exception) {
            gisCheck($exception->getStatusCode() === $status,
                $label.' returned HTTP '.$exception->getStatusCode().', expected '.$status.'.');

            return;
        }
        throw new RuntimeException($label.' was accepted.');
    };
    $rejectValidation = function (callable $operation, string $field, string $label): void {
        try {
            $operation();
        } catch (ValidationException $exception) {
            gisCheck(isset($exception->errors()[$field]), $label.' returned the wrong validation error.');

            return;
        }
        throw new RuntimeException($label.' was accepted.');
    };

    DB::table('gis_settings')->where('id', 1)->delete();
    $initial = $call('points');
    gisCheck(isset($initial['rows'], $initial['services']) && array_key_exists('home', $initial),
        'Admin points response must contain rows, services, and top-level home.');
    gisCheck($initial['home'] === null, 'Cleared top-level home did not return null.');
    foreach (['points', 'point', 'home'] as $action) {
        $rejectHttp(fn () => $call($action, [], false, $customer), 403, 'Customer '.$action.' access');
    }

    $name = fn (string $label): string => 'GIS QA '.$tag.' '.$label;
    $olt = $create([
        'kind' => 'OLT', 'name' => $name('OLT'), 'lat' => -6.2, 'lng' => 110.3,
        'capacity' => 50,
    ]);
    $odc = $create([
        'kind' => 'ODC', 'name' => $name('ODC'), 'lat' => -6.21, 'lng' => 110.31,
        'parent_id' => $olt, 'parent_port' => 1, 'capacity' => 10, 'splitter_ratio' => null,
    ]);
    $bends = [[-6.25, 110.25], [-6.3, 110.31]];
    $odp = $create([
        'kind' => 'ODP', 'name' => $name('ODP root'), 'lat' => -6.22, 'lng' => 110.32,
        'parent_id' => $odc, 'parent_port' => 1, 'capacity' => 2,
        'splitter_ratio' => 8, 'bends' => $bends,
    ]);
    $childOdp = $create([
        'kind' => 'ODP', 'name' => $name('ODP child'), 'lat' => -6.23, 'lng' => 110.33,
        'parent_id' => $odp, 'parent_port' => null, 'capacity' => null, 'splitter_ratio' => 4,
    ]);
    $pelanggan = $create([
        'kind' => 'Pelanggan', 'name' => $name('Pelanggan'), 'lat' => -6.24, 'lng' => 110.34,
        'parent_id' => $childOdp, 'subscription_id' => $subscription,
    ]);
    $odcSibling = $create([
        'kind' => 'ODP', 'name' => $name('ODP sibling'), 'lat' => -6.26, 'lng' => 110.35,
        'parent_id' => $odc, 'parent_port' => 2, 'splitter_ratio' => 4,
    ]);
    $legacyOdp = $create([
        'kind' => 'ODP', 'name' => $name('legacy direct ODP'), 'lat' => -6.27, 'lng' => 110.36,
        'parent_id' => $olt, 'parent_port' => 2, 'splitter_ratio' => 4,
    ]);

    $rows = DB::table('gis_points')->whereIn('id', [$olt, $odc, $odp, $childOdp, $pelanggan, $odcSibling, $legacyOdp])->get()->keyBy('id');
    gisCheck($rows->count() === 7, 'GIS cascade or direct OLT-to-ODP point was not saved.');
    gisCheck((int) $rows[$odc]->parent_id === $olt && (int) $rows[$odp]->parent_id === $odc
        && (int) $rows[$childOdp]->parent_id === $odp && (int) $rows[$pelanggan]->parent_id === $childOdp,
        'OLT→ODC→ODP→ODP→Pelanggan parent chain differs.');
    gisCheck((int) $rows[$legacyOdp]->parent_id === $olt, 'Legacy direct OLT→ODP link was not saved.');
    gisCheck((int) $rows[$olt]->capacity === 50 && (int) $rows[$odc]->capacity === 10
        && (int) $rows[$odc]->parent_port === 1 && $rows[$odc]->splitter_ratio === null
        && (int) $rows[$odp]->splitter_ratio === 8 && $rows[$childOdp]->parent_port === null
        && $rows[$childOdp]->capacity === null,
        'Nullable integer GIS fields did not round-trip.');

    $storedBends = json_decode((string) $rows[$odp]->route_json, true);
    gisCheck($storedBends === [[-6.25, 110.25], [-6.3, 110.31]], 'Custom cable bends did not round-trip.');
    $editedBends = [[-6.251, 110.251], [-6.301, 110.311]];
    $call('point', [
        'id' => $odp, 'kind' => 'ODP', 'name' => $name('ODP root'), 'lat' => -6.22, 'lng' => 110.32,
        'parent_id' => $odc, 'parent_port' => 1, 'capacity' => 2, 'splitter_ratio' => 8, 'bends' => $editedBends,
    ]);
    gisCheck(json_decode((string) DB::table('gis_points')->where('id', $odp)->value('route_json'), true) === $editedBends,
        'Custom cable bends were not preserved on point edit.');
    gisCheck((int) DB::table('gis_points')->where('id', $odp)->value('capacity') === 2,
        'Editing cable bends changed the point capacity.');

    $rejectValidation(fn () => $create([
        'kind' => 'OLT', 'name' => $name('bad lat'), 'lat' => 86, 'lng' => 110,
    ]), 'lat', 'Out-of-range latitude');
    $rejectValidation(fn () => $create([
        'kind' => 'OLT', 'name' => $name('bad lng'), 'lat' => -6, 'lng' => 181,
    ]), 'lng', 'Out-of-range longitude');
    $rejectValidation(fn () => $create([
        'kind' => 'ODP', 'name' => $name('bad bend coordinate'), 'lat' => -6, 'lng' => 110,
        'parent_id' => $olt, 'bends' => [[86, 110]],
    ]), 'bends.0.0', 'Out-of-range bend coordinate');
    $rejectValidation(fn () => $create([
        'kind' => 'ODP', 'name' => $name('bad bend shape'), 'lat' => -6, 'lng' => 110,
        'parent_id' => $olt, 'bends' => [[-6, 110, 111]],
    ]), 'bends.0', 'Malformed bend pair');
    foreach (['capacity', 'parent_port', 'splitter_ratio'] as $field) {
        foreach ([1.5, 2147483648] as $invalidValue) {
            $rejectValidation(fn () => $create([
                'kind' => 'ODP', 'name' => $name('bad '.$field), 'lat' => -6, 'lng' => 110,
                'parent_id' => $olt, $field => $invalidValue,
            ]), $field, 'Invalid integer range for '.$field);
        }
    }
    $rejectValidation(fn () => $create([
        'kind' => 'ODP', 'name' => $name('missing parent'), 'lat' => -6, 'lng' => 110,
        'parent_id' => PHP_INT_MAX,
    ]), 'parent_id', 'Unknown parent id');
    $rejectHttp(fn () => $create([
        'kind' => 'Pelanggan', 'name' => $name('wrong parent'), 'lat' => -6, 'lng' => 110,
        'parent_id' => $olt, 'subscription_id' => $subscription,
    ]), 422, 'Pelanggan with non-ODP parent');

    $numberedOverflowParent = $create([
        'kind' => 'ODP', 'name' => $name('numbered overflow parent'), 'lat' => -6.28, 'lng' => 110.37,
        'parent_id' => $odc, 'parent_port' => 3, 'capacity' => 1,
    ]);
    $create([
        'kind' => 'ODP', 'name' => $name('numbered first child'), 'lat' => -6.29, 'lng' => 110.38,
        'parent_id' => $numberedOverflowParent, 'parent_port' => null,
    ]);
    $rejectHttp(fn () => $create([
        'kind' => 'ODP', 'name' => $name('numbered overflow'), 'lat' => -6.3, 'lng' => 110.39,
        'parent_id' => $numberedOverflowParent, 'parent_port' => 1,
    ]), 422, 'Numbered link exceeds capacity after an unnumbered child');
    $unnumberedOverflowParent = $create([
        'kind' => 'ODP', 'name' => $name('unnumbered overflow parent'), 'lat' => -6.31, 'lng' => 110.4,
        'parent_id' => $odc, 'parent_port' => 4, 'capacity' => 1,
    ]);
    $create([
        'kind' => 'ODP', 'name' => $name('unnumbered first child'), 'lat' => -6.32, 'lng' => 110.41,
        'parent_id' => $unnumberedOverflowParent, 'parent_port' => null,
    ]);
    $rejectHttp(fn () => $create([
        'kind' => 'ODP', 'name' => $name('unnumbered overflow'), 'lat' => -6.33, 'lng' => 110.42,
        'parent_id' => $unnumberedOverflowParent, 'parent_port' => null,
    ]), 422, 'Capacity overflow with unnumbered link');
    $rejectHttp(fn () => $create([
        'kind' => 'ODP', 'name' => $name('duplicate port'), 'lat' => -6.34, 'lng' => 110.43,
        'parent_id' => $odc, 'parent_port' => 1,
    ]), 409, 'Duplicate parent port');

    $rejectHttp(fn () => $call('point', [
        'id' => $odp, 'kind' => 'ODP', 'name' => $name('ODP root'), 'lat' => -6.22, 'lng' => 110.32,
        'parent_id' => $childOdp, 'capacity' => 2, 'parent_port' => 1,
    ]), 422, 'Cycle attempt through descendant reparenting');
    gisCheck((int) DB::table('gis_points')->where('id', $odp)->value('parent_id') === $odc,
        'Rejected cycle attempt changed the ODP parent.');

    $pointIds = [$olt, $odc, $odp, $childOdp, $pelanggan, $odcSibling, $legacyOdp];
    $parents = DB::table('gis_points')->whereIn('id', $pointIds)->pluck('parent_id', 'id');
    foreach ($parents as $id => $parentId) {
        $seen = [];
        while ($parentId !== null && in_array((int) $parentId, $pointIds, true)) {
            gisCheck(!isset($seen[$parentId]) && (int) $parentId !== (int) $id, 'Stored GIS parent graph contains a cycle.');
            $seen[$parentId] = true;
            $parentId = $parents[$parentId] ?? null;
        }
    }
    $rejectValidation(fn () => $call('home', ['lat' => 86, 'lng' => 107.6098, 'zoom' => 13]),
        'lat', 'Out-of-range home latitude');
    $home = ['lat' => -6.9147, 'lng' => 107.6098, 'zoom' => 13];
    $call('home', $home);
    $savedHome = (array) $call('points')['home'];
    gisCheck((float) $savedHome['lat'] === $home['lat'] && (float) $savedHome['lng'] === $home['lng']
        && (int) $savedHome['zoom'] === $home['zoom'], 'Saved home did not round-trip at the top level.');

    echo "PASS admin/customer workspace access and nullable home save/read\n";
    echo "PASS OLT→ODC→ODP→ODP→Pelanggan plus legacy OLT→ODP and GIS field/bends round-trip\n";
    echo "PASS invalid coordinates/bends/integers/parents, cycles, and unnumbered capacity overflow\n";

    $rejectHttp(fn () => $create([
        'kind' => 'ODP', 'name' => $name('duplicate port'), 'lat' => -6, 'lng' => 110,
        'parent_id' => $odc, 'parent_port' => 1,
    ]), 409, 'Duplicate parent port');
    echo "PASS duplicate parent port\n";
} finally {
    DB::rollBack();
    echo "rolled back\n";
}
