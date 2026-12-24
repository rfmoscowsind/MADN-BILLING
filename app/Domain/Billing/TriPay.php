<?php

namespace App\Domain\Billing;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

final class TriPay
{
    public static function organization(): int
    {
        abort_unless(config('tripay.enabled') && config('tripay.api_key') && config('tripay.private_key')
            && config('tripay.merchant_code') && (int) config('tripay.organization_id') > 0, 503);

        return (int) config('tripay.organization_id');
    }

    public static function create(object $checkout, object $customer, array $items): array
    {
        $payload = [
            'method' => $checkout->channel, 'merchant_ref' => $checkout->id, 'amount' => $checkout->principal_idr,
            'customer_name' => $customer->name, 'customer_email' => $customer->email, 'customer_phone' => $customer->phone,
            'order_items' => $items, 'expired_time' => strtotime($checkout->expires_at),
            'signature' => hash_hmac('sha256', config('tripay.merchant_code').$checkout->id.$checkout->principal_idr, config('tripay.private_key')),
        ];
        if (config('tripay.callback_url')) {
            $payload['callback_url'] = config('tripay.callback_url');
        }

        return self::request('POST', '/transaction/create', $payload);
    }

    public static function detail(string $reference): array
    {
        return self::request('GET', '/transaction/detail', ['reference' => $reference]);
    }

    private static function request(string $method, string $path, array $payload): array
    {
        self::organization();
        $base = config('tripay.sandbox') ? 'https://tripay.co.id/api-sandbox' : 'https://tripay.co.id/api';
        $client = Http::acceptJson()->withToken(config('tripay.api_key'))->connectTimeout(3)->timeout(10)
            ->withOptions(['allow_redirects' => false]);
        try {
            // Tripay create-transaction expects a JSON body; form-encoded nested order_items are rejected.
            $response = $method === 'POST' ? $client->post($base.$path, $payload) : $client->get($base.$path, $payload);
            $data = $response->json();
        } catch (Throwable) {
            abort(503, 'Gateway unavailable.');
        }
        abort_unless($response->successful() && is_array($data) && ($data['success'] ?? false) === true && is_array($data['data'] ?? null), 503);

        return $data['data'];
    }

    public static function signatureValid(string $body, string $signature): bool
    {
        self::organization();

        return hash_equals(hash_hmac('sha256', $body, config('tripay.private_key')), $signature);
    }

    public static function disputed(int $organization, string $subscription): bool
    {
        // A pending installation cannot proceed on a historically reversed payment.
        // An already-active service retains its independent operator-managed holds.
        if (DB::table('subscriptions')->where('organization_id', $organization)->where('id', $subscription)->where('status', 'pending_installation')->exists()
            && DB::table('invoices')->where('organization_id', $organization)->where('subscription_id', $subscription)
                ->where('kind', 'reversal_recovery')->whereNull('paid_at')->exists()) {
            return true;
        }

        return DB::table('tripay_checkouts as c')
            ->join('tripay_checkout_items as i', function ($join): void {
                $join->on('i.organization_id', '=', 'c.organization_id')->on('i.checkout_id', '=', 'c.id');
            })
            ->join('invoices as v', function ($join): void {
                $join->on('v.organization_id', '=', 'i.organization_id')->on('v.id', '=', 'i.invoice_id');
            })
            ->where('c.organization_id', $organization)->where('v.subscription_id', $subscription)
            ->where('c.status', 'review_required')->exists();
    }

    public static function disputedInvoice(int $organization, string $invoice, ?string $exceptCheckout = null): bool
    {
        return DB::table('tripay_checkouts as c')
            ->join('tripay_checkout_items as i', function ($join): void {
                $join->on('i.organization_id', '=', 'c.organization_id')->on('i.checkout_id', '=', 'c.id');
            })
            ->where('c.organization_id', $organization)->where('i.invoice_id', $invoice)
            ->whereIn('c.status', ['creating', 'review_required'])
            ->when($exceptCheckout !== null, fn ($query) => $query->where('c.id', '!=', $exceptCheckout))
            ->exists();
    }

    public static function reversalConcern(?string $reason): bool
    {
        return in_array($reason, ['provider_reversal', 'provider_reversal_signed'], true);
    }

    public static function matches(object $checkout, array $data, string $reference): bool
    {
        foreach (['amount', 'fee_customer', 'fee_merchant', 'total_fee', 'amount_received'] as $key) {
            if (! isset($data[$key]) || filter_var($data[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 51000000000000]]) === false) {
                return false;
            }
        }
        $fee = (int) $data['fee_customer'];

        return ($data['merchant_ref'] ?? null) === $checkout->id
            && ($data['reference'] ?? null) === $reference
            && ($data['payment_method'] ?? null) === $checkout->channel
            && (int) $data['fee_merchant'] === 0
            && (int) $data['total_fee'] === $fee
            && (int) $data['amount'] === $checkout->principal_idr + $fee
            && (int) $data['amount_received'] === $checkout->principal_idr
            && ($checkout->provider_reference === null || $checkout->provider_reference === $reference)
            && ($checkout->fee_customer_idr === null || $checkout->fee_customer_idr === $fee)
            && $fee <= 1000000000000;
    }
}
