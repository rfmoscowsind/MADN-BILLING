<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class TopologyApiTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_session_composed_permissions_and_each_organization_object_scope_are_required(): void
    {
        $this->getEmptyJson('/api/v1/organizations/1/network/topologies')->assertUnauthorized();
        $f = $this->fixture();
        $created = $this->postJson($f['path'], $this->createInput())->assertCreated()->json('data');
        $member = $this->user();
        $role = $this->role($f['org'], $member, ['network.read']);
        $this->signIn($member);
        $this->getEmptyJson($f['path'])->assertForbidden();
        DB::table('organization_roles')->where('id', $role)->update(['permissions' => json_encode(['network.read', 'subscriptions.read'])]);
        $this->getEmptyJson($f['path'])->assertOk()->assertJsonCount(1, 'data.data');
        $this->getEmptyJson($f['path'].'/'.$created['id'])->assertOk();
        $this->getEmptyJson($f['path'].'/service-candidates')->assertOk();
        $this->postJson($f['path'], $this->createInput())->assertForbidden();
        $this->putJson($f['path'].'/'.$created['id'], $this->updateInput($created))->assertForbidden();
        $this->postJson($f['path'].'/'.$created['id'].'/archive', ['expected_version' => 1, 'reason' => 'Archive'])->assertForbidden();
        $this->getEmptyJson($f['path'].'/'.$created['id'].'/revisions')->assertForbidden();
        DB::table('organization_roles')->where('id', $role)->update(['permissions' => json_encode(['network.read', 'subscriptions.read', 'audit.read'])]);
        $this->getEmptyJson($f['path'].'/'.$created['id'].'/revisions')->assertOk();

        $foreign = $this->fixture();
        $other = $this->postJson($foreign['path'], $this->createInput())->assertCreated()->json('data');
        $this->getEmptyJson($f['path'])->assertNotFound();
        $this->signIn($f['user']);
        $this->getEmptyJson($f['path'].'/'.$other['id'])->assertNotFound();
        $this->getEmptyJson($f['path'].'/'.$other['id'].'/revisions')->assertNotFound();
        $this->getEmptyJson($f['path'].'/service-candidates?topology_id='.$other['id'])->assertNotFound();
        $this->putJson($f['path'].'/'.$other['id'], $this->updateInput($other))->assertNotFound();
        $this->postJson($f['path'].'/'.$other['id'].'/archive', ['expected_version' => 1, 'reason' => 'Archive'])->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_create_replay_revision_and_audit_are_atomic_and_do_not_provision_devices(): void
    {
        $f = $this->fixture();
        $tables = ['subscriptions', 'customer_accounts', 'invoices', 'payments', 'network_intents', 'provisioning_outbox', 'network_credentials', 'nas_devices', 'observed_network_bindings'];
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = DB::table($table)->count();
        }
        $input = $this->createInput($this->document($f['subscription']));
        $input['reason'] = '  Surveyed synthetic fixture  ';
        $created = $this->postJson($f['path'], $input)->assertCreated()
            ->assertJsonPath('data.version', 1)->assertJsonPath('data.state', 'active')
            ->assertJsonPath('data.capacity.total_outputs', 4)->assertJsonPath('data.capacity.occupied_outputs', 3)
            ->assertJsonPath('data.capacity.free_outputs', 1)->assertJsonPath('data.capacity.mapped_services', 1)
            ->assertJsonPath('data.capacity.active_services', 0)->assertJsonPath('data.services.0.status', 'pending_installation')
            ->assertJsonPath('data.services.0.attention', null)->assertJsonMissingPath('data.services.0.customer_id')
            ->assertJsonMissingPath('data.services.0.phone')->assertHeader('Cache-Control', 'no-store, private')->json('data');
        $this->assertMatchesRegularExpression('/T\d\d:\d\d:\d\d(?:\.\d{1,6})?(?:Z|[+-]\d\d:\d\d)$/', $created['created_at']);
        $this->assertSame(4, DB::table('network_topology_nodes')->where('topology_id', $created['id'])->count());
        $this->assertSame(1, DB::table('network_topology_assignments')->where('topology_id', $created['id'])->count());
        $replay = $input;
        $replay['request_id'] = strtoupper($input['request_id']);
        $replay['reason'] = trim($input['reason']);
        $replay['document']['nodes'] = array_reverse($replay['document']['nodes']);
        $replay['document']['links'] = array_reverse($replay['document']['links']);
        $this->postJson($f['path'], $replay)->assertOk()->assertJsonPath('data.id', $created['id']);
        $changed = $input;
        $changed['reason'] = 'Different reason';
        $this->postJson($f['path'], $changed)->assertConflict();
        $changed = $input;
        $changed['document']['name'] = 'Different graph';
        $this->postJson($f['path'], $changed)->assertConflict();
        $otherActor = $this->user();
        $this->role($f['org'], $otherActor, ['network.read', 'subscriptions.read', 'network.manage']);
        $this->signIn($otherActor);
        $this->postJson($f['path'], $input)->assertConflict();
        $this->signIn($f['user']);

        $update = $this->updateInput($created);
        $update['document']['name'] = 'Revised survey';
        $this->putJson($f['path'].'/'.$created['id'], $update)->assertOk()->assertJsonPath('data.version', 2);
        $this->postJson($f['path'], $input)->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.name', 'Revised survey');
        $history = $this->getEmptyJson($f['path'].'/'.$created['id'].'/revisions')->assertOk()->assertJsonCount(2, 'data.data')->json('data.data');
        $this->assertSame(2, $history[0]['version']);
        $this->assertSame('Synthetic PON', $history[1]['document']['name']);
        $this->assertSame('Surveyed synthetic fixture', $history[1]['reason']);
        $this->assertSame($f['user']->id, $history[1]['actor_id']);
        $this->assertSame(1, DB::table('audit_events')->where('subject_id', $created['id'])->where('event', 'network.topology.created')->count());
        $this->assertSame(1, DB::table('audit_events')->where('subject_id', $created['id'])->where('event', 'network.topology.revised')->count());
        $this->getEmptyJson($f['path'])->assertOk()->assertJsonMissingPath('data.data.0.document')->assertJsonMissingPath('data.data.0.services');
        foreach ($tables as $table) {
            $this->assertSame($before[$table], DB::table($table)->count(), "$table changed during topology documentation.");
        }
        Http::assertNothingSent();
    }

    public function test_stale_edits_bad_mappings_and_reference_conflicts_cannot_partially_replace_graph(): void
    {
        $f = $this->fixture();
        $created = $this->postJson($f['path'], $this->createInput($this->document($f['subscription'])))->assertCreated()->json('data');
        $foreign = $this->fixture();
        $this->signIn($f['user']);
        $bad = $this->updateInput($created);
        $bad['document']['name'] = 'Must roll back';
        $bad['document']['assignments'][0]['subscription_id'] = $foreign['subscription'];
        $this->putJson($f['path'].'/'.$created['id'], $bad)->assertNotFound();
        $this->getEmptyJson($f['path'].'/'.$created['id'])->assertOk()->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.name', 'Synthetic PON')->assertJsonPath('data.document.assignments.0.subscription_id', $f['subscription']);
        $good = $this->updateInput($created);
        $good['document']['name'] = 'First editor';
        $this->putJson($f['path'].'/'.$created['id'], $good)->assertOk()->assertJsonPath('data.version', 2);
        $stale = $good;
        $stale['document']['assignments'] = [];
        $stale['document']['name'] = 'Stale editor';
        $this->putJson($f['path'].'/'.$created['id'], $stale)->assertConflict();
        $this->postJson($f['path'].'/'.$created['id'].'/archive', ['expected_version' => 1, 'reason' => 'Stale archive'])->assertConflict();
        $this->assertSame(2, DB::table('network_topology_revisions')->where('topology_id', $created['id'])->count());
        $this->assertSame($f['subscription'], DB::table('network_topology_assignments')->where('topology_id', $created['id'])->value('subscription_id'));
        $this->assertSame('First editor', DB::table('network_topologies')->where('id', $created['id'])->value('name'));
        $caseCollision = $this->document();
        $caseCollision['olt_ref'] = 'OLT-DEMO';
        $this->postJson($f['path'], $this->createInput($caseCollision))->assertConflict();
        $this->assertSame(1, DB::table('network_topologies')->where('organization_id', $f['org'])->count());
    }

    public function test_current_assignment_is_unique_across_topologies_and_replacement_preserves_history(): void
    {
        $f = $this->fixture();
        $first = $this->postJson($f['path'], $this->createInput($this->document($f['subscription'])))->assertCreated()->json('data');
        $otherDocument = $this->document();
        $otherDocument['pon_ref'] = '1/2';
        $second = $this->postJson($f['path'], $this->createInput($otherDocument))->assertCreated()->json('data');
        $attempt = $this->updateInput($second);
        $attempt['document']['assignments'] = [['terminal' => 't1', 'subscription_id' => $f['subscription']]];
        $this->putJson($f['path'].'/'.$second['id'], $attempt)->assertConflict();
        $this->assertSame(1, DB::table('network_topologies')->where('id', $second['id'])->value('version'));
        $this->getEmptyJson($f['path'].'/service-candidates')->assertOk()->assertJsonCount(0, 'data.data');
        $this->getEmptyJson($f['path'].'/service-candidates?topology_id='.$first['id'])->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.terminal', 't1');
        $move = $this->updateInput($first);
        $move['document']['assignments'][0]['terminal'] = 't2';
        $moved = $this->putJson($f['path'].'/'.$first['id'], $move)->assertOk()->assertJsonPath('data.services.0.terminal', 't2')->json('data');
        $this->assertSame(2, DB::table('network_topology_assignments')->where('topology_id', $first['id'])->value('assigned_version'));
        $remove = $this->updateInput($moved);
        $remove['document']['assignments'] = [];
        $this->putJson($f['path'].'/'.$first['id'], $remove)->assertOk();
        $this->putJson($f['path'].'/'.$second['id'], $attempt)->assertOk()->assertJsonPath('data.version', 2);
        $history = $this->getEmptyJson($f['path'].'/'.$first['id'].'/revisions')->assertOk()->json('data.data');
        $this->assertSame([], $history[0]['document']['assignments']);
        $this->assertSame('t2', $history[1]['document']['assignments'][0]['terminal']);
        $this->assertSame('t1', $history[2]['document']['assignments'][0]['terminal']);
    }

    public function test_inactive_existing_mapping_is_visible_and_must_be_explicitly_removed_before_archive(): void
    {
        $f = $this->fixture();
        $created = $this->postJson($f['path'], $this->createInput($this->document($f['subscription'])))->assertCreated()->json('data');
        $assignment = DB::table('network_topology_assignments')->where('topology_id', $created['id'])->first();
        DB::table('subscriptions')->where('id', $f['subscription'])->update(['status' => 'cancelled']);
        $this->getEmptyJson($f['path'].'/'.$created['id'])->assertOk()->assertJsonPath('data.services.0.attention', 'inactive')
            ->assertJsonPath('data.services.0.status', 'cancelled')->assertJsonPath('data.capacity.mapped_services', 1)->assertJsonPath('data.capacity.active_services', 0);
        $this->getEmptyJson($f['path'].'/service-candidates?topology_id='.$created['id'])->assertOk()->assertJsonPath('data.data.0.status', 'cancelled');
        $this->postJson($f['path'].'/'.$created['id'].'/archive', ['expected_version' => 1, 'reason' => 'Retire'])->assertConflict();
        $retained = $this->putJson($f['path'].'/'.$created['id'], $this->updateInput($created))->assertOk()->assertJsonPath('data.version', 2)->json('data');
        $retainedAssignment = DB::table('network_topology_assignments')->where('topology_id', $created['id'])->first();
        $this->assertSame($assignment->assigned_at, $retainedAssignment->assigned_at);
        $this->assertSame(1, $retainedAssignment->assigned_version);
        $move = $this->updateInput($retained);
        $move['document']['assignments'][0]['terminal'] = 't2';
        $this->putJson($f['path'].'/'.$created['id'], $move)->assertConflict();
        $newMapping = $this->document($f['subscription']);
        $newMapping['pon_ref'] = '1/2';
        $this->postJson($f['path'], $this->createInput($newMapping))->assertConflict();
        $remove = $this->updateInput($retained);
        $remove['document']['assignments'] = [];
        $unmapped = $this->putJson($f['path'].'/'.$created['id'], $remove)->assertOk()->assertJsonPath('data.version', 3)->json('data');
        $this->postJson($f['path'].'/'.$created['id'].'/archive', ['expected_version' => 3, 'reason' => 'Retired without mappings'])
            ->assertOk()->assertJsonPath('data.version', 4)->assertJsonPath('data.state', 'archived');
        $this->postJson($f['path'].'/'.$created['id'].'/archive', ['expected_version' => 4, 'reason' => 'Replay archive'])->assertOk()->assertJsonPath('data.version', 4);
        $this->postJson($f['path'].'/'.$created['id'].'/archive', ['expected_version' => 3, 'reason' => 'Old archive'])->assertConflict();
        $unmapped['version'] = 4;
        $this->putJson($f['path'].'/'.$created['id'], $this->updateInput($unmapped))->assertConflict();
        $this->getEmptyJson($f['path'])->assertOk()->assertJsonCount(0, 'data.data');
        $this->getEmptyJson($f['path'].'?state=archived')->assertOk()->assertJsonCount(1, 'data.data');
        $this->getEmptyJson($f['path'].'/'.$created['id'])->assertOk()->assertJsonPath('data.state', 'archived');
        $this->getEmptyJson($f['path'].'/'.$created['id'].'/revisions')->assertOk()->assertJsonCount(4, 'data.data')->assertJsonPath('data.data.0.state', 'archived');
        $this->getEmptyJson($f['path'].'/service-candidates')->assertOk()->assertJsonCount(0, 'data.data');
        $this->postJson($f['path'], $this->createInput())->assertCreated();
        $this->assertSame(1, DB::table('audit_events')->where('subject_id', $created['id'])->where('event', 'network.topology.archived')->count());
    }

    public function test_postgresql_composite_foreign_keys_uniqueness_and_revision_immutability_are_enforced(): void
    {
        $f = $this->fixture();
        $created = $this->postJson($f['path'], $this->createInput($this->document($f['subscription'])))->assertCreated()->json('data');
        $otherDoc = $this->document();
        $otherDoc['pon_ref'] = '1/2';
        $other = $this->postJson($f['path'], $this->createInput($otherDoc))->assertCreated()->json('data');
        $foreign = $this->fixture();
        $row = ['organization_id' => $f['org'], 'topology_id' => $other['id'], 'node_key' => 't1', 'node_kind' => 'terminal', 'subscription_id' => $foreign['subscription'], 'assigned_version' => 1, 'assigned_at' => now()];
        $this->assertSqlRejected(fn () => DB::table('network_topology_assignments')->insert($row), '23503');
        $row['subscription_id'] = $f['subscription'];
        $this->assertSqlRejected(fn () => DB::table('network_topology_assignments')->insert($row), '23505');
        $row['node_key'] = 'pon';
        $row['node_kind'] = 'root';
        $this->assertSqlRejected(fn () => DB::table('network_topology_assignments')->insert($row), '23514');
        $this->assertSqlRejected(fn () => DB::table('network_topology_nodes')->where('organization_id', $f['org'])->where('topology_id', $created['id'])->where('node_key', 't1')->delete(), '23503');
        $this->assertSqlRejected(fn () => DB::table('network_topology_revisions')->where('topology_id', $created['id'])->update(['reason' => 'Rewritten history']), '55000');
        $this->assertSqlRejected(fn () => DB::table('network_topology_revisions')->where('topology_id', $created['id'])->delete(), '55000');
        $this->assertSame(1, DB::table('network_topology_revisions')->where('topology_id', $created['id'])->count());
        $this->assertSame('Initial synthetic survey', DB::table('network_topology_revisions')->where('topology_id', $created['id'])->value('reason'));
    }

    public function test_service_picker_is_scoped_minimal_literal_search_and_bounded(): void
    {
        $f = $this->fixture();
        $row = (array) DB::table('subscriptions')->where('id', $f['subscription'])->first();
        for ($i = 0; $i < 51; $i++) {
            $row['id'] = (string) Str::uuid();
            $row['request_id'] = (string) Str::uuid();
            DB::table('subscriptions')->insert($row);
        }
        $this->getEmptyJson($f['path'].'/service-candidates')->assertOk()->assertJsonCount(50, 'data.data')
            ->assertJsonPath('data.total', 52)->assertJsonPath('data.per_page', 50)
            ->assertJsonMissingPath('data.data.0.customer_id')->assertJsonMissingPath('data.data.0.location_id')
            ->assertJsonMissingPath('data.data.0.phone')->assertJsonMissingPath('data.data.0.pppoe_username');
        $withoutSearch = $this->getEmptyJson($f['path'].'/service-candidates')->assertOk()->json('data');
        $emptySearch = $this->getEmptyJson($f['path'].'/service-candidates?q=')->assertOk()->assertJsonPath('data.total', 52)->json('data');
        $this->assertSame(array_column($withoutSearch['data'], 'id'), array_column($emptySearch['data'], 'id'));
        $this->getEmptyJson($f['path'].'/service-candidates?page=2')->assertOk()->assertJsonCount(2, 'data.data');
        $this->getEmptyJson($f['path'].'/service-candidates?q='.$f['subscription'])->assertOk()->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.id', $f['subscription']);
        $this->getEmptyJson($f['path'].'/service-candidates?q=Synthetic')->assertOk()->assertJsonPath('data.total', 52);
        $this->getEmptyJson($f['path'].'/service-candidates?q=%25')->assertOk()->assertJsonCount(0, 'data.data');
        $this->getEmptyJson($f['path'].'/service-candidates?q=%5F')->assertOk()->assertJsonCount(0, 'data.data');
        $this->getEmptyJson($f['path'].'/service-candidates?q='.str_repeat('a', 101))->assertUnprocessable();
        $this->getEmptyJson($f['path'].'/service-candidates?include_customer=true')->assertUnprocessable();
        $this->getEmptyJson($f['path'].'/service-candidates?page=0')->assertUnprocessable();
    }

    public function test_read_and_mutation_transport_are_strict_and_body_limit_is_inclusive(): void
    {
        $f = $this->fixture();
        $input = $this->createInput();
        $json = json_encode($input, JSON_THROW_ON_ERROR);
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach (['{invalid', '[]', 'null', 'false', '{"nested":'.str_repeat('[', 65).'0'.str_repeat(']', 65).'}'] as $body) {
            $this->call('POST', $f['path'], [], [], [], $headers, $body)->assertUnprocessable()->assertJsonValidationErrors('input', 'error.fields');
        }
        $this->travel(61)->seconds();
        $this->postJson($f['path'].'?expected_version=1', $input)->assertUnprocessable();
        $this->postJson($f['path'], [...$input, 'apply_to_devices' => true])->assertUnprocessable();
        $this->call('POST', $f['path'], [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ACCEPT' => 'application/json'], $json)->assertUnprocessable();
        $this->getEmptyJson($f['path'].'?all_tenants=true')->assertUnprocessable();
        $this->call('GET', $f['path'], [], [], [], $headers, '{}')->assertUnprocessable();
        $bad = $input;
        $bad['document']['enclosures'][0]['latitude'] = 1;
        $this->postJson($f['path'], $bad)->assertUnprocessable()->assertJsonValidationErrors('document', 'error.fields');
        $this->assertSame(0, DB::table('network_topologies')->where('organization_id', $f['org'])->count());
        $atLimit = str_repeat(' ', 262144 - strlen($json)).$json;
        $created = $this->call('POST', $f['path'], [], [], [], $headers, $atLimit)->assertCreated()->json('data');
        $this->call('POST', $f['path'], [], [], [], $headers, ' '.$atLimit)->assertStatus(413);
        $invalidVersion = $this->updateInput($created);
        $invalidVersion['expected_version'] = '1';
        $this->putJson($f['path'].'/'.$created['id'], $invalidVersion)->assertUnprocessable()->assertJsonValidationErrors('expected_version', 'error.fields');
        $invalidReason = $this->updateInput($created);
        $invalidReason['reason'] = '  ';
        $this->putJson($f['path'].'/'.$created['id'], $invalidReason)->assertUnprocessable()->assertJsonValidationErrors('reason', 'error.fields');
        $this->assertSame(1, DB::table('network_topology_revisions')->where('topology_id', $created['id'])->count());
        Http::assertNothingSent();
    }

    public function test_topology_rate_limit_is_independent_and_enforces_thirty_requests_per_window(): void
    {
        $f = $this->fixture();
        $this->travel(61)->seconds();
        for ($i = 0; $i < 30; $i++) {
            $this->getEmptyJson($f['path'])->assertOk();
        }
        $this->getEmptyJson($f['path'])->assertStatus(429);
        $this->travel(61)->seconds();
        $this->getEmptyJson($f['path'])->assertOk();
    }

    private function getEmptyJson(string $uri): TestResponse
    {
        return $this->get($uri, ['Accept' => 'application/json']);
    }

    private function assertSqlRejected(callable $operation, string $state): void
    {
        try {
            DB::transaction($operation);
            $this->fail('PostgreSQL accepted an invalid topology mutation.');
        } catch (QueryException $exception) {
            $this->assertSame($state, $exception->getCode());
        }
    }

    private function fixture(): array
    {
        $user = $this->user();
        $org = DB::table('organizations')->insertGetId(['name' => 'Synthetic GIS', 'slug' => 'gis-'.Str::lower(Str::random(12))]);
        DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $user->id, 'is_owner' => true]);
        $this->signIn($user);
        $base = "/api/v1/organizations/$org";
        $customer = $this->postJson($base.'/customers', ['name' => 'Synthetic private customer', 'segment' => 'residential', 'phone' => null, 'email' => null])->assertCreated()->json('data.id');
        $location = $this->postJson("$base/customers/$customer/locations", ['label' => 'Synthetic location', 'address' => 'Synthetic address'])->assertCreated()->json('data.id');
        $product = $this->postJson($base.'/products', [
            'code' => 'gis-fixture', 'name' => 'Synthetic product', 'billing_mode' => 'prepaid', 'access_type' => 'pppoe',
            'monthly_price_idr' => 150000, 'download_kbps' => 10000, 'upload_kbps' => 5000,
            'installation_fee_idr' => 0, 'installation_timing' => 'free', 'available' => true,
        ])->assertCreated()->json('data.id');
        $subscription = $this->postJson("$base/customers/$customer/locations/$location/subscriptions", ['request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 1])->assertCreated()->json('data.id');
        $path = $base.'/network/topologies';

        return compact('user', 'org', 'subscription', 'path');
    }

    private function user(): User
    {
        $user = User::create(['name' => 'Synthetic GIS operator', 'phone' => '+62864'.random_int(10000000, 99999999), 'password' => Hash::make('synthetic-gis-password')]);
        $user->forceFill(['phone_verified_at' => now()])->save();

        return $user;
    }

    private function signIn(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'mfa_authenticated' => false]);
    }

    private function role(int $organization, User $user, array $permissions): int
    {
        $membership = DB::table('organization_memberships')->insertGetId(['organization_id' => $organization, 'user_id' => $user->id, 'is_owner' => false]);
        $role = DB::table('organization_roles')->insertGetId([
            'organization_id' => $organization, 'name' => 'GIS role '.Str::random(6), 'permissions' => json_encode($permissions), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('membership_roles')->insert(['organization_id' => $organization, 'membership_id' => $membership, 'role_id' => $role]);

        return $role;
    }

    private function createInput(?array $document = null): array
    {
        return ['request_id' => (string) Str::uuid(), 'reason' => 'Initial synthetic survey', 'document' => $document ?? $this->document()];
    }

    private function updateInput(array $topology): array
    {
        return ['expected_version' => $topology['version'], 'reason' => 'Update synthetic survey', 'document' => $topology['document']];
    }

    private function document(?string $subscription = null): array
    {
        return [
            'name' => 'Synthetic PON', 'olt_ref' => 'olt-demo', 'pon_ref' => '1/1', 'root' => 'pon',
            'enclosures' => [['id' => 'cabinet', 'label' => 'Synthetic OLT', 'kind' => 'olt', 'latitude' => null, 'longitude' => null]],
            'nodes' => [
                ['id' => 'pon', 'label' => 'PON', 'kind' => 'root', 'enclosure_id' => 'cabinet'],
                ['id' => 'split', 'label' => 'PLC', 'kind' => 'splitter', 'enclosure_id' => 'cabinet', 'splitter_type' => 'plc', 'outputs' => [['port' => 'p1'], ['port' => 'p2'], ['port' => 'p3']]],
                ['id' => 't1', 'label' => 'Terminal 1', 'kind' => 'terminal', 'enclosure_id' => 'cabinet'],
                ['id' => 't2', 'label' => 'Terminal 2', 'kind' => 'terminal', 'enclosure_id' => 'cabinet'],
            ],
            'links' => [
                ['id' => 'a', 'from' => 'pon', 'port' => 'out', 'to' => 'split', 'physical_length_m' => null, 'geometry' => null],
                ['id' => 'b', 'from' => 'split', 'port' => 'p1', 'to' => 't1', 'physical_length_m' => null, 'geometry' => null],
                ['id' => 'c', 'from' => 'split', 'port' => 'p2', 'to' => 't2', 'physical_length_m' => null, 'geometry' => null],
            ],
            'assignments' => $subscription === null ? [] : [['terminal' => 't1', 'subscription_id' => $subscription]],
        ];
    }
}
