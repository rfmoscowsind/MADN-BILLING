<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\OrganizationController;
use App\Http\Middleware\NoStore;
use Illuminate\Support\Facades\Route;

Route::view('/', 'app')->middleware(NoStore::class);

Route::prefix('api/v1')->middleware(NoStore::class)->group(function (): void {
    Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:auth-login');

    Route::middleware(['auth', 'throttle:120,1'])->group(function (): void {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/me/sessions', [AuthController::class, 'sessions']);
        Route::delete('/me/sessions/{session}', [AuthController::class, 'revokeSession']);

        Route::prefix('organizations/{organization}')->whereNumber('organization')->group(function (): void {
            Route::get('/', [OrganizationController::class, 'show']);
            Route::get('/roles', [OrganizationController::class, 'roles']);
            Route::post('/roles', [OrganizationController::class, 'createRole']);
            Route::patch('/roles/{role}', [OrganizationController::class, 'updateRole'])->whereNumber('role');
            Route::delete('/roles/{role}', [OrganizationController::class, 'deleteRole'])->whereNumber('role');
            Route::get('/members', [OrganizationController::class, 'members']);
            Route::post('/members', [OrganizationController::class, 'addMember']);
            Route::put('/members/{membership}/roles', [OrganizationController::class, 'updateMember'])->whereNumber('membership');
            Route::delete('/members/{membership}', [OrganizationController::class, 'removeMember'])->whereNumber('membership');
            Route::get('/audit-events', [OrganizationController::class, 'audit']);
        });
    });
});
