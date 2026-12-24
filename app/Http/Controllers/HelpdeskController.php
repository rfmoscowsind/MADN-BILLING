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

final class HelpdeskController
{
    private const SLA = ['urgent' => [1, 4], 'high' => [4, 24], 'normal' => [24, 72], 'low' => [72, 120]];
    private const TRANSITIONS = ['open' => ['assigned'], 'assigned' => ['in_progress'], 'in_progress' => ['waiting'], 'waiting' => ['resolved'], 'resolved' => ['closed', 'open'], 'closed' => ['open']];

    public function index(Request $request, int $organization): JsonResponse
    {
        $user = $request->user();
        Access::requirePermission($user, $organization, 'helpdesk.read');
        $request->validate(['state' => ['sometimes', Rule::in(['open','assigned','in_progress','waiting','resolved','closed'])], 'assignee' => ['sometimes','uuid'], 'subscription' => ['sometimes','uuid'], 'page' => ['sometimes','integer','min:1','max:100000']]);
        $query = DB::table('support_tickets')->where('organization_id', $organization);
        $this->scope($query, $user, $organization);
        if ($request->filled('state')) $query->where('state', $request->string('state'));
        if ($request->filled('assignee')) $query->where('assigned_user_id', $request->string('assignee'));
        if ($request->filled('subscription')) {
            MembershipScope::requireResource($user, $organization, 'subscription', $request->string('subscription'));
            $query->where('subscription_id', $request->string('subscription'));
        }
        return response()->json(['data' => $query->orderByDesc('created_at')->paginate(50)]);
    }

    public function store(Request $request, int $organization): JsonResponse
    {
        $user = $request->user();
        Access::requirePermission($user, $organization, 'customers.read');
        Access::requirePermission($user, $organization, 'helpdesk.manage');
        $data = $request->validate(['subscription_id' => ['nullable','uuid'], 'customer_account_id' => ['nullable','uuid'], 'subject' => ['required','string','max:200'], 'priority' => ['required', Rule::in(array_keys(self::SLA))]]);
        abort_unless(!empty($data['subscription_id']) || !empty($data['customer_account_id']), 422);
        $ticket = DB::transaction(function () use ($data, $organization, $user): object {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            if (!empty($data['subscription_id'])) MembershipScope::requireResource($user, $organization, 'subscription', $data['subscription_id']);
            if (!empty($data['customer_account_id'])) MembershipScope::requireResource($user, $organization, 'customer', $data['customer_account_id']);
            if (!empty($data['subscription_id'])) {
                $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $data['subscription_id'])->first();
                abort_unless($sub, 404);
                abort_if(!empty($data['customer_account_id']) && $sub->customer_id !== $data['customer_account_id'], 422);
                $data['customer_account_id'] ??= $sub->customer_id;
            }
            $now = now(); [$first, $resolve] = self::SLA[$data['priority']];
            $id = (string) Str::uuid();
            DB::table('support_tickets')->insert(['id' => $id, 'organization_id' => $organization, 'subscription_id' => $data['subscription_id'] ?? null,
                'customer_account_id' => $data['customer_account_id'] ?? null, 'subject' => $data['subject'], 'state' => 'open', 'priority' => $data['priority'],
                'assigned_user_id' => null, 'first_response_due_at' => $now->copy()->addHours($first), 'first_response_at' => null,
                'resolve_due_at' => $now->copy()->addHours($resolve), 'resolved_at' => null, 'created_by' => $user->id, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('ticket_state_history')->insert(['id' => (string) Str::uuid(), 'ticket_id' => $id, 'organization_id' => $organization, 'from_state' => null, 'to_state' => 'open', 'actor_user_id' => $user->id, 'created_at' => $now]);
            Audit::record('helpdesk.ticket_created', $user->id, $organization, $id, ['priority' => $data['priority']]);
            return DB::table('support_tickets')->where('organization_id', $organization)->where('id', $id)->first();
        });
        return response()->json(['data' => $ticket], 201);
    }

    public function show(Request $request, int $organization, string $ticket): JsonResponse
    {
        $user = $request->user(); Access::requirePermission($user, $organization, 'helpdesk.read');
        $row = $this->findTicket($user, $organization, $ticket);
        $messages = DB::table('ticket_messages')->where('organization_id', $organization)->where('ticket_id', $ticket)->orderBy('created_at')->get();
        if (!in_array('helpdesk.internal', Access::permissions(Access::membership($user, $organization)), true) || !MembershipScope::all($user, $organization)) $messages = $messages->where('kind', '!=', 'internal_note')->values();
        return response()->json(['data' => [...(array)$row, 'messages' => $messages]]);
    }

    public function message(Request $request, int $organization, string $ticket): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate(['kind' => ['required', Rule::in(['customer','internal_note','reply'])], 'body' => ['required','string','max:20000']]);
        if ($data['kind'] === 'customer') Access::requirePermission($user, $organization, 'helpdesk.reply');
        else Access::requirePermission($user, $organization, 'helpdesk.manage');
        if ($data['kind'] === 'internal_note') Access::requirePermission($user, $organization, 'helpdesk.internal');
        $message = DB::transaction(function () use ($user, $organization, $ticket, $data): object {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $row = $this->findTicket($user, $organization, $ticket, true);
            $now = now(); $id = (string) Str::uuid();
            DB::table('ticket_messages')->insert(['id' => $id, 'ticket_id' => $ticket, 'organization_id' => $organization, 'author_user_id' => $user->id,
                'kind' => $data['kind'], 'body' => $data['body'], 'created_at' => $now, 'read_at' => null]);
            if ($data['kind'] === 'reply' && $row->first_response_at === null) DB::table('support_tickets')->where('id', $ticket)->update(['first_response_at' => $now, 'updated_at' => $now]);
            Audit::record('helpdesk.message_added', $user->id, $organization, $ticket, ['kind' => $data['kind']]);
            return DB::table('ticket_messages')->where('id', $id)->first();
        });
        return response()->json(['data' => $message], 201);
    }

    public function assign(Request $request, int $organization, string $ticket): JsonResponse
    {
        $user = $request->user(); Access::requirePermission($user, $organization, 'helpdesk.manage');
        $data = $request->validate(['assigned_user_id' => ['required','uuid']]);
        $row = DB::transaction(function () use ($user, $organization, $ticket, $data): object {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $ticketRow = $this->findTicket($user, $organization, $ticket, true);
            abort_unless(DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', $data['assigned_user_id'])->exists(), 422);
            DB::table('support_tickets')->where('id', $ticket)->update(['assigned_user_id' => $data['assigned_user_id'], 'updated_at' => now()]);
            if ($ticketRow->state === 'open') $this->transitionRow($ticketRow, 'assigned', $user->id, $organization);
            Audit::record('helpdesk.ticket_assigned', $user->id, $organization, $ticket, ['assigned_user_id' => $data['assigned_user_id']]);
            return DB::table('support_tickets')->where('id', $ticket)->first();
        });
        return response()->json(['data' => $row]);
    }

    public function state(Request $request, int $organization, string $ticket): JsonResponse
    {
        $user = $request->user(); Access::requirePermission($user, $organization, 'helpdesk.manage');
        $data = $request->validate(['state' => ['required', Rule::in(['open','assigned','in_progress','waiting','resolved','closed'])]]);
        $row = DB::transaction(function () use ($user, $organization, $ticket, $data): object {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $ticketRow = $this->findTicket($user, $organization, $ticket, true);
            $this->transitionRow($ticketRow, $data['state'], $user->id, $organization);
            return DB::table('support_tickets')->where('id', $ticket)->first();
        });
        return response()->json(['data' => $row]);
    }

    public function history(Request $request, int $organization, string $ticket): JsonResponse
    {
        $user = $request->user(); Access::requirePermission($user, $organization, 'helpdesk.read');
        $this->findTicket($user, $organization, $ticket);
        return response()->json(['data' => DB::table('ticket_state_history')->where('organization_id', $organization)->where('ticket_id', $ticket)->orderBy('created_at')->get()]);
    }

    private function transitionRow(object $ticket, string $to, string $actor, int $organization): void
    {
        abort_unless(in_array($to, self::TRANSITIONS[$ticket->state] ?? [], true), 409);
        $now = now();
        $resolvedAt = $to === 'resolved' ? $now : ($to === 'open' ? null : $ticket->resolved_at);
        DB::table('support_tickets')->where('organization_id', $organization)->where('id', $ticket->id)->update(['state' => $to, 'resolved_at' => $resolvedAt, 'updated_at' => $now]);
        DB::table('ticket_state_history')->insert(['id' => (string) Str::uuid(), 'ticket_id' => $ticket->id, 'organization_id' => $organization,
            'from_state' => $ticket->state, 'to_state' => $to, 'actor_user_id' => $actor, 'created_at' => $now]);
        Audit::record('helpdesk.state_changed', $actor, $organization, $ticket->id, ['from' => $ticket->state, 'to' => $to]);
    }

    private function findTicket($user, int $organization, string $id, bool $lock = false): object
    {
        $query = DB::table('support_tickets')->where('organization_id', $organization)->where('id', $id);
        $row = ($lock ? $query->lockForUpdate() : $query)->first(); abort_unless($row, 404);
        if (!MembershipScope::all($user, $organization)) {
            $visible = false;
            if ($row->customer_account_id) $visible = DB::query()->fromSub(MembershipScope::customerIds($user, $organization), 'visible')->where('id', $row->customer_account_id)->exists();
            if (!$visible && $row->subscription_id) $visible = DB::query()->fromSub(MembershipScope::subscriptionIds($user, $organization), 'visible')->where('id', $row->subscription_id)->exists();
            abort_unless($visible, 404);
        }
        return $row;
    }

    private function scope($query, $user, int $organization): void
    {
        if (MembershipScope::all($user, $organization)) return;
        $query->where(function ($q) use ($user, $organization): void {
            $q->whereIn('customer_account_id', MembershipScope::customerIds($user, $organization))
                ->orWhereIn('subscription_id', MembershipScope::subscriptionIds($user, $organization));
        });
    }
}
