<?php

use App\Isolation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'throttle:30,1'])->group(function () {
    Route::get('/admin/isolation', function (Request $request) {
        abort_unless($request->user()->is_admin, 403);
        return response()->json(Isolation::dashboard())->header('Cache-Control', 'private, no-store');
    });

    Route::post('/admin/isolation/{id}', function (Request $request, int $id) {
        abort_unless($request->user()->is_admin, 403);
        return response()->json(Isolation::act($request, $id, (int) $request->user()->id))
            ->header('Cache-Control', 'private, no-store');
    })->whereNumber('id');
});
