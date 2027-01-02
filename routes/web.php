<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect(auth()->check() ? '/dashboard' : '/login'));
Route::view('/login', 'welcome')->name('login');

Route::post('/login', function (Request $request) {
    $credentials = $request->validate([
        'phone' => ['required', 'string', 'max:32'],
        'password' => ['required', 'string', 'max:255'],
    ]);
    if (!Auth::attempt($credentials)) {
        return back()->withErrors(['phone' => 'Nomor HP atau kata sandi salah.'])->onlyInput('phone');
    }
    $request->session()->regenerate();

    return redirect('/dashboard');
})->middleware('throttle:10,1');

Route::middleware('auth')->group(function () {
    Route::post('/logout', function (Request $request) {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    });

    Route::get('/dashboard', function (Request $request) {
        $user = $request->user();
        $admin = (bool) $user->is_admin;
        $rows = DB::table('subscriptions as s')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->leftJoin('devices as d', 'd.subscription_id', '=', 's.id')
            ->when(!$admin, fn ($query) => $query->where('s.user_id', $user->id))
            ->orderBy('s.id')->orderBy('d.id')
            ->get(['s.id', 's.location', 's.plan', 's.speed', 's.upload_speed', 's.access_medium', 's.price', 's.due_date', 'u.name as owner',
                'd.model', 'd.serial', 'd.observed_at',
                DB::raw("case when d.observed_at >= now() - interval '5 minutes' then d.online end as online")]);

        if (!$admin) {
            \App\Network::matchSerials($rows);
        }

        return response()->view('welcome', ['portal' => [
            'name' => $user->name, 'admin' => $admin, 'rows' => $rows,
            'customers' => $admin ? DB::table('users')->where('is_admin', false)->count() : null,
            'network' => $admin ? \App\Network::data() : null,
            'notice' => session('notice'),
            'demo' => \App\BillingMode::simulator(),
        ]])->header('Cache-Control', 'private, no-store');
    });
});

Route::post('/settings/{kind}', function (Request $request, string $kind) {
    abort_unless($request->user()->is_admin, 403);
    if (!$request->has('refresh')) {
        $fields = $request->validate([
            'host'=>'required|ipv4','port'=>'required|integer|min:1|max:65535',
            'username'=>($kind === 'router' ? 'required' : 'nullable').'|string|max:100',
            'password'=>'nullable|string|max:255','seconds'=>'required|integer|min:30|max:3600',
        ]);
        if (!in_array($fields['host'].':'.$fields['port'], config("network.$kind"), true)) {
            return redirect('/dashboard')->withErrors(['host'=>'Alamat dan port belum diizinkan di server.']);
        }
        $old = DB::table('network_sources')->where('kind',$kind)->first();
        $same = $old && $old->host === $fields['host'] && $old->port == $fields['port'] && $old->username === $fields['username'];
        $fields['password'] = $request->filled('password')
            ? encrypt($fields['password'], false) : ($same ? $old->password : null);
        if ($fields['username'] && !$fields['password']) return redirect('/dashboard')->withErrors(['password'=>'Masukkan kata sandi koneksi.']);
        if (!$same) $fields += ['snapshot'=>null,'synced_at'=>null];
        DB::table('network_sources')->updateOrInsert(['kind'=>$kind],$fields);
    }
    \App\Network::collect($kind, true);
    if ($request->expectsJson() && $request->has('refresh')) {
        $snapshot=\App\Network::data()[$kind]??[];
        return response()->json(array_intersect_key($snapshot,array_flip(['time','failed','rows'])))->header('Cache-Control','private, no-store');
    }
    return redirect('/dashboard')->with('notice','Status sinkronisasi tersedia di inventaris.');
})->whereIn('kind',['acs','router'])->middleware(['auth','throttle:12,1,network-settings']);

require __DIR__.'/customers.php';

Route::post('/admin/operations/{action}',function(Request $request,string $action,\App\BillingNetwork $router){
    abort_unless($request->user()->is_admin,403);
    if ($action==='onu') {
        $data=$request->validate(['olt'=>'required|string|max:64','pon'=>'required|integer|min:0',
            'onu'=>'required|integer|min:0','serial'=>'required|string|max:128']);
        try { $result=\App\Telemetry::onu($data); }
        catch (Throwable) { return response()->json(['message'=>'Riwayat OLT tidak tersedia.'],503); }
        if (!$result) return response()->json(['message'=>'Identitas ONU berubah atau data kedaluwarsa. Muat ulang daftar.'],404);
        try {
            $sn=$result['binding']['acs_serial']??null;
            $acs=$sn?\App\GisAccount::ontForSerial($sn):null;
            $result['acs']=$acs?array_intersect_key($acs,array_flip(['vendor','model','inform','temperature','temperature_at','optical'])):null;
        } catch (Throwable) { $result['acs']=null; }
        return response()->json($result)->header('Cache-Control','private, no-store');
    }
    if ($action==='billing-counts') {
        $r=$request->validate(['month'=>'nullable|date_format:Y-m']);
        $start=\Carbon\CarbonImmutable::parse(($r['month']??now('Asia/Jakarta')->format('Y-m')).'-01','Asia/Jakarta');
        $counts=DB::selectOne("WITH per_customer AS (
            SELECT u.id,u.name,count(i.id) bills,count(p.invoice_id) settled,
                coalesce(sum(p.amount),0) paid_amount,
                coalesce(sum(i.amount) FILTER(WHERE p.invoice_id IS NULL),0) open_amount
            FROM users u LEFT JOIN invoices i ON i.user_id=u.id AND i.due_date>=? AND i.due_date<?
            LEFT JOIN manual_payments p ON p.invoice_id=i.id WHERE NOT u.is_admin GROUP BY u.id)
            SELECT coalesce(json_agg(per_customer ORDER BY name),'[]') AS directory,
            count(*) customers, count(*) FILTER(WHERE bills=0) unbilled,
            count(*) FILTER(WHERE bills>0 AND bills=settled) paid,
            count(*) FILTER(WHERE bills>settled) unpaid,
            coalesce(sum(settled),0) paid_bills, coalesce(sum(bills-settled),0) unpaid_bills,
            coalesce(sum(paid_amount),0) paid_amount,coalesce(sum(open_amount),0) open_amount,
            (SELECT count(*) FROM subscriptions) subscriptions,
            (SELECT count(*) FROM gis_legacy_customers) mapped FROM per_customer",
            [$start->toDateString(),$start->addMonth()->toDateString()]);
        $counts->isolated=\App\BillingMode::simulator()?DB::table('qa_scenarios as q')
            ->join('subscriptions as s','s.id','=','q.subscription_id')->where('q.blocked',true)
            ->distinct()->count('s.id'):null;
        $counts->received=DB::table('cash_lines')->where('paid_at','>=',$start->utc())->where('paid_at','<',$start->addMonth()->utc())->sum('amount');
        $counts->directory=json_decode($counts->directory,true);
        $counts->blocked=\App\BillingMode::simulator()?DB::table('qa_scenarios as q')
            ->join('subscriptions as s','s.id','=','q.subscription_id')->join('users as u','u.id','=','s.user_id')
            ->where('q.blocked',true)->get(['u.name','s.location','s.plan','s.id']):[];
        $counts->tickets=DB::table('support_tickets')->where('status','<>','Selesai')->count();
        $counts->due=DB::selectOne("SELECT count(*) AS n, coalesce(sum(i.amount),0) AS amount FROM invoices i
            LEFT JOIN manual_payments p ON p.invoice_id=i.id WHERE p.invoice_id IS NULL
            AND i.due_date=(now() AT TIME ZONE 'Asia/Jakarta')::date");
        $counts->month=$start->format('Y-m');
        return response()->json($counts)->header('Cache-Control','private, no-store');
    }
    if ($action==='finance') {
        $today="(now() AT TIME ZONE 'Asia/Jakarta')::date";
        $balance=DB::selectOne("SELECT count(*) AS open_count,coalesce(sum(i.amount),0) AS unpaid,
            count(*) FILTER(WHERE due_date=$today) AS today,
            count(*) FILTER(WHERE due_date>$today AND due_date<=$today+7) AS soon,
            count(*) FILTER(WHERE due_date=$today-1) AS grace,
            count(*) FILTER(WHERE due_date<=$today-2) AS overdue
            FROM invoices i LEFT JOIN manual_payments p ON p.invoice_id=i.id WHERE p.invoice_id IS NULL");
        $pending=DB::table('invoices as i')->leftJoin('manual_payments as p','p.invoice_id','=','i.id')
            ->join('users as u','u.id','=','i.user_id')->whereNull('p.invoice_id')->orderBy('i.due_date')->limit(8)
            ->get(['i.id','u.name','i.location','i.amount','i.due_date']);
        $paid=DB::table('manual_payments as p')->join('invoices as i','p.invoice_id','=','i.id')
            ->join('users as u','u.id','=','i.user_id')->orderByDesc('p.paid_at')->limit(5)
            ->get(['u.name','p.paid_at','p.amount','p.invoice_id']);
        return response()->json(compact('balance','pending','paid'))->header('Cache-Control','private, no-store');
    }
    if (in_array($action,['olt','traffic','noc'],true) && is_file('/etc/madn-telemetry/dsn')) {
        try {
            return response()->json(\App\Telemetry::read($action))->header('Cache-Control','no-store');
        } catch (Throwable $e) {
            return response()->json(['message'=>'Telemetri belum tersedia.'],503);
        }
    }
    if ($action==='noc') abort(503,'Telemetri belum tersedia.');
    if ($action==='olt') {
        $file=storage_path('app/private/olt.json');
        return response()->json(['rows'=>is_file($file)?json_decode(file_get_contents($file),true):[]])->header('Cache-Control','no-store');
    }
    if ($action==='traffic') {
        $rows=DB::select('SELECT t.*, d.identity,d.method FROM devices d CROSS JOIN LATERAL
            (SELECT * FROM traffic_samples WHERE device_id=d.id ORDER BY sampled_at DESC LIMIT 1) t ORDER BY d.id');
        return ['state'=>cache('traffic-state'),'rows'=>$rows];
    }
    if ($action==='toggle') {
        $request->validate(['id'=>'required|integer','active'=>'required|boolean']);
        DB::table('plans')->where('id',$request->id)->update(['active'=>$request->boolean('active')]);
        return ['ok'=>true];
    }
    try { $profiles=$router->profiles(); }
    catch(Throwable $e) { $profiles=[]; }
    if ($action==='plans') return ['profiles'=>$profiles,'rows'=>DB::table('plans')->orderBy('speed')->orderBy('name')->get(['id','name','speed','upload_speed','price','profile','active','billing_mode','terms_days'])];
    $data=$request->validate(['name'=>'required|string|max:100','speed'=>'required|integer|min:1|max:100000',
        'billing_mode'=>'sometimes|in:prepaid,postpaid','terms_days'=>'sometimes|integer|min:0|max:90',
        'upload_speed'=>'sometimes|nullable|integer|min:1|max:100000',
        'price'=>'required|integer|min:0|max:999999999999','profile'=>'required|string|max:255']);
    if (!in_array($data['profile'],$profiles,true)) return response()->json(['message'=>'Profil tidak tersedia di MikroTik.'],422);
    try {
        $data['updated_at']=now()->toIso8601String();
        if($request->filled('id')){
            $request->validate(['id'=>'integer|min:1']);
            abort_unless(DB::table('plans')->where('id',$request->id)->update($data),404);
        } else DB::table('plans')->insert($data+['created_at'=>$data['updated_at']]);
    } catch(\Illuminate\Database\UniqueConstraintViolationException $e){
        return response()->json(['message'=>'Nama paket sudah digunakan.'],409);
    }
    return ['ok'=>true];
})->whereIn('action',['plans','save','toggle','traffic','olt','noc','finance','onu','billing-counts'])->middleware(['auth','throttle:90,1']);

require __DIR__.'/invoices.php';

require __DIR__.'/workspace.php';
require __DIR__.'/isolation.php';

Route::post('/admin/trial', function (Illuminate\Http\Request $request) {
    abort_unless($request->user()->is_admin, 403);
    return response()->json(App\Trial::preview())->header('Cache-Control', 'private, no-store');
})->middleware(['auth','throttle:30,1']);
