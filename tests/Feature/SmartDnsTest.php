<?php

namespace Tests\Feature;

use App\Domain\Network\SmartDnsPolicy;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\IdentityCustomerFixtures;
use Tests\TestCase;

final class SmartDnsTest extends TestCase
{
    use DatabaseTransactions, IdentityCustomerFixtures;

    private function setupOwner(): array
    {
        Http::preventStrayRequests();
        Http::fake();
        $user = $this->identityUser(); $org = $this->identityOrg($user); $this->identitySignIn($user);
        [$customer, $location, $subscription] = $this->serviceFixture($org);
        return [$user, $org, $subscription, "/api/v1/organizations/$org"];
    }

    private function resolver(string $base, string $name): string
    {
        return $this->postJson($base.'/dns/resolvers', ['name' => $name, 'endpoint' => $name.'.example.test:53', 'role' => 'primary', 'enabled' => true])
            ->assertCreated()->json('data.id');
    }

    private function profile(string $base, string $subscription, string $mode = 'adblock'): string
    {
        return $this->putJson($base."/subscriptions/$subscription/dns-profile", ['mode' => $mode, 'enabled' => true])
            ->assertSuccessful()->json('data.id');
    }

    private function networkFixture(string $base, string $product): array
    {
        $tag = 'dns-net-'.Str::random(5);
        $domain = $this->postJson($base.'/network/domains', ['name' => $tag])->assertCreated()->json('data.id');
        $nas = $this->postJson($base.'/network/nas', ['name' => $tag, 'domain_id' => $domain, 'auth_authority' => 'local'])->assertCreated()->json('data.id');
        $pool = $this->postJson($base.'/network/pools', ['name' => $tag, 'domain_id' => $domain, 'network' => '192.0.2.0/24'])->assertCreated()->json('data.id');
        $mapping = $this->postJson($base.'/network/mappings', ['nas_id' => $nas, 'product_id' => $product, 'product_revision' => 1,
            'local_profile' => 'synthetic-'.$tag, 'radius_group' => 'synthetic-'.$tag])->assertCreated()->json('data.id');

        return ['nas_id' => $nas, 'pool_id' => $pool, 'mapping_id' => $mapping];
    }

    private function report(string $base, string $profile, string $resolver, int $version, string $mode): void
    {
        $policy = SmartDnsPolicy::forMode($mode);
        $this->postJson($base."/dns/profiles/$profile/resolver-syncs", ['resolver_id' => $resolver, 'version' => $version,
            'applied_policy' => $policy, 'digest' => SmartDnsPolicy::digest($policy)])->assertOk();
    }

    public function test_mode_validation_versioning_and_no_pppoe_provisioning_mutation(): void
    {
        [, $org, $sub, $base] = $this->setupOwner();
        $before = [];
        foreach (['subscriptions', 'network_intents', 'provisioning_outbox'] as $table) {
            $before[$table] = DB::table($table)->where('organization_id', $org)->orderBy('id')->get()->toJson();
        }
        $this->putJson($base."/subscriptions/$sub/dns-profile", ['mode' => 'made_up', 'enabled' => true])->assertUnprocessable();
        $first = $this->putJson($base."/subscriptions/$sub/dns-profile", ['mode' => 'adblock', 'enabled' => true])->assertCreated()->json('data');
        $this->putJson($base."/subscriptions/$sub/dns-profile", ['mode' => 'security_only', 'enabled' => true])->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.sync_state', 'pending');
        $this->putJson($base."/subscriptions/$sub/dns-profile", ['mode' => 'security_only', 'enabled' => true])->assertOk()->assertJsonPath('data.version', 2);
        $this->assertSame(1, $first['version']);
        foreach ($before as $table => $rows) $this->assertSame($rows, DB::table($table)->where('organization_id', $org)->orderBy('id')->get()->toJson(), $table.' must not change on DNS profile update');
        Http::assertNothingSent();
    }

    public function test_two_resolver_agreement_and_lagging_drift(): void
    {
        [, , $sub, $base] = $this->setupOwner();
        $first = $this->resolver($base, 'dns-a'); $second = $this->resolver($base, 'dns-b'); $profile = $this->profile($base, $sub);
        $this->report($base, $profile, $first, 1, 'adblock');
        $this->getJson($base.'/dns/profiles')->assertOk()->assertJsonPath('data.data.0.sync_state', 'drift');
        $this->report($base, $profile, $second, 1, 'adblock');
        $this->getJson($base.'/dns/profiles')->assertOk()->assertJsonPath('data.data.0.sync_state', 'synced');
        $this->putJson($base."/subscriptions/$sub/dns-profile", ['mode' => 'security_only', 'enabled' => true])->assertOk();
        $this->report($base, $profile, $first, 1, 'adblock');
        $this->getJson($base.'/dns/profiles')->assertOk()->assertJsonPath('data.data.0.sync_state', 'drift');
        $this->getJson($base."/dns/profiles/$profile/syncs")->assertOk()->assertJsonFragment(['state' => 'drift']);
        Http::assertNothingSent();
    }

    public function test_no_resolver_is_pending_and_reports_reason(): void
    {
        [, , $sub, $base] = $this->setupOwner();
        $profile = $this->profile($base, $sub);
        $this->getJson($base.'/dns/profiles')->assertOk()->assertJsonPath('data.data.0.sync_state', 'pending')->assertJsonPath('data.data.0.reason', 'no_resolver');
        $this->getJson($base."/subscriptions/$sub/dns-profile")->assertOk()->assertJsonPath('data.reason', 'no_resolver');
        Http::assertNothingSent();
    }

    public function test_digest_is_deterministic_and_resolver_report_replay_is_idempotent(): void
    {
        [, $org, $sub, $base] = $this->setupOwner();
        $resolver = $this->resolver($base, 'dns-one'); $profile = $this->profile($base, $sub);
        $policy = SmartDnsPolicy::forMode('security_adblock');
        $digest = SmartDnsPolicy::digest($policy);
        $this->assertSame($digest, SmartDnsPolicy::digest(SmartDnsPolicy::forMode('security_adblock')));
        $this->assertSame(64, strlen($digest));
        $payload = ['resolver_id' => $resolver, 'version' => 1, 'applied_policy' => $policy, 'digest' => $digest];
        $this->postJson($base."/dns/profiles/$profile/resolver-syncs", $payload)->assertOk();
        $this->postJson($base."/dns/profiles/$profile/resolver-syncs", $payload)->assertOk();
        $this->assertSame(1, DB::table('dns_profile_syncs')->where('organization_id', $org)->where('dns_profile_id', $profile)->count());
        Http::assertNothingSent();
    }

    public function test_source_identity_change_flags_old_mapping_and_reconcile_advances_profile(): void
    {
        [, $org, $sub, $base] = $this->setupOwner();
        $resolver = $this->resolver($base, 'dns-identity'); $profile = $this->profile($base, $sub);
        $this->report($base, $profile, $resolver, 1, 'adblock');
        $old = DB::table('dns_profiles')->where('id', $profile)->value('source_identity');
        $network = $this->networkFixture($base, DB::table('subscriptions')->where('id', $sub)->value('product_id'));
        $this->postJson($base."/subscriptions/$sub/installation-order", ['installation_fee_idr' => 0, 'installation_timing' => 'free', 'override_reason' => 'Synthetic DNS fixture'])
            ->assertCreated();
        $order = DB::table('installation_orders')->where('organization_id', $org)->where('subscription_id', $sub)->value('id');
        $this->postJson($base."/installation-orders/$order/approve", ['expected_version' => 1])->assertOk();
        $this->postJson($base."/subscriptions/$sub/network-intent", [...$network, 'ip_address' => '192.0.2.44', 'pppoe_username' => 'dns-test-identity'])
            ->assertCreated();
        $this->assertNotSame($old, SmartDnsPolicy::sourceIdentity($org, $sub));
        $this->postJson($base."/subscriptions/$sub/dns-profile/reconcile")->assertOk()->assertJsonPath('data.version', 2);
        $this->assertDatabaseHas('dns_profile_syncs', ['dns_profile_id' => $profile, 'state' => 'drift', 'last_error' => 'source identity changed']);
        Http::assertNothingSent();
    }

    public function test_permissions_and_cross_organization_are_enforced(): void
    {
        [$owner, $org, $sub, $base] = $this->setupOwner();
        $other = $this->identityUser(); $otherOrg = $this->identityOrg($other); $this->identitySignIn($other);
        $this->getJson($base."/subscriptions/$sub/dns-profile")->assertNotFound();
        $this->putJson($base."/subscriptions/$sub/dns-profile", ['mode' => 'adblock', 'enabled' => true])->assertNotFound();
        $this->identitySignIn($owner);
        $reader = $this->identityUser(); $this->memberFixture($org, $reader, ['dns.read']); $this->identitySignIn($reader);
        $this->getJson($base.'/dns/profiles')->assertOk();
        $this->postJson($base.'/dns/resolvers', ['name' => 'denied', 'endpoint' => 'dns.example.test:53', 'role' => 'primary', 'enabled' => true])->assertForbidden();
        $this->putJson($base."/subscriptions/$sub/dns-profile", ['mode' => 'adblock', 'enabled' => true])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_contract_capture_reads_dns_resolvers(): void
    {
        [, , , $base] = $this->setupOwner();
        $resolver = $this->resolver($base, 'coverage-resolver');
        $this->getJson($base.'/dns/resolvers')->assertOk()->assertJsonFragment(['id' => $resolver]);
        Http::assertNothingSent();
    }

}
