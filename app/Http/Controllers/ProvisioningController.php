<?php

namespace App\Http\Controllers;

use App\Domain\Billing\TriPay;
use App\Domain\Identity\Audit;
use App\Domain\Identity\OrganizationAccess as Access;
use App\Domain\Network\Provisioning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use RuntimeException;

final class ProvisioningController
{
    public function queue(Request $request, int $organization, string $intent): JsonResponse
    {
        $this->authorize($request, $organization, 'network.provision');
        $request->validate(['expected_version' => ['required', 'integer', 'in:1']]);
        $row = DB::transaction(function () use ($request, $organization, $intent): object {
            $row = $this->lock($organization, $intent);
            abort_if(TriPay::disputed($organization, $row->subscription_id), 409, 'Provider payment reversal under review.');
            $this->configured($row);
            abort_unless($row->version === 1 && $row->desired_state === 'disabled', 409);
            $credentials = DB::table('network_credentials')->where('organization_id', $organization)->where('intent_id', $intent);
            if (! $credentials->exists()) {
                DB::table('network_credentials')->insert([
                    'organization_id' => $organization, 'intent_id' => $intent, 'ciphertext' => Crypt::encryptString(bin2hex(random_bytes(16))),
                ]);
                DB::table('provisioning_outbox')->where('organization_id', $organization)->where('intent_id', $intent)
                    ->where('version', 1)->where('status', 'blocked')->update(['status' => 'pending', 'reason' => 'queued', 'available_at' => now()]);
                Audit::record('network.provisioning_queued', $request->user()->id, $organization, $intent);
            }

            return $row;
        });

        return response()->json(['data' => $row]);
    }

    public function credentials(Request $request, int $organization, string $intent): JsonResponse
    {
        $this->authorize($request, $organization, 'network.credentials');
        $result = DB::transaction(function () use ($request, $organization, $intent): array {
            $row = $this->lock($organization, $intent);
            abort_unless($row->applied_version === $row->version && $row->applied_version > 0, 409);
            $ciphertext = DB::table('network_credentials')->where('organization_id', $organization)->where('intent_id', $intent)->value('ciphertext');
            abort_unless($ciphertext, 404);
            Audit::record('network.credentials_viewed', $request->user()->id, $organization, $intent);

            return ['username' => $row->pppoe_username, 'password' => Crypt::decryptString($ciphertext)];
        });

        return response()->json(['data' => $result])->header('Cache-Control', 'no-store');
    }

    public function confirm(Request $request, int $organization, string $intent): JsonResponse
    {
        $this->authorize($request, $organization, 'network.activate');
        $input = $request->validate([
            'expected_version' => ['required', 'integer', 'in:1'],
            'note' => ['required', 'string', 'max:500'],
            'first_period' => ['required', Rule::in(['prorata', 'free_until_anchor'])],
        ]);
        $row = DB::transaction(function () use ($request, $organization, $intent, $input): object {
            $row = $this->lock($organization, $intent);
            abort_if(TriPay::disputed($organization, $row->subscription_id), 409, 'Provider payment reversal under review.');
            $this->configured($row);
            if ($row->version === 2 && $row->installation_note === $input['note'] && $row->first_period === $input['first_period']) {
                return $row;
            }
            abort_unless($row->version === 1 && $row->applied_version === 1 && $row->applied_state === 'disabled', 409);
            abort_unless(DB::table('billing_policies')->where('organization_id', $organization)->exists(), 409);
            DB::table('network_intents')->where('organization_id', $organization)->where('id', $intent)->update([
                'desired_state' => 'enabled', 'version' => 2, 'installation_note' => $input['note'],
                'installation_confirmed_at' => now(), 'installation_confirmed_by' => $request->user()->id, 'first_period' => $input['first_period'],
            ]);
            $row = DB::table('network_intents')->where('organization_id', $organization)->where('id', $intent)->first();
            Provisioning::queue($row);
            Audit::record('network.installation_confirmed', $request->user()->id, $organization, $intent);

            return $row;
        });

        return response()->json(['data' => $row]);
    }

    private function lock(int $organization, string $intent): object
    {
        DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
        $row = DB::table('network_intents')->where('organization_id', $organization)->where('id', $intent)->lockForUpdate()->first();
        abort_unless($row, 404);

        return $row;
    }

    private function authorize(Request $request, int $organization, string $permission): void
    {
        Access::requirePermission($request->user(), $organization, 'network.read');
        Access::requirePermission($request->user(), $organization, $permission);
    }

    private function configured(object $row): void
    {
        abort_if($row->access_mode === 'ipoe_fixed', 409, 'IPoE reservation only: trusted circuit enforcement not verified.');
        abort_if($row->auth_authority === 'radius' && (config('network.targets')[$row->nas_id]['radius_authority_verified'] ?? false) !== true, 409, 'RADIUS authority lab verification required.');
        try {
            Provisioning::router($row->organization_id, $row->nas_id);
        } catch (RuntimeException) {
            abort(503);
        }
    }
}
