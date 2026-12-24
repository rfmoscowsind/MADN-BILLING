<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class WorkOrderController
{
    private const KINDS = ['survey', 'install', 'maintenance', 'relocation', 'retrieval'];
    private const STATES = ['open', 'assigned', 'in_progress', 'waiting', 'completed', 'cancelled'];

    public function index(Request $request, int $organization): JsonResponse
    {
        $this->authorizeRead($request, $organization);
        $input = $request->validate([
            'kind' => ['nullable', Rule::in(self::KINDS)], 'state' => ['nullable', Rule::in(self::STATES)],
            'assignee' => ['nullable', 'uuid'], 'subscription' => ['nullable', 'uuid'], 'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);
        $query = $this->visibleOrders($request, $organization);
        foreach (['kind' => 'kind', 'state' => 'state', 'assignee' => 'assigned_user_id', 'subscription' => 'subscription_id'] as $param => $column) {
            if (! empty($input[$param])) $query->where($column, $input[$param]);
        }
        return response()->json(['data' => $query->orderByDesc('created_at')->orderBy('id')->paginate(50)]);
    }

    public function store(Request $request, int $organization): JsonResponse
    {
        $this->authorizeManage($request, $organization, 'create');
        $data = $request->validate([
            'kind' => ['required', Rule::in(self::KINDS)], 'subscription_id' => ['nullable', 'uuid', 'required_if:force,true'],
            'customer_account_id' => ['nullable', 'uuid'], 'location_id' => ['nullable', 'uuid'],
            'priority' => ['sometimes', Rule::in(['low', 'normal', 'high', 'urgent'])],
            'scheduled_for' => ['nullable', 'date'], 'summary' => ['required', 'string', 'max:500'],
            'force' => ['sometimes', 'boolean'], 'force_reason' => ['required_if:force,true', 'nullable', 'string', 'max:500'],
        ]);
        abort_if(! empty($data['force']) && $data['kind'] !== 'retrieval', 422, 'Pengecualian cuti hanya berlaku untuk retrieval.');
        if (empty($data['subscription_id']) && empty($data['location_id']) && empty($data['customer_account_id'])) {
            throw ValidationException::withMessages(['subscription_id' => 'Pilih layanan, lokasi, atau pelanggan untuk work order.']);
        }
        $id = DB::transaction(function () use ($request, $organization, $data): string {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $this->authorizeManage($request, $organization, 'create');
            $subscription = null;
            if (! empty($data['subscription_id'])) {
                MembershipScope::requireResource($request->user(), $organization, 'subscription', $data['subscription_id']);
                $subscription = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $data['subscription_id'])->lockForUpdate()->first();
                abort_unless($subscription, 404);
                if (! empty($data['customer_account_id'])) abort_unless($subscription->customer_id === $data['customer_account_id'], 422);
                if (! empty($data['location_id'])) abort_unless($subscription->location_id === $data['location_id'], 422);
                $data['customer_account_id'] = $subscription->customer_id;
                $data['location_id'] = $subscription->location_id;
            } else {
                if (! empty($data['location_id'])) {
                    MembershipScope::requireResource($request->user(), $organization, 'location', $data['location_id']);
                    $location = DB::table('service_locations')->where('organization_id', $organization)->where('id', $data['location_id'])->first();
                    abort_unless($location, 404);
                    if (! empty($data['customer_account_id'])) abort_unless($location->customer_id === $data['customer_account_id'], 422);
                    $data['customer_account_id'] = $location->customer_id;
                }
                if (! empty($data['customer_account_id'])) MembershipScope::requireResource($request->user(), $organization, 'customer', $data['customer_account_id']);
            }
            if ($data['kind'] === 'retrieval' && $subscription) {
                $cuti = DB::table('service_holds')->where('organization_id', $organization)->where('subscription_id', $subscription->id)
                    ->where('kind', 'cuti')->whereNull('released_at')->lockForUpdate()->first();
                abort_if($cuti && empty($data['force']), 409, 'Terdapat cuti aktif. Retrieval memerlukan pengecualian dengan alasan.');
                abort_if(! $cuti && ! empty($data['force']), 422, 'Pengecualian hanya dapat digunakan saat cuti aktif.');
            }
            $id = (string) Str::uuid();
            DB::table('work_orders')->insert([
                'id' => $id, 'organization_id' => $organization, 'kind' => $data['kind'], 'subscription_id' => $data['subscription_id'] ?? null,
                'customer_account_id' => $data['customer_account_id'] ?? null, 'location_id' => $data['location_id'] ?? null,
                'state' => 'open', 'priority' => $data['priority'] ?? 'normal', 'scheduled_for' => $data['scheduled_for'] ?? null,
                'summary' => trim($data['summary']), 'evidence' => '[]', 'created_by' => $request->user()->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if (! empty($data['force'])) {
                $reason = trim($data['force_reason']);
                $this->event($organization, $id, $request->user()->id, 'note', null, null, ['force' => true, 'reason' => $reason]);
                Audit::record('work_order.cuti_override', $request->user()->id, $organization, $id, ['reason' => $reason, 'subscription_id' => $data['subscription_id'] ?? null]);
            }
            Audit::record('work_order.created', $request->user()->id, $organization, $id, ['kind' => $data['kind'], 'subscription_id' => $data['subscription_id'] ?? null]);
            return $id;
        });
        return response()->json(['data' => $this->visibleOrder($request, $organization, $id)], 201);
    }

    public function show(Request $request, int $organization, string $work_order): JsonResponse
    {
        $this->authorizeRead($request, $organization);
        return response()->json(['data' => $this->visibleOrder($request, $organization, $work_order)]);
    }

    public function assign(Request $request, int $organization, string $work_order): JsonResponse
    {
        $this->authorizeManage($request, $organization, 'edit');
        $data = $request->validate(['assigned_user_id' => ['required', 'uuid']]);
        DB::transaction(function () use ($request, $organization, $work_order, $data): void {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $this->authorizeManage($request, $organization, 'edit');
            $row = $this->lockedOrder($request, $organization, $work_order);
            $member = DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', $data['assigned_user_id'])->exists();
            abort_unless($member, 422, 'Petugas harus menjadi anggota organisasi.');
            abort_unless(in_array($row->state, ['open', 'assigned'], true), 409);
            $from = $row->state;
            DB::table('work_orders')->where('organization_id', $organization)->where('id', $work_order)->update([
                'assigned_user_id' => $data['assigned_user_id'], 'state' => 'assigned', 'updated_at' => now(),
            ]);
            $this->event($organization, $work_order, $request->user()->id, 'assign', $from, 'assigned', ['assigned_user_id' => $data['assigned_user_id']]);
            Audit::record('work_order.assigned', $request->user()->id, $organization, $work_order, ['assigned_user_id' => $data['assigned_user_id']]);
        });
        return response()->json(['data' => $this->visibleOrder($request, $organization, $work_order)]);
    }

    public function state(Request $request, int $organization, string $work_order): JsonResponse
    {
        $this->authorizeManage($request, $organization, 'edit');
        $data = $request->validate(['state' => ['required', Rule::in(self::STATES)], 'result_note' => ['nullable', 'string', 'max:5000']]);
        DB::transaction(function () use ($request, $organization, $work_order, $data): void {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $this->authorizeManage($request, $organization, 'edit');
            $row = $this->lockedOrder($request, $organization, $work_order);
            $allowed = ['open' => ['assigned', 'cancelled'], 'assigned' => ['in_progress', 'cancelled'], 'in_progress' => ['waiting', 'cancelled'], 'waiting' => ['completed', 'cancelled'], 'completed' => [], 'cancelled' => []];
            abort_unless(in_array($data['state'], $allowed[$row->state], true), 409);
            if ($data['state'] === 'completed' && trim($data['result_note'] ?? '') === '') {
                throw ValidationException::withMessages(['result_note' => 'Catatan hasil wajib saat work order diselesaikan.']);
            }
            DB::table('work_orders')->where('organization_id', $organization)->where('id', $work_order)->update([
                'state' => $data['state'], 'result_note' => $data['result_note'] ?? $row->result_note,
                'completed_at' => $data['state'] === 'completed' ? now() : null, 'updated_at' => now(),
            ]);
            $this->event($organization, $work_order, $request->user()->id, 'state_change', $row->state, $data['state'], ['result_note' => $data['result_note'] ?? null]);
            Audit::record('work_order.state_changed', $request->user()->id, $organization, $work_order, ['from' => $row->state, 'to' => $data['state']]);
        });
        return response()->json(['data' => $this->visibleOrder($request, $organization, $work_order)]);
    }

    public function evidence(Request $request, int $organization, string $work_order): JsonResponse
    {
        $this->authorizeManage($request, $organization, 'edit');
        $data = $request->validate([
            'label' => ['required', 'string', 'max:160'], 'kind' => ['required', Rule::in(['photo', 'document'])],
            'sha256' => ['required', 'string', 'regex:/\A[a-fA-F0-9]{64}\z/'], 'note' => ['nullable', 'string', 'max:500', 'not_regex:/(?:https?:\/\/|(?:^|\s)\/\/|(?:^|\s)(?:www\.)?[A-Za-z0-9.-]+\.[A-Za-z]{2,}(?:\/\S*)?)/i'],
        ]);
        $request->validate(['label' => ['not_regex:/(?:https?:\/\/|(?:^|\s)\/\/|(?:^|\s)(?:www\.)?[A-Za-z0-9.-]+\.[A-Za-z]{2,}(?:\/\S*)?)/i']]);
        abort_if($request->allFiles() !== [] || array_diff(array_keys($request->all()), ['label', 'kind', 'sha256', 'note']) !== [], 422, 'Unggah berkas dan URL eksternal tidak diterima; kirim metadata saja.');
        DB::transaction(function () use ($request, $organization, $work_order, $data): void {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $this->authorizeManage($request, $organization, 'edit');
            $row = $this->lockedOrder($request, $organization, $work_order);
            abort_unless(in_array($row->state, ['open', 'assigned', 'in_progress', 'waiting'], true), 409);
            $evidence = json_decode($row->evidence, true, 512, JSON_THROW_ON_ERROR);
            $item = ['label' => trim($data['label']), 'kind' => $data['kind'], 'sha256' => strtolower($data['sha256']), 'note' => $data['note'] ?? null];
            $evidence[] = $item;
            DB::table('work_orders')->where('organization_id', $organization)->where('id', $work_order)->update(['evidence' => json_encode($evidence, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            $this->event($organization, $work_order, $request->user()->id, 'evidence', null, null, $item);
            Audit::record('work_order.evidence_added', $request->user()->id, $organization, $work_order, ['kind' => $data['kind'], 'sha256' => strtolower($data['sha256'])]);
        });
        return response()->json(['data' => $this->visibleOrder($request, $organization, $work_order)]);
    }

    public function events(Request $request, int $organization, string $work_order): JsonResponse
    {
        $this->authorizeRead($request, $organization);
        $this->visibleOrder($request, $organization, $work_order);
        return response()->json(['data' => DB::table('work_order_events')->where('organization_id', $organization)->where('work_order_id', $work_order)->orderBy('created_at')->orderBy('id')->paginate(100)]);
    }

    public function followUps(Request $request, int $organization): JsonResponse
    {
        $this->authorizeRead($request, $organization);
        $cutoff = now()->subDays(45);
        $query = DB::table('service_holds as h')->join('subscriptions as s', function ($join): void {
            $join->on('s.organization_id', '=', 'h.organization_id')->on('s.id', '=', 'h.subscription_id');
        })->where('h.organization_id', $organization)->where('h.kind', 'financial')->whereNull('h.released_at')->where('h.created_at', '<=', $cutoff)
            ->whereNotExists(function (Builder $q): void {
                $q->selectRaw('1')->from('work_orders as wo')->whereColumn('wo.organization_id', 'h.organization_id')->whereColumn('wo.subscription_id', 'h.subscription_id')
                    ->where('wo.kind', 'retrieval')->whereIn('wo.state', ['open', 'assigned', 'in_progress', 'waiting']);
            })->whereNotExists(function (Builder $q): void {
                $q->selectRaw('1')->from('service_holds as earlier')->whereColumn('earlier.organization_id', 'h.organization_id')
                    ->whereColumn('earlier.subscription_id', 'h.subscription_id')->where('earlier.kind', 'financial')->whereNull('earlier.released_at')
                    ->where(function (Builder $tie): void {
                        $tie->whereColumn('earlier.created_at', '<', 'h.created_at')->orWhere(function (Builder $same): void {
                            $same->whereColumn('earlier.created_at', '=', 'h.created_at')->whereColumn('earlier.id', '<', 'h.id');
                        });
                    });
            })->select(['s.id as subscription_id', 's.customer_id', 's.location_id', 's.status as subscription_status', 'h.id as hold_id', 'h.created_at as hold_created_at']);
        if (!MembershipScope::all($request->user(), $organization)) $query->whereIn('s.id', MembershipScope::subscriptionIds($request->user(), $organization));
        return response()->json(['data' => $query->orderBy('h.created_at')->paginate(50)]);
    }

    public function createFollowUp(Request $request, int $organization, string $subscription): JsonResponse
    {
        $this->authorizeManage($request, $organization, 'create');
        MembershipScope::requireResource($request->user(), $organization, 'subscription', $subscription);
        [$id, $created] = DB::transaction(function () use ($request, $organization, $subscription): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $this->authorizeManage($request, $organization, 'create');
            $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $subscription)->lockForUpdate()->first();
            abort_unless($sub, 404);
            abort_if(DB::table('service_holds')->where('organization_id', $organization)->where('subscription_id', $subscription)->where('kind', 'cuti')->whereNull('released_at')->exists(), 409, 'Terdapat cuti aktif. Retrieval memerlukan pengecualian dengan alasan.');
            $existing = DB::table('work_orders')->where('organization_id', $organization)->where('subscription_id', $subscription)->where('kind', 'retrieval')->whereIn('state', ['open', 'assigned', 'in_progress', 'waiting'])->orderBy('created_at')->first();
            if ($existing) return [$existing->id, false];
            $hold = DB::table('service_holds')->where('organization_id', $organization)->where('subscription_id', $subscription)->where('kind', 'financial')->whereNull('released_at')->where('created_at', '<=', now()->subDays(45))->orderBy('created_at')->lockForUpdate()->first();
            abort_unless($hold, 409, 'Tidak ada penahanan finansial terbuka selama sedikitnya 45 hari.');
            $id = (string) Str::uuid();
            DB::table('work_orders')->insert([
                'id' => $id, 'organization_id' => $organization, 'kind' => 'retrieval', 'subscription_id' => $subscription,
                'customer_account_id' => $sub->customer_id, 'location_id' => $sub->location_id, 'state' => 'open', 'priority' => 'normal',
                'summary' => 'Tindak lanjut isolasi finansial 45 hari.', 'evidence' => '[]', 'created_by' => $request->user()->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->event($organization, $id, $request->user()->id, 'note', null, null, ['follow_up_hold_id' => $hold->id, 'hold_created_at' => $hold->created_at]);
            Audit::record('work_order.follow_up_created', $request->user()->id, $organization, $id, ['subscription_id' => $subscription, 'hold_id' => $hold->id]);
            return [$id, true];
        });
        return response()->json(['data' => $this->visibleOrder($request, $organization, $id)], $created ? 201 : 200);
    }

    private function authorizeRead(Request $request, int $organization): void
    {
        Access::requirePermission($request->user(), $organization, 'workorders.read');
    }

    private function authorizeManage(Request $request, int $organization, string $action): void
    {
        $permissions = Access::permissions(Access::membership($request->user(), $organization));
        abort_unless(in_array('workorders.manage', $permissions, true) || in_array('workorders.'.$action, $permissions, true), 403);
    }

    private function lockedOrder(Request $request, int $organization, string $id): object
    {
        $row = DB::table('work_orders')->where('organization_id', $organization)->where('id', $id)->lockForUpdate()->first();
        abort_unless($row, 404);
        if ($row->subscription_id !== null) MembershipScope::requireResource($request->user(), $organization, 'subscription', $row->subscription_id);
        elseif ($row->location_id !== null) MembershipScope::requireResource($request->user(), $organization, 'location', $row->location_id);
        elseif ($row->customer_account_id !== null) MembershipScope::requireResource($request->user(), $organization, 'customer', $row->customer_account_id);
        return $row;
    }

    private function visibleOrders(Request $request, int $organization): Builder
    {
        $query = DB::table('work_orders')->where('organization_id', $organization);
        if (!MembershipScope::all($request->user(), $organization)) {
            $subs = MembershipScope::subscriptionIds($request->user(), $organization);
            $locations = MembershipScope::locationIds($request->user(), $organization);
            $customers = MembershipScope::customerIds($request->user(), $organization);
            $query->where(function (Builder $visible) use ($subs, $locations, $customers): void {
                $visible->whereIn('subscription_id', $subs)->orWhereIn('location_id', $locations)->orWhereIn('customer_account_id', $customers);
            });
        }
        return $query;
    }

    private function visibleOrder(Request $request, int $organization, string $id): object
    {
        $row = $this->visibleOrders($request, $organization)->where('id', $id)->first();
        abort_unless($row, 404);
        $row->evidence = json_decode($row->evidence, true, 512, JSON_THROW_ON_ERROR);
        return $row;
    }

    private function event(int $organization, string $id, string $actor, string $type, ?string $from, ?string $to, array $details): void
    {
        DB::table('work_order_events')->insert([
            'id' => (string) Str::uuid(), 'organization_id' => $organization, 'work_order_id' => $id, 'actor_id' => $actor,
            'event' => $type, 'from_state' => $from, 'to_state' => $to, 'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }
}
