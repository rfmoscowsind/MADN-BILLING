<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ObservedBindingFreshnessTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2027-01-15T03:00:00Z'));
    }

    public function test_binding_retains_oldest_source_time_and_reverification_does_not_refresh_cache(): void
    {
        [$base, $input] = $this->fixture();
        $source = now()->subSeconds(120)->toIso8601String();
        $this->fakeObservations($source);
        $path = "$base/network/bindings";
        $this->postJson("$path/discover", $input)->assertOk()->assertJsonCount(4, 'data')
            ->assertJsonMissingPath('data.observed_at');
        $first = $this->postJson($path, $input)->assertCreated()->json('data');
        $this->assertTrue(CarbonImmutable::parse($first['observed_at'])->equalTo(CarbonImmutable::parse($source)));
        $createdAt = $first['created_at'];
        $this->travel(2)->minutes();
        $again = $this->postJson($path, $input)->assertCreated()->json('data');
        $this->assertSame($first['id'], $again['id']);
        $this->assertSame($first['observed_at'], $again['observed_at']);
        $this->assertSame($createdAt, $again['created_at'], 'Reverification must not move NOC ownership start.');
        $this->assertNotSame($first['updated_at'], $again['updated_at']);
        $this->assertDatabaseHas('audit_events', ['event' => 'migration.identity_reverified', 'subject_id' => $first['id']]);
        $this->assertDatabaseCount('network_intents', 0);
        $this->assertDatabaseCount('provisioning_outbox', 0);
        $this->assertDatabaseCount('invoices', 0);
        $this->travelBack();
    }

    public static function bindingStates(): array
    {
        return [['new'], ['existing']];
    }

    #[DataProvider('bindingStates')]
    public function test_evidence_expiring_while_waiting_for_organization_lock_cannot_be_saved(string $state): void
    {
        [$base, $input] = $this->fixture();
        $this->fakeObservations(now()->subSeconds(899)->toIso8601String());
        $path = "$base/network/bindings";
        if ($state === 'existing') {
            $this->postJson($path, $input)->assertCreated();
        }
        $before = DB::table('observed_network_bindings')->orderBy('id')->get()->toJson();
        $audit = DB::table('audit_events')->count();
        $wait = true;
        DB::listen(function (QueryExecuted $query) use (&$wait): void {
            // Advance the clock exactly when the blocking organization lock
            // returns; evidence was still fresh before transaction admission.
            if ($wait && str_contains($query->sql, '"organizations"') && str_contains($query->sql, 'for update')) {
                $wait = false;
                $this->travel(2)->seconds();
            }
        });

        $this->postJson($path, $input)->assertConflict();
        $this->assertFalse($wait, 'The lock admission boundary must be exercised.');
        $this->assertSame($before, DB::table('observed_network_bindings')->orderBy('id')->get()->toJson());
        $this->assertSame($audit, DB::table('audit_events')->count());
        $this->assertDatabaseCount('network_intents', 0);
        $this->assertDatabaseCount('invoices', 0);
        $this->travelBack();
    }

    private function fakeObservations(string $oldest): void
    {
        $newer = now()->subSeconds(20)->toIso8601String();
        Http::fake(function ($request) use ($oldest, $newer) {
            $this->assertSame('GET', $request->method());
            if (str_starts_with($request->url(), 'https://acs.qa.test/devices')) {
                return Http::response([['_id' => 'synthetic-binding-device', '_lastInform' => $newer, 'Device' => [
                    'Serial' => ['_value' => 'QA-BINDING-SERIAL', '_timestamp' => $newer],
                    'Username' => ['_value' => 'qa-binding-user', '_timestamp' => $oldest],
                    'IP' => ['_value' => '192.0.2.22', '_timestamp' => $newer],
                ]]]);
            }
            $this->assertStringStartsWith('https://nas.qa.test/rest/ppp/active', $request->url());

            return Http::response([['name' => 'qa-binding-user', 'address' => '192.0.2.22', 'service' => 'pppoe']]);
        });
    }

    private function fixture(): array
    {
        $user = User::create(['name' => 'Synthetic binding owner', 'phone' => '+6286200000952', 'password' => Hash::make('synthetic-long-password')]);
        $user->forceFill(['phone_verified_at' => now()])->save();
        $org = DB::table('organizations')->insertGetId(['name' => 'Synthetic binding organization', 'slug' => 'binding-'.Str::uuid()]);
        DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $user->id, 'is_owner' => true]);
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'mfa_authenticated' => false]);
        $base = "/api/v1/organizations/$org";
        $customer = $this->postJson("$base/customers", ['name' => 'Synthetic binding', 'segment' => 'residential', 'phone' => null, 'email' => null])->assertCreated()->json('data.id');
        $location = $this->postJson("$base/customers/$customer/locations", ['label' => 'Synthetic site', 'address' => 'Synthetic address'])->assertCreated()->json('data.id');
        $product = $this->postJson("$base/products", [
            'code' => 'binding-qa', 'name' => 'Synthetic internet', 'billing_mode' => 'prepaid', 'access_type' => 'pppoe',
            'monthly_price_idr' => 150000, 'download_kbps' => 10000, 'upload_kbps' => 5000,
            'installation_fee_idr' => 0, 'installation_timing' => 'free', 'available' => true,
        ])->assertCreated()->json('data.id');
        $sub = $this->postJson("$base/customers/$customer/locations/$location/subscriptions", [
            'request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 1,
        ])->assertCreated()->json('data.id');
        $domain = $this->postJson("$base/network/domains", ['name' => 'Synthetic binding domain'])->assertCreated()->json('data.id');
        $nas = $this->postJson("$base/network/nas", ['name' => 'Synthetic binding NAS', 'domain_id' => $domain, 'auth_authority' => 'local'])->assertCreated()->json('data.id');
        config(['network.enabled' => false, 'network.discovery_enabled' => true, 'network.organization_id' => $org,
            'network.targets' => [$nas => ['url' => 'https://nas.qa.test', 'username' => 'qa', 'password' => 'synthetic']],
            'network.acs' => ['url' => 'https://acs.qa.test', 'paths' => ['serial' => 'Device.Serial', 'username' => 'Device.Username', 'ip_address' => 'Device.IP']],
        ]);

        return [$base, [
            'nas_id' => $nas, 'kind' => 'serial', 'value' => 'QA-BINDING-SERIAL', 'subscription_id' => $sub,
            'note' => 'Synthetic ownership evidence', 'confirmed' => true,
            'expected_serial' => 'QA-BINDING-SERIAL', 'expected_username' => 'qa-binding-user', 'expected_ip' => '192.0.2.22',
        ]];
    }
}
