<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\IdentityAssist;
use App\Domain\Identity\IdentitySession;
use App\Domain\Identity\OrganizationAccess;
use App\Domain\Identity\Registration;
use App\Domain\Identity\Totp;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class IdentitySecurityController
{
    public function startMfa(Request $request): JsonResponse
    {
        $data = $request->validate(['current_password' => ['required', 'string', 'max:72']]);
        $user = $request->user();
        abort_unless($user->phone_verified_at !== null, 403);
        abort_if($user->mfa_secret !== null, 409);
        $this->checkPassword($user, $data['current_password']);

        $secret = Totp::secret();
        $request->session()->put('mfa_enrollment', [
            'user' => $user->id, 'version' => $user->auth_version,
            'secret' => Crypt::encryptString($secret), 'expires' => now()->addMinutes(10)->timestamp,
        ]);

        return response()->json(['data' => [
            'setup_key' => Totp::setupKey($secret), 'issuer' => 'MADN ISP OS',
            'account' => $user->phone, 'period' => 30, 'digits' => 6,
        ]]);
    }

    public function confirmMfa(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^[0-9]{6}$/D']]);
        $pending = $request->session()->get('mfa_enrollment');
        abort_unless(is_array($pending) && $pending['user'] === $request->user()->id
            && $pending['expires'] > now()->timestamp, 409);

        [$user, $codes] = DB::transaction(function () use ($request, $data, $pending): array {
            $user = $this->lockedCurrent($request);
            abort_if($user->mfa_secret !== null || $user->phone_verified_at === null
                || $pending['version'] !== $user->auth_version, 409);
            $secret = Crypt::decryptString($pending['secret']);
            $step = Totp::matchingStep($secret, $data['code']);
            if ($step === null) {
                $this->invalidFactor();
            }
            $codes = Totp::recoveryCodes();
            $user->forceFill([
                'mfa_secret' => $secret, 'mfa_last_step' => $step,
                'mfa_recovery_hashes' => Totp::hashes($codes),
            ])->save();
            IdentitySession::invalidateAll($user);
            Audit::record('identity.mfa_enabled', $user->id);

            return [$user, $codes];
        });
        IdentitySession::rotate($request, $user, true);

        return $this->codesResponse($request, $codes);
    }

    public function replaceRecoveryCodes(Request $request): JsonResponse
    {
        $data = $this->sensitiveInput($request);
        [$user, $codes] = DB::transaction(function () use ($request, $data): array {
            $user = $this->lockedCurrent($request);
            $this->checkPassword($user, $data['current_password']);
            if (! Totp::consume($user, $data['code'])) {
                $this->invalidFactor();
            }
            $codes = Totp::recoveryCodes();
            $user->forceFill(['mfa_recovery_hashes' => Totp::hashes($codes)])->save();
            IdentitySession::invalidateAll($user);
            Audit::record('identity.recovery_codes_replaced', $user->id);

            return [$user, $codes];
        });
        IdentitySession::rotate($request, $user, true);

        return $this->codesResponse($request, $codes);
    }

    public function disableMfa(Request $request): JsonResponse
    {
        $data = $this->sensitiveInput($request);
        $user = DB::transaction(function () use ($request, $data): User {
            $user = $this->lockedCurrent($request);
            abort_if(OrganizationAccess::requiresMfa($user), 409, 'MFA is required by an organization.');
            $this->checkPassword($user, $data['current_password']);
            if (! Totp::consume($user, $data['code'])) {
                $this->invalidFactor();
            }
            $user->forceFill(['mfa_secret' => null, 'mfa_last_step' => null, 'mfa_recovery_hashes' => null])->save();
            IdentitySession::invalidateAll($user);
            Audit::record('identity.mfa_disabled', $user->id);

            return $user;
        });
        IdentitySession::rotate($request, $user, false);

        return response()->json(['data' => ['mfa_enabled' => false], 'meta' => ['csrf_token' => $request->session()->token()]]);
    }

    public function verifyPhone(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:72'],
            'code' => ['required', 'string', 'regex:/^[a-f0-9]{48}$/D'],
        ]);
        $user = DB::transaction(function () use ($request, $data): User {
            $user = $this->lockedCurrent($request);
            abort_if($user->phone_verified_at !== null, 409);
            $this->checkPassword($user, $data['current_password']);
            IdentityAssist::consume($user, 'verify-phone', $data['code']);
            $user->forceFill(['phone_verified_at' => now()])->save();
            IdentitySession::invalidateAll($user);
            Audit::record('identity.phone_verified', $user->id);

            return $user;
        });
        IdentitySession::rotate($request, $user, $user->mfa_secret !== null);

        return response()->json(['data' => ['phone_verified' => true], 'meta' => ['csrf_token' => $request->session()->token()]]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        abort_if(Auth::check(), 409);
        $request->merge(['phone' => Registration::normalizePhone($request->input('phone'))]);
        $data = $request->validate([
            'phone' => Registration::phoneRules(),
            'code' => ['required', 'string', 'regex:/^[a-f0-9]{48}$/D'],
            'password' => [...Registration::passwordRules(), 'confirmed'],
        ]);

        DB::transaction(function () use ($data): void {
            $user = User::query()->where('phone', $data['phone'])->lockForUpdate()->first();
            if (! $user || $user->phone_verified_at === null) {
                IdentityAssist::invalid();
            }
            IdentityAssist::consume($user, 'reset-password', $data['code']);
            $user->forceFill(['password' => Hash::make($data['password'])])->save();
            IdentitySession::invalidateAll($user);
            Audit::record('identity.password_reset', $user->id);
        });

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['data' => null, 'meta' => ['csrf_token' => $request->session()->token()]]);
    }

    public function organizationMfa(Request $request, int $organization): JsonResponse
    {
        $data = $this->sensitiveInput($request, ['mfa_required' => ['required', 'boolean']]);
        DB::transaction(function () use ($request, $organization, $data): void {
            $user = $this->lockedCurrent($request);
            OrganizationAccess::owner($user, $organization);
            $this->checkPassword($user, $data['current_password']);
            if (! Totp::consume($user, $data['code'])) {
                $this->invalidFactor();
            }
            DB::table('organizations')->where('id', $organization)->update([
                'mfa_required' => (bool) $data['mfa_required'], 'updated_at' => now(),
            ]);
            Audit::record('organization.mfa_policy_updated', $user->id, $organization, details: ['required' => (bool) $data['mfa_required']]);
        });

        return response()->json(['data' => ['mfa_required' => (bool) $data['mfa_required']]]);
    }

    private function sensitiveInput(Request $request, array $extra = []): array
    {
        return $request->validate([
            'current_password' => ['required', 'string', 'max:72'],
            'code' => ['required', 'string', 'max:32'],
            ...$extra,
        ]);
    }

    private function lockedCurrent(Request $request): User
    {
        $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
        abort_unless($request->session()->get('auth_version') === $user->auth_version, 401);

        return $user;
    }

    private function checkPassword(User $user, string $password): void
    {
        if (strlen($password) > 72 || ! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'Password tidak sesuai.']);
        }
    }

    private function invalidFactor(): never
    {
        throw ValidationException::withMessages(['code' => 'Kode tidak valid, sudah digunakan, atau kedaluwarsa.']);
    }

    private function codesResponse(Request $request, array $codes): JsonResponse
    {
        return response()->json(['data' => ['recovery_codes' => $codes], 'meta' => ['csrf_token' => $request->session()->token()]]);
    }
}
