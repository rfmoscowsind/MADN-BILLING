<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\IdentitySession;
use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess;
use App\Domain\Identity\Registration;
use App\Domain\Identity\Totp;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AuthController
{
    public function register(Request $request): JsonResponse
    {
        abort_if(Auth::check(), 409, 'Already authenticated.');
        abort_unless(config('identity.public_registration'), 403);

        $user = DB::transaction(function () use ($request): User {
            $user = Registration::create($request->only('name', 'phone', 'email', 'password', 'password_confirmation'));
            Audit::record('identity.registered', $user->id, subjectId: $user->id);

            return $user;
        });

        IdentitySession::establish($request, $user);

        return $this->identityResponse($request, 201);
    }

    public function login(Request $request): JsonResponse
    {
        abort_if(Auth::check(), 409, 'Already authenticated.');

        $request->merge(['phone' => Registration::normalizePhone($request->input('phone'))]);
        $credentials = $request->validate([
            'phone' => Registration::phoneRules(),
            'password' => ['required', 'string', 'max:72'],
        ]);

        $request->session()->forget('mfa_pending');
        $guard = Auth::guard('web');
        if (strlen($credentials['password']) > 72 || ! $guard->validate($credentials)) {
            throw ValidationException::withMessages(['phone' => 'Nomor HP atau password tidak sesuai.']);
        }

        $user = $guard->getLastAttempted();
        if ($user->mfa_secret !== null) {
            $request->session()->regenerate(true);
            $request->session()->put('mfa_pending', [
                'user' => $user->id, 'version' => $user->auth_version,
                'expires' => now()->addMinutes(5)->timestamp,
            ]);

            return response()->json(['data' => ['mfa_challenge_required' => true], 'meta' => [
                'csrf_token' => $request->session()->token(),
            ]], 202);
        }

        IdentitySession::establish($request, $user);
        Audit::record('identity.logged_in', $user->id);

        return $this->identityResponse($request);
    }

    public function challenge(Request $request): JsonResponse
    {
        abort_if(Auth::check(), 409);
        $data = $request->validate(['code' => ['required', 'string', 'max:32']]);
        $pending = $request->session()->get('mfa_pending');
        abort_unless(is_array($pending) && $pending['expires'] > now()->timestamp, 401);

        $user = DB::transaction(function () use ($pending, $data): User {
            $user = User::query()->lockForUpdate()->find($pending['user']);
            abort_unless($user && $user->auth_version === $pending['version'] && $user->mfa_secret !== null, 401);
            if (! Totp::consume($user, $data['code'])) {
                throw ValidationException::withMessages(['code' => 'Kode tidak valid, sudah digunakan, atau kedaluwarsa.']);
            }
            Audit::record('identity.logged_in_mfa', $user->id);

            return $user;
        });
        IdentitySession::establish($request, $user, true);

        return $this->identityResponse($request);
    }

    public function me(Request $request): JsonResponse
    {
        return $this->identityResponse($request);
    }

    public function logout(Request $request): JsonResponse
    {
        DB::transaction(function () use ($request): void {
            IdentitySession::revoke($request->user(), $request->session()->getId());
            Audit::record('identity.logged_out', $request->user()->id);
        });
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['data' => null, 'meta' => ['csrf_token' => $request->session()->token()]]);
    }

    public function sessions(Request $request): JsonResponse
    {
        abort_unless(config('session.driver') === 'database', 503, 'Session inventory unavailable.');

        $rows = $this->activeSessions($request)
            ->map(fn ($row) => [
                'id' => hash('sha256', $row->id),
                'last_activity' => $row->last_activity,
                'current' => $row->id === $request->session()->getId(),
            ]);

        return response()->json(['data' => $rows]);
    }

    public function revokeSession(Request $request, string $session): JsonResponse
    {
        abort_unless(config('session.driver') === 'database', 503, 'Session inventory unavailable.');
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', $session), 404);
        abort_if(hash_equals(hash('sha256', $request->session()->getId()), $session), 409, 'Use logout for the current session.');

        DB::transaction(function () use ($request, $session): void {
            $target = $this->activeSessions($request)->first(fn ($row) => hash_equals(hash('sha256', $row->id), $session));
            abort_unless($target, 404);
            $deleted = IdentitySession::revoke($request->user(), $target->id);
            abort_unless($deleted, 404);
            Audit::record('identity.session_revoked', $request->user()->id);
        });

        return response()->json(['data' => null]);
    }

    private function activeSessions(Request $request)
    {
        $sessions = DB::table('sessions')->where('user_id', $request->user()->id)
            ->where('last_activity', '>=', now()->subMinutes((int) config('session.lifetime'))->timestamp)
            ->orderByDesc('last_activity')->orderBy('id')->limit(100)->get(['id', 'last_activity']);

        $revoked = DB::table('identity_session_revocations')->where('user_id', $request->user()->id)
            ->whereIn('session_ref', $sessions->map(fn ($row) => hash('sha256', $row->id)))
            ->pluck('session_ref')->flip();

        return $sessions->reject(fn ($row) => $revoked->has(hash('sha256', $row->id)))->values();
    }

    private function identityResponse(Request $request, int $status = 200): JsonResponse
    {
        $user = $request->user();
        $memberships = DB::table('organization_memberships as m')
            ->join('organizations as o', 'm.organization_id', '=', 'o.id')
            ->where('m.user_id', $user->id)
            ->orderBy('o.id')
            ->get(['m.id', 'm.organization_id', 'm.is_owner', 'm.access_scope', 'o.name', 'o.slug', 'o.mfa_required'])
            ->filter(fn ($m) => $user->phone_verified_at !== null && (! $m->mfa_required || $user->mfa_secret !== null))
            ->values()
            ->map(fn ($m) => [
                'id' => $m->organization_id,
                'name' => $m->name,
                'slug' => $m->slug,
                'is_owner' => (bool) $m->is_owner,
                'mfa_required' => (bool) $m->mfa_required,
                'permissions' => OrganizationAccess::permissions($m),
                'access_scope' => MembershipScope::of($m),
            ]);

        return response()->json([
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'phone' => $user->phone,
                'email' => $user->email,
                'phone_verified' => $user->phone_verified_at !== null,
                'mfa_enabled' => $user->mfa_secret !== null,
                'mfa_required' => OrganizationAccess::requiresMfa($user),
                'recovery_operator' => $user->phone_verified_at !== null && $user->mfa_secret !== null
                    && DB::table('identity_recovery_operators')->where('user_id', $user->id)->whereNull('revoked_at')->exists(),
                'organizations' => $memberships,
            ],
            'meta' => ['csrf_token' => $request->session()->token()],
        ], $status);
    }
}
