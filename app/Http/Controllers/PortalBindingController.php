<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PortalBindingController
{
    public function index(Request $request, int $organization, string $customer): JsonResponse
    {
        $this->authorize($request, $organization, $customer);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);

        return response()->json(['data' => DB::table('customer_portal_bindings')->where('organization_id', $organization)
            ->where('customer_id', $customer)->orderByDesc('verified_at')->orderBy('id')->paginate(50)]);
    }

    public function store(Request $request, int $organization, string $customer): JsonResponse
    {
        $this->authorize($request, $organization, $customer);
        $data = $request->validate([
            'request_id' => ['required', 'uuid'], 'user_id' => ['required', 'uuid'],
            'expected_customer_version' => ['required', 'integer', 'min:1'],
            'verification_reference' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/D'],
            'identity_and_ownership_verified' => ['required', 'accepted'],
        ]);
        [$row, $created] = DB::transaction(function () use ($request, $organization, $customer, $data): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $this->authorize($request, $organization, $customer);
            $account = DB::table('customer_accounts')->where('organization_id', $organization)->where('id', $customer)->lockForUpdate()->first();
            $old = DB::table('customer_portal_bindings')->where('organization_id', $organization)->where('request_id', strtolower($data['request_id']))->first();
            if ($old) {
                abort_unless($old->customer_id === $customer && $old->user_id === strtolower($data['user_id'])
                    && $old->verification_reference === $data['verification_reference'], 409);

                return [$old, false];
            }
            abort_unless((int) $account->version === (int) $data['expected_customer_version'], 409);
            abort_unless(User::whereKey($data['user_id'])->whereNotNull('phone_verified_at')->exists(), 422);
            abort_if(DB::table('customer_portal_bindings')->where('organization_id', $organization)
                ->where('customer_id', $customer)->whereNull('released_at')->exists(), 409);
            $id = (string) Str::uuid();
            DB::table('customer_portal_bindings')->insert([
                'id' => $id, 'organization_id' => $organization, 'customer_id' => $customer, 'user_id' => strtolower($data['user_id']),
                'request_id' => strtolower($data['request_id']), 'verification_reference' => $data['verification_reference'],
                'verified_by' => $request->user()->id, 'verified_at' => now(),
            ]);
            Audit::record('customer.portal_bound', $request->user()->id, $organization, $customer,
                ['binding_id' => $id, 'user_id' => strtolower($data['user_id']), 'verification_reference' => $data['verification_reference']]);

            return [DB::table('customer_portal_bindings')->where('id', $id)->first(), true];
        });

        return response()->json(['data' => $row], $created ? 201 : 200);
    }

    public function release(Request $request, int $organization, string $customer, string $binding): JsonResponse
    {
        $this->authorize($request, $organization, $customer);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500'], 'confirmed' => ['required', 'accepted']]);
        $row = DB::transaction(function () use ($request, $organization, $customer, $binding, $data): object {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $this->authorize($request, $organization, $customer);
            $query = DB::table('customer_portal_bindings')->where('organization_id', $organization)->where('customer_id', $customer)->where('id', $binding);
            $row = (clone $query)->lockForUpdate()->first();
            abort_unless($row, 404);
            if ($row->released_at !== null) {
                abort_unless($row->release_reason === $data['reason'], 409);

                return $row;
            }
            $query->update(['released_at' => now(), 'released_by' => $request->user()->id, 'release_reason' => $data['reason']]);
            Audit::record('customer.portal_released', $request->user()->id, $organization, $customer, ['binding_id' => $binding, 'reason' => $data['reason']]);

            return $query->first();
        });

        return response()->json(['data' => $row]);
    }

    private function authorize(Request $request, int $organization, string $customer): void
    {
        Access::requirePermission($request->user(), $organization, 'customers.read');
        Access::requirePermission($request->user(), $organization, 'customers.bind');
        MembershipScope::requireResource($request->user(), $organization, 'customer', $customer);
        // A customer binding exposes every location on that account. A scoped
        // administrator must have access to all of them, not just one location.
        abort_if(DB::table('service_locations')->where('organization_id', $organization)->where('customer_id', $customer)
            ->whereNotIn('id', MembershipScope::locationIds($request->user(), $organization))->exists(), 403);
    }
}
