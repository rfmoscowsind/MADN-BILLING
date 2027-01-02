<?php

use App\WanLookup;
use App\SerialLinks;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::post('/admin/customers/{action}', function (Request $request, string $action, WanLookup $lookup) {
    abort_unless($request->user()->is_admin, 403);
    try {
        if ($action==='optical-options') return response()->json(['options'=>SerialLinks::options()])->header('Cache-Control','no-store');
        if ($action==='optical-link') return SerialLinks::update($request);
        if ($action === 'create') {
            $data = $request->validate(['name' => 'required|string|max:100', 'phone' => 'required|regex:/^\+?[0-9]{8,16}$/', 'email' => 'nullable|email|max:150']);
            $id = DB::table('users')->insertGetId($data + ['password' => bcrypt(bin2hex(random_bytes(32))), 'created_at' => now()]);

            return ['customer' => $id];
        }
        if ($action === 'subscribe') {
            $data = $request->validate(['user_id' => 'required|integer', 'location' => 'required|string|max:100', 'plan_id' => 'required|integer', 'access_medium' => 'sometimes|nullable|in:gpon,ethernet,wireless,other', 'due_date' => 'nullable|date_format:Y-m-d']);
            abort_unless(DB::table('users')->where('id', $data['user_id'])->where('is_admin', false)->exists(), 404);

            return DB::transaction(function () use ($data) {
                $plan = DB::table('plans')->where('id', $data['plan_id'])->where('active', true)->sharedLock()->first();
                if (! $plan) {
                    return response()->json(['message' => 'Pilih paket aktif.'], 422);
                }

                if($plan->billing_mode==='postpaid'){
                    abort_unless(!empty($data['due_date']),422,'Tanggal mulai layanan wajib diisi.');
                    $start=CarbonImmutable::parse($data['due_date'],'Asia/Jakarta');
                    $end=\App\Invoices::boundary($start);
                    $data['billing_mode']='postpaid';
                    $data['terms_days']=$plan->terms_days;
                    $data['due_day_anchor']=$start->day;
                    $data['period_start']=$start->toDateString();
                    $data['period_end']=$end->toDateString();
                    $data['due_date']=$end->addDays($plan->terms_days)->toDateString();
                } elseif (empty($data['due_date'])) {
                    $data['due_date'] = \App\Invoices::boundary(CarbonImmutable::today('Asia/Jakarta'))->toDateString();
                }
                return ['subscription' => DB::table('subscriptions')->insertGetId($data + [
                    'plan' => $plan->name, 'price' => $plan->price, 'speed' => $plan->speed, 'access_medium' => $data['access_medium'] ?? null,
                    'upload_speed' => $plan->upload_speed, 'profile' => $plan->profile,
                    'due_day_anchor' => isset($data['due_date']) ? CarbonImmutable::parse($data['due_date'], 'Asia/Jakarta')->day : null,
                ])];
            });
        }
        if ($action === 'due-date') {
            $data = $request->validate(['id' => 'required|integer|min:1', 'due_date' => 'required|date_format:Y-m-d']);

            return DB::transaction(function () use ($data, $request) {
                $id = (int) $data['id'];
                DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['madn-billing-invoice-issue']);
                DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["madn-billing-subscription:$id"]);
                $subscription = DB::table('subscriptions')->where('id', $id)->lockForUpdate()->first();
                abort_unless($subscription, 404);
                abort_if($subscription->billing_mode==='postpaid',409,'Tanggal mengikuti periode pascabayar.');
                $openInvoice = DB::table('invoices as i')->leftJoin('manual_payments as p', 'p.invoice_id', '=', 'i.id')
                    ->where('i.subscription_id', $id)->whereNull('p.invoice_id')->exists();
                abort_unless(! $openInvoice, 409, 'Selesaikan tagihan terbuka sebelum mengubah jatuh tempo.');
                abort_unless(! DB::table('invoices')->where('subscription_id', $id)->where('due_date', $data['due_date'])->exists(), 409, 'Tanggal sudah pernah ditagihkan.');
                DB::table('subscriptions')->where('id', $id)->update([
                    'due_date' => $data['due_date'],
                    'due_day_anchor' => CarbonImmutable::parse($data['due_date'], 'Asia/Jakarta')->day,
                ]);
                DB::table('subscription_due_date_audits')->insert([
                    'subscription_id' => $id, 'old_due_date' => $subscription->due_date, 'new_due_date' => $data['due_date'],
                    'admin_id' => $request->user()->id, 'changed_at' => CarbonImmutable::now('Asia/Jakarta')->toIso8601String(),
                ]);

                return ['updated' => true];
            });
        }
        if ($action === 'list') {
            return response()->json([
                'links'=>SerialLinks::all(),
                'plans' => DB::table('plans')->where('active', true)->orderBy('speed')->get(['id', 'name', 'speed', 'upload_speed', 'price', 'profile','billing_mode','terms_days']),
                'customers' => DB::table('users')->where('is_admin', false)->orderBy('name')->get(['id', 'name', 'phone', 'email']),
                'services' => DB::table('subscriptions as s')->leftJoin('devices as d', 'd.subscription_id', '=', 's.id')
                    ->orderBy('s.id')->get(['s.*', 'd.id as device', 'd.serial', 'd.model', 'd.method', 'd.identity', 'd.wan_ip']),
            ])->header('Cache-Control', 'private, no-store');
        }
        $data = $request->validate(['serial' => 'required|string|regex:/^[a-zA-Z0-9_.:-]{4,64}$/']);
        try {
            $options = $lookup->find(strtoupper($data['serial']));
        } catch (Throwable $e) {
            return response()->json(['message' => 'Gagal membaca ACS atau MikroTik. Periksa koneksi.'], 503);
        }
        if ($action === 'lookup') {
            return response()->json(['options' => $options])->header('Cache-Control', 'no-store');
        }
        $request->validate(['subscription' => 'required|integer', 'choice' => 'required|array']);
        $match = collect($options)->first(fn ($o) => $o['ok'] && collect(['serial', 'method', 'ip', 'identity', 'path'])->every(fn ($key) => $o[$key] === $request->input("choice.$key")));
        if (! $match) {
            return response()->json(['message' => 'WAN berubah atau belum terverifikasi. Cari ulang.'], 409);
        }

        return DB::transaction(function () use ($request, $match) {
            $id = $request->integer('subscription');
            abort_unless(DB::table('subscriptions')->where('id', $id)->lockForUpdate()->first(), 404);
            if (DB::table('devices')->where('subscription_id', $id)->exists()) {
                return response()->json(['message' => 'Langganan sudah terikat.'], 409);
            }
            DB::statement('LOCK TABLE qa_optical_links IN SHARE ROW EXCLUSIVE MODE');
            abort_if(DB::table('qa_optical_links')->where('gpon',$match['serial'])->where('acs','<>',$match['serial'])->exists(),409,'Serial dipakai GPON lain.');
            DB::table('devices')->insert([
                'subscription_id' => $id, 'model' => $match['model'], 'serial' => $match['serial'],
                'method' => $match['method'], 'identity' => $match['identity'], 'wan_ip' => $match['ip'],
                'bound_by' => $request->user()->id, 'bound_at' => now()->toIso8601String(),
            ]);

            return ['saved' => true];
        });
    } catch (UniqueConstraintViolationException $e) {
        return response()->json(['message' => 'Nomor, email, serial atau identitas jaringan sudah digunakan.'], 409);
    }
})->whereIn('action',['list', 'create', 'subscribe', 'lookup', 'bind', 'due-date','optical-options','optical-link'])->middleware(['auth', 'throttle:60,1']);
