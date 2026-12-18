<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class OpticalApiTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
    }

    public function test_optical_calculation_requires_session_permission_and_organization_membership(): void
    {
        $this->postJson('/api/v1/organizations/1/network/optical/calculate', $this->scenario())->assertUnauthorized();
        $owner = $this->user();
        $org = $this->organization($owner);
        $path = $this->path($org);
        $this->signIn($owner);
        $this->postJson($path, $this->scenario())->assertOk();

        $member = $this->user();
        $membership = DB::table('organization_memberships')->insertGetId([
            'organization_id' => $org, 'user_id' => $member->id, 'is_owner' => false,
        ]);
        $role = DB::table('organization_roles')->insertGetId([
            'organization_id' => $org, 'name' => 'Optical reader', 'permissions' => json_encode(['organization.read']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('membership_roles')->insert(['organization_id' => $org, 'membership_id' => $membership, 'role_id' => $role]);
        $this->signIn($member);
        $this->postJson($path, $this->scenario())->assertForbidden();
        DB::table('organization_roles')->where('id', $role)->update(['permissions' => json_encode(['network.read'])]);
        $this->postJson($path, $this->scenario())->assertOk();
        $other = $this->organization($this->user());
        $this->postJson($this->path($other), $this->scenario())->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_known_cascade_is_read_only_and_does_not_open_aaa_or_network_connections(): void
    {
        $user = $this->user();
        $org = $this->organization($user);
        $this->signIn($user);
        $tables = ['customer_accounts', 'subscriptions', 'invoices', 'payments', 'network_intents', 'provisioning_outbox', 'network_credentials', 'nas_devices', 'observed_network_bindings', 'ip_pools', 'audit_events'];
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = DB::table($table)->count();
        }
        $connections = array_keys(DB::getConnections());
        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        try {
            $response = $this->postJson($this->path($org), $this->scenario())
                ->assertOk()->assertJsonPath('data.model', 'specified')
                ->assertJsonPath('data.wavelength_nm', 1490)->assertJsonPath('data.direction', 'downstream')
                ->assertJsonCount(1, 'data.paths')->assertJsonCount(4, 'data.unused_ports')
                ->assertJsonPath('data.paths.0.total_loss_db', 16.8)
                ->assertJsonPath('data.paths.0.estimated_rx_dbm', -8.8)
                ->assertJsonPath('data.paths.0.measurement.delta_db', 0)
                ->assertJsonPath('data.paths.0.status', 'within_budget');
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            foreach ($connection->getQueryLog() as $query) {
                $this->assertDoesNotMatchRegularExpression('/\b(?:insert|update|delete|alter|create|drop|truncate)\b/i', $query['query']);
            }
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }
        foreach ($tables as $table) {
            $this->assertSame($before[$table], DB::table($table)->count(), "$table changed during pure calculation.");
        }
        $this->assertSame($connections, array_keys(DB::getConnections()));
        Http::assertNothingSent();
    }

    public function test_optical_http_body_type_query_and_size_are_bounded(): void
    {
        $user = $this->user();
        $org = $this->organization($user);
        $this->signIn($user);
        $path = $this->path($org);
        $json = json_encode($this->scenario(), JSON_THROW_ON_ERROR);
        $this->postJson($path.'?nas_id=untrusted', $this->scenario())->assertUnprocessable()->assertJsonValidationErrors('scenario', 'error.fields');
        $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ACCEPT' => 'application/json'], $json)
            ->assertUnprocessable()->assertJsonValidationErrors('scenario', 'error.fields');
        foreach (['{invalid', 'null', 'false', '[]', '"string"', '{"nested":'.str_repeat('[', 65).'0'.str_repeat(']', 65).'}'] as $body) {
            $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body)
                ->assertUnprocessable()->assertJsonValidationErrors('scenario', 'error.fields');
        }
        $atLimit = str_repeat(' ', 262144 - strlen($json)).$json;
        $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $atLimit)->assertOk();
        $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], ' '.$atLimit)->assertStatus(413);
        Http::assertNothingSent();
    }

    public function test_invalid_topology_and_implicit_values_return_field_errors_without_persistence(): void
    {
        $user = $this->user();
        $org = $this->organization($user);
        $this->signIn($user);
        $path = $this->path($org);
        $outboxCount = DB::table('provisioning_outbox')->count();
        $intentCount = DB::table('network_intents')->count();
        foreach (['ratio', 'occupied', 'unknown', 'string-number', 'null-measurement'] as $case) {
            $scenario = $this->scenario();
            match ($case) {
                'ratio' => $scenario['nodes'][2]['outputs'][0]['ratio_percent'] = 30,
                'occupied' => $scenario['links'][] = $scenario['links'][1],
                'unknown' => $scenario['apply_to_network'] = true,
                'string-number' => $scenario['tx_dbm'] = '8',
                'null-measurement' => $scenario['measurements'] = null,
            };
            $this->postJson($path, $scenario)->assertUnprocessable()->assertJsonValidationErrors('scenario', 'error.fields');
        }
        $this->assertSame($outboxCount, DB::table('provisioning_outbox')->count());
        $this->assertSame($intentCount, DB::table('network_intents')->count());
        Http::assertNothingSent();
    }

    private function path(int $organization): string
    {
        return "/api/v1/organizations/$organization/network/optical/calculate";
    }

    private function user(): User
    {
        $user = User::create(['name' => 'Synthetic optical operator', 'phone' => '+62863'.random_int(10000000, 99999999), 'password' => Hash::make('synthetic-optical-password')]);
        $user->forceFill(['phone_verified_at' => now()])->save();

        return $user;
    }

    private function organization(User $owner): int
    {
        $org = DB::table('organizations')->insertGetId(['name' => 'Synthetic optics', 'slug' => 'optics-'.bin2hex(random_bytes(8))]);
        DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $owner->id, 'is_owner' => true]);

        return $org;
    }

    private function signIn(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'mfa_authenticated' => false]);
    }

    private function scenario(): array
    {
        return [
            'wavelength_nm' => 1490, 'direction' => 'downstream', 'tx_dbm' => 8,
            'receiver_min_dbm' => -28, 'receiver_max_dbm' => -8, 'required_margin_db' => 3, 'root' => 'olt',
            'nodes' => [
                ['id' => 'olt', 'kind' => 'root'],
                ['id' => 'plc', 'kind' => 'splitter', 'splitter_type' => 'plc', 'outputs' => [
                    ['port' => 'p1', 'insertion_loss_db' => 7], ['port' => 'p2', 'insertion_loss_db' => 7],
                    ['port' => 'p3', 'insertion_loss_db' => 7], ['port' => 'p4', 'insertion_loss_db' => 7],
                ]],
                ['id' => 'fbt', 'kind' => 'splitter', 'splitter_type' => 'fbt', 'outputs' => [
                    ['port' => 'p20', 'ratio_percent' => 20, 'insertion_loss_db' => 8],
                    ['port' => 'p80', 'ratio_percent' => 80, 'insertion_loss_db' => 1.5],
                ]],
                ['id' => 'onu', 'kind' => 'terminal'],
            ],
            'links' => [
                ['from' => 'olt', 'port' => 'out', 'to' => 'plc', 'loss_db' => 0],
                ['from' => 'plc', 'port' => 'p1', 'to' => 'fbt', 'loss_db' => 0],
                ['from' => 'fbt', 'port' => 'p80', 'to' => 'onu', 'loss_db' => 8.3],
            ],
            'measurements' => [['terminal' => 'onu', 'received_dbm' => -8.8]],
        ];
    }
}
