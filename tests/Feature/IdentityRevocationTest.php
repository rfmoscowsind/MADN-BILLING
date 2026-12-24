<?php

namespace Tests\Feature;

use App\Domain\Identity\IdentitySession;
use App\Http\Middleware\IdentitySessionValid;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class IdentityRevocationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
    }

    public function test_revocation_survives_session_row_reinsertion_and_remains_self_scoped(): void
    {
        $user = $this->user('+6286700000001');
        $other = $this->user('+6286700000002');
        $target = str_repeat('a', 40);
        $foreign = str_repeat('b', 40);
        config(['session.driver' => 'database']);
        $this->signedIn($user);
        $row = $this->sessionRow($user, $target);
        DB::table('sessions')->insert([$row, $this->sessionRow($other, $foreign)]);

        $this->assertProtectedRequestAllowed($user, $target, 1);
        $this->deleteJson('/api/v1/me/sessions/'.hash('sha256', $foreign))->assertNotFound();
        $this->assertDatabaseMissing('identity_session_revocations', ['user_id' => $other->id]);
        $this->deleteJson('/api/v1/me/sessions/'.hash('sha256', $target))->assertOk();
        $this->assertDatabaseHas('identity_session_revocations', [
            'user_id' => $user->id, 'session_ref' => hash('sha256', $target),
        ]);
        $this->assertDatabaseMissing('sessions', ['id' => $target]);

        // Model explicit old-payload recreation. The normal loaded database handler uses UPDATE 0 instead.
        DB::table('sessions')->insert($row);
        $this->getJson('/api/v1/me/sessions')->assertOk()
            ->assertJsonMissing(['id' => hash('sha256', $target)])
            ->assertJsonMissing(['id' => hash('sha256', $foreign)]);
        $this->deleteJson('/api/v1/me/sessions/'.hash('sha256', $target))->assertNotFound();
        $this->assertSame(1, DB::table('identity_session_revocations')->where('user_id', $user->id)->count());
        $this->assertSame(1, DB::table('audit_events')->where('event', 'identity.session_revoked')->where('actor_id', $user->id)->count());
        $this->assertDatabaseHas('sessions', ['id' => $foreign, 'user_id' => $other->id]);
        $this->assertProtectedRequestRejected($user, $target, 1);
        $this->assertProtectedRequestAllowed($user, str_repeat('c', 40), 1);
        $this->assertProtectedRequestAllowed($other, $foreign, 1);
    }

    public function test_revocation_does_not_expire_when_old_session_activity_is_rewritten(): void
    {
        $user = $this->user('+6286700000003');
        $target = str_repeat('d', 40);
        $row = $this->sessionRow($user, $target);
        DB::table('sessions')->insert($row);
        DB::transaction(fn () => IdentitySession::revoke($user, $target));

        $this->travel(3)->days();
        try {
            DB::table('sessions')->insert([...$row, 'last_activity' => now()->timestamp]);
            $this->assertProtectedRequestRejected($user, $target, 1);
            $this->assertDatabaseHas('identity_session_revocations', ['session_ref' => hash('sha256', $target)]);
        } finally {
            $this->travelBack();
        }
    }

    public function test_logout_rejects_reinserted_database_session_and_preserves_other_sessions(): void
    {
        $user = $this->user('+6286700000007');
        config(['session.driver' => 'database']);
        $this->withCredentials();
        $this->postJson('/api/v1/auth/login', ['phone' => $user->phone, 'password' => 'test-password-long'])->assertOk();
        $current = session()->getId();
        $row = (array) DB::table('sessions')->where('id', $current)->first();
        $this->assertSame($user->id, $row['user_id']);
        $other = str_repeat('h', 40);
        DB::table('sessions')->insert([...$row, 'id' => $other]);

        $this->withCookie(config('session.cookie'), $current)->postJson('/api/v1/auth/logout')->assertOk()->assertJsonPath('data', null);
        $this->assertGuest();
        $this->assertDatabaseMissing('sessions', ['id' => $current]);
        $this->assertDatabaseHas('identity_session_revocations', ['user_id' => $user->id, 'session_ref' => hash('sha256', $current)]);
        $this->assertDatabaseMissing('identity_session_revocations', ['session_ref' => hash('sha256', $other)]);
        $this->assertDatabaseHas('sessions', ['id' => $other, 'user_id' => $user->id]);

        DB::table('sessions')->insert($row);
        Auth::forgetGuards();
        $this->withCookie(config('session.cookie'), $current)->getJson('/api/v1/me')->assertUnauthorized();
        Auth::forgetGuards();
        $this->withCookie(config('session.cookie'), $other)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.id', $user->id);
    }

    public function test_logout_still_rotates_array_sessions_and_allows_fresh_login(): void
    {
        $user = $this->user('+6286700000008');
        $this->withCredentials();
        $this->postJson('/api/v1/auth/login', ['phone' => $user->phone, 'password' => 'test-password-long'])->assertOk();
        $current = session()->getId();
        $this->withCookie(config('session.cookie'), $current)->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertGuest();
        $this->assertDatabaseHas('identity_session_revocations', ['user_id' => $user->id, 'session_ref' => hash('sha256', $current)]);
        $this->assertNotSame($current, session()->getId());
        $this->withCookie(config('session.cookie'), session()->getId())
            ->postJson('/api/v1/auth/login', ['phone' => $user->phone, 'password' => 'test-password-long'])->assertOk();
        $this->withCookie(config('session.cookie'), session()->getId())
            ->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.id', $user->id);
    }

    public function test_populated_revocation_table_refuses_destructive_rollback(): void
    {
        $user = $this->user('+6286700000009');
        $id = str_repeat('i', 40);
        DB::table('sessions')->insert($this->sessionRow($user, $id));
        DB::transaction(fn () => IdentitySession::revoke($user, $id));
        $migration = require database_path('migrations/2026_12_20_000026_create_identity_session_revocations.php');

        try {
            $migration->down();
            $this->fail('Rollback removed a recorded revocation.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Preserve session revocation decisions', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasTable('identity_session_revocations'));
        $this->assertDatabaseHas('identity_session_revocations', ['session_ref' => hash('sha256', $id)]);
    }

    public function test_full_identity_invalidation_preserves_revocations_and_allows_only_new_session_version(): void
    {
        $user = $this->user('+6286700000004');
        $target = str_repeat('e', 40);
        DB::table('sessions')->insert($this->sessionRow($user, $target));
        DB::transaction(fn () => IdentitySession::revoke($user, $target));
        DB::transaction(function () use ($user): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            IdentitySession::invalidateAll($locked);
        });
        $user->refresh();

        $this->assertSame(2, $user->auth_version);
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->assertDatabaseHas('identity_session_revocations', ['session_ref' => hash('sha256', $target)]);
        $this->assertProtectedRequestRejected($user, str_repeat('f', 40), 1);
        $this->assertProtectedRequestRejected($user, $target, 2);
        $this->assertProtectedRequestAllowed($user, str_repeat('g', 40), 2);
    }

    public function test_login_identity_limit_is_shared_across_ips_and_normalized_phone_forms(): void
    {
        $phones = ['086700000005', '6286700000005', '+6286700000005', '086700000005', '+6286700000005'];
        foreach ($phones as $index => $phone) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.($index + 1)])
                ->postJson('/api/v1/auth/login', ['phone' => $phone, 'password' => 'wrong'])->assertUnprocessable();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20'])
            ->postJson('/api/v1/auth/login', ['phone' => '+6286700000005', 'password' => 'wrong'])->assertTooManyRequests();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20'])
            ->postJson('/api/v1/auth/login', ['phone' => '+6286700000006', 'password' => 'wrong'])->assertUnprocessable();

        $this->travel(61)->seconds();
        try {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20'])
                ->postJson('/api/v1/auth/login', ['phone' => '+6286700000005', 'password' => 'wrong'])->assertUnprocessable();
        } finally {
            $this->travelBack();
        }
    }

    public function test_login_ip_limit_still_covers_different_identities(): void
    {
        for ($index = 0; $index < 10; $index++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
                ->postJson('/api/v1/auth/login', ['phone' => '+62867000001'.str_pad((string) $index, 2, '0', STR_PAD_LEFT), 'password' => 'wrong'])
                ->assertUnprocessable();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->postJson('/api/v1/auth/login', ['phone' => '+6286700000199', 'password' => 'wrong'])->assertTooManyRequests();
    }

    private function sessionRow(User $user, string $id): array
    {
        return [
            'id' => $id, 'user_id' => $user->id,
            'payload' => base64_encode(json_encode(['auth_version' => $user->auth_version, 'mfa_authenticated' => false], JSON_THROW_ON_ERROR)),
            'last_activity' => now()->timestamp,
        ];
    }

    private function protectedRequest(User $user, string $id, int $version): Request
    {
        $session = new Store('identity-revocation-qa', new ArraySessionHandler(120), $id);
        $session->start();
        $session->put(['auth_version' => $version, 'mfa_authenticated' => false]);
        $request = Request::create('/api/v1/me');
        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    private function assertProtectedRequestAllowed(User $user, string $id, int $version): void
    {
        $response = (new IdentitySessionValid)->handle($this->protectedRequest($user, $id, $version), fn () => new Response('allowed'));
        $this->assertSame('allowed', $response->getContent());
    }

    private function assertProtectedRequestRejected(User $user, string $id, int $version): void
    {
        $called = false;
        try {
            (new IdentitySessionValid)->handle($this->protectedRequest($user, $id, $version), function () use (&$called): Response {
                $called = true;

                return new Response('unexpected');
            });
            $this->fail('The invalidated session reached protected handling.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(401, $exception->getStatusCode());
        }
        $this->assertFalse($called);
    }

    private function signedIn(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'mfa_authenticated' => false]);
    }

    private function user(string $phone): User
    {
        $user = User::create(['name' => 'Synthetic Revocation QA', 'phone' => $phone, 'password' => Hash::make('test-password-long')]);
        $user->forceFill(['phone_verified_at' => now()])->save();

        return $user;
    }
}
