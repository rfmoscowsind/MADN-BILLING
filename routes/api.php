<?php

use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class)->middleware('throttle:60,1');

\Illuminate\Support\Facades\Route::post('/payments/tripay/callback', [\App\Http\Controllers\TriPayController::class, 'callback'])->middleware('throttle:120,1');
