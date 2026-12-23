<?php

namespace App\Http\Controllers;

use App\Domain\Identity\PortalAccess;
use App\Domain\Network\Diagnostics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class PortalDiagnosticController
{
    public function index(Request $request, string $binding, string $subscription): JsonResponse
    {
        [$account, $sub] = $this->authorize($request, $binding, $subscription);
        $this->page($request);
        $rows = DB::table('diagnostic_reports')->where('organization_id', $account->organization_id)
            ->where('subscription_id', $sub->id)->orderByDesc('created_at')->orderBy('id')->paginate(50);
        PortalAccess::binding($request->user(), $binding);

        return response()->json(['data' => $rows]);
    }

    public function store(Request $request, string $binding, string $subscription): JsonResponse
    {
        [$account, $sub] = $this->authorize($request, $binding, $subscription);
        $allowed = ['network_path', 'ssid', 'signal_dbm', 'speedtest_direction', 'speedtest_bytes', 'speedtest_duration_ms', 'notes'];
        if (array_diff(array_keys($request->all()), $allowed) !== []) {
            throw ValidationException::withMessages(['diagnostic' => 'Parameter diagnostik tidak dikenal.']);
        }
        $data = $request->validate([
            'network_path' => ['required', Rule::in(['wifi', 'cellular'])],
            'ssid' => ['nullable', 'string', 'max:64'],
            'signal_dbm' => ['nullable', 'integer', 'between:-120,0'],
            'speedtest_direction' => ['nullable', 'required_with:speedtest_bytes,speedtest_duration_ms', Rule::in(['download', 'upload'])],
            'speedtest_bytes' => ['nullable', 'required_with:speedtest_duration_ms', 'integer', 'between:1,1000000000'],
            'speedtest_duration_ms' => ['nullable', 'required_with:speedtest_bytes', 'integer', 'between:100,120000'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        // Recheck portal ownership immediately before any external OLT read.
        PortalAccess::binding($request->user(), $binding);
        $row = Diagnostics::submit((int) $account->organization_id, $sub, $binding, $request->user()->id, $data);
        PortalAccess::binding($request->user(), $binding);

        return response()->json(['data' => $row], 201);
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
