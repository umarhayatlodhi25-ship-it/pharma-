<?php

namespace App\Services\Firebase;

use Illuminate\Support\Facades\Http;

class FirebaseHealthService
{
    public function __construct(protected FirebaseAuthService $authService)
    {
    }

    public function isConfigured(): bool
    {
        return $this->authService->isConfigured();
    }

    public function isReachable(): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }

        try {
            $response = Http::timeout((int) config('firebase.timeout', 5))
                ->get('https://www.googleapis.com/robot/v1/metadata/x509/securetoken@system.gserviceaccount.com');
            return $response->successful();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Return safe diagnostic status (never exposes secrets or keys).
     */
    public function status(): array
    {
        return [
            'environment' => (string) config('firebase.environment', 'development'),
            'project_id_configured' => !empty(config('firebase.project_id')),
            'credentials_present' => $this->isConfigured(),
            'reachable' => $this->isReachable(),
            'pharmacy_id' => (string) config('firebase.pharmacy_id', 'default-pharmacy'),
            'branch_id' => (string) config('firebase.branch_id', 'main-branch'),
        ];
    }
}

