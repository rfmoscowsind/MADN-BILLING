<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use App\Domain\Identity\Registration;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class CustomerController
{
    public function index(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'customers.read');
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'segment' => ['nullable', Rule::in(['residential', 'business'])],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);

        $query = $this->customers($organization);
        if (! empty($filters['segment'])) {
            $query->where('segment', $filters['segment']);
        }
        if (isset($filters['q']) && trim($filters['q']) !== '') {
            $needle = trim($filters['q']);
            $phone = Registration::normalizePhone($needle);
            $query->where(function (Builder $query) use ($needle, $phone): void {
                $query->whereRaw('strpos(lower(name), lower(?)) > 0', [$needle])
                    ->orWhereRaw('strpos(phone, ?) > 0', [$phone])
                    ->orWhereRaw('strpos(lower(email), lower(?)) > 0', [$needle]);
            });
        }

        return response()->json(['data' => $query->orderBy('name')->orderBy('id')->paginate(50)]);
    }

    public function show(Request $request, int $organization, string $customer): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'customers.read');

        return response()->json(['data' => $this->customer($organization, $customer)]);
    }

    public function store(Request $request, int $organization): JsonResponse
    {
        $this->authorizeWrite($request, $organization);
        $input = $this->customerInput($request);
        $initialData = $request->validate(['initial_location' => ['sometimes', 'array:label,address,area_scope_id,pop_scope_id']]);
        $initial = $initialData['initial_location'] ?? null;
        if (! MembershipScope::all($request->user(), $organization) || $initial !== null) {
            $initial = validator($initial ?? [], [
                'label' => ['required', 'string', 'max:100'], 'address' => ['required', 'string', 'max:2000'],
                'area_scope_id' => ['nullable', 'uuid'], 'pop_scope_id' => ['nullable', 'uuid'],
            ])->validate();
            MembershipScope::assertLocationInput($request->user(), $organization, $initial);
        }
        $id = (string) Str::uuid();

        DB::transaction(function () use ($request, $organization, $input, $id, $initial): void {
            DB::table('customer_accounts')->insert([
                'id' => $id, 'organization_id' => $organization,
                ...$input, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($initial !== null) {
                DB::table('service_locations')->insert(['id' => (string) Str::uuid(), 'organization_id' => $organization, 'customer_id' => $id, ...$initial, 'created_at' => now(), 'updated_at' => now()]);
            }
            Audit::record('customer.created', $request->user()->id, $organization, $id);
        });

        return response()->json(['data' => $this->customer($organization, $id)], 201);
    }

    public function update(Request $request, int $organization, string $customer): JsonResponse
    {
        $this->authorizeWrite($request, $organization);
        $this->customer($organization, $customer);
        $input = $this->customerInput($request, true);
        $version = (int) $input['expected_version'];
        unset($input['expected_version']);

        DB::transaction(function () use ($request, $organization, $customer, $input, $version): void {
            $changed = $this->customers($organization)->where('id', $customer)->where('version', $version)
                ->update([...$input, 'version' => $version + 1, 'updated_at' => now()]);
            abort_unless($changed === 1, 409);
            Audit::record('customer.updated', $request->user()->id, $organization, $customer, [
                'version' => $version + 1, 'fields' => array_keys($input),
            ]);
        });

        return response()->json(['data' => $this->customer($organization, $customer)]);
    }

    public function locations(Request $request, int $organization, string $customer): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'customers.read');
        $this->customer($organization, $customer);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);

        return response()->json(['data' => $this->locationQuery($organization, $customer)
            ->orderBy('label')->orderBy('id')->paginate(50)]);
    }

    public function storeLocation(Request $request, int $organization, string $customer): JsonResponse
    {
        $this->authorizeWrite($request, $organization);
        $this->customer($organization, $customer);
        $input = $this->locationInput($request);
        MembershipScope::assertLocationInput($request->user(), $organization, $input);
        $id = (string) Str::uuid();

        DB::transaction(function () use ($request, $organization, $customer, $input, $id): void {
            DB::table('service_locations')->insert([
                'id' => $id, 'organization_id' => $organization, 'customer_id' => $customer,
                ...$input, 'created_at' => now(), 'updated_at' => now(),
            ]);
            Audit::record('location.created', $request->user()->id, $organization, $id, ['customer_id' => $customer]);
        });

        return response()->json(['data' => $this->locationQuery($organization, $customer)->where('id', $id)->first()], 201);
    }

    public function updateLocation(Request $request, int $organization, string $customer, string $location): JsonResponse
    {
        $this->authorizeWrite($request, $organization);
        $this->customer($organization, $customer);
        abort_unless($this->locationQuery($organization, $customer)->where('id', $location)->exists(), 404);
        $input = $this->locationInput($request, true);
        $existing = $this->locationQuery($organization, $customer)->where('id', $location)->first();
        $input += ['area_scope_id' => $existing->area_scope_id, 'pop_scope_id' => $existing->pop_scope_id];
        MembershipScope::assertLocationInput($request->user(), $organization, $input, true);
        $version = (int) $input['expected_version'];
        unset($input['expected_version']);

        DB::transaction(function () use ($request, $organization, $customer, $location, $input, $version): void {
            $changed = $this->locationQuery($organization, $customer)->where('id', $location)->where('version', $version)
                ->update([...$input, 'version' => $version + 1, 'updated_at' => now()]);
            abort_unless($changed === 1, 409);
            Audit::record('location.updated', $request->user()->id, $organization, $location, [
                'customer_id' => $customer, 'version' => $version + 1, 'fields' => array_keys($input),
            ]);
        });

        return response()->json(['data' => $this->locationQuery($organization, $customer)->where('id', $location)->first()]);
    }

    private function authorizeWrite(Request $request, int $organization): void
    {
        Access::requirePermission($request->user(), $organization, 'customers.read');
        Access::requirePermission($request->user(), $organization, 'customers.manage');
    }

    private function customers(int $organization): Builder
    {
        return MembershipScope::constrain(DB::table('customer_accounts')->where('organization_id', $organization), request()->user(), $organization, 'customer', 'customer_accounts.id');
    }

    private function customer(int $organization, string $customer): object
    {
        $row = $this->customers($organization)->where('id', $customer)->first();
        abort_unless($row, 404);

        return $row;
    }

    private function locationQuery(int $organization, string $customer): Builder
    {
        return MembershipScope::constrain(DB::table('service_locations')->where('organization_id', $organization)->where('customer_id', $customer), request()->user(), $organization, 'location', 'service_locations.id');
    }

    private function customerInput(Request $request, bool $updating = false): array
    {
        if ($request->has('phone')) {
            $request->merge(['phone' => Registration::normalizePhone($request->input('phone'))]);
        }

        return $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'segment' => ['required', Rule::in(['residential', 'business'])],
            'phone' => ['present', 'nullable', 'string', 'regex:/^\+[1-9][0-9]{7,14}$/D'],
            'email' => ['present', 'nullable', 'email:rfc', 'max:254'],
            ...($updating ? ['expected_version' => ['required', 'integer', 'min:1', 'max:2147483646']] : []),
        ]);
    }

    private function locationInput(Request $request, bool $updating = false): array
    {
        return $request->validate([
            'label' => ['required', 'string', 'max:100'],
            'address' => ['required', 'string', 'max:2000'],
            'area_scope_id' => ['sometimes', 'nullable', 'uuid'],
            'pop_scope_id' => ['sometimes', 'nullable', 'uuid'],
            ...($updating ? ['expected_version' => ['required', 'integer', 'min:1', 'max:2147483646']] : []),
        ]);
    }
}
