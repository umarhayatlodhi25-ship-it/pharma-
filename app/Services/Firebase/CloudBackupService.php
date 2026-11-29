<?php

namespace App\Services\Firebase;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CloudBackupService
{
    public function __construct(protected FirebaseStorageService $storageService)
    {
    }

    /**
     * Create an encrypted backup payload and integrity manifest.
     * Never includes .env, service-account credentials, or raw secrets.
     *
     * @return array{
     *     ok: bool,
     *     backup_id: string,
     *     local_archive_path: string,
     *     local_manifest_path: string,
     *     sha256: string,
     *     cloud_uploaded: bool,
     *     cloud_error: ?string
     * }
     */
    public function createEncryptedBackup(array $payloadData, bool $uploadToCloud = true): array
    {
        $backupId = 'bkp_' . now()->format('Ymd_His') . '_' . Str::lower(Str::random(6));
        $pharmacyId = (string) config('firebase.pharmacy_id', 'default-pharmacy');
        $branchId = (string) config('firebase.branch_id', 'main-branch');

        // Strip any accidental secret keys before serialization
        $sanitized = $this->stripSensitiveKeys($payloadData);
        $plaintext = (string) json_encode($sanitized, JSON_THROW_ON_ERROR);
        $compressed = gzencode($plaintext, 6);

        $encrypted = $this->encryptBytes($compressed);
        $sha256 = hash('sha256', $encrypted);

        $manifest = [
            'backup_id' => $backupId,
            'pharmacy_id' => $pharmacyId,
            'branch_id' => $branchId,
            'created_at' => now()->toIso8601String(),
            'encrypted' => true,
            'cipher' => 'AES-256-CBC+HMAC-SHA256',
            'size_bytes' => strlen($encrypted),
            'sha256' => $sha256,
            'contains_credentials' => false,
        ];

        $manifestJson = (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

        $localArchivePath = "backups/{$backupId}.enc";
        $localManifestPath = "backups/{$backupId}.manifest.json";

        Storage::disk('local')->put($localArchivePath, $encrypted);
        Storage::disk('local')->put($localManifestPath, $manifestJson);

        $cloudUploaded = false;
        $cloudError = null;

        if ($uploadToCloud) {
            $cloudPrefix = "backups/{$pharmacyId}/{$branchId}/{$backupId}";
            $uploadRes = $this->storageService->uploadObject(
                "{$cloudPrefix}.enc",
                $encrypted,
                'application/octet-stream',
                $pharmacyId
            );

            if ($uploadRes['ok']) {
                $this->storageService->uploadObject(
                    "{$cloudPrefix}.manifest.json",
                    $manifestJson,
                    'application/json',
                    $pharmacyId
                );
                $cloudUploaded = true;
            } else {
                $cloudError = $uploadRes['error'];
            }
        }

        return [
            'ok' => true,
            'backup_id' => $backupId,
            'local_archive_path' => $localArchivePath,
            'local_manifest_path' => $localManifestPath,
            'sha256' => $sha256,
            'cloud_uploaded' => $cloudUploaded,
            'cloud_error' => $cloudError,
        ];
    }

    public function encryptBytes(string $plaintext): string
    {
        $rawKey = (string) config('firebase.backup_encryption_key', config('app.key', ''));
        if (str_starts_with($rawKey, 'base64:')) {
            $key = base64_decode(substr($rawKey, 7), true) ?: hash('sha256', $rawKey, true);
        } else {
            $key = hash('sha256', $rawKey, true);
        }

        $iv = random_bytes(16);
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        $mac = hash_hmac('sha256', $iv . $ciphertext, $key, true);

        return $iv . $mac . $ciphertext;
    }

    public function decryptBytes(string $payload): string|false
    {
        if (strlen($payload) <= 48) {
            return false;
        }

        $rawKey = (string) config('firebase.backup_encryption_key', config('app.key', ''));
        if (str_starts_with($rawKey, 'base64:')) {
            $key = base64_decode(substr($rawKey, 7), true) ?: hash('sha256', $rawKey, true);
        } else {
            $key = hash('sha256', $rawKey, true);
        }

        $iv = substr($payload, 0, 16);
        $mac = substr($payload, 16, 32);
        $ciphertext = substr($payload, 48);

        $expectedMac = hash_hmac('sha256', $iv . $ciphertext, $key, true);
        if (!hash_equals($expectedMac, $mac)) {
            return false;
        }

        return openssl_decrypt($ciphertext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
    }

    protected function stripSensitiveKeys(array $data): array
    {
        $blocked = ['password', 'app_key', 'api_key', 'private_key', 'secret', 'firebase_credentials'];
        $clean = [];
        foreach ($data as $k => $v) {
            if (in_array(strtolower((string) $k), $blocked, true)) {
                continue;
            }
            $clean[$k] = is_array($v) ? $this->stripSensitiveKeys($v) : $v;
        }
        return $clean;
    }
}

