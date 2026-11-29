<?php

namespace App\Services\Firebase;

class FirebaseTenantPathGuard
{
    private const ALLOWED_BRANCH_COLLECTIONS = [
        'medicines',
        'batches',
        'suppliers',
        'customers',
        'sales',
        'purchases',
        'stock_movements',
        'patients',
        'hospital_bills',
        'audit_logs',
        'sync_metadata',
    ];

    private const ALLOWED_GLOBAL_READONLY_COLLECTIONS = [
        'medicine_master',
        'manufacturers',
        'generics',
    ];

    private const ALLOWED_STORAGE_BRANCH_FOLDERS = [
        'documents',
        'products',
        'reports',
        'attachments',
    ];

    /**
     * Resolve the authoritative pharmacy ID.
     * - If authenticated: exclusively uses auth()->user()->pharmacy_id (never falls back to config or caller args).
     * - If unauthenticated (background job): requires an explicit validated $jobPharmacyId.
     * Fails closed (returns null) if missing or invalid.
     */
    public function resolveAuthorizedPharmacyId(?string $jobPharmacyId = null): ?string
    {
        if (function_exists('auth') && auth()->check()) {
            $userPharmacy = trim((string) (auth()->user()->pharmacy_id ?? ''));
            if ($userPharmacy === '' || !preg_match('/^[a-zA-Z0-9_-]{3,64}$/', $userPharmacy)) {
                return null;
            }
            return $userPharmacy;
        }

        $jobTenant = trim((string) ($jobPharmacyId ?? ''));
        if ($jobTenant === '' || !preg_match('/^[a-zA-Z0-9_-]{3,64}$/', $jobTenant)) {
            return null;
        }

        return $jobTenant;
    }

    /**
     * Validate a Firestore document path against server-side tenant isolation rules.
     *
     * @return array{ok: bool, path: string, error: ?string}
     */
    public function validateFirestorePath(string $rawPath, string $mode = 'read', ?string $jobPharmacyId = null): array
    {
        $clean = $this->sanitizeAndSplit($rawPath);
        if (!$clean['ok']) {
            return $clean;
        }

        $segments = $clean['segments'];
        $path = $clean['path'];

        // Explicit read-only exception for global reference catalogues
        if ($segments[0] === 'global') {
            if ($mode !== 'read') {
                return ['ok' => false, 'path' => $path, 'error' => 'Unauthorized: Global reference collections are strictly read-only.'];
            }
            if (count($segments) !== 3 || !in_array($segments[1], self::ALLOWED_GLOBAL_READONLY_COLLECTIONS, true)) {
                return ['ok' => false, 'path' => $path, 'error' => 'Invalid global Firestore collection path.'];
            }
            return ['ok' => true, 'path' => $path, 'error' => null];
        }

        $authorizedPharmacyId = $this->resolveAuthorizedPharmacyId($jobPharmacyId);
        if ($authorizedPharmacyId === null) {
            return ['ok' => false, 'path' => $path, 'error' => 'Unauthorized: Missing or invalid pharmacy tenant context.'];
        }

        if ($segments[0] !== 'pharmacies' || count($segments) < 2) {
            return ['ok' => false, 'path' => $path, 'error' => 'Unauthorized: Path must be scoped under pharmacies/{pharmacy_id}.'];
        }

        if (!hash_equals($authorizedPharmacyId, $segments[1])) {
            return ['ok' => false, 'path' => $path, 'error' => 'Forbidden: Cross-pharmacy Firestore access denied.'];
        }

        if (count($segments) > 2) {
            if (!in_array($segments[2], ['users', 'branches'], true)) {
                return ['ok' => false, 'path' => $path, 'error' => 'Invalid pharmacy subcollection.'];
            }

            if ($segments[2] === 'users' && count($segments) !== 4) {
                return ['ok' => false, 'path' => $path, 'error' => 'Invalid user document path.'];
            }

            if ($segments[2] === 'branches') {
                if (count($segments) < 4) {
                    return ['ok' => false, 'path' => $path, 'error' => 'Invalid branch document path.'];
                }
                if (count($segments) > 4) {
                    if (count($segments) !== 6 || !in_array($segments[4], self::ALLOWED_BRANCH_COLLECTIONS, true)) {
                        return ['ok' => false, 'path' => $path, 'error' => 'Invalid or unauthorized branch subcollection path.'];
                    }
                }
            }
        }

        return ['ok' => true, 'path' => $path, 'error' => null];
    }

    /**
     * Validate a Firebase Cloud Storage object path against server-side tenant isolation rules.
     *
     * @return array{ok: bool, path: string, error: ?string}
     */
    public function validateStoragePath(string $rawPath, ?string $jobPharmacyId = null): array
    {
        $clean = $this->sanitizeAndSplit($rawPath);
        if (!$clean['ok']) {
            return $clean;
        }

        $segments = $clean['segments'];
        $path = $clean['path'];

        $authorizedPharmacyId = $this->resolveAuthorizedPharmacyId($jobPharmacyId);
        if ($authorizedPharmacyId === null) {
            return ['ok' => false, 'path' => $path, 'error' => 'Unauthorized: Missing or invalid pharmacy tenant context.'];
        }

        $root = $segments[0];

        if ($root === 'logos') {
            if (count($segments) !== 3 || !hash_equals($authorizedPharmacyId, $segments[1])) {
                return ['ok' => false, 'path' => $path, 'error' => 'Forbidden: Cross-pharmacy or malformed logo path.'];
            }
            return ['ok' => true, 'path' => $path, 'error' => null];
        }

        if ($root === 'backups') {
            if (count($segments) !== 4 || !hash_equals($authorizedPharmacyId, $segments[1])) {
                return ['ok' => false, 'path' => $path, 'error' => 'Forbidden: Cross-pharmacy or malformed backup path.'];
            }
            if (!preg_match('/\.(enc|manifest\.json)$/', $segments[3])) {
                return ['ok' => false, 'path' => $path, 'error' => 'Invalid backup file extension.'];
            }
            return ['ok' => true, 'path' => $path, 'error' => null];
        }

        if ($root === 'pharmacies') {
            if (count($segments) < 4 || !hash_equals($authorizedPharmacyId, $segments[1])) {
                return ['ok' => false, 'path' => $path, 'error' => 'Forbidden: Cross-pharmacy storage access denied.'];
            }
            if ($segments[2] === 'documents' && count($segments) === 4) {
                return ['ok' => true, 'path' => $path, 'error' => null];
            }
            if (
                $segments[2] === 'branches'
                && count($segments) === 6
                && in_array($segments[4], self::ALLOWED_STORAGE_BRANCH_FOLDERS, true)
            ) {
                return ['ok' => true, 'path' => $path, 'error' => null];
            }
        }

        return ['ok' => false, 'path' => $path, 'error' => 'Unauthorized: Storage path outside allowed tenant structure.'];
    }

    /**
     * @return array{ok: bool, path: string, segments?: list<string>, error: ?string}
     */
    protected function sanitizeAndSplit(string $rawPath): array
    {
        if (
            $rawPath === ''
            || str_contains($rawPath, "\0")
            || str_contains($rawPath, '\\')
            || str_contains($rawPath, '..')
            || str_contains($rawPath, '//')
            || preg_match('/%2e|%2f|%5c/i', $rawPath)
        ) {
            return ['ok' => false, 'path' => '', 'error' => 'Malformed or unsafe path detected.'];
        }

        $trimmed = trim($rawPath, '/');
        if ($trimmed === '') {
            return ['ok' => false, 'path' => '', 'error' => 'Path cannot be empty.'];
        }

        $segments = explode('/', $trimmed);
        foreach ($segments as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..' || !preg_match('/^[a-zA-Z0-9_.-]{1,128}$/', $seg)) {
                return ['ok' => false, 'path' => '', 'error' => 'Invalid path segment.'];
            }
        }

        return ['ok' => true, 'path' => $trimmed, 'segments' => $segments, 'error' => null];
    }
}

