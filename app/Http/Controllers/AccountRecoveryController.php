<?php

namespace App\Http\Controllers;

use App\Domain\Identity\AccountRecovery;
use App\Domain\Identity\Registration;
use App\Domain\Identity\Totp;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class AccountRecoveryController
{
    public function issue(Request $request): JsonResponse
    {
        $request->merge(['phone' => Registration::normalizePhone($request->input('phone'))]);
        $data = $request->validate([
            'user_id' => ['required', 'uuid'], 'phone' => Registration::phoneRules(),
            'case_reference' => ['required', 'string', 'max:80', 'regex:/^[A-Za-z0-9._-]+$/D'],
            'identity_and_phone_verified' => ['required', 'accepted'],
            'current_password' => ['required', 'string', 'max:72'], 'code' => ['required', 'string', 'max:32'],
        ]);
        $code = DB::transaction(function () use ($request, $data): string {
            $operator = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            abort_unless($operator->phone_verified_at !== null && $operator->mfa_secret !== null
                && $operator->auth_version === $request->session()->get('auth_version'), 403);
            abort_unless(DB::table('identity_recovery_operators')->where('user_id', $operator->id)->whereNull('revoked_at')->exists(), 403);
            abort_unless(strlen($data['current_password']) <= 72 && Hash::check($data['current_password'], $operator->password)
                && Totp::consume($operator, $data['code']), 422);

            return AccountRecovery::issue(strtolower($data['user_id']), $data['case_reference'], $data['phone'], $operator);
        });

        return response()->json(['data' => ['one_time_code' => $code, 'expires_in_seconds' => 900]], 201);
    }

    public function complete(Request $request): JsonResponse
    {
        abort_if(Auth::check(), 409);
        $data = $request->validate([
            'user_id' => ['required', 'uuid'], 'code' => ['required', 'string', 'regex:/^[a-f0-9]{48}$/D'],
            'password' => [...Registration::passwordRules(), 'confirmed'],
        ]);
        AccountRecovery::complete(strtolower($data['user_id']), $data['code'], $data['password']);
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['data' => null, 'meta' => ['csrf_token' => $request->session()->token()]]);
    }
}
