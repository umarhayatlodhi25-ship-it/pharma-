<?php

namespace App\Http\Controllers;

use App\Services\ConnectivityModeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ConnectivityModeController extends Controller
{
    public function __construct(protected ConnectivityModeService $connectivityService)
    {
    }

    public function status(Request $request): JsonResponse
    {
        $forceRefresh = $request->boolean('force', false);

        return response()->json($this->connectivityService->getStatus($forceRefresh));
    }

    public function updateMode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'mode' => ['required', 'string', Rule::in(ConnectivityModeService::VALID_MODES)],
        ]);

        $this->connectivityService->setMode($validated['mode']);

        return response()->json([
            'ok' => true,
            'message' => 'Connectivity mode updated to ' . strtoupper($validated['mode']) . '.',
            'status' => $this->connectivityService->getStatus(true),
        ]);
    }

    public function syncNow(): JsonResponse
    {
        $result = $this->connectivityService->syncNow();
        $httpCode = !empty($result['blocked']) ? 409 : 200;

        return response()->json($result, $httpCode);
    }
}
