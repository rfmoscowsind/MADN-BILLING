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
            ->get(['s.id', 's.location', 's.plan', 's.due_date', 'u.name as owner',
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
            'demo' => config('app.env') === 'local',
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
    return redirect('/dashboard')->with('notice','Status sinkronisasi tersedia di inventaris.');
})->whereIn('kind',['acs','router'])->middleware(['auth','throttle:12,1']);

require __DIR__.'/customers.php';
