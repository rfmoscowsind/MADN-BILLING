<?php

namespace App\Http\Controllers;

use App\Domain\Helpdesk\TicketAttachments;
use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class TicketAttachmentController
{
    private const COLUMNS = ['id', 'ticket_id', 'message_id', 'uploaded_by', 'visibility', 'filename', 'content_type', 'byte_size', 'sha256', 'created_at'];

    public function index(Request $request, int $organization, string $ticket): JsonResponse
    {
        $user = $request->user();
        Access::requirePermission($user, $organization, 'helpdesk.read');
        $this->findTicket($user, $organization, $ticket);
        $query = DB::table('ticket_attachments')->where('organization_id', $organization)->where('ticket_id', $ticket);
        if (! $this->canInternal($user, $organization)) {
            $query->where('visibility', '!=', 'internal');
        }

        return response()->json(['data' => $query->orderBy('created_at')->orderBy('id')->get(self::COLUMNS)]);
    }

    public function store(Request $request, int $organization, string $ticket): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'visibility' => ['sometimes', Rule::in(['customer', 'internal'])],
            'message_id' => ['sometimes', 'nullable', 'uuid'],
            'file' => ['required', 'file', 'max:5120'],
        ]);
        $visibility = $data['visibility'] ?? 'customer';
        if ($visibility === 'internal') {
            Access::requirePermission($user, $organization, 'helpdesk.manage');
            Access::requirePermission($user, $organization, 'helpdesk.internal');
        } else {
            Access::requirePermission($user, $organization, 'helpdesk.reply');
        }
        $file = $request->file('file');
        $row = DB::transaction(function () use ($user, $organization, $ticket, $visibility, $data, $file): object {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $this->findTicket($user, $organization, $ticket, true);
            $message = $data['message_id'] ?? null;
            if ($message !== null) {
                abort_unless(DB::table('ticket_messages')->where('organization_id', $organization)
                    ->where('ticket_id', $ticket)->where('id', $message)->exists(), 404);
            }
            $bytes = file_get_contents($file->getRealPath());
            abort_unless(is_string($bytes), 422, 'Lampiran tidak dapat dibaca.');

            return TicketAttachments::store($organization, $ticket, $user->id, $visibility, $message, $file->getClientOriginalName(), $bytes);
        });

        return response()->json(['data' => $this->payload($row)], 201);
    }

    public function download(Request $request, int $organization, string $attachment): Response
    {
        $user = $request->user();
        Access::requirePermission($user, $organization, 'helpdesk.read');
        $row = DB::table('ticket_attachments')->where('organization_id', $organization)->where('id', $attachment)->first();
        abort_unless($row, 404);
        $this->findTicket($user, $organization, $row->ticket_id);
        abort_if($row->visibility === 'internal' && ! $this->canInternal($user, $organization), 404);
        $bytes = TicketAttachments::contents($row);

        return response($bytes, 200, [
            'Content-Type' => $row->content_type,
            'Content-Disposition' => 'attachment; filename="'.$row->filename.'"',
            'Content-Length' => (string) strlen($bytes),
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function payload(object $row): array
    {
        return array_intersect_key((array) $row, array_flip(self::COLUMNS));
    }

    private function canInternal($user, int $organization): bool
    {
        return in_array('helpdesk.internal', Access::permissions(Access::membership($user, $organization)), true);
    }

    private function findTicket($user, int $organization, string $id, bool $lock = false): object
    {
        $query = DB::table('support_tickets')->where('organization_id', $organization)->where('id', $id);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($row, 404);
        if (! MembershipScope::all($user, $organization)) {
            $visible = false;
            if ($row->customer_account_id) {
                $visible = DB::query()->fromSub(MembershipScope::customerIds($user, $organization), 'visible')->where('id', $row->customer_account_id)->exists();
            }
            if (! $visible && $row->subscription_id) {
                $visible = DB::query()->fromSub(MembershipScope::subscriptionIds($user, $organization), 'visible')->where('id', $row->subscription_id)->exists();
            }
            abort_unless($visible, 404);
        }

        return $row;
    }
}
