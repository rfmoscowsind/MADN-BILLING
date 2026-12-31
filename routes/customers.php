<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Route,DB};
use Illuminate\Database\UniqueConstraintViolationException;
use App\WanLookup;

Route::post('/admin/customers/{action}', function (Request $request, string $action, WanLookup $lookup) {
    abort_unless($request->user()->is_admin,403);
    try {
        if ($action==='create') {
            $data = $request->validate(['name'=>'required|string|max:100','phone'=>'required|regex:/^\+?[0-9]{8,16}$/','email'=>'nullable|email|max:150']);
            $id = DB::table('users')->insertGetId($data+['password'=>bcrypt(bin2hex(random_bytes(32))),'created_at'=>now()]);
            return ['customer'=>$id];
        }
        if ($action==='subscribe') {
            $data = $request->validate(['user_id'=>'required|integer','location'=>'required|string|max:100','plan_id'=>'required|integer','access_medium'=>'sometimes|nullable|in:gpon,ethernet,wireless,other','due_date'=>'nullable|date_format:Y-m-d']);
            abort_unless(DB::table('users')->where('id',$data['user_id'])->where('is_admin',false)->exists(),404);
            return DB::transaction(function() use ($data){
                $plan=DB::table('plans')->where('id',$data['plan_id'])->where('active',true)->sharedLock()->first();
                if (!$plan) return response()->json(['message'=>'Pilih paket aktif.'],422);
                return ['subscription'=>DB::table('subscriptions')->insertGetId($data+[
                    'plan'=>$plan->name,'price'=>$plan->price,'speed'=>$plan->speed,'access_medium'=>$data['access_medium'] ?? null,
                    'upload_speed'=>$plan->upload_speed,'profile'=>$plan->profile
                ])];
            });
        }
        if ($action==='list') {
            return response()->json([
                'plans'=>DB::table('plans')->where('active',true)->orderBy('speed')->get(['id','name','speed','upload_speed','price','profile']),
                'customers'=>DB::table('users')->where('is_admin',false)->orderBy('name')->get(['id','name','phone','email']),
                'services'=>DB::table('subscriptions as s')->leftJoin('devices as d','d.subscription_id','=','s.id')
                    ->orderBy('s.id')->get(['s.*','d.id as device','d.serial','d.model','d.method','d.identity','d.wan_ip']),
            ])->header('Cache-Control','private, no-store');
        }
        $data = $request->validate(['serial'=>'required|string|regex:/^[a-zA-Z0-9_.:-]{4,64}$/']);
        try {
            $options = $lookup->find(strtoupper($data['serial']));
        } catch (Throwable $e) {
            return response()->json(['message'=>'Gagal membaca ACS atau MikroTik. Periksa koneksi.'],503);
        }
        if ($action==='lookup') return response()->json(['options'=>$options])->header('Cache-Control','no-store');
        $request->validate(['subscription'=>'required|integer','choice'=>'required|array']);
        $match = collect($options)->first(fn ($o)=>$o['ok'] && collect(['serial','method','ip','identity','path'])->every(fn ($key) => $o[$key] === $request->input("choice.$key")));
        if (!$match) return response()->json(['message'=>'WAN berubah atau belum terverifikasi. Cari ulang.'],409);
        return DB::transaction(function () use ($request,$match) {
            $id = $request->integer('subscription');
            abort_unless(DB::table('subscriptions')->where('id',$id)->lockForUpdate()->first(),404);
            if (DB::table('devices')->where('subscription_id',$id)->exists()) {
                return response()->json(['message'=>'Langganan sudah terikat.'],409);
            }
            DB::table('devices')->insert([
                'subscription_id'=>$id,'model'=>$match['model'],'serial'=>$match['serial'],
                'method'=>$match['method'],'identity'=>$match['identity'],'wan_ip'=>$match['ip'],
                'bound_by'=>$request->user()->id,'bound_at'=>now()->toIso8601String(),
            ]);
            return ['saved'=>true];
        });
    } catch (UniqueConstraintViolationException $e) {
        return response()->json(['message'=>'Nomor, email, serial atau identitas jaringan sudah digunakan.'],409);
    }
})->whereIn('action',['list','create','subscribe','lookup','bind'])->middleware(['auth','throttle:60,1']);
