<?php

namespace App\Domain\Helpdesk;

use App\Domain\Identity\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

final class NotificationDelivery
{
    public const CHANNELS = ['email', 'wa', 'fcm'];

    /** Attempt every configured external channel for a freshly created notification. */
    public static function dispatch(int $organization, object $notification, string $actor): void
    {
        $deliveries = DB::table('notification_deliveries')->where('notification_id', $notification->id)
            ->whereIn('channel', self::CHANNELS)->orderBy('channel')->get();
        foreach ($deliveries as $delivery) {
            self::send($organization, $notification, $delivery, $actor);
        }
    }

    /** Send one delivery row; never throws, never touches the inbox row. */
    public static function send(int $organization, object $notification, object $delivery, string $actor): object
    {
        $channel = $delivery->channel;
        $url = config('notifications.endpoints.'.$channel);
        $configured = (bool) config('notifications.channels.'.$channel, false) && is_string($url) && $url !== '';
        if (! $configured) {
            DB::table('notification_deliveries')->where('id', $delivery->id)->update([
                'state' => 'skipped', 'last_error' => 'channel not configured', 'updated_at' => now(),
            ]);

            return DB::table('notification_deliveries')->where('id', $delivery->id)->first();
        }
        if ($delivery->state === 'sent') {
            return $delivery;
        }
        $payload = [
            'notification_id' => $notification->id, 'customer_account_id' => $notification->customer_account_id,
            'subscription_id' => $notification->subscription_id, 'event' => $notification->event,
            'channel' => $channel, 'title' => $notification->title, 'body' => $notification->body,
            'created_at' => $notification->created_at,
        ];
        try {
            $request = Http::acceptJson()->timeout(max(1, (int) config('notifications.timeout', 5)))
                ->withHeaders(['Idempotency-Key' => $notification->id.':'.$channel]);
            $token = config('notifications.tokens.'.$channel);
            if (is_string($token) && $token !== '') {
                $request = $request->withToken($token);
            }
            $response = $request->post($url, $payload);
            $ok = $response->successful();
            $error = $ok ? null : 'provider returned HTTP '.$response->status();
        } catch (Throwable $exception) {
            $ok = false;
            $error = 'delivery failed: '.class_basename($exception);
        }
        DB::table('notification_deliveries')->where('id', $delivery->id)->update([
            'state' => $ok ? 'sent' : 'failed',
            'attempt_count' => $delivery->attempt_count + 1,
            'last_error' => $error ? mb_substr($error, 0, 500) : null,
            'attempted_at' => now(), 'updated_at' => now(),
        ]);
        Audit::record($ok ? 'notification.delivery_sent' : 'notification.delivery_failed', $actor, $organization,
            $notification->id, ['channel' => $channel, 'delivery_id' => $delivery->id]);

        return DB::table('notification_deliveries')->where('id', $delivery->id)->first();
    }
}
