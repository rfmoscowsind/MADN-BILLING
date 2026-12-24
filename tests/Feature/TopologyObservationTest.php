<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class TopologyObservationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
        $this->at(0);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_authenticated_composed_permissions_and_tenant_scope_apply_to_all_evidence_routes(): void
    {
        $this->getEmptyJson('/api/v1/organizations/1/network/topologies/'.Str::uuid().'/observations')->assertUnauthorized();
        $f = $this->fixture();
        $member = $this->user();
        $role = $this->role($f['org'], $member, []);
        $this->signIn($member);
        $read = ['network.read', 'subscriptions.read', 'telemetry.read'];
        foreach ($read as $missing) {
            $this->permissions($role, [...array_values(array_diff($read, [$missing])), 'network.manage']);
            $this->getEmptyJson($f['path'].'/observations')->assertForbidden();
            $this->getEmptyJson($f['path'].'/correlation')->assertForbidden();
            $this->postJson($f['path'].'/observations', $this->statusReport('t1'))->assertForbidden();
        }
        $this->permissions($role, $read);
        $this->getEmptyJson($f['path'].'/observations')->assertOk()->assertJsonCount(0, 'data.items');
        $this->getEmptyJson($f['path'].'/correlation')->assertOk()->assertJsonPath('data.candidate_count', 0);
        $this->postJson($f['path'].'/observations', $this->statusReport('t1'))->assertForbidden();
        $foreign = $this->fixture();
        $this->signIn($f['user']);
        $wrong = $f['collection'].'/'.$foreign['topology']['id'];
        $this->getEmptyJson($wrong.'/observations')->assertNotFound();
        $this->getEmptyJson($wrong.'/correlation')->assertNotFound();
        $this->postJson($wrong.'/observations', $this->statusReport('t1'))->assertNotFound();
        $this->getEmptyJson($foreign['path'].'/observations')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_canonical_request_replay_is_actor_bound_and_preserves_immutable_evidence_and_audit(): void
    {
        $f = $this->fixture();
        $tables = ['subscriptions', 'network_intents', 'provisioning_outbox', 'invoices', 'payments', 'network_credentials', 'observed_network_bindings'];
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = DB::table($table)->orderBy($table === 'network_credentials' ? 'intent_id' : 'id')->get()->toJson();
        }
        $this->at(10);
        $input = $this->statusReport('t1');
        $input['note'] = '  Synthetic field note  ';
        $event = $this->postJson($f['path'].'/observations', $input)->assertCreated()
            ->assertJsonPath('data.source', 'manual_field_report')->assertJsonPath('data.status', 'fault')
            ->assertJsonPath('data.freshness', 'fresh')->assertJsonPath('data.applicability', 'current')
            ->assertJsonPath('data.note', 'Synthetic field note')->assertJsonPath('data.measurement', null)
            ->assertJsonMissingPath('data.service_context')->assertJsonMissingPath('data.request_hash')
            ->assertJsonMissingPath('data._eligible_services')->assertHeader('Cache-Control', 'no-store, private')->json('data');
        $same = $input;
        $same['request_id'] = strtoupper($input['request_id']);
        $same['observed_at'] = '2026-12-18T07:00:10+07:00';
        $same['note'] = trim($input['note']);
        $this->postJson($f['path'].'/observations', $same)->assertOk()->assertJsonPath('data.id', $event['id']);
        foreach (['note' => 'Changed note', 'status' => 'normal', 'component_id' => 't2'] as $key => $value) {
            $changed = $input;
            $changed[$key] = $value;
            $this->postJson($f['path'].'/observations', $changed)->assertConflict();
        }
        $otherActor = $this->user();
        $this->role($f['org'], $otherActor, ['network.read', 'subscriptions.read', 'telemetry.read', 'network.manage']);
        $this->signIn($otherActor);
        $this->postJson($f['path'].'/observations', $same)->assertConflict();
        $this->signIn($f['user']);
        $this->assertSame(1, DB::table('network_topology_observations')->where('topology_id', $f['topology']['id'])->count());
        $this->assertSame(1, DB::table('audit_events')->where('subject_id', $event['id'])->where('event', 'network.topology.observation_recorded')->count());
        $this->assertSqlRejected(fn () => DB::table('network_topology_observations')->where('id', $event['id'])->update(['note' => 'Rewrite']), '55000');
        $this->assertSqlRejected(fn () => DB::table('network_topology_observations')->where('id', $event['id'])->delete(), '55000');
        $row = (array) DB::table('network_topology_observations')->where('id', $event['id'])->first();
        unset($row['sequence']);
        $row['id'] = (string) Str::uuid();
        $row['request_id'] = (string) Str::uuid();
        $row['version'] = 999;
        $this->assertSqlRejected(fn () => DB::table('network_topology_observations')->insert($row), '23503');
        $row['version'] = 1;
        $row['status'] = 'offline';
        $this->assertSqlRejected(fn () => DB::table('network_topology_observations')->insert($row), '23514');
        foreach ($tables as $table) {
            $this->assertSame($before[$table], DB::table($table)->orderBy($table === 'network_credentials' ? 'intent_id' : 'id')->get()->toJson(), "$table changed during manual observation.");
        }
        Http::assertNothingSent();
    }

    public function test_strict_payload_timestamp_and_transport_validation_leave_no_partial_evidence(): void
    {
        $f = $this->fixture();
        $this->at(100);
        $base = $this->statusReport('t1');
        $badCases = [
            ['expected_version', 0], ['expected_version', '1'], ['request_id', 'invalid'], ['component_id', 'not-listed'],
            ['kind', 'online'], ['status', 'offline'], ['note', ' '], ['note', str_repeat('x', 501)],
            ['observed_at', '2026-12-18 00:01:00'], ['observed_at', '2026-02-30T00:00:00Z'],
            ['observed_at', '2026-12-18T00:01:41Z'], ['observed_at', '2026-12-17T23:59:59Z'],
        ];
        foreach ($badCases as [$field, $value]) {
            $bad = $base;
            $bad[$field] = $value;
            $this->postJson($f['path'].'/observations', $bad)->assertUnprocessable();
        }
        $this->at(200);
        $this->postJson($f['path'].'/observations', [...$base, 'measurement' => null])->assertUnprocessable();
        $this->postJson($f['path'].'/observations', [...$base, 'source' => 'collector'])->assertUnprocessable();
        $missing = $base;
        unset($missing['note']);
        $this->postJson($f['path'].'/observations', $missing)->assertUnprocessable();
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach (['{invalid', '[]', 'null', 'false'] as $raw) {
            $this->call('POST', $f['path'].'/observations', [], [], [], $headers, $raw)->assertUnprocessable();
        }
        $this->postJson($f['path'].'/observations?apply=true', $base)->assertUnprocessable();
        $json = json_encode($base, JSON_THROW_ON_ERROR);
        $this->call('POST', $f['path'].'/observations', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ACCEPT' => 'application/json'], $json)->assertUnprocessable();
        $this->at(300);
        $this->getEmptyJson($f['path'].'/observations?all_revisions=true')->assertUnprocessable();
        $this->getEmptyJson($f['path'].'/correlation?status=fault')->assertUnprocessable();
        $this->call('GET', $f['path'].'/observations', [], [], [], $headers, '{}')->assertUnprocessable();
        $this->call('GET', $f['path'].'/correlation', [], [], [], $headers, '{}')->assertUnprocessable();
        $this->assertSame(0, DB::table('network_topology_observations')->where('topology_id', $f['topology']['id'])->count());
        $limit = str_repeat(' ', 65536 - strlen($json)).$json;
        $this->call('POST', $f['path'].'/observations', [], [], [], $headers, $limit)->assertCreated();
        $this->call('POST', $f['path'].'/observations', [], [], [], $headers, ' '.$limit)->assertStatus(413);
        $this->assertSame(1, DB::table('network_topology_observations')->where('topology_id', $f['topology']['id'])->count());
    }

    public function test_opm_requires_a_real_port_and_explicit_valid_channel_without_inventing_faults(): void
    {
        $f = $this->fixture();
        $this->at(10);
        foreach ([['pon', 'output', 'out'], ['split', 'input', null], ['split', 'output', 'p1'], ['t1', 'input', null]] as [$node, $point, $port]) {
            $input = $this->opm($node, $point, $port);
            $this->postJson($f['path'].'/observations', $input)->assertCreated()
                ->assertJsonPath('data.status', null)->assertJsonPath('data.measurement.received_dbm', -8.8)
                ->assertJsonPath('data.measurement.direction', 'downstream')->assertJsonPath('data.measurement.wavelength_nm', 1490);
        }
        foreach ([['pon', 'input', null], ['t1', 'output', 'out'], ['split', 'output', 'missing'], ['split', 'input', 'p1']] as [$node, $point, $port]) {
            $this->postJson($f['path'].'/observations', $this->opm($node, $point, $port))->assertUnprocessable();
        }
        foreach ([['direction', 'both'], ['wavelength_nm', 399], ['wavelength_nm', 2001], ['wavelength_nm', '1490'], ['received_dbm', -100.1], ['received_dbm', 50.1], ['received_dbm', '-8.8'], ['port', null]] as [$field, $value]) {
            $input = $this->opm('split', 'output', 'p1');
            $input['measurement'][$field] = $value;
            $this->postJson($f['path'].'/observations', $input)->assertUnprocessable();
        }
        $extra = $this->opm('split', 'output', 'p1');
        $extra['measurement']['loss_db'] = 8.8;
        $this->postJson($f['path'].'/observations', $extra)->assertUnprocessable();
        $this->getEmptyJson($f['path'].'/correlation')->assertOk()->assertJsonCount(0, 'data.latest_statuses')->assertJsonCount(0, 'data.candidates')
            ->assertJsonPath('data.counts.reported_services', 0)->assertJsonPath('data.counts.unobserved_services', 5);
        $this->getEmptyJson($f['path'])->assertOk()->assertJsonMissingPath('data.document.measurements')->assertJsonMissingPath('data.document.loss_db');
    }

    public function test_latest_unknown_suppresses_fault_while_opm_does_not_and_freshness_boundary_is_explicit(): void
    {
        $f = $this->fixture();
        $this->at(100);
        $fault = $this->postJson($f['path'].'/observations', $this->statusReport('t1'))->assertCreated()->json('data.id');
        $this->at(101);
        $this->postJson($f['path'].'/observations', $this->opm('t1', 'input', null))->assertCreated();
        $response = $this->getEmptyJson($f['path'].'/correlation')->assertOk()->assertJsonCount(1, 'data.latest_statuses')
            ->assertJsonPath('data.latest_statuses.0.observation_id', $fault)->assertJsonPath('data.counts.reported_services', 1)->json('data');
        $this->assertSame([$fault], $response['candidates'][0]['evidence_ids']);
        $this->at(1000);
        $this->getEmptyJson($f['path'].'/correlation')->assertOk()->assertJsonPath('data.latest_statuses.0.freshness', 'fresh')->assertJsonPath('data.candidate_count', 1);
        $this->at(1001);
        $this->getEmptyJson($f['path'].'/correlation')->assertOk()->assertJsonPath('data.latest_statuses.0.freshness', 'stale')
            ->assertJsonPath('data.counts.stale_statuses', 1)->assertJsonPath('data.counts.reported_services', 0)->assertJsonPath('data.candidate_count', 0);
        $this->postJson($f['path'].'/observations', $this->statusReport('t1', 'fault'))->assertCreated();
        $this->at(1002);
        $unknown = $this->postJson($f['path'].'/observations', $this->statusReport('t1', 'unknown'))->assertCreated()->json('data.id');
        $this->getEmptyJson($f['path'].'/correlation')->assertOk()->assertJsonPath('data.latest_statuses.0.observation_id', $unknown)
            ->assertJsonPath('data.latest_statuses.0.status', 'unknown')->assertJsonPath('data.counts.reported_services', 0)
            ->assertJsonPath('data.counts.unobserved_services', 5)->assertJsonPath('data.candidate_count', 0);
    }

    public function test_shared_path_requires_distinct_branches_uses_latest_viable_window_and_preserves_counterevidence(): void
    {
        $f = $this->fixture();
        $this->at(100);
        $this->postJson($f['path'].'/observations', $this->statusReport('t1'))->assertCreated();
        $this->at(110);
        $old = $this->postJson($f['path'].'/observations', $this->statusReport('t2'))->assertCreated()->json('data.id');
        $sameBranch = $this->getEmptyJson($f['path'].'/correlation')->assertOk()->json('data');
        $this->assertCount(1, $sameBranch['candidates']);
        $this->assertSame('branch', $sameBranch['candidates'][0]['component_id']);
        $this->assertSame('shared_path_indication', $sameBranch['candidates'][0]['kind']);
        $this->at(500);
        $second = $this->postJson($f['path'].'/observations', $this->statusReport('t3', 'los'))->assertCreated()->json('data.id');
        $separated = $this->getEmptyJson($f['path'].'/correlation')->assertOk()->json('data.candidates');
        $this->assertNotContains('split', array_column($separated, 'component_id'));
        $this->at(600);
        $first = $this->postJson($f['path'].'/observations', $this->statusReport('t1'))->assertCreated()->json('data.id');
        $this->at(601);
        $this->postJson($f['path'].'/observations', $this->statusReport('t4', 'normal'))->assertCreated();
        $data = $this->getEmptyJson($f['path'].'/correlation')->assertOk()->json('data');
        $candidate = collect($data['candidates'])->firstWhere('component_id', 'split');
        $this->assertNotNull($candidate);
        $this->assertEqualsCanonicalizing([$first, $second], $candidate['evidence_ids']);
        $this->assertNotContains($old, $candidate['evidence_ids']);
        $this->assertSame('indication', $candidate['conclusion']);
        $this->assertEqualsCanonicalizing($f['subscriptions'], $candidate['mapped_service_ids']);
        $this->assertEqualsCanonicalizing(array_slice($f['subscriptions'], 0, 3), $candidate['reported_service_ids']);
        $this->assertSame([$f['subscriptions'][3]], $candidate['normal_service_ids']);
        $this->assertSame([$f['subscriptions'][4]], $candidate['unobserved_service_ids']);
        $this->assertSame(3, $data['counts']['reported_services']);
        $this->assertSame(1, $data['counts']['normal_services']);
        $this->assertSame(1, $data['counts']['unobserved_services']);
        $this->assertEqualsCanonicalizing($candidate['mapped_service_ids'], [...$candidate['reported_service_ids'], ...$candidate['normal_service_ids'], ...$candidate['unobserved_service_ids']]);
    }

    public function test_component_fault_only_marks_downstream_services_as_potentially_affected_and_normal_evidence_survives(): void
    {
        $f = $this->fixture();
        $this->at(20);
        $this->postJson($f['path'].'/observations', $this->statusReport('split'))->assertCreated();
        $this->postJson($f['path'].'/observations', $this->statusReport('t4', 'normal'))->assertCreated();
        $data = $this->getEmptyJson($f['path'].'/correlation')->assertOk()->json('data');
        $this->assertCount(1, $data['candidates']);
        $candidate = $data['candidates'][0];
        $this->assertSame('reported_component_fault', $candidate['kind']);
        $this->assertEqualsCanonicalizing($f['subscriptions'], $candidate['mapped_service_ids']);
        $this->assertSame([], $candidate['reported_service_ids']);
        $this->assertSame([$f['subscriptions'][3]], $candidate['normal_service_ids']);
        $this->assertCount(4, $candidate['unobserved_service_ids']);
        $this->assertSame(0, $data['counts']['reported_services']);
        $this->assertSame('indication', $candidate['conclusion']);
    }

    public function test_binding_refresh_preserves_evidence_but_release_replacement_and_prebinding_time_are_protected(): void
    {
        $f = $this->fixture();
        $binding = $this->binding($f, $f['subscriptions'][0]);
        $this->at(10);
        $status = $this->postJson($f['path'].'/observations', $this->statusReport('t1'))->assertCreated()->json('data.id');
        $opm = $this->postJson($f['path'].'/observations', $this->opm('t1', 'input', null))->assertCreated()->json('data.id');
        $component = $this->postJson($f['path'].'/observations', $this->statusReport('split'))->assertCreated()->json('data.id');
        $this->at(15);
        DB::table('observed_network_bindings')->where('id', $binding)->update(['observed_at' => now(), 'updated_at' => now()]);
        $this->assertSame('current', $this->events($f)[$status]['applicability']);
        $this->at(20);
        DB::table('observed_network_bindings')->where('id', $binding)->update(['released_at' => now(), 'released_by' => $f['user']->id, 'release_reason' => 'Synthetic release']);
        $events = $this->events($f);
        foreach ([$status, $opm] as $id) {
            $this->assertSame('identity_changed', $events[$id]['applicability']);
            $this->assertNull($events[$id]['status']);
            $this->assertNull($events[$id]['measurement']);
            $this->assertNull($events[$id]['note']);
        }
        $this->assertSame('current', $events[$component]['applicability']);
        $this->assertSame('fault', $events[$component]['status']);
        $this->assertSame(1, $events[$component]['excluded_service_count']);
        $data = $this->getEmptyJson($f['path'].'/correlation')->assertOk()->json('data');
        $this->assertSame(0, $data['counts']['reported_services']);
        $this->assertNotContains($f['subscriptions'][0], $data['candidates'][0]['mapped_service_ids']);
        $this->at(30);
        $this->binding($f, $f['subscriptions'][0]);
        $bad = $this->statusReport('t1');
        $bad['observed_at'] = '2026-12-18T00:00:29Z';
        $this->postJson($f['path'].'/observations', $bad)->assertUnprocessable()->assertJsonValidationErrors('observed_at', 'error.fields');
        $this->at(31);
        $new = $this->postJson($f['path'].'/observations', $this->statusReport('t1', 'normal'))->assertCreated()->json('data.id');
        $events = $this->events($f);
        $this->assertSame('identity_changed', $events[$status]['applicability']);
        $this->assertSame('current', $events[$new]['applicability']);
        $this->assertSame('normal', $events[$new]['status']);
    }

    public function test_unbound_evidence_never_resurrects_after_a_binding_is_created_then_released(): void
    {
        $f = $this->fixture();
        $this->at(10);
        $old = $this->postJson($f['path'].'/observations', $this->statusReport('t1'))->assertCreated()->json('data.id');
        $this->at(20);
        $binding = $this->binding($f, $f['subscriptions'][0]);
        $this->assertSame('identity_changed', $this->events($f)[$old]['applicability']);
        $this->at(30);
        DB::table('observed_network_bindings')->where('id', $binding)->update(['released_at' => now(), 'released_by' => $f['user']->id, 'release_reason' => 'Synthetic release']);
        $this->assertSame('identity_changed', $this->events($f)[$old]['applicability']);
        $this->getEmptyJson($f['path'].'/correlation')->assertOk()->assertJsonPath('data.candidate_count', 0)->assertJsonPath('data.counts.reported_services', 0);
        $beforeRelease = $this->statusReport('t1');
        $beforeRelease['observed_at'] = '2026-12-18T00:00:25Z';
        $this->postJson($f['path'].'/observations', $beforeRelease)->assertUnprocessable();
        $this->at(31);
        $this->postJson($f['path'].'/observations', $this->statusReport('t1', 'normal'))->assertCreated()->assertJsonPath('data.applicability', 'current');
    }

    public function test_customer_location_or_commercial_status_changes_invalidate_old_terminal_evidence(): void
    {
        $f = $this->fixture();
        $this->at(10);
        $event = $this->postJson($f['path'].'/observations', $this->statusReport('t1'))->assertCreated()->json('data.id');
        $this->at(20);
        $location = $this->postJson($f['base'].'/customers/'.$f['customer'].'/locations', ['label' => 'New synthetic location', 'address' => 'Synthetic relocation'])->assertCreated()->json('data.id');
        DB::table('subscriptions')->where('id', $f['subscriptions'][0])->update(['location_id' => $location, 'updated_at' => now()]);
        $this->assertSame('identity_changed', $this->events($f)[$event]['applicability']);
        $this->getEmptyJson($f['path'].'/correlation')->assertOk()->assertJsonPath('data.counts.reported_services', 0);
        $this->at(30);
        $event = $this->postJson($f['path'].'/observations', $this->statusReport('t1'))->assertCreated()->json('data.id');
        $this->at(40);
        $customer = $this->postJson($f['base'].'/customers', ['name' => 'New synthetic owner', 'segment' => 'residential', 'phone' => null, 'email' => null])->assertCreated()->json('data.id');
        $location = $this->postJson($f['base'].'/customers/'.$customer.'/locations', ['label' => 'New owner location', 'address' => 'Synthetic owner change'])->assertCreated()->json('data.id');
        DB::table('subscriptions')->where('id', $f['subscriptions'][0])->update(['customer_id' => $customer, 'location_id' => $location, 'updated_at' => now()]);
        $this->assertSame('identity_changed', $this->events($f)[$event]['applicability']);
        $this->at(50);
        $event = $this->postJson($f['path'].'/observations', $this->statusReport('t1'))->assertCreated()->json('data.id');
        $this->at(60);
        DB::table('subscriptions')->where('id', $f['subscriptions'][0])->update(['status' => 'cancelled', 'activated_at' => null, 'activation_intent_id' => null, 'updated_at' => now()]);
        $this->assertSame('identity_changed', $this->events($f)[$event]['applicability']);
        $this->getEmptyJson($f['path'].'/correlation')->assertOk()->assertJsonPath('data.counts.mapped_services', 4)->assertJsonPath('data.candidate_count', 0);
    }

    public function test_observation_pages_have_a_frozen_insertion_boundary_and_scoped_revision_cursor(): void
    {
        $f = $this->fixture();
        $this->at(100);
        $ids = [];
        for ($i = 0; $i < 53; $i++) {
            $this->at(100 + $i * 3);
            $ids[] = $this->postJson($f['path'].'/observations', $this->statusReport('t1', 'unknown'))->assertCreated()->json('data.id');
        }
        $first = $this->getEmptyJson($f['path'].'/observations')->assertOk()->assertJsonCount(50, 'data.items')->json('data');
        $this->assertNotNull($first['next_cursor']);
        $backdated = $this->statusReport('t1', 'fault');
        $backdated['observed_at'] = '2026-12-18T00:00:50Z';
        // Same recorded_at as page one, but inserted later. Timestamp-only pagination would leak it.
        $late = $this->postJson($f['path'].'/observations', $backdated)->assertCreated()->json('data.id');
        $cursor = rawurlencode($first['next_cursor']);
        $second = $this->getEmptyJson($f['path'].'/observations?cursor='.$cursor)->assertOk()->assertJsonCount(3, 'data.items')->json('data');
        $all = [...array_column($first['items'], 'id'), ...array_column($second['items'], 'id')];
        $this->assertSame($first['as_of'], $second['as_of']);
        $this->assertNull($second['next_cursor']);
        $this->assertCount(53, array_unique($all));
        $this->assertEqualsCanonicalizing($ids, $all);
        $this->assertNotContains($late, $all);
        $this->getEmptyJson($f['path'].'/observations?cursor=invalid')->assertUnprocessable();
        $this->getEmptyJson($f['path'].'/observations?cursor=')->assertUnprocessable();
        $this->getEmptyJson($f['path'].'/observations?cursor='.str_repeat('x', 4097))->assertUnprocessable();
        $other = $f['topology']['document'];
        $other['pon_ref'] = '1/2';
        $other['assignments'] = [];
        $otherId = $this->postJson($f['collection'], ['request_id' => (string) Str::uuid(), 'reason' => 'Other synthetic PON', 'document' => $other])->assertCreated()->json('data.id');
        $this->getEmptyJson($f['collection'].'/'.$otherId.'/observations?cursor='.$cursor)->assertUnprocessable();
        $this->at(300);
        $changed = $f['topology']['document'];
        $changed['enclosures'][0]['latitude'] = 0;
        $changed['enclosures'][0]['longitude'] = 0;
        $this->putJson($f['path'], ['expected_version' => 1, 'reason' => 'Geometry-only revision', 'document' => $changed])->assertOk()->assertJsonPath('data.version', 2);
        $this->getEmptyJson($f['path'].'/observations?cursor='.$cursor)->assertUnprocessable();
        $this->getEmptyJson($f['path'].'/observations')->assertOk()->assertJsonCount(0, 'data.items');
        $this->getEmptyJson($f['path'].'/correlation')->assertOk()->assertJsonCount(0, 'data.latest_statuses')->assertJsonPath('data.candidate_count', 0);
        $this->assertSame(54, DB::table('network_topology_observations')->where('topology_id', $f['topology']['id'])->count());
    }

    public function test_replayed_or_new_observations_cannot_target_stale_versions_or_archived_topologies(): void
    {
        $f = $this->fixture();
        $this->at(10);
        $input = $this->statusReport('t1');
        $this->postJson($f['path'].'/observations', $input)->assertCreated();
        $this->at(20);
        $document = $f['topology']['document'];
        $document['assignments'] = [];
        $this->putJson($f['path'], ['expected_version' => 1, 'reason' => 'Unmap documented services', 'document' => $document])->assertOk()->assertJsonPath('data.version', 2);
        $this->postJson($f['path'].'/observations', $input)->assertConflict();
        $this->postJson($f['path'].'/observations', $this->statusReport('t1'))->assertConflict();
        $v2 = $this->statusReport('t1');
        $v2['expected_version'] = 2;
        $v2['observed_at'] = '2026-12-18T00:00:19Z';
        $this->postJson($f['path'].'/observations', $v2)->assertUnprocessable();
        $v2['observed_at'] = now()->toISOString();
        $this->postJson($f['path'].'/observations', $v2)->assertCreated()->assertJsonPath('data.applicability', 'current');
        $this->at(30);
        $this->postJson($f['path'].'/archive', ['expected_version' => 2, 'reason' => 'Retire synthetic graph'])->assertOk()->assertJsonPath('data.version', 3);
        $v2['expected_version'] = 3;
        $this->postJson($f['path'].'/observations', $v2)->assertConflict();
        $this->getEmptyJson($f['path'].'/observations')->assertOk()->assertJsonCount(0, 'data.items');
        $this->assertSame(2, DB::table('network_topology_observations')->where('topology_id', $f['topology']['id'])->count());
    }

    public function test_revision_boundaries_preserve_microseconds_in_recording_and_replacement(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-18T00:00:00.500000Z'));
        $f = $this->fixture();
        $this->at(1);
        $input = $this->statusReport('t1');
        $input['observed_at'] = '2026-12-18T00:00:00.499999Z';
        $this->postJson($f['path'].'/observations', $input)->assertUnprocessable()->assertJsonValidationErrors('observed_at', 'error.fields');
        $input['observed_at'] = '2026-12-18T00:00:00.500000Z';
        $this->postJson($f['path'].'/observations', $input)->assertCreated();
        $this->travelTo(CarbonImmutable::parse('2026-12-18T00:00:10.500000Z'));
        $document = $f['topology']['document'];
        $document['name'] = 'Precise revision boundary';
        $this->putJson($f['path'], ['expected_version' => 1, 'reason' => 'Precise synthetic update', 'document' => $document])->assertOk();
        $this->at(11);
        $input = $this->statusReport('t1');
        $input['expected_version'] = 2;
        $input['observed_at'] = '2026-12-18T00:00:10.499999Z';
        $this->postJson($f['path'].'/observations', $input)->assertUnprocessable()->assertJsonValidationErrors('observed_at', 'error.fields');
        $input['observed_at'] = '2026-12-18T00:00:10.500000Z';
        $this->postJson($f['path'].'/observations', $input)->assertCreated();
    }

    private function at(int $seconds): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-18T00:00:00Z')->addSeconds($seconds));
    }

    private function events(array $fixture): array
    {
        return array_column($this->getEmptyJson($fixture['path'].'/observations')->assertOk()->json('data.items'), null, 'id');
    }

    private function statusReport(string $component, string $status = 'fault'): array
    {
        return ['request_id' => (string) Str::uuid(), 'expected_version' => 1, 'component_id' => $component,
            'kind' => 'status', 'observed_at' => now()->toISOString(), 'note' => 'Synthetic field observation', 'status' => $status];
    }

    private function opm(string $component, string $point, ?string $port): array
    {
        $input = $this->statusReport($component);
        unset($input['status']);
        $input['kind'] = 'opm';
        $input['measurement'] = ['point' => $point, 'port' => $port, 'direction' => 'downstream', 'wavelength_nm' => 1490, 'received_dbm' => -8.8];

        return $input;
    }

    private function fixture(): array
    {
        $user = $this->user();
        $org = DB::table('organizations')->insertGetId(['name' => 'Synthetic field QA', 'slug' => 'field-'.Str::lower(Str::random(12))]);
        DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $user->id, 'is_owner' => true]);
        $this->signIn($user);
        $base = "/api/v1/organizations/$org";
        $customer = $this->postJson($base.'/customers', ['name' => 'Synthetic private field customer', 'segment' => 'residential', 'phone' => null, 'email' => null])->assertCreated()->json('data.id');
        $location = $this->postJson("$base/customers/$customer/locations", ['label' => 'Synthetic site', 'address' => 'Synthetic address'])->assertCreated()->json('data.id');
        $product = $this->postJson($base.'/products', [
            'code' => 'field-fixture', 'name' => 'Synthetic field product', 'billing_mode' => 'prepaid', 'access_type' => 'pppoe',
            'monthly_price_idr' => 150000, 'download_kbps' => 10000, 'upload_kbps' => 5000,
            'installation_fee_idr' => 0, 'installation_timing' => 'free', 'available' => true,
        ])->assertCreated()->json('data.id');
        $first = $this->postJson("$base/customers/$customer/locations/$location/subscriptions", ['request_id' => (string) Str::uuid(), 'product_id' => $product, 'product_revision' => 1])->assertCreated()->json('data.id');
        $row = (array) DB::table('subscriptions')->where('id', $first)->first();
        $subscriptions = [$first];
        for ($i = 1; $i < 5; $i++) {
            $row['id'] = (string) Str::uuid();
            $row['request_id'] = (string) Str::uuid();
            DB::table('subscriptions')->insert($row);
            $subscriptions[] = $row['id'];
        }
        $domain = (string) Str::uuid();
        $nas = (string) Str::uuid();
        $pool = (string) Str::uuid();
        $mapping = (string) Str::uuid();
        DB::table('routing_domains')->insert(['id' => $domain, 'organization_id' => $org, 'name' => 'Synthetic field domain', 'created_at' => now()]);
        DB::table('nas_devices')->insert(['id' => $nas, 'organization_id' => $org, 'domain_id' => $domain, 'name' => 'Synthetic field NAS', 'auth_authority' => 'radius', 'created_at' => now()]);
        DB::table('ip_pools')->insert(['id' => $pool, 'organization_id' => $org, 'domain_id' => $domain, 'name' => 'Synthetic field pool', 'network' => '192.0.2.0/24', 'created_at' => now()]);
        DB::table('network_profile_mappings')->insert(['id' => $mapping, 'organization_id' => $org, 'nas_id' => $nas, 'product_id' => $product, 'product_revision' => 1,
            'local_profile' => 'synthetic-field', 'radius_group' => 'synthetic-field', 'created_at' => now()]);
        foreach ($subscriptions as $index => $subscription) {
            $intent = (string) Str::uuid();
            DB::table('network_intents')->insert(['id' => $intent, 'organization_id' => $org, 'subscription_id' => $subscription,
                'domain_id' => $domain, 'nas_id' => $nas, 'pool_id' => $pool, 'mapping_id' => $mapping,
                'ip_address' => '192.0.2.'.($index + 10), 'pppoe_username' => 'synthetic-field-'.$index, 'access_mode' => 'pppoe_fixed',
                'auth_authority' => 'radius', 'version' => 1, 'desired_state' => 'enabled', 'created_at' => now(),
                'applied_version' => 1, 'applied_state' => 'enabled', 'applied_at' => now(), 'installation_confirmed_at' => now(),
                'installation_confirmed_by' => $user->id, 'installation_note' => 'Synthetic activation fixture', 'first_period' => 'prorata', 'activation_verified_at' => now()]);
            DB::table('subscriptions')->where('id', $subscription)->update(['status' => 'active', 'activated_at' => now(), 'activation_intent_id' => $intent]);
        }
        $document = $this->document($subscriptions);
        $collection = $base.'/network/topologies';
        $topology = $this->postJson($collection, ['request_id' => (string) Str::uuid(), 'reason' => 'Synthetic field survey', 'document' => $document])->assertCreated()->json('data');
        $path = $collection.'/'.$topology['id'];

        return compact('user', 'org', 'base', 'collection', 'path', 'topology', 'subscriptions', 'customer');
    }

    private function document(array $subscriptions): array
    {
        $nodes = [
            ['id' => 'pon', 'label' => 'PON', 'kind' => 'root', 'enclosure_id' => 'cabinet'],
            ['id' => 'split', 'label' => 'Main PLC', 'kind' => 'splitter', 'enclosure_id' => 'cabinet', 'splitter_type' => 'plc', 'outputs' => [['port' => 'p1'], ['port' => 'p2'], ['port' => 'p3'], ['port' => 'p4']]],
            ['id' => 'branch', 'label' => 'Branch FBT', 'kind' => 'splitter', 'enclosure_id' => 'cabinet', 'splitter_type' => 'fbt', 'outputs' => [['port' => 'low', 'ratio_percent' => 5], ['port' => 'high', 'ratio_percent' => 95]]],
        ];
        $assignments = [];
        for ($i = 1; $i <= 5; $i++) {
            $nodes[] = ['id' => 't'.$i, 'label' => 'Terminal '.$i, 'kind' => 'terminal', 'enclosure_id' => 'cabinet'];
            $assignments[] = ['terminal' => 't'.$i, 'subscription_id' => $subscriptions[$i - 1]];
        }
        $links = [];
        foreach ([['pon', 'out', 'split'], ['split', 'p1', 'branch'], ['branch', 'low', 't1'], ['branch', 'high', 't2'], ['split', 'p2', 't3'], ['split', 'p3', 't4'], ['split', 'p4', 't5']] as $i => [$from, $port, $to]) {
            $links[] = ['id' => 'link'.$i, 'from' => $from, 'port' => $port, 'to' => $to, 'physical_length_m' => null, 'geometry' => null];
        }

        return ['name' => 'Synthetic evidence PON', 'olt_ref' => 'synthetic-olt', 'pon_ref' => '1/1', 'root' => 'pon',
            'enclosures' => [['id' => 'cabinet', 'label' => 'Synthetic OLT', 'kind' => 'olt', 'latitude' => null, 'longitude' => null]],
            'nodes' => $nodes, 'links' => $links, 'assignments' => $assignments];
    }

    private function binding(array $fixture, string $subscription): string
    {
        $id = (string) Str::uuid();
        $domain = $this->postJson($fixture['base'].'/network/domains', ['name' => 'Synthetic domain '.Str::random(8)])->assertCreated()->json('data.id');
        $nas = $this->postJson($fixture['base'].'/network/nas', ['name' => 'Synthetic NAS '.Str::random(8), 'domain_id' => $domain, 'auth_authority' => 'radius'])->assertCreated()->json('data.id');
        DB::table('observed_network_bindings')->insert([
            'id' => $id, 'organization_id' => $fixture['org'], 'subscription_id' => $subscription, 'nas_id' => $nas,
            'pppoe_username' => 'fixture-'.Str::lower(Str::random(12)), 'serial' => 'SYNTHETIC-'.Str::random(12), 'acs_device_id' => 'SYNTHETIC-DEVICE-'.Str::random(12),
            'observed_ip' => '192.0.2.10', 'note' => 'Synthetic binding only', 'bound_by' => $fixture['user']->id,
            'observed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function user(): User
    {
        $user = User::create(['name' => 'Synthetic field operator', 'phone' => '+62863'.random_int(10000000, 99999999), 'password' => Hash::make('synthetic-field-password')]);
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
        $role = DB::table('organization_roles')->insertGetId(['organization_id' => $organization, 'name' => 'Field role '.Str::random(8), 'permissions' => json_encode($permissions), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('membership_roles')->insert(['organization_id' => $organization, 'membership_id' => $membership, 'role_id' => $role]);

        return $role;
    }

    private function permissions(int $role, array $permissions): void
    {
        DB::table('organization_roles')->where('id', $role)->update(['permissions' => json_encode($permissions)]);
    }

    private function getEmptyJson(string $uri): TestResponse
    {
        return $this->get($uri, ['Accept' => 'application/json']);
    }

    private function assertSqlRejected(callable $operation, string $state): void
    {
        try {
            DB::transaction($operation);
            $this->fail('PostgreSQL accepted mutation of immutable field evidence.');
        } catch (QueryException $exception) {
            $this->assertSame($state, $exception->getCode());
        }
    }
}
