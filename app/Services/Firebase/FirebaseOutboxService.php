<?php

namespace App\Services\Firebase;

use App\Models\AccountProfile;
use App\Models\FirebaseSyncOutbox;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

class FirebaseOutboxService
{
    public const SUPPORTED_EVENTS = [
        'medicine.created' => 'medicines',
        'medicine.updated' => 'medicines',
        'sale.created' => 'sales',
        'purchase.created' => 'purchases',
        'stock_movement.created' => 'stock_movements',
        'supplier.created' => 'suppliers',
        'supplier.updated' => 'suppliers',
        'customer.created' => 'customers',
        'customer.updated' => 'customers',
        'pharmacy.updated' => 'pharmacies',
        'branch.updated' => 'branches',
    ];

    /**
     * Enqueue a Firebase replication event inside the caller's MariaDB transaction.
     * Never performs network/Firebase HTTP calls.
     */
    public function enqueue(
        string $eventType,
        string $aggregateType,
        string $aggregateUuid,
        array $payload,
        ?string $pharmacyId = null,
        ?string $branchId = null,
        int $version = 1
    ): ?FirebaseSyncOutbox {
        if (!array_key_exists($eventType, self::SUPPORTED_EVENTS)) {
            throw new InvalidArgumentException("Unsupported Firebase sync event type: {$eventType}");
        }

        if (!Schema::hasTable('firebase_sync_outbox')) {
            return null;
        }

        $resolvedPharmacyId = $this->resolvePharmacyId($pharmacyId);
        $resolvedBranchId = $this->resolveBranchId($branchId);
        $documentPath = $this->buildDocumentPath($eventType, $resolvedPharmacyId, $resolvedBranchId, $aggregateUuid);

        $sanitizedPayload = $this->stripSensitiveFields($payload);
        $sanitizedPayload['uuid'] = $aggregateUuid;
        $sanitizedPayload['pharmacy_id'] = $resolvedPharmacyId;
        $sanitizedPayload['branch_id'] = $resolvedBranchId;
        $sanitizedPayload['version'] = $version;
        $sanitizedPayload['updated_at'] = $sanitizedPayload['updated_at'] ?? now()->toIso8601String();

        return FirebaseSyncOutbox::create([
            'event_id' => (string) Str::uuid(),
            'pharmacy_id' => $resolvedPharmacyId,
            'branch_id' => $resolvedBranchId,
            'event_type' => $eventType,
            'aggregate_type' => $aggregateType,
            'aggregate_uuid' => $aggregateUuid,
            'document_path' => $documentPath,
            'payload' => $sanitizedPayload,
            'version' => $version,
            'status' => 'pending',
            'attempts' => 0,
            'max_attempts' => 10,
        ]);
    }

    protected function buildDocumentPath(string $eventType, string $pharmacyId, string $branchId, string $aggregateUuid): string
    {
        if ($eventType === 'pharmacy.updated') {
            return "pharmacies/{$pharmacyId}";
        }
        if ($eventType === 'branch.updated') {
            return "pharmacies/{$pharmacyId}/branches/{$branchId}";
        }

        $collection = self::SUPPORTED_EVENTS[$eventType];
        return "pharmacies/{$pharmacyId}/branches/{$branchId}/{$collection}/{$aggregateUuid}";
    }

    protected function resolvePharmacyId(?string $explicit): string
    {
        if (function_exists('auth') && auth()->check()) {
            $userPharmacy = trim((string) (auth()->user()->pharmacy_id ?? ''));
            if ($userPharmacy !== '') {
                return $userPharmacy;
            }
        }

        if ($explicit !== null && trim($explicit) !== '') {
            return trim($explicit);
        }

        $profileUuid = Schema::hasTable('account_profiles')
            ? trim((string) (AccountProfile::query()->value('pharmacy_uuid') ?? ''))
            : '';
        if ($profileUuid !== '') {
            return $profileUuid;
        }

        return (string) config('firebase.pharmacy_id', 'default-pharmacy');
    }

    protected function resolveBranchId(?string $explicit): string
    {
        if (function_exists('auth') && auth()->check()) {
            $userBranch = trim((string) (auth()->user()->branch_id ?? ''));
            if ($userBranch !== '') {
                return $userBranch;
            }
        }

        if ($explicit !== null && trim($explicit) !== '') {
            return trim($explicit);
        }

        $profileBranch = Schema::hasTable('account_profiles')
            ? trim((string) (AccountProfile::query()->value('branch_uuid') ?? ''))
            : '';
        if ($profileBranch !== '') {
            return $profileBranch;
        }

        return (string) config('firebase.branch_id', 'main-branch');
    }

    protected function stripSensitiveFields(array $data): array
    {
        $blocked = ['password', 'remember_token', 'api_key', 'secret', 'token', 'private_key', 'firebase_credentials'];
        $clean = [];
        foreach ($data as $key => $value) {
            if (in_array(strtolower((string) $key), $blocked, true)) {
                continue;
            }
            $clean[$key] = is_array($value) ? $this->stripSensitiveFields($value) : $value;
        }
        return $clean;
    }
}

