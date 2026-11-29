<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LanHealthController extends Controller
{
    /**
     * Lightweight LAN health endpoint for Electron client polling and server recovery.
     */
    public function health(Request $request): JsonResponse
    {
        $dbConnected = false;
        $dbDriver = DB::getDriverName();

        try {
            DB::select('SELECT 1');
            $dbConnected = true;
        } catch (\Throwable $e) {
            $dbConnected = false;
        }

        $status = $dbConnected ? 200 : 503;

        return response()->json([
            'status' => $dbConnected ? 'ok' : 'degraded',
            'database' => [
                'connected' => $dbConnected,
                'driver' => $dbDriver,
            ],
            'device_id' => $request->header((string) config('lan.device_header', 'X-Device-Id')),
            'server_time' => now()->toIso8601String(),
        ], $status);
    }

    /**
     * Authenticated LAN terminal status endpoint.
     */
    public function status(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'authenticated' => (bool) $user,
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->name,
                'role' => $user->role,
            ] : null,
            'device_id' => $request->header((string) config('lan.device_header', 'X-Device-Id')),
            'server_time' => now()->toIso8601String(),
        ]);
    }
}

