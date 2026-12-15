<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\OrganizationAccess;
use App\Domain\Identity\Registration;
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

        $user = DB::transaction(function () use ($request): User {
            $user = Registration::create($request->only('name', 'phone', 'email', 'password', 'password_confirmation'));
            Audit::record('identity.registered', $user->id, subjectId: $user->id);

            return $user;
        });

        Auth::login($user);
        $request->session()->regenerate();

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

        if (strlen($credentials['password']) > 72 || ! Auth::attempt($credentials)) {
            throw ValidationException::withMessages(['phone' => 'Nomor HP atau password tidak sesuai.']);
        }

        $request->session()->regenerate();
        Audit::record('identity.logged_in', $request->user()->id);

        return $this->identityResponse($request);
    }

    public function me(Request $request): JsonResponse
    {
        return $this->identityResponse($request);
    }

    public function logout(Request $request): JsonResponse
    {
        Audit::record('identity.logged_out', $request->user()->id);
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
            $deleted = DB::table('sessions')->where('id', $target->id)->where('user_id', $request->user()->id)->delete();
            abort_unless($deleted, 404);
            Audit::record('identity.session_revoked', $request->user()->id);
        });

        return response()->json(['data' => null]);
    }

    private function activeSessions(Request $request)
    {
        return DB::table('sessions')->where('user_id', $request->user()->id)
            ->where('last_activity', '>=', now()->subMinutes((int) config('session.lifetime'))->timestamp)
            ->orderByDesc('last_activity')->orderBy('id')->limit(100)->get(['id', 'last_activity']);
    }

    private function identityResponse(Request $request, int $status = 200): JsonResponse
    {
        $user = $request->user();
        $memberships = DB::table('organization_memberships as m')
            ->join('organizations as o', 'm.organization_id', '=', 'o.id')
            ->where('m.user_id', $user->id)
            ->orderBy('o.id')
            ->get(['m.id', 'm.organization_id', 'm.is_owner', 'o.name', 'o.slug'])
            ->map(fn ($m) => [
                'id' => $m->organization_id,
                'name' => $m->name,
                'slug' => $m->slug,
                'is_owner' => (bool) $m->is_owner,
                'permissions' => OrganizationAccess::permissions($m),
            ]);

        return response()->json([
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'phone' => $user->phone,
                'email' => $user->email,
                'organizations' => $memberships,
            ],
            'meta' => ['csrf_token' => $request->session()->token()],
        ], $status);
    }
}
