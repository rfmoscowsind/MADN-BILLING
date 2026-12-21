<?php

namespace Tests\Feature;

use App\Domain\Network\NocClient;
use App\Domain\Network\TopologyTelemetry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class TopologyTelemetryTest extends TestCase
{
    use DatabaseTransactions;

    private CarbonImmutable $baseTime;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
        $this->baseTime = CarbonImmutable::parse('2026-12-18T00:00:00Z');
        $this->at(0);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_reads_require_each_permission_and_current_scoped_objects_before_querying_telemetry(): void
    {
        $this->getEmptyJson('/api/v1/organizations/1/network/topologies/'.Str::uuid().'/telemetry-correlation?source=radius')->assertUnauthorized();
        $f = $this->fixture();
        $reader = $this->user();
        $permissions = ['network.read', 'subscriptions.read', 'telemetry.read'];
        $role = $this->role($f['org'], $reader, []);
        $client = Mockery::mock(NocClient::class);
        $client->shouldNotReceive('query');
        $this->app->instance(NocClient::class, $client);
        $this->signIn($reader);
        foreach ($permissions as $missing) {
            DB::table('organization_roles')->where('id', $role)->update(['permissions' => json_encode(array_values(array_diff($permissions, [$missing])))]);
            $this->getEmptyJson($f['read'])->assertForbidden();
            $this->getEmptyJson($this->lookup($f, 0))->assertForbidden();
        }
        DB::table('organization_roles')->where('id', $role)->update(['permissions' => json_encode($permissions)]);
        $this->getEmptyJson($this->lookup($f, 0))->assertOk()->assertJsonPath('data.topology_id', $f['topology']['id']);
        $foreign = $this->fixture();
        $this->getEmptyJson($f['read'])->assertNotFound();
        $this->getEmptyJson($foreign['base'].'/network/topologies/'.$f['topology']['id'].'/telemetry-correlation?source=radius')->assertNotFound();
        $this->getEmptyJson($foreign['base'].'/noc/nas/'.$f['nas'].'/bindings/'.$f['bindings'][0].'/topology')->assertNotFound();
        $this->signIn($f['user']);
        $this->getEmptyJson($f['base'].'/noc/nas/'.$f['nas'].'/bindings/'.$foreign['bindings'][0].'/topology')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_source_and_transport_are_strict_and_cannot_supply_query_identities_or_windows(): void
    {
        $f = $this->fixture();
        $client = Mockery::mock(NocClient::class);
        $client->shouldNotReceive('query');
        $this->app->instance(NocClient::class, $client);
        foreach (['', '?source=', '?source=combined', '?source=Radius', '?source[]=radius', '?source=radius&username=other',
            '?source=radius&subscriber_key='.str_repeat('a', 64), '?source=radius&nas_id='.$f['nas'],
            '?source=radius&organization_id='.$f['org'], '?source=radius&as_of=2026-12-18T00:01:00Z',
            '?source=radius&from=2026-12-18T00:00:00Z', '?source=radius&limit=1', '?source=radius&cursor=x'] as $suffix) {
            $this->getEmptyJson($f['path'].'/telemetry-correlation'.$suffix)->assertUnprocessable();
        }
        $this->json('GET', $f['read'], ['source' => 'radius'])->assertUnprocessable();
        $this->getEmptyJson($this->lookup($f, 0).'?source=radius')->assertUnprocessable();
        $this->json('GET', $this->lookup($f, 0), [])->assertUnprocessable();
    }

    public function test_one_bounded_query_uses_current_confirmed_bindings_and_preserves_unbound_and_inactive_rows(): void
    {
        $f = $this->fixture();
        DB::table('observed_network_bindings')->where('id', $f['bindings'][3])->update(['released_at' => $this->moment(50)]);
        DB::table('subscriptions')->where('id', $f['subscriptions'][4])->update(['status' => 'pending_installation', 'activated_at' => null, 'activation_intent_id' => null, 'updated_at' => $this->moment(50)]);
        $this->mockQuery(function (array $input) use ($f): array {
            $this->assertSame('topology', $input['operation']);
            $this->assertSame($f['org'], $input['organization_id']);
            $this->assertSame('radius', $input['source']);
            $this->assertSame($this->moment(100)->toISOString(), $input['as_of']);
            $this->assertCount(3, $input['bindings']);
            $this->assertEqualsCanonicalizing(array_slice($f['bindings'], 0, 3), array_column($input['bindings'], 'ref'));
            foreach ($input['bindings'] as $binding) {
                $index = array_search($binding['ref'], $f['bindings'], true);
                $this->assertSame($f['nas'], $binding['nas_id']);
                $this->assertSame($f['usernames'][$index], $binding['username']);
                $this->assertSame($this->moment(0)->toISOString(), $binding['ownership_start']);
                $this->assertSame($this->moment(20)->toISOString(), $binding['evidence_start']);
            }

            return $this->reply($input, [
                $f['bindings'][0] => ['signal' => 'session_observed'],
                $f['bindings'][1] => ['signal' => 'session_end_reported'],
            ]);
        });
        $response = $this->getEmptyJson($f['read'])->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $data = $response->json('data');
        $this->assertSame($f['topology']['id'], $data['topology_id']);
        $this->assertSame(1, $data['version']);
        $this->assertSame('radius', $data['source']);
        $this->assertSame(900, $data['freshness_seconds']);
        $this->assertSame(300, $data['coincidence_seconds']);
        $this->assertSame(['mapped_services' => 5, 'active_services' => 4, 'queried_services' => 3,
            'session_observed_services' => 1, 'session_end_reported_services' => 1, 'unknown_services' => 3], $data['counts']);
        $services = array_column($data['services'], null, 'component_id');
        $this->assertCount(5, $services);
        $this->assertSame('session_observed', $services['t1']['signal']);
        $this->assertSame('session_end_reported', $services['t2']['signal']);
        $this->assertSame('missing_session_evidence', $services['t3']['reason']);
        $this->assertSame('unbound', $services['t4']['applicability']);
        $this->assertSame('unbound_service', $services['t4']['reason']);
        $this->assertNull($services['t4']['binding_id']);
        $this->assertSame('inactive', $services['t5']['applicability']);
        $this->assertSame('inactive_service', $services['t5']['reason']);
        foreach (['pppoe_username', 'username', 'ownership_start', 'evidence_start', 'service_context', 'signature', 'serial', 'acs_device_id', 'observed_ip'] as $private) {
            $response->assertDontSee('"'.$private.'"', false);
        }
        foreach ($f['usernames'] as $username) {
            $response->assertDontSee($username, false);
        }
        foreach ($services as $row) {
            $this->assertArrayNotHasKey('ref', $row);
            $this->assertNotContains($row['signal'], ['offline', 'fault', 'los', 'normal']);
        }
        Http::assertNothingSent();
    }

    public function test_no_eligible_binding_returns_explicit_unknown_without_starting_a_bridge(): void
    {
        $f = $this->fixture();
        DB::table('observed_network_bindings')->where('organization_id', $f['org'])->update(['released_at' => $this->moment(50)]);
        DB::table('subscriptions')->where('id', $f['subscriptions'][0])->update(['status' => 'cancelled', 'activated_at' => null, 'activation_intent_id' => null, 'updated_at' => $this->moment(50)]);
        $client = Mockery::mock(NocClient::class);
        $client->shouldNotReceive('query');
        $this->app->instance(NocClient::class, $client);
        $data = $this->getEmptyJson($f['read'])->assertOk()->json('data');
        $this->assertSame([], $data['polls']);
        $this->assertSame([], $data['candidates']);
        $this->assertSame(0, $data['candidate_count']);
        $this->assertFalse($data['candidates_truncated']);
        $this->assertSame(0, $data['counts']['queried_services']);
        $this->assertSame(5, $data['counts']['unknown_services']);
        foreach ($data['services'] as $service) {
            $this->assertSame('unknown', $service['signal']);
            $this->assertNull($service['observed_at']);
            $this->assertNull($service['evidence_id']);
        }
    }

    public function test_mapping_revision_and_service_identity_boundaries_do_not_move_binding_ownership_start(): void
    {
        $f = $this->fixture();
        $revision = $this->moment(30)->addMicroseconds(500000);
        $this->travelTo($revision);
        $document = $f['topology']['document'];
        $document['name'] = 'Synthetic revised route';
        $this->putJson($f['path'], ['expected_version' => 1, 'reason' => 'Synthetic revision', 'document' => $document])->assertOk();
        DB::table('subscriptions')->where('id', $f['subscriptions'][0])->update(['updated_at' => $this->moment(50)]);
        DB::table('subscriptions')->where('id', $f['subscriptions'][1])->update(['activated_at' => $this->moment(40)]);
        DB::table('observed_network_bindings')->where('id', $f['bindings'][2])->update(['created_at' => $this->moment(60)]);
        $this->at(100);
        $this->mockQuery(function (array $input) use ($f, $revision): array {
            $bindings = array_column($input['bindings'], null, 'ref');
            foreach ($f['bindings'] as $index => $id) {
                $this->assertSame($this->moment($index === 2 ? 60 : 0)->toISOString(), $bindings[$id]['ownership_start']);
                $expected = match ($index) {
                    0 => $this->moment(50), 1 => $this->moment(40), 2 => $this->moment(60), default => $revision
                };
                $this->assertSame($expected->toISOString(), $bindings[$id]['evidence_start']);
            }

            return $this->reply($input);
        });
        $this->getEmptyJson($f['read'])->assertOk()->assertJsonPath('data.version', 2);
    }

    public function test_session_ends_need_distinct_branches_and_the_latest_qualifying_time_window(): void
    {
        $f = $this->fixture();
        $this->at(700);
        $scenarios = [
            [$f['bindings'][0] => ['signal' => 'session_end_reported', 'at' => 100], $f['bindings'][1] => ['signal' => 'session_end_reported', 'at' => 110]],
            [$f['bindings'][0] => ['signal' => 'session_end_reported', 'at' => 100], $f['bindings'][1] => ['signal' => 'session_end_reported', 'at' => 110], $f['bindings'][2] => ['signal' => 'session_end_reported', 'at' => 500]],
            [$f['bindings'][0] => ['signal' => 'session_end_reported', 'at' => 600], $f['bindings'][1] => ['signal' => 'session_end_reported', 'at' => 110], $f['bindings'][2] => ['signal' => 'session_end_reported', 'at' => 500], $f['bindings'][3] => ['signal' => 'session_observed', 'at' => 601]],
        ];
        $client = Mockery::mock(NocClient::class);
        foreach ($scenarios as $scenario) {
            $client->shouldReceive('query')->once()->ordered()->andReturnUsing(fn (array $input): array => $this->reply($input, $scenario));
        }
        $this->app->instance(NocClient::class, $client);
        $first = $this->getEmptyJson($f['read'])->assertOk()->json('data.candidates');
        $this->assertContains('branch', array_column($first, 'component_id'));
        $this->assertNotContains('split', array_column($first, 'component_id'));
        $separated = $this->getEmptyJson($f['read'])->assertOk()->json('data.candidates');
        $this->assertNotContains('split', array_column($separated, 'component_id'));
        $data = $this->getEmptyJson($f['read'])->assertOk()->json('data');
        $candidate = collect($data['candidates'])->firstWhere('component_id', 'split');
        $this->assertNotNull($candidate);
        $this->assertSame('shared_session_end_indication', $candidate['kind']);
        $this->assertSame('indication', $candidate['conclusion']);
        $this->assertSame($this->moment(500)->toISOString(), $candidate['first_observed_at']);
        $this->assertSame($this->moment(600)->toISOString(), $candidate['last_observed_at']);
        $rows = array_column($data['services'], null, 'component_id');
        $this->assertEqualsCanonicalizing([$rows['t1']['evidence_id'], $rows['t3']['evidence_id']], $candidate['evidence_ids']);
        $this->assertNotContains($rows['t2']['evidence_id'], $candidate['evidence_ids']);
        $this->assertEqualsCanonicalizing($f['subscriptions'], $candidate['mapped_service_ids']);
        $this->assertEqualsCanonicalizing(array_slice($f['subscriptions'], 0, 3), $candidate['reported_service_ids']);
        $this->assertSame([$f['subscriptions'][3]], $candidate['observed_service_ids']);
        $this->assertSame([$f['subscriptions'][4]], $candidate['unknown_service_ids']);
        $this->assertEqualsCanonicalizing($candidate['mapped_service_ids'], [...$candidate['reported_service_ids'], ...$candidate['observed_service_ids'], ...$candidate['unknown_service_ids']]);
        $this->assertSame(3, $data['counts']['session_end_reported_services']);
        $this->assertSame(1, $data['counts']['session_observed_services']);
        $this->assertSame(1, $data['counts']['unknown_services']);
    }

    public function test_coincidence_window_is_inclusive_to_the_microsecond(): void
    {
        $f = $this->fixture();
        $this->at(700);
        $client = Mockery::mock(NocClient::class);
        foreach ([0, 1] as $extraMicrosecond) {
            $client->shouldReceive('query')->once()->ordered()->andReturnUsing(fn (array $input): array => $this->reply($input, [
                $f['bindings'][0] => ['signal' => 'session_end_reported', 'at' => $this->moment(300)],
                $f['bindings'][2] => ['signal' => 'session_end_reported', 'at' => $this->moment(600)->addMicroseconds($extraMicrosecond)],
            ]));
        }
        $this->app->instance(NocClient::class, $client);
        $this->assertContains('split', array_column($this->getEmptyJson($f['read'])->assertOk()->json('data.candidates'), 'component_id'));
        $this->assertNotContains('split', array_column($this->getEmptyJson($f['read'])->assertOk()->json('data.candidates'), 'component_id'));
    }

    public function test_routeros_observations_and_all_unknown_results_do_not_create_session_end_or_manual_fault_candidates(): void
    {
        $f = $this->fixture();
        $client = Mockery::mock(NocClient::class);
        $client->shouldReceive('query')->once()->ordered()->withArgs(function (array $input): bool {
            return $input['source'] === 'routeros';
        })->andReturnUsing(fn (array $input): array => $this->reply($input, [$f['bindings'][0] => ['signal' => 'session_observed']]));
        $client->shouldReceive('query')->once()->ordered()->withArgs(fn (array $input): bool => $input['source'] === 'radius')
            ->andReturnUsing(fn (array $input): array => $this->reply($input));
        $this->app->instance(NocClient::class, $client);
        $this->getEmptyJson($f['path'].'/telemetry-correlation?source=routeros')->assertOk()
            ->assertJsonPath('data.source', 'routeros')->assertJsonPath('data.counts.session_observed_services', 1)
            ->assertJsonPath('data.counts.session_end_reported_services', 0)->assertJsonCount(0, 'data.candidates');
        $this->getEmptyJson($f['read'])->assertOk()->assertJsonPath('data.counts.unknown_services', 5)
            ->assertJsonPath('data.counts.session_end_reported_services', 0)->assertJsonCount(0, 'data.candidates');
    }

    public function test_candidate_limit_reports_true_total_without_counting_services_again_for_each_ancestor(): void
    {
        $nodes = [
            ['id' => 'pon', 'label' => 'PON', 'kind' => 'root', 'enclosure_id' => 'cabinet'],
            ['id' => 'hub', 'label' => 'Hub', 'kind' => 'splitter', 'enclosure_id' => 'cabinet', 'splitter_type' => 'plc',
                'outputs' => array_map(fn (int $port): array => ['port' => 'p'.$port], range(1, 65))],
        ];
        $links = [['id' => 'root-link', 'from' => 'pon', 'port' => 'out', 'to' => 'hub', 'physical_length_m' => null, 'geometry' => null]];
        $active = $services = $assignments = [];
        for ($branch = 1; $branch <= 65; $branch++) {
            $component = 'branch'.$branch;
            $nodes[] = ['id' => $component, 'label' => 'Branch '.$branch, 'kind' => 'splitter', 'enclosure_id' => 'cabinet', 'splitter_type' => 'plc', 'outputs' => [['port' => 'p1'], ['port' => 'p2']]];
            $links[] = ['id' => 'branch-link'.$branch, 'from' => 'hub', 'port' => 'p'.$branch, 'to' => $component, 'physical_length_m' => null, 'geometry' => null];
            for ($leaf = 1; $leaf <= 2; $leaf++) {
                $terminal = $component.'-t'.$leaf;
                $subscription = (string) Str::uuid();
                $nodes[] = ['id' => $terminal, 'label' => $terminal, 'kind' => 'terminal', 'enclosure_id' => 'cabinet'];
                $links[] = ['id' => $terminal.'-link', 'from' => $component, 'port' => 'p'.$leaf, 'to' => $terminal, 'physical_length_m' => null, 'geometry' => null];
                $active[$terminal] = $subscription;
                $assignments[] = ['terminal' => $terminal, 'subscription_id' => $subscription];
                $services[] = ['component_id' => $terminal, 'subscription_id' => $subscription,
                    'applicability' => 'current', 'signal' => 'session_end_reported', 'quality' => 'reported', 'reason' => 'session_end_reported',
                    'freshness' => 'fresh', 'observed_at' => $this->moment(500)->toISOString(),
                    'received_at' => $this->moment(501)->toISOString(), 'evidence_id' => hash('sha256', $terminal), 'terminate_cause' => 'lost-carrier'];
            }
        }
        $document = ['name' => 'Synthetic bounded telemetry plant', 'olt_ref' => 'synthetic-olt', 'pon_ref' => '1/1', 'root' => 'pon',
            'enclosures' => [['id' => 'cabinet', 'label' => 'Synthetic OLT', 'kind' => 'olt', 'latitude' => null, 'longitude' => null]],
            'nodes' => $nodes, 'links' => $links, 'assignments' => $assignments];
        $data = TopologyTelemetry::correlate((string) Str::uuid(), 1, $document,
            $active, $services, [], 'radius', $this->moment(700), 130);
        $this->assertSame(66, $data['candidate_count']);
        $this->assertTrue($data['candidates_truncated']);
        $this->assertCount(64, $data['candidates']);
        $this->assertCount(64, array_unique(array_column($data['candidates'], 'id')));
        $this->assertSame(130, $data['counts']['mapped_services']);
        $this->assertSame(130, $data['counts']['session_end_reported_services']);
        $this->assertSame(0, $data['counts']['unknown_services']);
        foreach ($data['candidates'] as $candidate) {
            $this->assertSame('shared_session_end_indication', $candidate['kind']);
            $this->assertSame('indication', $candidate['conclusion']);
        }
    }

    #[DataProvider('contextChanges')]
    public function test_context_changes_during_the_bounded_query_discard_all_results(string $change): void
    {
        $f = $this->fixture();
        $this->mockQuery(function (array $input) use ($f, $change): array {
            $reply = $this->reply($input, [$f['bindings'][0] => ['signal' => 'session_end_reported']]);
            $this->changeContext($f, $change);

            return $reply;
        });
        $this->getEmptyJson($f['read'])->assertConflict()->assertJsonMissingPath('data')
            ->assertDontSee($f['usernames'][0], false)->assertDontSee('session_end_reported', false);
    }

    public static function contextChanges(): array
    {
        return array_map(fn (string $change): array => [$change], [
            'binding_released', 'same_username_rebound', 'binding_device_replaced',
            'customer_location_changed', 'subscription_cancelled', 'activation_changed',
            'topology_revised', 'assignment_removed', 'topology_archived',
        ]);
    }

    public function test_binding_reverification_preserves_the_same_identity_and_evidence_boundary(): void
    {
        $f = $this->fixture();
        $this->mockQuery(function (array $input) use ($f): array {
            DB::table('observed_network_bindings')->where('id', $f['bindings'][0])->update(['observed_at' => now(), 'updated_at' => now()]);

            return $this->reply($input, [$f['bindings'][0] => ['signal' => 'session_observed']]);
        });
        $this->getEmptyJson($f['read'])->assertOk()->assertJsonPath('data.counts.session_observed_services', 1);
    }

    public function test_permission_revocation_during_query_discards_the_result(): void
    {
        $f = $this->fixture();
        $reader = $this->user();
        $role = $this->role($f['org'], $reader, ['network.read', 'subscriptions.read', 'telemetry.read']);
        $this->signIn($reader);
        $this->mockQuery(function (array $input) use ($f, $role): array {
            DB::table('organization_roles')->where('id', $role)->update(['permissions' => json_encode(['network.read', 'subscriptions.read'])]);

            return $this->reply($input, [$f['bindings'][0] => ['signal' => 'session_observed']]);
        });
        $this->getEmptyJson($f['read'])->assertForbidden()->assertJsonMissingPath('data');
    }

    public function test_transient_bridge_failure_is_unavailable_and_does_not_fall_back_to_previous_results(): void
    {
        $f = $this->fixture();
        $client = Mockery::mock(NocClient::class);
        $client->shouldReceive('query')->once()->ordered()->andReturnUsing(fn (array $input): array => $this->reply($input, [$f['bindings'][0] => ['signal' => 'session_observed']]));
        $client->shouldReceive('query')->once()->ordered()->andThrow(new RuntimeException('synthetic private DSN and identity'));
        $client->shouldReceive('query')->once()->ordered()->andReturnUsing(fn (array $input): array => $this->reply($input));
        $this->app->instance(NocClient::class, $client);
        $this->getEmptyJson($f['read'])->assertOk()->assertJsonPath('data.counts.session_observed_services', 1);
        $this->getEmptyJson($f['read'])->assertStatus(503)->assertJsonPath('error.message', 'Service unavailable.')
            ->assertJsonMissingPath('data')->assertDontSee('private DSN')->assertDontSee($f['usernames'][0])
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->getEmptyJson($f['read'])->assertOk()->assertJsonPath('data.counts.session_observed_services', 0)
            ->assertJsonPath('data.counts.unknown_services', 5);
    }

    public function test_automatic_reads_preserve_manual_opm_and_all_business_and_evidence_records(): void
    {
        $f = $this->fixture();
        $this->postJson($f['path'].'/observations', ['request_id' => (string) Str::uuid(), 'expected_version' => 1,
            'component_id' => 't1', 'kind' => 'status', 'observed_at' => $this->moment(90)->toISOString(), 'note' => 'Synthetic manual report', 'status' => 'fault'])->assertCreated();
        $this->postJson($f['path'].'/observations', ['request_id' => (string) Str::uuid(), 'expected_version' => 1,
            'component_id' => 't1', 'kind' => 'opm', 'observed_at' => $this->moment(90)->toISOString(), 'note' => 'Synthetic measured power',
            'measurement' => ['point' => 'input', 'port' => null, 'direction' => 'downstream', 'wavelength_nm' => 1490, 'received_dbm' => -19.5]])->assertCreated();
        $before = $this->storedRows($f['org']);
        $manualBefore = $this->getEmptyJson($f['path'].'/correlation')->assertOk()->json('data');
        $this->mockQuery(fn (array $input): array => $this->reply($input, [$f['bindings'][0] => ['signal' => 'session_observed']]));
        $this->getEmptyJson($f['read'])->assertOk()->assertJsonPath('data.counts.session_observed_services', 1);
        $this->assertSame($manualBefore, $this->getEmptyJson($f['path'].'/correlation')->assertOk()->json('data'));
        $this->assertSame($before, $this->storedRows($f['org']));
        Http::assertNothingSent();
    }

    public function test_noc_lookup_returns_only_the_current_saved_mapping_and_handles_release_and_archive(): void
    {
        $f = $this->fixture();
        $client = Mockery::mock(NocClient::class);
        $client->shouldNotReceive('query');
        $this->app->instance(NocClient::class, $client);
        $this->getEmptyJson($this->lookup($f, 0))->assertOk()->assertExactJson(['data' => [
            'topology_id' => $f['topology']['id'], 'version' => 1, 'topology_name' => $f['topology']['document']['name'],
            'component_id' => 't1', 'enclosure_id' => 'cabinet',
        ]]);
        $document = $f['topology']['document'];
        $document['assignments'] = array_values(array_filter($document['assignments'], fn (array $a): bool => $a['terminal'] !== 't1'));
        $this->at(110);
        $this->putJson($f['path'], ['expected_version' => 1, 'reason' => 'Synthetic unmap', 'document' => $document])->assertOk();
        $this->getEmptyJson($this->lookup($f, 0))->assertOk()->assertExactJson(['data' => null]);
        $this->getEmptyJson($this->lookup($f, 1))->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.component_id', 't2');
        $document['assignments'] = [];
        $this->putJson($f['path'], ['expected_version' => 2, 'reason' => 'Synthetic remove mappings', 'document' => $document])->assertOk();
        $this->postJson($f['path'].'/archive', ['expected_version' => 3, 'reason' => 'Synthetic archived route'])->assertOk();
        $this->getEmptyJson($this->lookup($f, 1))->assertOk()->assertExactJson(['data' => null]);
        $this->getEmptyJson($f['read'])->assertConflict();
        DB::table('observed_network_bindings')->where('id', $f['bindings'][0])->update(['released_at' => now()]);
        $this->getEmptyJson($this->lookup($f, 0))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_authenticated_read_uses_real_go_and_postgresql_for_scoped_source_evidence(): void
    {
        if (! getenv('MADN_NOC_TEST_READER_DSN') || ! is_executable((string) config('noc.binary'))) {
            $this->markTestSkipped('Isolated compiled NOC bridge and telemetry fixture are required.');
        }
        $this->travelBack();
        $this->baseTime = CarbonImmutable::now('UTC')->subSeconds(100)->startOfSecond();
        $f = $this->fixture();
        $host = DB::connection()->getConfig('host');
        $this->assertStringStartsWith('/', $host);
        $pdo = new \PDO('pgsql:host='.$host.';port='.DB::connection()->getConfig('port').';dbname=madn_telemetry_test', 'madnqa');
        $this->assertSame('madn_telemetry_test', $pdo->query('SELECT current_database()')->fetchColumn());
        $identityKey = base64_decode(config('noc.identity_key'), true);
        $this->assertSame(32, strlen($identityKey));
        $subscriber = fn (int $index): string => hash_hmac('sha256', json_encode([(string) $f['org'], $f['nas'], 'radius', 'subscriber', $f['usernames'][$index]], JSON_THROW_ON_ERROR), $identityKey);
        $insert = function (string $sql, array $values) use ($pdo): void {
            $pdo->prepare($sql)->execute($values);
        };
        try {
            $insert("INSERT INTO telemetry.polls (organization_id,nas_id,source,observed_at,state,reason,freshness_ms,max_gap_ms,payload_sha256,session_count,received_at) VALUES (?,?,'radius',?,'complete','',90000,90000,?,1,?)",
                [$f['org'], $f['nas'], $this->moment(99)->toISOString(), str_repeat('a', 64), $this->moment(99)->toISOString()]);
            $insert("INSERT INTO telemetry.session_samples (organization_id,nas_id,source,observed_at,session_key,subscriber_key,uptime_seconds,download_bytes,upload_bytes,sampled_at,started_at) VALUES (?,?,'radius',?,?,?,60,1024,512,?,?)",
                [$f['org'], $f['nas'], $this->moment(99)->toISOString(), str_repeat('d', 64), $subscriber(3), $this->moment(90)->toISOString(), $this->moment(30)->toISOString()]);
            foreach ([0 => 80, 2 => 85] as $index => $seconds) {
                $insert("INSERT INTO telemetry.closed_session_evidence (organization_id,nas_id,record_key,session_key,subscriber_key,evidence_sha256,started_at,stopped_at,duration_seconds,download_bytes,upload_bytes,terminate_cause,received_at) VALUES (?,?,?,?,?,?,?,?,50,1024,512,'lost-carrier',?)",
                    [$f['org'], $f['nas'], hash('sha256', 'synthetic-record-'.$index), hash('sha256', 'synthetic-session-'.$index), $subscriber($index), hash('sha256', 'synthetic-evidence-'.$index),
                        $this->moment(30)->toISOString(), $this->moment($seconds)->toISOString(), $this->moment($seconds + 1)->toISOString()]);
            }
            $response = $this->getEmptyJson($f['read'])->assertOk();
            $data = $response->json('data');
            $this->assertSame(5, $data['counts']['queried_services']);
            $this->assertSame(1, $data['counts']['session_observed_services']);
            $this->assertSame(2, $data['counts']['session_end_reported_services']);
            $this->assertSame(2, $data['counts']['unknown_services']);
            $candidate = collect($data['candidates'])->firstWhere('component_id', 'split');
            $this->assertNotNull($candidate);
            $this->assertSame('shared_session_end_indication', $candidate['kind']);
            $this->assertEqualsCanonicalizing([$f['subscriptions'][0], $f['subscriptions'][2]], $candidate['reported_service_ids']);
            $this->assertSame([$f['subscriptions'][3]], $candidate['observed_service_ids']);
            foreach ($f['usernames'] as $username) {
                $response->assertDontSee($username, false);
            }
            $response->assertDontSee('subscriber_key', false)->assertDontSee(config('noc.identity_key'), false);
            $this->getEmptyJson($f['path'].'/telemetry-correlation?source=routeros')->assertOk()
                ->assertJsonPath('data.counts.unknown_services', 5)->assertJsonPath('data.counts.session_end_reported_services', 0)
                ->assertJsonCount(0, 'data.candidates');
        } finally {
            foreach (['session_samples', 'polls', 'closed_session_evidence'] as $table) {
                $pdo->prepare('DELETE FROM telemetry.'.$table.' WHERE organization_id=?')->execute([$f['org']]);
            }
        }
    }

    private function mockQuery(callable $reply): void
    {
        $client = Mockery::mock(NocClient::class);
        $client->shouldReceive('query')->once()->andReturnUsing($reply);
        $this->app->instance(NocClient::class, $client);
    }

    private function reply(array $input, array $signals = []): array
    {
        $asOf = CarbonImmutable::parse($input['as_of']);
        $polls = [];
        $items = [];
        foreach ($input['bindings'] as $binding) {
            $polls[$binding['nas_id']] = ['nas_id' => $binding['nas_id'], 'state' => 'complete', 'reason' => '',
                'freshness' => 'fresh', 'observation_status' => 'observed', 'observed_at' => $asOf->subSecond()->toISOString(),
                'received_at' => $asOf->subSecond()->toISOString(), 'reported_rows' => count($input['bindings'])];
            $signal = $signals[$binding['ref']] ?? [];
            $value = $signal['signal'] ?? 'unknown';
            $at = $signal['at'] ?? 90;
            $at = $at instanceof CarbonImmutable ? $at : $this->moment($at);
            $items[] = ['ref' => $binding['ref'], 'signal' => $value,
                'quality' => match ($value) {
                    'session_observed' => 'observed', 'session_end_reported' => 'reported', default => 'unknown'
                },
                'reason' => $value === 'unknown' ? 'missing_session_evidence' : $value,
                'freshness' => $value === 'unknown' ? 'missing' : 'fresh',
                'observed_at' => $value === 'unknown' ? null : $at->toISOString(),
                'received_at' => $value === 'unknown' ? null : $asOf->subSecond()->toISOString(),
                'evidence_id' => $value === 'unknown' ? null : hash('sha256', $binding['ref'].':'.$value.':'.$at->toISOString()),
                'terminate_cause' => $value === 'session_end_reported' ? 'lost-carrier' : null];
        }

        return ['as_of' => $input['as_of'], 'polls' => array_values($polls), 'items' => $items];
    }

    private function changeContext(array $f, string $change): void
    {
        switch ($change) {
            case 'binding_released':
                DB::table('observed_network_bindings')->where('id', $f['bindings'][0])->update(['released_at' => now()]);
                break;
            case 'same_username_rebound':
                $row = (array) DB::table('observed_network_bindings')->where('id', $f['bindings'][0])->first();
                DB::table('observed_network_bindings')->where('id', $row['id'])->update(['released_at' => now()]);
                $row['id'] = (string) Str::uuid();
                $row['created_at'] = $row['observed_at'] = $row['updated_at'] = now();
                DB::table('observed_network_bindings')->insert($row);
                break;
            case 'binding_device_replaced':
                DB::table('observed_network_bindings')->where('id', $f['bindings'][0])->update(['serial' => 'SYNTHETIC-REPLACEMENT', 'acs_device_id' => 'SYNTHETIC-REPLACEMENT-DEVICE']);
                break;
            case 'customer_location_changed':
                $customer = (array) DB::table('customer_accounts')->where('id', $f['customer'])->first();
                $customer['id'] = (string) Str::uuid();
                DB::table('customer_accounts')->insert($customer);
                $location = (array) DB::table('service_locations')->where('id', $f['location'])->first();
                $location['id'] = (string) Str::uuid();
                $location['customer_id'] = $customer['id'];
                DB::table('service_locations')->insert($location);
                DB::table('subscriptions')->where('id', $f['subscriptions'][0])->update(['customer_id' => $customer['id'], 'location_id' => $location['id'], 'updated_at' => now()]);
                break;
            case 'subscription_cancelled':
                DB::table('subscriptions')->where('id', $f['subscriptions'][0])->update(['status' => 'cancelled', 'activated_at' => null, 'activation_intent_id' => null, 'updated_at' => now()]);
                break;
            case 'activation_changed':
                DB::table('subscriptions')->where('id', $f['subscriptions'][0])->update(['activated_at' => $this->moment(30), 'updated_at' => now()]);
                break;
            case 'topology_revised':
                $revision = (array) DB::table('network_topology_revisions')->where('topology_id', $f['topology']['id'])->where('version', 1)->first();
                $revision['version'] = 2;
                $revision['created_at'] = now();
                DB::table('network_topology_revisions')->insert($revision);
                DB::table('network_topologies')->where('id', $f['topology']['id'])->update(['version' => 2, 'updated_at' => now()]);
                break;
            case 'assignment_removed':
                DB::table('network_topology_assignments')->where('topology_id', $f['topology']['id'])->where('subscription_id', $f['subscriptions'][0])->delete();
                break;
            case 'topology_archived':
                DB::table('network_topology_assignments')->where('topology_id', $f['topology']['id'])->delete();
                DB::table('network_topologies')->where('id', $f['topology']['id'])->update(['archived_at' => now()]);
                break;
            default:
                $this->fail('Unknown synthetic context change.');
        }
    }

    private function storedRows(int $organization): array
    {
        $result = [];
        foreach (['network_topologies', 'network_topology_revisions', 'network_topology_assignments', 'network_topology_observations',
            'observed_network_bindings', 'subscriptions', 'network_intents', 'network_credentials', 'provisioning_outbox', 'invoices', 'payments', 'audit_events'] as $table) {
            $result[$table] = DB::table($table)->where('organization_id', $organization)->get()->map(fn (object $row): string => json_encode($row, JSON_THROW_ON_ERROR))->sort()->values()->all();
        }

        return $result;
    }

    private function fixture(): array
    {
        $this->at(0);
        $user = $this->user();
        $org = DB::table('organizations')->insertGetId(['name' => 'Synthetic telemetry topology QA', 'slug' => 'topology-telemetry-'.Str::lower(Str::random(10))]);
        DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $user->id, 'is_owner' => true]);
        $this->signIn($user);
        $base = "/api/v1/organizations/$org";
        $customer = $this->postJson($base.'/customers', ['name' => 'Synthetic topology customer', 'segment' => 'residential', 'phone' => null, 'email' => null])->assertCreated()->json('data.id');
        $location = $this->postJson("$base/customers/$customer/locations", ['label' => 'Synthetic site', 'address' => 'Synthetic address'])->assertCreated()->json('data.id');
        $product = $this->postJson($base.'/products', ['code' => 'telemetry-fixture', 'name' => 'Synthetic telemetry product',
            'billing_mode' => 'prepaid', 'access_type' => 'pppoe', 'monthly_price_idr' => 150000, 'download_kbps' => 10000, 'upload_kbps' => 5000,
            'installation_fee_idr' => 0, 'installation_timing' => 'free', 'available' => true])->assertCreated()->json('data.id');
        $first = $this->postJson("$base/customers/$customer/locations/$location/subscriptions", ['request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 1])->assertCreated()->json('data.id');
        $subscriptionRow = (array) DB::table('subscriptions')->where('id', $first)->first();
        $subscriptions = [$first];
        for ($i = 1; $i < 5; $i++) {
            $subscriptionRow['id'] = (string) Str::uuid();
            $subscriptionRow['request_id'] = (string) Str::uuid();
            DB::table('subscriptions')->insert($subscriptionRow);
            $subscriptions[] = $subscriptionRow['id'];
        }
        $domain = (string) Str::uuid();
        $nas = (string) Str::uuid();
        $pool = (string) Str::uuid();
        $mapping = (string) Str::uuid();
        DB::table('routing_domains')->insert(['id' => $domain, 'organization_id' => $org, 'name' => 'Synthetic telemetry domain', 'created_at' => now()]);
        DB::table('nas_devices')->insert(['id' => $nas, 'organization_id' => $org, 'domain_id' => $domain, 'name' => 'Synthetic telemetry NAS', 'auth_authority' => 'radius', 'created_at' => now()]);
        DB::table('ip_pools')->insert(['id' => $pool, 'organization_id' => $org, 'domain_id' => $domain, 'name' => 'Synthetic telemetry pool', 'network' => '192.0.2.0/24', 'created_at' => now()]);
        DB::table('network_profile_mappings')->insert(['id' => $mapping, 'organization_id' => $org, 'nas_id' => $nas, 'product_id' => $product, 'product_revision' => 1,
            'local_profile' => 'synthetic-telemetry', 'radius_group' => 'synthetic-telemetry', 'created_at' => now()]);
        $bindings = $usernames = [];
        foreach ($subscriptions as $i => $subscription) {
            $intent = (string) Str::uuid();
            $username = 'synthetic-telemetry-'.$i;
            DB::table('network_intents')->insert(['id' => $intent, 'organization_id' => $org, 'subscription_id' => $subscription, 'domain_id' => $domain,
                'nas_id' => $nas, 'pool_id' => $pool, 'mapping_id' => $mapping, 'ip_address' => '192.0.2.'.($i + 10), 'pppoe_username' => $username,
                'access_mode' => 'pppoe_fixed', 'auth_authority' => 'radius', 'version' => 1, 'desired_state' => 'enabled', 'created_at' => now(),
                'applied_version' => 1, 'applied_state' => 'enabled', 'applied_at' => now(), 'installation_confirmed_at' => now(),
                'installation_confirmed_by' => $user->id, 'installation_note' => 'Synthetic activation fixture', 'first_period' => 'prorata', 'activation_verified_at' => now()]);
            DB::table('subscriptions')->where('id', $subscription)->update(['status' => 'active', 'activated_at' => now(), 'activation_intent_id' => $intent]);
            $binding = (string) Str::uuid();
            DB::table('observed_network_bindings')->insert(['id' => $binding, 'organization_id' => $org, 'subscription_id' => $subscription, 'nas_id' => $nas,
                'pppoe_username' => $username, 'serial' => 'SYNTHETIC-TELEMETRY-'.$i, 'acs_device_id' => 'SYNTHETIC-TELEMETRY-DEVICE-'.$i,
                'observed_ip' => '192.0.2.'.($i + 10), 'note' => 'Synthetic confirmed binding', 'bound_by' => $user->id,
                'observed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $bindings[] = $binding;
            $usernames[] = $username;
        }
        $nodes = [
            ['id' => 'pon', 'label' => 'PON', 'kind' => 'root', 'enclosure_id' => 'cabinet'],
            ['id' => 'split', 'label' => 'Main PLC', 'kind' => 'splitter', 'enclosure_id' => 'cabinet', 'splitter_type' => 'plc', 'outputs' => [['port' => 'p1'], ['port' => 'p2'], ['port' => 'p3'], ['port' => 'p4']]],
            ['id' => 'branch', 'label' => 'Branch splitter', 'kind' => 'splitter', 'enclosure_id' => 'cabinet', 'splitter_type' => 'plc', 'outputs' => [['port' => 'p1'], ['port' => 'p2']]],
        ];
        $assignments = [];
        for ($i = 1; $i <= 5; $i++) {
            $nodes[] = ['id' => 't'.$i, 'label' => 'Terminal '.$i, 'kind' => 'terminal', 'enclosure_id' => 'cabinet'];
            $assignments[] = ['terminal' => 't'.$i, 'subscription_id' => $subscriptions[$i - 1]];
        }
        $links = [];
        foreach ([['pon', 'out', 'split'], ['split', 'p1', 'branch'], ['branch', 'p1', 't1'], ['branch', 'p2', 't2'], ['split', 'p2', 't3'], ['split', 'p3', 't4'], ['split', 'p4', 't5']] as $i => [$from, $port, $to]) {
            $links[] = ['id' => 'link'.$i, 'from' => $from, 'port' => $port, 'to' => $to, 'physical_length_m' => null, 'geometry' => null];
        }
        $document = ['name' => 'Synthetic telemetry PON', 'olt_ref' => 'synthetic-olt', 'pon_ref' => '1/1', 'root' => 'pon',
            'enclosures' => [['id' => 'cabinet', 'label' => 'Synthetic OLT', 'kind' => 'olt', 'latitude' => null, 'longitude' => null]],
            'nodes' => $nodes, 'links' => $links, 'assignments' => $assignments];
        $this->at(20);
        $topology = $this->postJson($base.'/network/topologies', ['request_id' => (string) Str::uuid(), 'reason' => 'Synthetic telemetry route', 'document' => $document])->assertCreated()->json('data');
        $path = $base.'/network/topologies/'.$topology['id'];
        $read = $path.'/telemetry-correlation?source=radius';
        $this->at(100);

        return compact('user', 'org', 'base', 'path', 'read', 'topology', 'subscriptions', 'bindings', 'usernames', 'nas', 'customer', 'location');
    }

    private function lookup(array $f, int $index): string
    {
        return $f['base'].'/noc/nas/'.$f['nas'].'/bindings/'.$f['bindings'][$index].'/topology';
    }

    private function at(int $seconds): void
    {
        $this->travelTo($this->moment($seconds));
    }

    private function moment(int $seconds): CarbonImmutable
    {
        return $this->baseTime->addSeconds($seconds);
    }

    private function user(): User
    {
        $user = User::create(['name' => 'Synthetic telemetry operator', 'phone' => '+62864'.random_int(10000000, 99999999), 'password' => Hash::make('synthetic-telemetry-password')]);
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
        $role = DB::table('organization_roles')->insertGetId(['organization_id' => $organization, 'name' => 'Synthetic telemetry reader', 'permissions' => json_encode($permissions), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('membership_roles')->insert(['organization_id' => $organization, 'membership_id' => $membership, 'role_id' => $role]);

        return $role;
    }

    private function getEmptyJson(string $uri): TestResponse
    {
        return $this->get($uri, ['Accept' => 'application/json']);
    }
}
