<?php

namespace App\Services\Firebase;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FirebaseStorageService
{
    public function __construct(
        protected FirebaseAuthService $authService,
        protected ?FirebaseTenantPathGuard $pathGuard = null
    ) {
        $this->pathGuard = $pathGuard ?? new FirebaseTenantPathGuard();
    }

    protected function bucket(): string
    {
        return (string) config('firebase.storage_bucket', '');
    }

    /**
     * Upload a binary payload to Firebase Cloud Storage with integrity metadata.
     * Fails gracefully when offline or unconfigured.
     *
     * @return array{ok: bool, object: ?string, sha256: string, error: ?string}
     */
    public function uploadObject(string $objectPath, string $contents, string $contentType = 'application/octet-stream', ?string $jobPharmacyId = null): array
    {
        $sha256 = hash('sha256', $contents);
        $pathCheck = $this->pathGuard->validateStoragePath($objectPath, $jobPharmacyId);
        if (!$pathCheck['ok']) {
            return [
                'ok' => false,
                'object' => null,
                'sha256' => $sha256,
                'error' => $pathCheck['error'],
            ];
        }

        if (!config('firebase.storage_enabled', false)) {
            return [
                'ok' => false,
                'object' => null,
                'sha256' => $sha256,
                'error' => 'Firebase Cloud Storage integration is disabled.',
            ];
        }

        $bucket = $this->bucket();
        $token = $this->authService->getAccessToken();

        if ($bucket === '' || !$token) {
            return [
                'ok' => false,
                'object' => null,
                'sha256' => $sha256,
                'error' => 'Firebase Cloud Storage unavailable or unconfigured.',
            ];
        }

        try {
            $encodedName = rawurlencode(ltrim($objectPath, '/'));
            $url = "https://storage.googleapis.com/upload/storage/v1/b/{$bucket}/o?uploadType=media&name={$encodedName}";

            $response = Http::withToken($token)
                ->timeout((int) config('firebase.timeout', 5))
                ->withHeaders([
                    'Content-Type' => $contentType,
                    'X-Goog-Meta-Sha256' => $sha256,
                ])
                ->withBody($contents, $contentType)
                ->post($url);

            if ($response->successful()) {
                return [
                    'ok' => true,
                    'object' => $objectPath,
                    'sha256' => $sha256,
                    'error' => null,
                ];
            }

            return [
                'ok' => false,
                'object' => null,
                'sha256' => $sha256,
                'error' => 'HTTP ' . $response->status(),
            ];
        } catch (\Throwable $e) {
            Log::warning('FirebaseStorageService::uploadObject failed: ' . $e->getMessage());
            return [
                'ok' => false,
                'object' => null,
                'sha256' => $sha256,
                'error' => $e->getMessage(),
            ];
        }
    }
}

