<?php

namespace App\Services\Firebase;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FirebaseAuthService
{
    public function isConfigured(): bool
    {
        $path = (string) config('firebase.credentials_path', '');
        $projectId = (string) config('firebase.project_id', '');

        return $projectId !== '' && $path !== '' && is_file($path);
    }

    /**
     * Obtain a short-lived Google OAuth2 access token using the server-only Service Account JSON.
     * Fails gracefully (returns null) if unconfigured or offline.
     */
    public function getAccessToken(): ?string
    {
        if (!$this->isConfigured()) {
            return null;
        }

        $cacheKey = 'firebase_sa_oauth_token_' . md5((string) config('firebase.project_id'));
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        try {
            $json = json_decode((string) file_get_contents((string) config('firebase.credentials_path')), true);
            if (!is_array($json) || empty($json['client_email']) || empty($json['private_key'])) {
                return null;
            }

            $now = time();
            $header = $this->base64UrlEncode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
            $claims = $this->base64UrlEncode((string) json_encode([
                'iss' => $json['client_email'],
                'scope' => 'https://www.googleapis.com/auth/datastore https://www.googleapis.com/auth/devstorage.read_write',
                'aud' => $json['token_uri'] ?? 'https://oauth2.googleapis.com/token',
                'iat' => $now,
                'exp' => $now + 3600,
            ]));

            $signature = '';
            $signed = openssl_sign("{$header}.{$claims}", $signature, $json['private_key'], OPENSSL_ALGO_SHA256);
            if (!$signed) {
                return null;
            }

            $assertion = "{$header}.{$claims}." . $this->base64UrlEncode($signature);
            $timeout = (int) config('firebase.timeout', 5);

            $response = Http::asForm()
                ->timeout($timeout)
                ->post($json['token_uri'] ?? 'https://oauth2.googleapis.com/token', [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $assertion,
                ]);

            if ($response->successful()) {
                $token = $response->json('access_token');
                $expiresIn = max(60, ((int) $response->json('expires_in', 3600)) - 300);
                if (is_string($token) && $token !== '') {
                    Cache::put($cacheKey, $token, $expiresIn);
                    return $token;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('FirebaseAuthService unavailable: ' . $e->getMessage());
        }

        return null;
    }

    protected function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}

