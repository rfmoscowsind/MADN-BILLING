<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use PDOException;

final class HealthController
{
    public function __invoke(): JsonResponse
    {
        try {
            DB::table('organizations')->exists();
        } catch (PDOException) {
            return response()->json([
                'error' => [
                    'code' => 'NOT_READY',
                    'message' => 'Service unavailable.',
                ],
            ], 503)->header('Cache-Control', 'no-store');
        }

        return response()->json([
            'data' => ['status' => 'ready'],
        ])->header('Cache-Control', 'no-store');
    }
}
