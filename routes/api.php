<?php

use App\Http\Controllers\HealthController;
use App\Http\Controllers\TriPayController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class)->middleware('throttle:60,1');

Route::post('/payments/tripay/callback', [TriPayController::class, 'callback'])->middleware('throttle:120,1');
