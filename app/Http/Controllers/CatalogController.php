<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\OrganizationAccess as Access;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class CatalogController
{
    public function index(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'catalog.read');
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'available' => ['sometimes', 'boolean'],
            'q' => ['nullable', 'string', 'max:120'],
        ]);
        $query = $this->current($organization);
        if (array_key_exists('available', $filters)) {
            $query->where('r.available', (bool) $filters['available']);
        }
        if (! empty($filters['q'])) {
            $query->where(function (Builder $query) use ($filters): void {
                $query->whereRaw('strpos(lower(r.name), lower(?)) > 0', [$filters['q']])
                    ->orWhereRaw('strpos(lower(p.code), lower(?)) > 0', [$filters['q']]);
            });
        }

        return response()->json(['data' => $query->orderBy('p.code')->paginate(50, ['p.code', 'p.id', 'r.*'])]);
    }

    public function history(Request $request, int $organization, string $product): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'catalog.read');
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        abort_unless($this->products($organization)->where('id', $product)->exists(), 404);

        return response()->json(['data' => DB::table('product_revisions')->where('organization_id', $organization)
            ->where('product_id', $product)->orderByDesc('revision')->paginate(50)]);
    }

    public function store(Request $request, int $organization): JsonResponse
    {
        $this->authorizeWrite($request, $organization);
        $input = $this->terms($request);
        $code = strtolower($request->validate(['code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9_-]*$/D']])['code']);
        $id = (string) Str::uuid();

        DB::transaction(function () use ($request, $organization, $input, $code, $id): void {
            $this->products($organization)->insert([
                'id' => $id, 'organization_id' => $organization, 'code' => $code,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->insertRevision($organization, $id, 1, $input);
            Audit::record('product.created', $request->user()->id, $organization, $id, ['revision' => 1]);
        });

        return response()->json(['data' => $this->current($organization)->where('p.id', $id)->first(['p.code', 'p.id', 'r.*'])], 201);
    }

    public function publish(Request $request, int $organization, string $product): JsonResponse
    {
        $this->authorizeWrite($request, $organization);
        $input = $this->terms($request);
        $expected = (int) $request->validate(['expected_revision' => ['required', 'integer', 'min:1', 'max:2147483646']])['expected_revision'];

        DB::transaction(function () use ($request, $organization, $product, $input, $expected): void {
            $row = $this->products($organization)->where('id', $product)->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_unless($row->current_revision === $expected, 409);
            $this->insertRevision($organization, $product, $expected + 1, $input);
            $this->products($organization)->where('id', $product)->update(['current_revision' => $expected + 1, 'updated_at' => now()]);
            Audit::record('product.revision_published', $request->user()->id, $organization, $product, ['revision' => $expected + 1]);
        });

        return response()->json(['data' => $this->current($organization)->where('p.id', $product)->first(['p.code', 'p.id', 'r.*'])], 201);
    }

    private function products(int $organization): Builder
    {
        return DB::table('products')->where('organization_id', $organization);
    }

    private function current(int $organization): Builder
    {
        return DB::table('products as p')->join('product_revisions as r', function ($join): void {
            $join->on('r.organization_id', '=', 'p.organization_id')->on('r.product_id', '=', 'p.id')
                ->on('r.revision', '=', 'p.current_revision');
        })->where('p.organization_id', $organization);
    }

    private function insertRevision(int $organization, string $product, int $revision, array $terms): void
    {
        DB::table('product_revisions')->insert([
            'organization_id' => $organization, 'product_id' => $product, 'revision' => $revision,
            ...$terms, 'created_at' => now(),
        ]);
    }

    private function authorizeWrite(Request $request, int $organization): void
    {
        Access::requirePermission($request->user(), $organization, 'catalog.read');
        Access::requirePermission($request->user(), $organization, 'catalog.manage');
    }

    private function terms(Request $request): array
    {
        $terms = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'billing_mode' => ['required', Rule::in(['prepaid', 'postpaid'])],
            'access_type' => ['required', Rule::in(['pppoe', 'ipoe', 'static'])],
            'monthly_price_idr' => ['required', 'integer', 'min:0', 'max:1000000000000'],
            'download_kbps' => ['required', 'integer', 'min:1', 'max:10000000'],
            'upload_kbps' => ['required', 'integer', 'min:1', 'max:10000000'],
            'installation_fee_idr' => ['required', 'integer', 'min:0', 'max:1000000000000'],
            'installation_timing' => ['required', Rule::in(['free', 'before_install', 'after_install'])],
            'available' => ['required', 'boolean'],
            'resume_mode' => ['sometimes', 'nullable', Rule::in(['fixed_prorata', 'fixed_free', 'rolling'])],
            'postpaid_issuance' => ['sometimes', 'nullable', Rule::in(['earned', 'lead'])],
            'upgrade_mode' => ['sometimes', Rule::in(['pay_first', 'next_bill', 'next_period'])],
        ]);
        if (((int) $terms['installation_fee_idr'] === 0) !== ($terms['installation_timing'] === 'free')) {
            throw ValidationException::withMessages(['installation_timing' => 'Biaya nol harus menggunakan pemasangan gratis; biaya positif harus sebelum atau sesudah pemasangan.']);
        }

        return $terms;
    }
}
