<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class HotspotVoucherController
{
    public function products(Request $request, int $organization): JsonResponse
    {
        $membership = $this->authorize($request, $organization, 'hotspot.read');
        $query = DB::table('voucher_products')->where('organization_id', $organization)->orderBy('name');
        $this->scopeQuery($query, $membership, 'nas_id');

        return response()->json(['data' => $query->paginate(50)]);
    }

    public function storeProduct(Request $request, int $organization): JsonResponse
    {
        $membership = $this->authorize($request, $organization, 'hotspot.manage');
        $data = $this->validate($request, $this->productRules($organization));
        $product = DB::transaction(function () use ($request, $organization, $membership, $data): object {
            $this->lockOrganization($organization);
            $this->guardNas($membership, $data['nas_id'] ?? null);
            $id = (string) Str::uuid();
            DB::table('voucher_products')->insert(['id' => $id, 'organization_id' => $organization, ...$data,
                'created_at' => now(), 'updated_at' => now()]);
            Audit::record('hotspot.voucher_product_created', $request->user()->id, $organization, $id, ['code' => $data['code']]);

            return $this->product($organization, $id);
        });

        return response()->json(['data' => $product], 201);
    }

    public function updateProduct(Request $request, int $organization, string $product): JsonResponse
    {
        $membership = $this->authorize($request, $organization, 'hotspot.manage');
        $data = $this->validate($request, $this->productRules($organization, true));
        $row = DB::transaction(function () use ($request, $organization, $product, $membership, $data): object {
            $this->lockOrganization($organization);
            $current = $this->product($organization, $product, true);
            $this->guardNas($membership, $current->nas_id);
            if (array_key_exists('nas_id', $data)) $this->guardNas($membership, $data['nas_id']);
            DB::table('voucher_products')->where('organization_id', $organization)->where('id', $product)->update([...$data, 'updated_at' => now()]);
            Audit::record('hotspot.voucher_product_updated', $request->user()->id, $organization, $product, ['code' => $data['code'] ?? $current->code]);

            return $this->product($organization, $product);
        });

        return response()->json(['data' => $row]);
    }

    public function deleteProduct(Request $request, int $organization, string $product): JsonResponse
    {
        $membership = $this->authorize($request, $organization, 'hotspot.manage');
        DB::transaction(function () use ($request, $organization, $product, $membership): void {
            $this->lockOrganization($organization);
            $row = $this->product($organization, $product, true);
            $this->guardNas($membership, $row->nas_id);
            abort_if(DB::table('vouchers')->where('organization_id', $organization)->where('voucher_product_id', $product)->exists(), 409);
            DB::table('voucher_products')->where('organization_id', $organization)->where('id', $product)->delete();
            Audit::record('hotspot.voucher_product_deleted', $request->user()->id, $organization, $product);
        });

        return response()->json(['data' => ['id' => $product, 'deleted' => true]]);
    }

    public function vouchers(Request $request, int $organization): JsonResponse
    {
        $membership = $this->authorize($request, $organization, 'hotspot.read');
        $filters = $this->validate($request, ['state' => ['sometimes', Rule::in(['issued', 'redeemed', 'expired', 'revoked'])],
            'product_id' => ['sometimes', 'uuid'], 'page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $query = DB::table('vouchers as v')->join('voucher_products as p', function ($join): void {
            $join->on('p.organization_id', '=', 'v.organization_id')->on('p.id', '=', 'v.voucher_product_id');
        })->where('v.organization_id', $organization)->select('v.*', 'p.code as product_code', 'p.name as product_name')->orderByDesc('v.created_at');
        $this->scopeQuery($query, $membership, 'p.nas_id');
        if (isset($filters['state'])) $query->where('v.state', $filters['state']);
        if (isset($filters['product_id'])) $query->where('v.voucher_product_id', $filters['product_id']);

        return response()->json(['data' => $query->paginate(50)]);
    }

    public function batch(Request $request, int $organization): JsonResponse
    {
        $membership = $this->authorize($request, $organization, 'hotspot.manage');
        $data = $this->validate($request, ['product_id' => ['required', 'uuid'], 'quantity' => ['required', 'integer', 'min:1', 'max:500']]);
        $batch = DB::transaction(function () use ($request, $organization, $membership, $data): array {
            $this->lockOrganization($organization);
            $product = $this->product($organization, $data['product_id'], true);
            abort_unless($product->available, 409);
            $this->guardNas($membership, $product->nas_id);
            $batchId = (string) Str::uuid();
            $codes = [];
            $now = now();
            for ($i = 0; $i < $data['quantity']; $i++) {
                do { $code = strtoupper(bin2hex(random_bytes(8))); }
                while (isset($codes[$code]) || DB::table('vouchers')->where('organization_id', $organization)->where('code', $code)->exists());
                $codes[$code] = true;
                DB::table('vouchers')->insert(['id' => (string) Str::uuid(), 'organization_id' => $organization,
                    'voucher_product_id' => $product->id, 'code' => $code, 'batch_id' => $batchId, 'state' => 'issued',
                    'redeemed_at' => null, 'redeemed_client_ref' => null, 'expires_at' => null, 'created_at' => $now, 'updated_at' => $now]);
            }
            Audit::record('hotspot.voucher_batch_created', $request->user()->id, $organization, $batchId,
                ['product_id' => $product->id, 'quantity' => count($codes)]);

            return ['batch_id' => $batchId, 'product_id' => $product->id, 'quantity' => count($codes), 'codes' => array_keys($codes)];
        });

        return response()->json(['data' => $batch], 201);
    }

    public function revokeVoucher(Request $request, int $organization, string $voucher): JsonResponse
    {
        $membership = $this->authorize($request, $organization, 'hotspot.manage');
        $row = DB::transaction(function () use ($request, $organization, $voucher, $membership): object {
            $this->lockOrganization($organization);
            $voucherRow = DB::table('vouchers')->where('organization_id', $organization)->where('id', $voucher)->lockForUpdate()->first();
            abort_unless($voucherRow, 404);
            $product = $this->product($organization, $voucherRow->voucher_product_id);
            $this->guardNas($membership, $product->nas_id);
            if ($voucherRow->state === 'revoked') return $voucherRow;
            abort_if(in_array($voucherRow->state, ['expired'], true), 409);
            DB::table('vouchers')->where('organization_id', $organization)->where('id', $voucher)->update(['state' => 'revoked', 'updated_at' => now()]);
            DB::table('voucher_redemptions')->where('organization_id', $organization)->where('voucher_id', $voucher)->where('state', 'active')
                ->update(['state' => 'revoked', 'updated_at' => now()]);
            Audit::record('hotspot.voucher_revoked', $request->user()->id, $organization, $voucher);

            return DB::table('vouchers')->where('organization_id', $organization)->where('id', $voucher)->first();
        });

        return response()->json(['data' => $row]);
    }

    public function redeem(Request $request, int $organization): JsonResponse
    {
        $membership = $this->authorize($request, $organization, 'hotspot.manage');
        $data = $this->validate($request, ['trial' => ['sometimes', 'boolean'], 'code' => ['required_unless:trial,true', 'nullable', 'string', 'max:40'],
            'client_ref' => ['required', 'string', 'min:1', 'max:200'], 'nas_id' => ['nullable', 'uuid']]);
        $isTrial = (bool) ($data['trial'] ?? false);
        $result = DB::transaction(function () use ($request, $organization, $membership, $data, $isTrial): array {
            $this->lockOrganization($organization);
            $this->guardNas($membership, $data['nas_id'] ?? null);
            $now = now();
            if ($isTrial) {
                $policy = $this->policy($organization);
                abort_unless((bool) $policy->enabled, 409);
                $existing = DB::table('voucher_redemptions')->where('organization_id', $organization)->where('trial', true)
                    ->where('client_ref', $data['client_ref'])->where('cooldown_until', '>', $now)->orderByDesc('started_at')->lockForUpdate()->first();
                if ($existing) {
                    $this->guardNas($membership, $existing->nas_id);

                    return [$existing, false];
                }
                $pool = DB::table('voucher_redemptions')->where('organization_id', $organization)->where('trial', true)->where('state', 'active')
                    ->where('started_at', '>', $now->copy()->subMinutes((int) $policy->duration_minutes));
                if (($data['nas_id'] ?? null) !== null) $pool->where('nas_id', $data['nas_id']);
                abort_if(($pool->count() * (int) $policy->rate_kbps) + (int) $policy->rate_kbps > (int) $policy->pool_rate_kbps, 409);
                $id = (string) Str::uuid();
                DB::table('voucher_redemptions')->insert(['id' => $id, 'organization_id' => $organization, 'voucher_id' => null,
                    'voucher_product_id' => null, 'trial' => true, 'client_ref' => $data['client_ref'], 'nas_id' => $data['nas_id'] ?? null,
                    'state' => 'active', 'started_at' => $now, 'last_seen_at' => $now, 'consumed_seconds' => 0, 'consumed_bytes' => 0,
                    'cooldown_until' => $now->copy()->addHours((int) $policy->cooldown_hours), 'created_at' => $now, 'updated_at' => $now]);
                Audit::record('hotspot.trial_started', $request->user()->id, $organization, $id, ['nas_id' => $data['nas_id'] ?? null]);

                return [$this->redemption($organization, $id), true];
            }

            $voucher = DB::table('vouchers')->where('organization_id', $organization)->where('code', $data['code'])->lockForUpdate()->first();
            abort_unless($voucher, 404);
            abort_unless($voucher->state === 'issued', 409);
            $product = $this->product($organization, $voucher->voucher_product_id, true);
            abort_unless($product->available, 409);
            $nasId = $data['nas_id'] ?? $product->nas_id;
            abort_unless($product->nas_id === null || $nasId === $product->nas_id, 422);
            $this->guardNas($membership, $nasId);
            $id = (string) Str::uuid();
            $expires = $now->copy()->addMinutes((int) $product->validity_minutes);
            DB::table('vouchers')->where('organization_id', $organization)->where('id', $voucher->id)->update([
                'state' => 'redeemed', 'redeemed_at' => $now, 'redeemed_client_ref' => $data['client_ref'], 'expires_at' => $expires, 'updated_at' => $now]);
            DB::table('voucher_redemptions')->insert(['id' => $id, 'organization_id' => $organization, 'voucher_id' => $voucher->id,
                'voucher_product_id' => $product->id, 'trial' => false, 'client_ref' => $data['client_ref'], 'nas_id' => $nasId,
                'state' => 'active', 'started_at' => $now, 'last_seen_at' => $now, 'consumed_seconds' => 0, 'consumed_bytes' => 0,
                'cooldown_until' => null, 'created_at' => $now, 'updated_at' => $now]);
            Audit::record('hotspot.voucher_redeemed', $request->user()->id, $organization, $id, ['voucher_id' => $voucher->id, 'product_id' => $product->id]);

            return [$this->redemption($organization, $id), true];
        });

        return response()->json(['data' => $result[0], 'idempotent' => ! $result[1]], $result[1] ? 201 : 200);
    }

    public function reconcile(Request $request, int $organization, string $redemption): JsonResponse
    {
        $membership = $this->authorize($request, $organization, 'hotspot.manage');
        $data = $this->validate($request, ['delta_seconds' => ['required', 'integer', 'min:0', 'max:31536000'], 'delta_bytes' => ['required', 'integer', 'min:0', 'max:1000000000000000']]);
        $row = DB::transaction(function () use ($request, $organization, $redemption, $membership, $data): object {
            $this->lockOrganization($organization);
            $row = DB::table('voucher_redemptions')->where('organization_id', $organization)->where('id', $redemption)->lockForUpdate()->first();
            abort_unless($row, 404);
            $this->guardNas($membership, $row->nas_id);
            if ($row->state !== 'active') return $row;

            if ($row->trial) {
                $policy = $this->policy($organization);
                $limitSeconds = (int) $policy->duration_minutes * 60;
                $maxBytes = (int) $policy->quota_mb * 1048576;
                $continuous = false;
            } else {
                $product = $this->product($organization, $row->voucher_product_id);
                $limitSeconds = (int) $product->validity_minutes * 60;
                $maxBytes = $product->quota_mb === null ? null : (int) $product->quota_mb * 1048576;
                $continuous = $product->mode === 'continuous';
            }
            $seconds = $continuous
                ? max((int) $row->consumed_seconds, min($limitSeconds, max(0, (int) abs(\Illuminate\Support\Carbon::parse($row->started_at)->diffInSeconds(now())))))
                : min($limitSeconds, (int) $row->consumed_seconds + (int) $data['delta_seconds']);
            $currentBytes = (int) $row->consumed_bytes;
            $deltaBytes = (int) $data['delta_bytes'];
            $bytes = $maxBytes === null
                ? ($deltaBytes > PHP_INT_MAX - $currentBytes ? PHP_INT_MAX : $currentBytes + $deltaBytes)
                : min($maxBytes, $currentBytes + $deltaBytes);
            $validUntil = $row->trial ? null : DB::table('vouchers')->where('organization_id', $organization)->where('id', $row->voucher_id)->value('expires_at');
            $timeExpired = $seconds >= $limitSeconds || ($validUntil !== null && now()->greaterThanOrEqualTo($validUntil));
            $quotaExhausted = $maxBytes !== null && $bytes >= $maxBytes;
            $state = $quotaExhausted ? 'exhausted' : ($timeExpired ? 'expired' : 'active');
            $now = now();
            DB::table('voucher_redemptions')->where('organization_id', $organization)->where('id', $redemption)->update([
                'consumed_seconds' => $seconds, 'consumed_bytes' => $bytes, 'last_seen_at' => $now, 'state' => $state, 'updated_at' => $now]);
            if ($state === 'expired' && ! $row->trial) {
                DB::table('vouchers')->where('organization_id', $organization)->where('id', $row->voucher_id)->where('state', 'redeemed')
                    ->update(['state' => 'expired', 'updated_at' => $now]);
            }
            Audit::record('hotspot.redemption_reconciled', $request->user()->id, $organization, $redemption,
                ['delta_seconds' => $data['delta_seconds'], 'delta_bytes' => $data['delta_bytes'], 'state' => $state]);

            return $this->redemption($organization, $redemption);
        });

        return response()->json(['data' => $row]);
    }

    public function revokeRedemption(Request $request, int $organization, string $redemption): JsonResponse
    {
        $membership = $this->authorize($request, $organization, 'hotspot.manage');
        $row = DB::transaction(function () use ($request, $organization, $redemption, $membership): object {
            $this->lockOrganization($organization);
            $row = DB::table('voucher_redemptions')->where('organization_id', $organization)->where('id', $redemption)->lockForUpdate()->first();
            abort_unless($row, 404);
            $this->guardNas($membership, $row->nas_id);
            if ($row->state === 'active') {
                DB::table('voucher_redemptions')->where('organization_id', $organization)->where('id', $redemption)->update(['state' => 'revoked', 'updated_at' => now()]);
                if ($row->voucher_id !== null) DB::table('vouchers')->where('organization_id', $organization)->where('id', $row->voucher_id)->update(['state' => 'revoked', 'updated_at' => now()]);
                Audit::record('hotspot.redemption_revoked', $request->user()->id, $organization, $redemption);
            }

            return $this->redemption($organization, $redemption);
        });

        return response()->json(['data' => $row]);
    }

    public function redemptions(Request $request, int $organization): JsonResponse
    {
        $membership = $this->authorize($request, $organization, 'hotspot.read');
        $filters = $this->validate($request, ['state' => ['sometimes', Rule::in(['active', 'expired', 'exhausted', 'revoked'])],
            'trial' => ['sometimes', 'boolean'], 'page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $query = DB::table('voucher_redemptions')->where('organization_id', $organization)->orderByDesc('started_at');
        $this->scopeQuery($query, $membership, 'nas_id');
        if (isset($filters['state'])) $query->where('state', $filters['state']);
        if (isset($filters['trial'])) $query->where('trial', (bool) $filters['trial']);

        return response()->json(['data' => $query->paginate(50)]);
    }

    public function trialPolicy(Request $request, int $organization): JsonResponse
    {
        $membership = $this->authorize($request, $organization, 'hotspot.read');
        abort_unless(MembershipScope::of($membership)['all'], 403);

        return response()->json(['data' => $this->policy($organization)]);
    }

    public function saveTrialPolicy(Request $request, int $organization): JsonResponse
    {
        $membership = $this->authorize($request, $organization, 'hotspot.manage');
        abort_unless(MembershipScope::of($membership)['all'], 403);
        $data = $this->validate($request, ['duration_minutes' => ['required', 'integer', 'min:1', 'max:1440'], 'quota_mb' => ['required', 'integer', 'min:1', 'max:1000000'],
            'rate_kbps' => ['required', 'integer', 'min:1', 'max:10000000'], 'cooldown_hours' => ['required', 'integer', 'min:1', 'max:8760'],
            'pool_rate_kbps' => ['required', 'integer', 'min:1', 'max:100000000'], 'enabled' => ['required', 'boolean']]);
        $row = DB::transaction(function () use ($request, $organization, $data): object {
            $this->lockOrganization($organization);
            $existing = DB::table('trial_policies')->where('organization_id', $organization)->lockForUpdate()->first();
            $now = now();
            if ($existing) DB::table('trial_policies')->where('organization_id', $organization)->update([...$data, 'updated_at' => $now]);
            else DB::table('trial_policies')->insert(['id' => (string) Str::uuid(), 'organization_id' => $organization, ...$data, 'created_at' => $now, 'updated_at' => $now]);
            $row = $this->policy($organization);
            Audit::record('hotspot.trial_policy_updated', $request->user()->id, $organization, $row->id, ['enabled' => (bool) $row->enabled]);

            return $row;
        });

        return response()->json(['data' => $row]);
    }

    private function validate(Request $request, array $rules): array
    {
        return $request->validate($rules, [
            'required' => ':attribute wajib diisi.',
            'required_unless' => ':attribute wajib diisi untuk permintaan ini.',
            'string' => ':attribute harus berupa teks.',
            'integer' => ':attribute harus berupa bilangan bulat.',
            'boolean' => ':attribute harus bernilai benar atau salah.',
            'uuid' => ':attribute harus berupa UUID yang valid.',
            'array' => ':attribute harus berupa daftar yang valid.',
            'in' => ':attribute tidak termasuk pilihan yang tersedia.',
            'unique' => ':attribute sudah digunakan dalam organisasi ini.',
            'min' => ['numeric' => ':attribute minimal :min.', 'string' => ':attribute minimal :min karakter.'],
            'max' => ['numeric' => ':attribute maksimal :max.', 'string' => ':attribute maksimal :max karakter.'],
        ]);
    }

    private function authorize(Request $request, int $organization, string $permission): object
    {
        $membership = Access::membership($request->user(), $organization);
        if ($permission === 'hotspot.read' && in_array('hotspot.manage', Access::permissions($membership), true)) {
            MembershipScope::guardRoute($membership);
            return $membership;
        }
        abort_unless($permission !== 'hotspot.read' || MembershipScope::of($membership)['all'] || MembershipScope::of($membership)['nas_ids'] !== [], 403);
        return Access::requirePermission($request->user(), $organization, $permission);
    }

    private function lockOrganization(int $organization): void
    {
        abort_unless(DB::table('organizations')->where('id', $organization)->lockForUpdate()->first(), 404);
    }

    private function product(int $organization, string $id, bool $lock = false): object
    {
        $query = DB::table('voucher_products')->where('organization_id', $organization)->where('id', $id);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($row, 404);

        return $row;
    }

    private function redemption(int $organization, string $id): object
    {
        $row = DB::table('voucher_redemptions')->where('organization_id', $organization)->where('id', $id)->first();
        abort_unless($row, 404);

        return $row;
    }

    private function policy(int $organization): object
    {
        $row = DB::table('trial_policies')->where('organization_id', $organization)->first();

        return $row ?? (object) ['id' => null, 'organization_id' => $organization, 'duration_minutes' => 10, 'quota_mb' => 500,
            'rate_kbps' => 10000, 'cooldown_hours' => 24, 'pool_rate_kbps' => 50000, 'enabled' => false];
    }

    private function productRules(int $organization, bool $updating = false): array
    {
        return ['code' => [$updating ? 'sometimes' : 'required', 'string', 'max:40', Rule::unique('voucher_products', 'code')->where('organization_id', $organization)->ignore(request()->route('product'))],
            'name' => [$updating ? 'sometimes' : 'required', 'string', 'max:120'],
            'nas_id' => ['sometimes', 'nullable', 'uuid'], 'mode' => [$updating ? 'sometimes' : 'required', Rule::in(['accumulated', 'continuous'])],
            'rate_kbps' => [$updating ? 'sometimes' : 'required', 'integer', 'min:1', 'max:10000000'],
            'quota_mb' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000000'],
            'validity_minutes' => [$updating ? 'sometimes' : 'required', 'integer', 'min:1', 'max:525600'],
            'price_idr' => [$updating ? 'sometimes' : 'required', 'integer', 'min:0', 'max:1000000000000'],
            'available' => [$updating ? 'sometimes' : 'required', 'boolean']];
    }

    private function guardNas(object $membership, ?string $nas): void
    {
        $scope = MembershipScope::of($membership);
        abort_if(! $scope['all'] && ($nas === null || ! in_array($nas, $scope['nas_ids'], true)), 403);
        if ($nas !== null) abort_unless(DB::table('nas_devices')->where('organization_id', $membership->organization_id)->where('id', $nas)->exists(), 404);
    }

    private function scopeQuery(\Illuminate\Database\Query\Builder $query, object $membership, string $column): void
    {
        $scope = MembershipScope::of($membership);
        if (! $scope['all']) {
            if ($scope['nas_ids'] === []) $query->whereRaw('false');
            else $query->whereIn($column, $scope['nas_ids']);
        }
    }
}
