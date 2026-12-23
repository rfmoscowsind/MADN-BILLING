<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\PortalAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PortalNotificationController
{
    public function index(Request $request, string $binding): JsonResponse
    {
        $account = PortalAccess::binding($request->user(), $binding);
        $request->validate(['unread' => ['sometimes', 'boolean'], 'page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $query = $this->owned($account);
        if ($request->boolean('unread')) {
            $query->whereNull('read_at');
        }

        return response()->json(['data' => $query->orderByDesc('created_at')->orderBy('id')->paginate(50, [
            'id', 'subscription_id', 'event', 'title', 'body', 'read_at', 'created_at',
        ])]);
    }

    public function read(Request $request, string $binding, string $notification): JsonResponse
    {
        $account = PortalAccess::binding($request->user(), $binding);
        $row = DB::transaction(function () use ($request, $account, $notification): object {
            $org = (int) $account->organization_id;
            DB::table('organizations')->where('id', $org)->lockForUpdate()->first();
            $row = $this->owned($account)->where('id', $notification)->lockForUpdate()->first();
            abort_unless($row, 404);
            if ($row->read_at === null) {
                DB::table('notifications')->where('organization_id', $org)->where('id', $row->id)
                    ->update(['read_at' => now(), 'updated_at' => now()]);
                Audit::record('notification.read', $request->user()->id, $org, $row->id, ['source' => 'portal']);
            }

            return DB::table('notifications')->where('organization_id', $org)->where('id', $row->id)->first();
        });

        return response()->json(['data' => $row]);
    }

    private function owned(object $account)
    {
        $org = (int) $account->organization_id;

        return DB::table('notifications')->where('organization_id', $org)->where(function ($owned) use ($org, $account): void {
            $owned->where('customer_account_id', $account->customer_id)->orWhere(function ($bySubscription) use ($org, $account): void {
                $bySubscription->whereNull('customer_account_id')->whereIn('subscription_id', function ($subs) use ($org, $account): void {
                    $subs->select('id')->from('subscriptions')->where('organization_id', $org)->where('customer_id', $account->customer_id);
                });
            });
        });
    }
}
