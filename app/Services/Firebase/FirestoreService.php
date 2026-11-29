<?php

namespace App\Services\Firebase;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FirestoreService
{
    public function __construct(
        protected FirebaseAuthService $authService,
        protected ?FirebaseTenantPathGuard $pathGuard = null
    ) {
        $this->pathGuard = $pathGuard ?? new FirebaseTenantPathGuard();
    }

    protected function baseUrl(): string
    {
        $projectId = (string) config('firebase.project_id', '');
        return "https://firestore.googleapis.com/v1/projects/{$projectId}/databases/(default)/documents";
    }

    /**
     * Fetch a Firestore document gracefully. Never throws on network/outage.
     *
     * @return array{ok: bool, data: ?array, error: ?string}
     */
    public function getDocument(string $documentPath, ?string $jobPharmacyId = null): array
    {
        $pathCheck = $this->pathGuard->validateFirestorePath($documentPath, 'read', $jobPharmacyId);
        if (!$pathCheck['ok']) {
            return ['ok' => false, 'data' => null, 'error' => $pathCheck['error']];
        }

        if (!config('firebase.firestore_enabled', false)) {
            return ['ok' => false, 'data' => null, 'error' => 'Firestore integration is disabled.'];
        }

        $token = $this->authService->getAccessToken();
        if (!$token) {
            return ['ok' => false, 'data' => null, 'error' => 'Firebase unavailable or unconfigured.'];
        }

        try {
            $url = $this->baseUrl() . '/' . $pathCheck['path'];
            $response = Http::withToken($token)
                ->timeout((int) config('firebase.timeout', 5))
                ->get($url);

            if ($response->successful()) {
                $json = $response->json();
                return [
                    'ok' => true,
                    'data' => $this->decodeFields($json['fields'] ?? []),
                    'error' => null,
                ];
            }

            return ['ok' => false, 'data' => null, 'error' => 'HTTP ' . $response->status()];
        } catch (\Throwable $e) {
            Log::warning('FirestoreService::getDocument failed: ' . $e->getMessage());
            return ['ok' => false, 'data' => null, 'error' => $e->getMessage()];
        }
    }

    /**
     * Upsert a Firestore document via PATCH. Fails gracefully when offline.
     *
     * @return array{ok: bool, data: ?array, error: ?string}
     */
    public function setDocument(string $documentPath, array $fields, ?string $jobPharmacyId = null): array
    {
        $pathCheck = $this->pathGuard->validateFirestorePath($documentPath, 'write', $jobPharmacyId);
        if (!$pathCheck['ok']) {
            return ['ok' => false, 'data' => null, 'error' => $pathCheck['error']];
        }

        if (!config('firebase.firestore_enabled', false)) {
            return ['ok' => false, 'data' => null, 'error' => 'Firestore integration is disabled.'];
        }

        $token = $this->authService->getAccessToken();
        if (!$token) {
            return ['ok' => false, 'data' => null, 'error' => 'Firebase unavailable or unconfigured.'];
        }

        try {
            $url = $this->baseUrl() . '/' . $pathCheck['path'];
            $response = Http::withToken($token)
                ->timeout((int) config('firebase.timeout', 5))
                ->patch($url, ['fields' => $this->encodeFields($fields)]);

            if ($response->successful()) {
                return ['ok' => true, 'data' => $response->json(), 'error' => null];
            }

            return ['ok' => false, 'data' => null, 'error' => 'HTTP ' . $response->status()];
        } catch (\Throwable $e) {
            Log::warning('FirestoreService::setDocument failed: ' . $e->getMessage());
            return ['ok' => false, 'data' => null, 'error' => $e->getMessage()];
        }
    }

    public function encodeFields(array $data): array
    {
        $fields = [];
        foreach ($data as $key => $value) {
            $fields[$key] = $this->encodeValue($value);
        }
        return $fields;
    }

    protected function encodeValue(mixed $value): array
    {
        if (is_null($value)) {
            return ['nullValue' => null];
        }
        if (is_bool($value)) {
            return ['booleanValue' => $value];
        }
        if (is_int($value)) {
            return ['integerValue' => (string) $value];
        }
        if (is_float($value)) {
            return ['doubleValue' => $value];
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                return ['arrayValue' => ['values' => array_map(fn ($v) => $this->encodeValue($v), $value)]];
            }
            return ['mapValue' => ['fields' => $this->encodeFields($value)]];
        }
        return ['stringValue' => (string) $value];
    }

    public function decodeFields(array $fields): array
    {
        $result = [];
        foreach ($fields as $key => $typed) {
            $result[$key] = $this->decodeValue($typed);
        }
        return $result;
    }

    protected function decodeValue(array $typed): mixed
    {
        if (array_key_exists('nullValue', $typed)) {
            return null;
        }
        if (array_key_exists('booleanValue', $typed)) {
            return (bool) $typed['booleanValue'];
        }
        if (array_key_exists('integerValue', $typed)) {
            return (int) $typed['integerValue'];
        }
        if (array_key_exists('doubleValue', $typed)) {
            return (float) $typed['doubleValue'];
        }
        if (array_key_exists('stringValue', $typed)) {
            return (string) $typed['stringValue'];
        }
        if (array_key_exists('timestampValue', $typed)) {
            return (string) $typed['timestampValue'];
        }
        if (array_key_exists('arrayValue', $typed)) {
            $vals = $typed['arrayValue']['values'] ?? [];
            return array_map(fn ($v) => $this->decodeValue($v), $vals);
        }
        if (array_key_exists('mapValue', $typed)) {
            return $this->decodeFields($typed['mapValue']['fields'] ?? []);
        }
        return null;
    }
}

