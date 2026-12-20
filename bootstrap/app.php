<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\TriPayController;
use App\Http\Middleware\NoStore;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::post('/payment/tripay/callback', [TriPayController::class, 'callback'])
                ->middleware(['api', NoStore::class, 'throttle:120,1,tripay-callback-']);
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {})
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['code', 'current_password', 'password', 'password_confirmation']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => ($request->is('api/*') || $request->is('payment/tripay/callback')) || $request->expectsJson(),
        );
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if (($request->is('api/*') || $request->is('payment/tripay/callback'))) {
                return response()->json(['error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Authentication required.']], 401)->header('Cache-Control', 'no-store');
            }
        });
        $exceptions->render(function (ValidationException $e, Request $request) {
            if (($request->is('api/*') || $request->is('payment/tripay/callback'))) {
                return response()->json(['error' => ['code' => 'VALIDATION_FAILED', 'message' => 'Periksa input.', 'fields' => $e->errors()]], 422)->header('Cache-Control', 'no-store');
            }
        });
        $exceptions->render(function (UniqueConstraintViolationException $e, Request $request) {
            if (($request->is('api/*') || $request->is('payment/tripay/callback'))) {
                return response()->json(['error' => ['code' => 'CONFLICT', 'message' => 'Record already exists or conflicts.']], 409)->header('Cache-Control', 'no-store');
            }
        });
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if (($request->is('api/*') || $request->is('payment/tripay/callback'))) {
                $status = $e->getStatusCode();
                $message = match ($status) {
                    403 => 'Access denied.',
                    404 => 'Not found.',
                    409 => 'Request conflicts with current state.',
                    419 => 'Session expired. Refresh the page.',
                    429 => 'Too many requests. Try again later.',
                    503 => 'Service unavailable.',
                    default => 'Request failed.',
                };

                return response()->json(['error' => ['code' => 'HTTP_'.$status, 'message' => $message]], $status, $e->getHeaders())->header('Cache-Control', 'no-store');
            }
        });
    })->create();
