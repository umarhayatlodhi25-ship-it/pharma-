<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FirebaseService
{
    /**
     * Get base Firebase Realtime Database URL.
     */
    protected static function getDbUrl(): string
    {
        $url = config('services.firebase.database_url', '');
        return rtrim((string) $url, '/');
    }

    /**
     * Verify a Firebase ID Token (RS256 JWT) server-side against Google's public X.509 certificates.
     * Returns decoded payload claims on success, or null on any validation failure.
     */
    public static function verifyIdToken(string $idToken): ?array
    {
        $projectId = (string) config('services.firebase.project_id', '');
        if ($projectId === '' || $idToken === '') {
            return null;
        }

        $parts = explode('.', $idToken);
        if (count($parts) !== 3) {
            return null;
        }

        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;

        $headerJson = self::base64UrlDecode($encodedHeader);
        $payloadJson = self::base64UrlDecode($encodedPayload);
        $signature = self::base64UrlDecode($encodedSignature);

        if ($headerJson === false || $payloadJson === false || $signature === false) {
            return null;
        }

        $header = json_decode($headerJson, true);
        $payload = json_decode($payloadJson, true);

        if (!is_array($header) || !is_array($payload)) {
            return null;
        }

        if (($header['alg'] ?? '') !== 'RS256' || empty($header['kid'])) {
            return null;
        }

        // Validate standard Firebase ID token claims before signature check
        $now = time();
        $expectedIss = 'https://securetoken.google.com/' . $projectId;

        if (($payload['aud'] ?? '') !== $projectId) {
            return null;
        }
        if (($payload['iss'] ?? '') !== $expectedIss) {
            return null;
        }
        if (empty($payload['sub']) || !is_string($payload['sub'])) {
            return null;
        }
        if (empty($payload['exp']) || (int) $payload['exp'] <= $now) {
            return null;
        }
        if (isset($payload['iat']) && (int) $payload['iat'] > $now + 300) {
            return null;
        }

        // Fetch and cache Google's public X.509 certificates
        $certs = self::getGooglePublicCertificates();
        $kid = (string) $header['kid'];
        if (empty($certs[$kid])) {
            return null;
        }

        $publicKey = openssl_pkey_get_public($certs[$kid]);
        if ($publicKey === false) {
            return null;
        }

        $signedData = $encodedHeader . '.' . $encodedPayload;
        $verified = openssl_verify($signedData, $signature, $publicKey, OPENSSL_ALGO_SHA256);

        if ($verified !== 1) {
            return null;
        }

        return $payload;
    }

    /**
     * Fetch Google Secure Token public certificates (cached for 1 hour).
     */
    protected static function getGooglePublicCertificates(): array
    {
        return Cache::remember('firebase_google_x509_certs', 3600, function () {
            try {
                $response = Http::timeout(5)->get(
                    'https://www.googleapis.com/robot/v1/metadata/x509/securetoken@system.gserviceaccount.com'
                );
                if ($response->successful() && is_array($response->json())) {
                    return $response->json();
                }
            } catch (\Throwable $e) {
                Log::warning('Failed to fetch Firebase public certificates: ' . $e->getMessage());
            }
            return [];
        });
    }

    protected static function base64UrlDecode(string $input): string|false
    {
        $remainder = strlen($input) % 4;
        if ($remainder) {
            $input .= str_repeat('=', 4 - $remainder);
        }
        return base64_decode(strtr($input, '-_', '+/'), true);
    }

    /**
     * Save/Update non-sensitive user metadata in Firebase (never sync password hashes).
     * Intended for asynchronous background sync only.
     */
    public static function syncUser(User $user): bool
    {
        if (app()->environment('testing') || str_contains($user->email ?? '', '@example.')) {
            return false;
        }

        $dbUrl = self::getDbUrl();
        if ($dbUrl === '') {
            return false;
        }

        try {
            $url = $dbUrl . '/users/' . md5(strtolower(trim($user->email))) . '.json';

            // Never include password hashes or credentials in cloud payloads
            $payload = [
                'id' => $user->id,
                'name' => $user->name,
                'email' => strtolower(trim($user->email)),
                'role' => $user->role ?? 'cashier',
                'status' => $user->status ?? 'active',
                'deleted_at' => $user->deleted_at?->toIso8601String(),
                'created_at' => $user->created_at?->toIso8601String() ?? now()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
            ];

            $response = Http::timeout(4)->put($url, $payload);
            return $response->successful();
        } catch (\Throwable $e) {
            Log::error('Firebase syncUser error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Delete user metadata from Firebase.
     */
    public static function deleteUser(string $email): bool
    {
        $dbUrl = self::getDbUrl();
        if ($dbUrl === '') {
            return false;
        }

        try {
            $url = $dbUrl . '/users/' . md5(strtolower(trim($email))) . '.json';
            $response = Http::timeout(4)->delete($url);
            return $response->successful();
        } catch (\Throwable $e) {
            Log::error('Firebase deleteUser error: ' . $e->getMessage());
            return false;
        }
    }
}
