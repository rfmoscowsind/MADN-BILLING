<?php

namespace App\Http\Controllers;

use App\Domain\Billing\Boosters;
use App\Domain\Identity\PortalAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PortalBoosterController
{
    public function options(Request $request, string $binding, string $subscription): JsonResponse
    {
        [$account, $sub] = $this->authorize($request, $binding, $subscription);
        $data = [
            'effective' => Boosters::effective((int) $account->organization_id, $sub->id),
            'products' => DB::table('booster_products')->where('organization_id', $account->organization_id)
                ->where('available', true)->orderBy('price_idr')->orderBy('id')->get(),
        ];
        PortalAccess::binding($request->user(), $binding);

        return response()->json(['data' => $data]);
    }

    public function index(Request $request, string $binding, string $subscription): JsonResponse
    {
        [$account, $sub] = $this->authorize($request, $binding, $subscription);
        $this->page($request);
        $rows = DB::table('booster_orders')->where('organization_id', $account->organization_id)
            ->where('subscription_id', $sub->id)->orderByDesc('created_at')->orderBy('id')->paginate(50);
        PortalAccess::binding($request->user(), $binding);

        return response()->json(['data' => $rows]);
    }

    public function store(Request $request, string $binding, string $subscription): JsonResponse
    {
        [$account, $sub] = $this->authorize($request, $binding, $subscription);
        if (array_diff(array_keys($request->all()), ['request_id', 'booster_product_id']) !== []) {
            throw ValidationException::withMessages(['booster' => 'Parameter booster tidak dikenal.']);
        }
        $data = $request->validate(['request_id' => ['required', 'uuid'], 'booster_product_id' => ['required', 'uuid']]);
        [$order, $created] = Boosters::order((int) $account->organization_id, $sub->id, $data['booster_product_id'], $data['request_id'], $request->user()->id);
        PortalAccess::binding($request->user(), $binding);

        return response()->json(['data' => $order], $created ? 201 : 200);
    }

    private function authorize(Request $request, string $binding, string $subscription): array
    {
        $account = PortalAccess::binding($request->user(), $binding);
        $sub = DB::table('subscriptions')->where('organization_id', $account->organization_id)
            ->where('customer_id', $account->customer_id)->where('id', $subscription)->first();
        abort_unless($sub, 404);

        return [$account, $sub];
    }

    private function page(Request $request): void
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
    }
}
