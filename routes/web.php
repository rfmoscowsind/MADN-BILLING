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

        return response()->view('welcome', ['portal' => [
            'name' => $user->name, 'admin' => $admin, 'rows' => $rows,
            'customers' => $admin ? DB::table('users')->where('is_admin', false)->count() : null,
            'demo' => config('app.env') === 'local',
        ]])->header('Cache-Control', 'private, no-store');
    });
});
