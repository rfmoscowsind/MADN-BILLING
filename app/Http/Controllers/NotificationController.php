<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Audit;
use App\Domain\Helpdesk\NotificationDelivery;
use App\Domain\Identity\MembershipScope;
use App\Domain\Identity\OrganizationAccess as Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

final class NotificationController
{
    private const PLACEHOLDERS = ['customer_name', 'invoice_number', 'amount', 'due_date'];

    public function templates(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'notifications.read');
        return response()->json(['data' => DB::table('notification_templates')->where('organization_id', $organization)->orderBy('event')->orderBy('channel')->paginate(50)]);
    }

    public function saveTemplate(Request $request, int $organization, string $event, string $channel): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'notifications.manage');
        abort_unless(preg_match('/^[a-z][a-z0-9_.-]{1,99}$/', $event), 404);
        abort_unless(in_array($channel, ['in_app','email','wa','fcm'], true), 404);
        $data = $request->validate(['subject' => ['required','string','max:200'], 'body' => ['required','string','max:20000'], 'enabled' => ['required','boolean']]);
        self::render($data['subject'], []);
        self::render($data['body'], []);
        [$row, $created] = DB::transaction(function () use ($request, $organization, $event, $channel, $data): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $existing = DB::table('notification_templates')->where('organization_id', $organization)->where('event', $event)->where('channel', $channel)->lockForUpdate()->first();
            $now = now();
            if ($existing) DB::table('notification_templates')->where('id', $existing->id)->update([...$data, 'updated_at' => $now]);
            else DB::table('notification_templates')->insert(['id' => (string) Str::uuid(), 'organization_id' => $organization, 'event' => $event, 'channel' => $channel, ...$data, 'created_at' => $now, 'updated_at' => $now]);
            $row = DB::table('notification_templates')->where('organization_id', $organization)->where('event', $event)->where('channel', $channel)->first();
            Audit::record('notification.template_saved', $request->user()->id, $organization, $row->id, ['event' => $event, 'channel' => $channel]);
            return [$row, $existing === null];
        });
        return response()->json(['data' => $row], $created ? 201 : 200);
    }

    public function preview(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'notifications.manage');
        $data = $request->validate(['subject' => ['required','string','max:200'], 'body' => ['required','string','max:20000'], 'values' => ['sometimes','array']]);
        $values = $data['values'] ?? [];
        return response()->json(['data' => ['subject' => self::render($data['subject'], $values), 'body' => self::render($data['body'], $values)]]);
    }

    public function store(Request $request, int $organization): JsonResponse
    {
        $user = $request->user(); Access::requirePermission($user, $organization, 'notifications.manage');
        $data = $request->validate(['event' => ['required','string','max:100'], 'dedup_key' => ['required','string','max:160'], 'customer_account_id' => ['nullable','uuid'], 'subscription_id' => ['nullable','uuid'], 'title' => ['sometimes','string','max:200'], 'body' => ['sometimes','string','max:20000'], 'values' => ['sometimes','array']]);
        abort_unless(!empty($data['customer_account_id']) || !empty($data['subscription_id']), 422);
        if (!empty($data['customer_account_id'])) MembershipScope::requireResource($user, $organization, 'customer', $data['customer_account_id']);
        if (!empty($data['subscription_id'])) MembershipScope::requireResource($user, $organization, 'subscription', $data['subscription_id']);
        if (!empty($data['subscription_id']) && !empty($data['customer_account_id'])) {
            $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $data['subscription_id'])->first();
            abort_unless($sub && $sub->customer_id === $data['customer_account_id'], 422);
        }
        $existing = DB::table('notifications')->where('organization_id', $organization)->where('dedup_key', $data['dedup_key'])->first();
        if ($existing) {
            abort_unless(($existing->customer_account_id ?? null) === ($data['customer_account_id'] ?? null)
                && ($existing->subscription_id ?? null) === ($data['subscription_id'] ?? null), 409);
            return response()->json(['data' => $existing], 200);
        }
        $inApp = DB::table('notification_templates')->where('organization_id', $organization)->where('event', $data['event'])->where('channel', 'in_app')->where('enabled', true)->first();
        $values = $data['values'] ?? [];
        $title = $inApp ? self::render($inApp->subject, $values) : ($data['title'] ?? null);
        $body = $inApp ? self::render($inApp->body, $values) : ($data['body'] ?? null);
        abort_unless(is_string($title) && is_string($body), 422);
        [$notification, $created] = DB::transaction(function () use ($request, $organization, $data, $title, $body, $user): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            if (!empty($data['customer_account_id'])) MembershipScope::requireResource($user, $organization, 'customer', $data['customer_account_id']);
            if (!empty($data['subscription_id'])) MembershipScope::requireResource($user, $organization, 'subscription', $data['subscription_id']);
            $already = DB::table('notifications')->where('organization_id', $organization)->where('dedup_key', $data['dedup_key'])->first();
            if ($already) {
                abort_unless(($already->customer_account_id ?? null) === ($data['customer_account_id'] ?? null)
                    && ($already->subscription_id ?? null) === ($data['subscription_id'] ?? null), 409);
                return [$already, false];
            }
            $id = (string) Str::uuid(); $now = now();
            DB::table('notifications')->insert(['id' => $id, 'organization_id' => $organization, 'customer_account_id' => $data['customer_account_id'] ?? null,
                'subscription_id' => $data['subscription_id'] ?? null, 'event' => $data['event'], 'title' => $title, 'body' => $body, 'read_at' => null,
                'dedup_key' => $data['dedup_key'], 'created_at' => $now, 'updated_at' => $now]);
            Audit::record('notification.created', $request->user()->id, $organization, $id, ['event' => $data['event']]);
            return [DB::table('notifications')->where('id', $id)->first(), true];
        });
        if (!$created) return response()->json(['data' => $notification], 200);
        try {
            DB::transaction(function () use ($organization, $data, $notification): void {
                $channels = DB::table('notification_templates')->where('organization_id', $organization)->where('event', $data['event'])->where('enabled', true)->pluck('channel')->all();
                $channels = array_values(array_unique(array_merge(['in_app'], $channels)));
                foreach ($channels as $channel) {
                    $configured = $channel === 'in_app' || (bool) config('notifications.channels.'.$channel, false);
                    $now = now();
                    DB::table('notification_deliveries')->insert(['id' => (string) Str::uuid(), 'notification_id' => $notification->id, 'channel' => $channel,
                        'state' => $channel === 'in_app' ? 'sent' : ($configured ? 'pending' : 'skipped'), 'attempt_count' => $channel === 'in_app' ? 1 : 0,
                        'last_error' => $channel !== 'in_app' && !$configured ? 'channel not configured' : null, 'attempted_at' => $channel === 'in_app' ? $now : null, 'created_at' => $now, 'updated_at' => $now]);
                }
            });
        } catch (Throwable) {
            // Inbox creation is canonical; delivery bookkeeping is best-effort.
        }
        try {
            NotificationDelivery::dispatch($organization, $notification, (string) $user->id);
        } catch (Throwable) {
            // Delivery failures never block the canonical inbox row.
        }
        return response()->json(['data' => $notification], 201);
    }

    public function index(Request $request, int $organization): JsonResponse
    {
        $user = $request->user(); Access::requirePermission($user, $organization, 'notifications.read');
        $request->validate(['unread' => ['sometimes','boolean'], 'event' => ['sometimes','string','max:100'], 'page' => ['sometimes','integer','min:1','max:100000']]);
        $query = DB::table('notifications')->where('organization_id', $organization);
        if ($request->boolean('unread')) $query->whereNull('read_at');
        if ($request->filled('event')) $query->where('event', $request->string('event'));
        if (!MembershipScope::all($user, $organization)) $query->where(function ($q) use ($user, $organization): void {
            $q->whereIn('customer_account_id', MembershipScope::customerIds($user, $organization))->orWhereIn('subscription_id', MembershipScope::subscriptionIds($user, $organization));
        });
        return response()->json(['data' => $query->orderByDesc('created_at')->paginate(50)]);
    }

    public function read(Request $request, int $organization, string $notification): JsonResponse
    {
        $user = $request->user(); Access::requirePermission($user, $organization, 'notifications.read');
        $row = DB::transaction(function () use ($user, $organization, $notification): object {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $query = DB::table('notifications')->where('organization_id', $organization)->where('id', $notification);
            if (!MembershipScope::all($user, $organization)) $query->where(function ($q) use ($user, $organization): void {
                $q->whereIn('customer_account_id', MembershipScope::customerIds($user, $organization))->orWhereIn('subscription_id', MembershipScope::subscriptionIds($user, $organization));
            });
            $row = $query->lockForUpdate()->first(); abort_unless($row, 404);
            if (!$row->read_at) { DB::table('notifications')->where('id', $notification)->update(['read_at' => now(), 'updated_at' => now()]); Audit::record('notification.read', $user->id, $organization, $notification); }
            return DB::table('notifications')->where('id', $notification)->first();
        });
        return response()->json(['data' => $row]);
    }

    public function deliveries(Request $request, int $organization, string $notification): JsonResponse
    {
        $user = $request->user(); Access::requirePermission($user, $organization, 'notifications.read');
        $row = DB::table('notifications')->where('organization_id', $organization)->where('id', $notification)->first(); abort_unless($row, 404);
        if (!MembershipScope::all($user, $organization)) {
            $visible = ($row->customer_account_id && DB::query()->fromSub(MembershipScope::customerIds($user, $organization), 'c')->where('id', $row->customer_account_id)->exists())
                || ($row->subscription_id && DB::query()->fromSub(MembershipScope::subscriptionIds($user, $organization), 's')->where('id', $row->subscription_id)->exists());
            abort_unless($visible, 404);
        }
        return response()->json(['data' => DB::table('notification_deliveries')->where('notification_id', $notification)->orderBy('created_at')->get()]);
    }

    public function retryDelivery(Request $request, int $organization, string $notification, string $delivery): JsonResponse
    {
        $user = $request->user();
        Access::requirePermission($user, $organization, 'notifications.manage');
        $row = DB::transaction(function () use ($user, $organization, $notification, $delivery): object {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $message = DB::table('notifications')->where('organization_id', $organization)->where('id', $notification)->first();
            abort_unless($message, 404);
            $deliveryRow = DB::table('notification_deliveries')->where('notification_id', $notification)->where('id', $delivery)->first();
            abort_unless($deliveryRow, 404);
            abort_if($deliveryRow->channel === 'in_app', 422);
            return NotificationDelivery::send($organization, $message, $deliveryRow, (string) $user->id);
        });
        return response()->json(['data' => $row]);
    }

    private static function render(string $text, array $values): string
    {
        preg_match_all('/{{\s*([a-z_]+)\s*}}/', $text, $matches);
        foreach (array_unique($matches[1]) as $placeholder) if (!in_array($placeholder, self::PLACEHOLDERS, true)) abort(422, 'Placeholder tidak diizinkan.');
        $remainder = preg_replace('/{{\s*[a-z_]+\s*}}/', '', $text);
        if (str_contains($remainder, '{{') || str_contains($remainder, '}}')) abort(422, 'Format placeholder tidak valid.');
        foreach ($values as $key => $value) {
            if (!in_array($key, self::PLACEHOLDERS, true) || !is_scalar($value)) abort(422, 'Placeholder tidak diizinkan.');
            if ($key === 'amount' && (!is_int($value) || $value < 0 || $value > 1000000000000)) abort(422, 'Nominal harus berupa integer IDR yang valid.');
        }
        return preg_replace_callback('/{{\s*([a-z_]+)\s*}}/', fn ($m) => htmlspecialchars((string) ($values[$m[1]] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $text);
    }
}
