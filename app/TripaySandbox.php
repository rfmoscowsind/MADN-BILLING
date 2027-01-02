<?php

namespace App;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class TripaySandbox
{
    private static function config(): array
    {
        $c = config('tripay_sandbox');
        abort_unless(app()->environment('local', 'testing') && ($c['enabled'] ?? false) === true, 404);
        foreach (['key', 'private', 'merchant', 'callback'] as $field) {
            abort_unless(is_string($c[$field] ?? null) && trim($c[$field]) !== '', 503);
        }
        abort_unless(filter_var($c['callback'], FILTER_VALIDATE_URL)
            && parse_url($c['callback'], PHP_URL_SCHEME) === 'https'
            && parse_url($c['callback'], PHP_URL_PATH) === '/api/v1/qa/tripay-sandbox', 503);
        return $c;
    }

    private static function client(array $c)
    {
        return Http::baseUrl('https://tripay.co.id/api-sandbox/transaction/')
            ->withToken($c['key'])->withoutRedirecting()->connectTimeout(3)->timeout(8);
    }

    // Operator-only synthetic checkout. Never accepts a customer or invoice identifier.
    public static function create(string $method, int $amount): array
    {
        abort_unless(app()->runningInConsole(), 403);
        $c = self::config();
        abort_unless(preg_match('/^[A-Z0-9]{2,16}VA$/D', $method) && $amount > 0 && $amount <= 1000000, 422);
        $id = 'QA'.Str::upper(Str::random(20));
        DB::table('qa_tripay_sandbox')->insert([
            'merchant_ref'=>$id, 'principal'=>$amount, 'method'=>$method, 'status'=>'CREATING',
        ]);
        $response = self::client($c)->asForm()->post('create', [
            'method'=>$method, 'merchant_ref'=>$id, 'amount'=>$amount,
            'customer_name'=>'QA Sandbox', 'customer_email'=>'qa@example.com',
            'order_items'=>[['name'=>'QA Sandbox', 'price'=>$amount, 'quantity'=>1]],
            'callback_url'=>$c['callback'],
            'signature'=>hash_hmac('sha256', $c['merchant'].$id.$amount, $c['private']),
        ]);
        $data = $response->json('data');
        abort_unless($response->successful() && $response->json('success') === true
            && ($data['merchant_ref'] ?? null) === $id && is_string($data['reference'] ?? null)
            && preg_match('/^T[A-Za-z0-9]{1,99}$/D', $data['reference'])
            && ($data['payment_method'] ?? null) === $method
            && ($data['status'] ?? null) === 'UNPAID', 502);
        self::amounts($data, $amount, 'amount');
        DB::table('qa_tripay_sandbox')->where('merchant_ref', $id)->update([
            'reference'=>$data['reference'], 'fee_customer'=>$data['fee_customer'], 'status'=>'UNPAID',
        ]);
        return ['merchant_ref'=>$id, 'reference'=>$data['reference']];
    }

    private static function amounts(array $data, int $principal, string $field): void
    {
        $fee = $data['fee_customer'] ?? null;
        abort_unless(is_int($fee) && $fee >= 0 && ($data['fee_merchant'] ?? null) === 0
            && ($data['total_fee'] ?? null) === $fee && ($data[$field] ?? null) === $principal + $fee
            && ($data['amount_received'] ?? null) === $principal, 409);
    }

    public static function callback(Request $request): array
    {
        $c = self::config();
        $raw = $request->getContent();
        abort_unless(strlen($raw) <= 32768 && $request->isJson(), 422);
        abort_unless(hash_equals(hash_hmac('sha256', $raw, $c['private']),
            (string)$request->header('X-Callback-Signature')), 403);
        abort_unless($request->header('X-Callback-Event') === 'payment_status', 422);
        $data = json_decode($raw, true, 16);
        $status = $data['status'] ?? null;
        abort_unless(is_string($data['reference'] ?? null) && is_string($data['merchant_ref'] ?? null)
            && ($data['is_closed_payment'] ?? null) === 1
            && in_array($status, ['PAID','FAILED','EXPIRED','REFUND'], true), 422);
        $query = DB::table('qa_tripay_sandbox')->where('merchant_ref', $data['merchant_ref'])
            ->where('reference', $data['reference']);
        $row = (clone $query)->first();
        abort_unless($row, 404);
        self::amounts($data, $row->principal, 'total_amount');
        abort_unless($row->method === ($data['payment_method_code'] ?? null)
            && $row->fee_customer === $data['fee_customer'], 409);
        if ($row->status === $status) return ['success'=>true, 'replay'=>true];

        $response = self::client($c)->get('detail', ['reference'=>$row->reference]);
        $detail = $response->json('data');
        abort_unless($response->successful() && $response->json('success') === true
            && ($detail['reference'] ?? null) === $row->reference
            && ($detail['merchant_ref'] ?? null) === $row->merchant_ref
            && ($detail['payment_method'] ?? null) === $row->method
            && ($detail['fee_customer'] ?? null) === $row->fee_customer
            && ($detail['status'] ?? null) === $status, 503);
        self::amounts($detail, $row->principal, 'amount');
        return DB::transaction(function () use ($query, $status) {
            $current = (clone $query)->lockForUpdate()->first();
            abort_unless($current, 404);
            if ($current->status === $status) return ['success'=>true, 'replay'=>true];
            abort_unless($status === 'REFUND' ? $current->status === 'PAID' : $current->status === 'UNPAID', 409);
            $query->update(['status'=>$status, 'verified_at'=>now()]);
            return ['success'=>true];
        });
    }
}
