<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Identity\PortalAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class PortalTicketController
{
    private const SLA = ['urgent' => [1, 4], 'high' => [4, 24], 'normal' => [24, 72], 'low' => [72, 120]];

    public function index(Request $request, string $binding): JsonResponse
    {
        $account = PortalAccess::binding($request->user(), $binding);
        $request->validate(['state' => ['sometimes', Rule::in(['open', 'assigned', 'in_progress', 'waiting', 'resolved', 'closed'])], 'page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $query = DB::table('support_tickets')->where('organization_id', $account->organization_id)->where('customer_account_id', $account->customer_id);
        if ($request->filled('state')) {
            $query->where('state', (string) $request->input('state'));
        }

        return response()->json(['data' => $query->orderByDesc('created_at')->orderBy('id')->paginate(50, [
            'id', 'subscription_id', 'subject', 'state', 'priority', 'first_response_due_at', 'first_response_at',
            'resolve_due_at', 'resolved_at', 'created_at', 'updated_at',
        ])]);
    }

    public function store(Request $request, string $binding): JsonResponse
    {
        $account = PortalAccess::binding($request->user(), $binding);
        $data = $request->validate([
            'subscription_id' => ['nullable', 'uuid'],
            'subject' => ['required', 'string', 'max:200'],
            'priority' => ['required', Rule::in(array_keys(self::SLA))],
            'body' => ['nullable', 'string', 'max:20000'],
        ]);
        $ticket = DB::transaction(function () use ($request, $account, $data): object {
            $org = (int) $account->organization_id;
            DB::table('organizations')->where('id', $org)->lockForUpdate()->first();
            if (! empty($data['subscription_id'])) {
                $owned = DB::table('subscriptions')->where('organization_id', $org)
                    ->where('customer_id', $account->customer_id)->where('id', $data['subscription_id'])->exists();
                abort_unless($owned, 404);
            }
            $now = now();
            [$first, $resolve] = self::SLA[$data['priority']];
            $id = (string) Str::uuid();
            DB::table('support_tickets')->insert([
                'id' => $id, 'organization_id' => $org, 'subscription_id' => $data['subscription_id'] ?? null,
                'customer_account_id' => $account->customer_id, 'subject' => $data['subject'], 'state' => 'open',
                'priority' => $data['priority'], 'assigned_user_id' => null,
                'first_response_due_at' => $now->copy()->addHours($first), 'first_response_at' => null,
                'resolve_due_at' => $now->copy()->addHours($resolve), 'resolved_at' => null,
                'created_by' => $request->user()->id, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('ticket_state_history')->insert([
                'id' => (string) Str::uuid(), 'ticket_id' => $id, 'organization_id' => $org,
                'from_state' => null, 'to_state' => 'open', 'actor_user_id' => $request->user()->id, 'created_at' => $now,
            ]);
            if (! empty($data['body'])) {
                DB::table('ticket_messages')->insert([
                    'id' => (string) Str::uuid(), 'ticket_id' => $id, 'organization_id' => $org,
                    'author_user_id' => $request->user()->id, 'kind' => 'customer', 'body' => $data['body'],
                    'created_at' => $now, 'read_at' => null,
                ]);
            }
            Audit::record('helpdesk.ticket_created', $request->user()->id, $org, $id, ['priority' => $data['priority'], 'source' => 'portal']);

            return DB::table('support_tickets')->where('organization_id', $org)->where('id', $id)->first();
        });

        return response()->json(['data' => $ticket], 201);
    }

    public function show(Request $request, string $binding, string $ticket): JsonResponse
    {
        $account = PortalAccess::binding($request->user(), $binding);
        $request->validate(['after' => ['sometimes', 'date']]);
        $row = $this->findTicket($account, $ticket);
        $messages = DB::table('ticket_messages')->where('organization_id', $account->organization_id)
            ->where('ticket_id', $row->id)->where('kind', '!=', 'internal_note');
        if ($request->filled('after')) {
            $messages->where('created_at', '>', CarbonImmutable::parse((string) $request->input('after')));
        }

        return response()->json(['data' => [
            ...(array) $row,
            'messages' => $messages->orderBy('created_at')->orderBy('id')->get(),
            'server_time' => now()->toISOString(),
        ]]);
    }

    public function message(Request $request, string $binding, string $ticket): JsonResponse
    {
        $account = PortalAccess::binding($request->user(), $binding);
        $data = $request->validate(['body' => ['required', 'string', 'max:20000'], 'kind' => ['sometimes', Rule::in(['customer'])]]);
        $message = DB::transaction(function () use ($request, $account, $ticket, $data): object {
            $org = (int) $account->organization_id;
            DB::table('organizations')->where('id', $org)->lockForUpdate()->first();
            $row = $this->findTicket($account, $ticket, true);
            $now = now();
            $id = (string) Str::uuid();
            DB::table('ticket_messages')->insert([
                'id' => $id, 'ticket_id' => $row->id, 'organization_id' => $org,
                'author_user_id' => $request->user()->id, 'kind' => 'customer', 'body' => $data['body'],
                'created_at' => $now, 'read_at' => null,
            ]);
            if (in_array($row->state, ['resolved', 'closed'], true)) {
                DB::table('support_tickets')->where('organization_id', $org)->where('id', $row->id)
                    ->update(['state' => 'open', 'resolved_at' => null, 'updated_at' => $now]);
                DB::table('ticket_state_history')->insert([
                    'id' => (string) Str::uuid(), 'ticket_id' => $row->id, 'organization_id' => $org,
                    'from_state' => $row->state, 'to_state' => 'open', 'actor_user_id' => $request->user()->id, 'created_at' => $now,
                ]);
                Audit::record('helpdesk.state_changed', $request->user()->id, $org, $row->id, ['from' => $row->state, 'to' => 'open', 'source' => 'portal']);
            } else {
                DB::table('support_tickets')->where('organization_id', $org)->where('id', $row->id)->update(['updated_at' => $now]);
            }
            Audit::record('helpdesk.message_added', $request->user()->id, $org, $row->id, ['kind' => 'customer', 'source' => 'portal']);

            return DB::table('ticket_messages')->where('id', $id)->first();
        });

        return response()->json(['data' => $message], 201);
    }

    private function findTicket(object $account, string $id, bool $lock = false): object
    {
        $query = DB::table('support_tickets')->where('organization_id', $account->organization_id)
            ->where('customer_account_id', $account->customer_id)->where('id', $id);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($row, 404);

        return $row;
    }
}
