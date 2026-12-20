<?php

namespace Tests\Feature;

use App\Domain\Network\RadiusProjection;
use App\Domain\Network\RouterOs;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class ProvisioningDriftRegressionTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = ['pgsql', 'aaa'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        $this->assertSame('madn_aaa_test', DB::connection('aaa')->getDatabaseName());
        Http::preventStrayRequests();
        DB::connection('aaa')->table('radgroupreply')->insert([
            ['groupname' => 'qa-drift-normal', 'attribute' => 'Mikrotik-Rate-Limit', 'op' => ':=', 'value' => '5M/10M'],
            ['groupname' => 'qa-drift-restricted', 'attribute' => 'Mikrotik-Rate-Limit', 'op' => ':=', 'value' => '64k/64k'],
        ]);
    }

    public static function radiusDrifts(): array
    {
        return [['password'], ['missing_reply'], ['extra_check'], ['group']];
    }

    #[DataProvider('radiusDrifts')]
    public function test_owned_radius_drift_preserves_source_rows_and_nonzero_ledger(string $drift): void
    {
        $intent = $this->paidIntent();
        $adapter = new RadiusProjection;
        $adapter->apply($intent, 'synthetic-drift-secret', 'qa-drift-normal', true);
        $aaa = DB::connection('aaa');
        match ($drift) {
            'password' => $aaa->table('radcheck')->where('username', $intent->pppoe_username)->where('attribute', 'Cleartext-Password')->update(['value' => 'changed-outside-projection']),
            'missing_reply' => $aaa->table('radreply')->where('username', $intent->pppoe_username)->delete(),
            'extra_check' => $aaa->table('radcheck')->insert(['username' => $intent->pppoe_username, 'attribute' => 'Calling-Station-Id', 'op' => ':=', 'value' => 'synthetic-foreign-value']),
            'group' => $aaa->table('radusergroup')->where('username', $intent->pppoe_username)->update(['groupname' => 'qa-drift-restricted']),
        };
        $beforeAAA = $this->aaaSnapshot();
        $beforeCore = $this->coreSnapshot($intent->organization_id);
        $this->assertSame(100000, (int) DB::table('invoices')->where('organization_id', $intent->organization_id)->sum('amount_idr'));
        $this->assertSame(100000, (int) DB::table('payments')->where('organization_id', $intent->organization_id)->sum('amount_idr'));
        $this->assertSame(100000, (int) DB::table('payment_allocations')->where('organization_id', $intent->organization_id)->sum('amount_idr'));

        try {
            $adapter->apply($intent, 'synthetic-drift-secret', 'qa-drift-normal', true);
            $this->fail('Owned drift was overwritten.');
        } catch (RuntimeException $e) {
            $this->assertSame('radius_projection_drift', $e->getMessage());
        }

        $this->assertSame($beforeAAA, $this->aaaSnapshot());
        $this->assertSame($beforeCore, $this->coreSnapshot($intent->organization_id));
        Http::assertNothingSent();
    }

    public function test_radius_exact_retry_is_read_only_and_newer_managed_version_can_converge(): void
    {
        $intent = $this->paidIntent();
        $adapter = new RadiusProjection;
        $adapter->apply($intent, 'synthetic-drift-secret', 'qa-drift-normal', true);
        $before = $this->aaaSnapshot();
        $core = $this->coreSnapshot($intent->organization_id);
        $adapter->apply($intent, 'synthetic-drift-secret', 'qa-drift-normal', true);
        $this->assertSame($before, $this->aaaSnapshot(), 'Retry must retain original target row identities.');

        $intent->version++;
        $adapter->apply($intent, 'synthetic-drift-secret', 'qa-drift-restricted', false);
        $this->assertDatabaseHas('madn_managed_identities', ['intent_id' => $intent->id, 'version' => 2], 'aaa');
        $this->assertDatabaseHas('radusergroup', ['username' => $intent->pppoe_username, 'groupname' => 'qa-drift-restricted'], 'aaa');
        $this->assertDatabaseMissing('radcheck', ['username' => $intent->pppoe_username, 'attribute' => 'Auth-Type'], 'aaa');
        $applied = $this->aaaSnapshot();
        $adapter->apply($intent, 'synthetic-drift-secret', 'qa-drift-restricted', false);
        $this->assertSame($applied, $this->aaaSnapshot());
        $this->assertSame($core, $this->coreSnapshot($intent->organization_id));
    }

    public static function missingOwnership(): array
    {
        return [['missing'], ['older']];
    }

    #[DataProvider('missingOwnership')]
    public function test_radius_previously_verified_projection_cannot_be_recreated_or_downgraded(string $state): void
    {
        $intent = $this->paidIntent();
        $adapter = new RadiusProjection;
        $adapter->apply($intent, 'synthetic-drift-secret', 'qa-drift-normal', true);
        $intent->applied_version = $intent->version;
        $aaa = DB::connection('aaa');
        if ($state === 'missing') {
            foreach (['radcheck', 'radreply', 'radusergroup', 'madn_managed_identities'] as $table) {
                $aaa->table($table)->where('username', $intent->pppoe_username)->delete();
            }
        } else {
            $intent->version = $intent->applied_version = 2;
        }
        $beforeAAA = $this->aaaSnapshot();
        $beforeCore = $this->coreSnapshot($intent->organization_id);
        try {
            $adapter->apply($intent, 'synthetic-drift-secret', 'qa-drift-normal', true);
            $this->fail('A previously verified projection was silently recreated.');
        } catch (RuntimeException $e) {
            $this->assertSame('radius_projection_drift', $e->getMessage());
        }
        $this->assertSame($beforeAAA, $this->aaaSnapshot());
        $this->assertSame($beforeCore, $this->coreSnapshot($intent->organization_id));
        $intent->version++;
        $adapter->apply($intent, 'synthetic-drift-secret', 'qa-drift-normal', true);
        $this->assertDatabaseHas('madn_managed_identities', ['intent_id' => $intent->id, 'version' => $intent->version], 'aaa');
        $applied = $this->aaaSnapshot();
        $adapter->apply($intent, 'synthetic-drift-secret', 'qa-drift-normal', true);
        $this->assertSame($applied, $this->aaaSnapshot());
        $this->assertSame($beforeCore, $this->coreSnapshot($intent->organization_id));
    }

    public static function routerDrifts(): array
    {
        return [
            ['password', 'changed'], ['profile', 'foreign-profile'], ['disabled', 'false'],
            ['service', 'any'], ['password', null],
        ];
    }

    #[DataProvider('routerDrifts')]
    public function test_owned_router_same_version_drift_never_writes(string $field, ?string $value): void
    {
        $intent = (object) ['id' => (string) Str::uuid(), 'version' => 1, 'pppoe_username' => 'qa-router-drift', 'ip_address' => '192.0.2.20'];
        $record = null;
        $writes = 0;
        $this->fakeRouter($record, $writes);
        $adapter = new RouterOs(['url' => 'https://nas.qa.test', 'username' => 'qa', 'password' => 'synthetic']);
        $adapter->apply($intent, 'synthetic-router-secret', 'qa-normal', true);
        if ($value === null) {
            unset($record[$field]);
        } else {
            $record[$field] = $value;
        }
        $before = $record;
        try {
            $adapter->apply($intent, 'synthetic-router-secret', 'qa-normal', true);
            $this->fail('Owned RouterOS drift was overwritten.');
        } catch (RuntimeException $e) {
            $this->assertSame('router_projection_drift', $e->getMessage());
        }
        $this->assertSame($before, $record);
        $this->assertSame(1, $writes);
    }

    public function test_router_retry_verifies_prior_write_and_new_version_updates_once(): void
    {
        $intent = (object) ['id' => (string) Str::uuid(), 'version' => 1, 'pppoe_username' => 'qa-router-drift', 'ip_address' => '192.0.2.20'];
        $record = null;
        $writes = 0;
        $this->fakeRouter($record, $writes);
        $adapter = new RouterOs(['url' => 'https://nas.qa.test', 'username' => 'qa', 'password' => 'synthetic']);
        $adapter->apply($intent, 'synthetic-router-secret', 'qa-normal', true);
        $adapter->apply($intent, 'synthetic-router-secret', 'qa-normal', true);
        $this->assertSame(1, $writes);
        $intent->version = 2;
        $adapter->apply($intent, 'synthetic-router-secret', 'qa-normal', false);
        $this->assertSame(2, $writes);
        $this->assertSame('false', $record['disabled']);
        $adapter->apply($intent, 'synthetic-router-secret', 'qa-normal', false);
        $this->assertSame(2, $writes);
    }

    #[DataProvider('missingOwnership')]
    public function test_router_previously_verified_projection_cannot_be_recreated_or_downgraded(string $state): void
    {
        $intent = (object) ['id' => (string) Str::uuid(), 'version' => 1, 'applied_version' => 0, 'pppoe_username' => 'qa-router-drift', 'ip_address' => '192.0.2.20'];
        $record = null;
        $writes = 0;
        $this->fakeRouter($record, $writes);
        $adapter = new RouterOs(['url' => 'https://nas.qa.test', 'username' => 'qa', 'password' => 'synthetic']);
        $adapter->apply($intent, 'synthetic-router-secret', 'qa-normal', true);
        $intent->applied_version = $intent->version;
        if ($state === 'missing') {
            $record = null;
        } else {
            $intent->version = $intent->applied_version = 2;
        }
        $before = $record;
        try {
            $adapter->apply($intent, 'synthetic-router-secret', 'qa-normal', true);
            $this->fail('A previously verified projection was silently recreated.');
        } catch (RuntimeException $e) {
            $this->assertSame('router_projection_drift', $e->getMessage());
        }
        $this->assertSame($before, $record);
        $this->assertSame(1, $writes);
        $intent->version++;
        $adapter->apply($intent, 'synthetic-router-secret', 'qa-normal', true);
        $this->assertSame(2, $writes);
        $this->assertSame('madn:'.$intent->id.':v'.$intent->version, $record['comment']);
        $adapter->apply($intent, 'synthetic-router-secret', 'qa-normal', true);
        $this->assertSame(2, $writes);
    }

    private function fakeRouter(?array &$record, int &$writes): void
    {
        Http::fake(function ($request) use (&$record, &$writes) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($request->method() === 'GET') {
                return Http::response(match ($path) {
                    '/rest/ppp/profile' => [['name' => 'qa-normal']],
                    '/rest/ppp/active' => [],
                    '/rest/ppp/secret' => $record ? [$record] : [],
                    default => throw new RuntimeException('Unexpected synthetic route.'),
                });
            }
            $this->assertContains($request->method(), ['PUT', 'PATCH']);
            $writes++;
            $record = ['.id' => '*A', ...$request->data()];

            return Http::response($record);
        });
    }

    private function aaaSnapshot(): string
    {
        $db = DB::connection('aaa');
        $rows = [];
        foreach (['radcheck', 'radreply'] as $table) {
            $rows[$table] = $db->table($table)->orderBy('id')->get()->all();
        }
        $rows['radusergroup'] = $db->table('radusergroup')->orderBy('username')->orderBy('groupname')->orderBy('priority')->get()->all();
        $rows['madn_managed_identities'] = $db->table('madn_managed_identities')->orderBy('username')->get()->all();

        return json_encode($rows, JSON_THROW_ON_ERROR);
    }

    private function coreSnapshot(int $org): string
    {
        $rows = [];
        foreach (['invoices', 'payments', 'payment_allocations', 'network_intents', 'provisioning_outbox'] as $table) {
            $rows[$table] = DB::table($table)->where('organization_id', $org)->orderBy($table === 'payment_allocations' ? 'invoice_id' : 'id')->get()->all();
        }

        return json_encode($rows, JSON_THROW_ON_ERROR);
    }

    private function paidIntent(): object
    {
        $user = User::create(['name' => 'Synthetic drift owner', 'phone' => '+6286200000951', 'password' => Hash::make('synthetic-long-password')]);
        $user->forceFill(['phone_verified_at' => now()])->save();
        $org = DB::table('organizations')->insertGetId(['name' => 'Synthetic drift organization', 'slug' => 'drift-'.Str::uuid()]);
        DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $user->id, 'is_owner' => true]);
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'mfa_authenticated' => false]);
        $base = "/api/v1/organizations/$org";
        $customer = $this->postJson("$base/customers", ['name' => 'Synthetic drift', 'segment' => 'residential', 'phone' => null, 'email' => null])->assertCreated()->json('data.id');
        $location = $this->postJson("$base/customers/$customer/locations", ['label' => 'Synthetic site', 'address' => 'Synthetic address'])->assertCreated()->json('data.id');
        $product = $this->postJson("$base/products", [
            'code' => 'drift-qa', 'name' => 'Synthetic internet', 'billing_mode' => 'prepaid', 'access_type' => 'pppoe',
            'monthly_price_idr' => 150000, 'download_kbps' => 10000, 'upload_kbps' => 5000,
            'installation_fee_idr' => 100000, 'installation_timing' => 'before_install', 'available' => true,
        ])->assertCreated()->json('data.id');
        $sub = $this->postJson("$base/customers/$customer/locations/$location/subscriptions", [
            'request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 1,
        ])->assertCreated()->json('data.id');
        $order = $this->postJson("$base/subscriptions/$sub/installation-order", [
            'installation_fee_idr' => 100000, 'installation_timing' => 'before_install',
        ])->assertCreated()->json('data.id');
        $this->postJson("$base/installation-orders/$order/approve", ['expected_version' => 1])->assertOk();
        $invoice = $this->postJson("$base/installation-orders/$order/invoice", ['due_on' => now('Asia/Jakarta')->addDays(3)->toDateString()])->assertCreated()->json('data.id');
        $this->postJson("$base/payments/verify", [
            'request_id' => (string) Str::uuid(), 'invoice_ids' => [$invoice], 'method' => 'transfer',
            'reference' => 'QA-DRIFT-PAID', 'amount_idr' => 100000, 'confirmed' => true,
        ])->assertCreated();
        $domain = $this->postJson("$base/network/domains", ['name' => 'Synthetic drift domain'])->assertCreated()->json('data.id');
        $nas = $this->postJson("$base/network/nas", ['name' => 'Synthetic drift NAS', 'domain_id' => $domain, 'auth_authority' => 'local'])->assertCreated()->json('data.id');
        $pool = $this->postJson("$base/network/pools", ['name' => 'Synthetic drift pool', 'domain_id' => $domain, 'network' => '192.0.2.0/24'])->assertCreated()->json('data.id');
        $mapping = $this->postJson("$base/network/mappings", [
            'nas_id' => $nas, 'product_id' => $product, 'product_revision' => 1,
            'local_profile' => 'qa-normal', 'radius_group' => 'qa-drift-normal',
        ])->assertCreated()->json('data.id');
        $id = $this->postJson("$base/subscriptions/$sub/network-intent", [
            'nas_id' => $nas, 'pool_id' => $pool, 'mapping_id' => $mapping,
            'ip_address' => '192.0.2.20', 'pppoe_username' => 'qa-paid-drift',
        ])->assertCreated()->json('data.id');

        return DB::table('network_intents')->where('id', $id)->first();
    }
}
