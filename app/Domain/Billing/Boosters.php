<?php

namespace App\Domain\Billing;

use App\Domain\Identity\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Boosters
{
    /**
     * Booster is paid first: the order stays awaiting_payment until its
     * one-off invoice is settled by the normal verified payment path.
     */
    public static function order(int $organization, string $subscription, string $product, string $requestId, string $actor): array
    {
        return DB::transaction(function () use ($organization, $subscription, $product, $requestId, $actor): array {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $subscription)->lockForUpdate()->first();
            abort_unless($sub, 404);
            $requestId = strtolower($requestId);
            $prior = DB::table('booster_orders')->where('organization_id', $organization)->where('request_id', $requestId)->first();
            if ($prior) {
                abort_unless($prior->subscription_id === $subscription && $prior->booster_product_id === $product
                    && $prior->customer_account_id === $sub->customer_id, 409);

                return [self::record($organization, $prior->id), false];
            }
            abort_unless($sub->status === 'active', 409, 'Booster hanya untuk layanan yang sudah aktif.');
            $plan = DB::table('booster_products')->where('organization_id', $organization)->where('id', $product)->first();
            abort_unless($plan, 404);
            abort_unless($plan->available, 409, 'Booster sedang tidak tersedia.');
            abort_if(DB::table('booster_orders')->where('organization_id', $organization)->where('subscription_id', $subscription)
                ->where('status', 'awaiting_payment')->exists(), 409, 'Masih ada pesanan booster yang menunggu pembayaran.');
            $today = now('Asia/Jakarta')->toDateString();
            $invoice = (string) Str::uuid();
            DB::table('invoices')->insert(['id' => $invoice, 'organization_id' => $organization, 'subscription_id' => $subscription,
                'kind' => 'booster', 'issued_on' => $today, 'due_on' => $today, 'amount_idr' => $plan->price_idr,
                'created_at' => now(), 'updated_at' => now()]);
            $id = (string) Str::uuid();
            DB::table('booster_orders')->insert([
                'id' => $id, 'organization_id' => $organization, 'subscription_id' => $subscription,
                'booster_product_id' => $plan->id, 'customer_account_id' => $sub->customer_id, 'request_id' => $requestId,
                'status' => 'awaiting_payment', 'price_idr' => $plan->price_idr, 'duration_hours' => $plan->duration_hours,
                'download_kbps' => $plan->download_kbps, 'upload_kbps' => $plan->upload_kbps, 'invoice_id' => $invoice,
                'requested_by' => $actor, 'created_at' => now(), 'updated_at' => now(),
            ]);
            Audit::record('booster.order_requested', $actor, $organization, $id, [
                'booster_product_id' => $plan->id, 'price_idr' => (int) $plan->price_idr, 'invoice_id' => $invoice,
            ]);

            return [self::record($organization, $id), true];
        });
    }

    /** Called by InvoiceSettlement::allocate while the organization/invoice locks are held. */
    public static function paid(int $organization, string $invoice): void
    {
        $now = now();
        $orders = DB::table('booster_orders')->where('organization_id', $organization)->where('invoice_id', $invoice)
            ->where('status', 'awaiting_payment')->lockForUpdate()->get();
        foreach ($orders as $order) {
            // Only one booster is effective per subscription; a newer paid
            // booster replaces the previous one without extending its window.
            DB::table('booster_orders')->where('organization_id', $organization)->where('subscription_id', $order->subscription_id)
                ->where('status', 'active')->update(['status' => 'expired', 'updated_at' => $now]);
            DB::table('booster_orders')->where('organization_id', $organization)->where('id', $order->id)->update([
                'status' => 'active', 'paid_at' => $now, 'starts_at' => $now,
                'expires_at' => $now->copy()->addHours((int) $order->duration_hours), 'updated_at' => $now,
            ]);
            Audit::record('booster.activated', null, $organization, $order->id, ['invoice_id' => $invoice, 'expires_at' => $now->copy()->addHours((int) $order->duration_hours)->toIso8601String()]);
        }
    }

    public static function reconcile(int $organization, string $subscription): void
    {
        DB::transaction(function () use ($organization, $subscription): void {
            DB::table('organizations')->where('id', $organization)->lockForUpdate()->first();
            $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $subscription)->lockForUpdate()->first();
            abort_unless($sub, 404);
            $now = now();
            $paidInvoices = DB::table('booster_orders as o')->join('invoices as i', function ($join): void {
                $join->on('i.organization_id', '=', 'o.organization_id')->on('i.id', '=', 'o.invoice_id');
            })->where('o.organization_id', $organization)->where('o.subscription_id', $subscription)
                ->where('o.status', 'awaiting_payment')->whereNotNull('i.paid_at')->pluck('o.invoice_id');
            foreach ($paidInvoices as $invoice) {
                self::paid($organization, $invoice);
            }
            $expired = DB::table('booster_orders')->where('organization_id', $organization)->where('subscription_id', $subscription)
                ->where('status', 'active')->where('expires_at', '<=', $now)->pluck('id');
            foreach ($expired as $id) {
                DB::table('booster_orders')->where('organization_id', $organization)->where('id', $id)
                    ->update(['status' => 'expired', 'updated_at' => $now]);
                Audit::record('booster.expired', null, $organization, $id);
            }
        });
    }

    /**
     * Effective speed always starts from the CURRENT base product revision, so
     * an expired booster restores whatever the base package is at that time.
     */
    public static function effective(int $organization, string $subscription): array
    {
        $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $subscription)->first();
        abort_unless($sub, 404);
        $base = DB::table('products as p')->join('product_revisions as r', function ($join): void {
            $join->on('r.organization_id', '=', 'p.organization_id')->on('r.product_id', '=', 'p.id')->on('r.revision', '=', 'p.current_revision');
        })->where('p.organization_id', $organization)->where('p.id', $sub->product_id)
            ->first(['r.revision', 'r.download_kbps', 'r.upload_kbps']);
        $active = DB::table('booster_orders')->where('organization_id', $organization)->where('subscription_id', $subscription)
            ->where('status', 'active')->where('expires_at', '>', now())->orderByDesc('expires_at')->first();

        return [
            'base_revision' => (int) $base->revision,
            'base_download_kbps' => (int) $base->download_kbps,
            'base_upload_kbps' => (int) $base->upload_kbps,
            'booster_id' => $active?->id,
            'booster_expires_at' => $active?->expires_at,
            'download_kbps' => $active ? max((int) $base->download_kbps, (int) $active->download_kbps) : (int) $base->download_kbps,
            'upload_kbps' => $active ? max((int) $base->upload_kbps, (int) $active->upload_kbps) : (int) $base->upload_kbps,
        ];
    }

    private static function record(int $organization, string $id): object
    {
        return DB::table('booster_orders')->where('organization_id', $organization)->where('id', $id)->first();
    }
}
