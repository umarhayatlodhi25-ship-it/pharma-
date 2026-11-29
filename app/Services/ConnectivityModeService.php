<?php

namespace App\Services;

use App\Models\FirebaseSyncOutbox;
use App\Models\SyncOutbox;
use App\Services\Firebase\FirebaseConnectivityService;
use App\Services\Firebase\FirebaseSyncWorkerService;
use App\Services\Firebase\FirebaseTenantPathGuard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ConnectivityModeService
{
    public const MODE_AUTO = 'auto';
    public const MODE_ONLINE = 'online';
    public const MODE_OFFLINE = 'offline';

    public const VALID_MODES = [
        self::MODE_AUTO,
        self::MODE_ONLINE,
        self::MODE_OFFLINE,
    ];

    public function __construct(
        protected FirebaseConnectivityService $firebaseConnectivity,
        protected FirebaseSyncWorkerService $firebaseSyncWorker,
        protected FirebaseTenantPathGuard $tenantGuard,
        protected TokenSyncService $tokenSync
    ) {
    }

    public function getMode(?int $userId = null): string
    {
        $resolvedUserId = $userId ?? (auth()->check() ? (int) auth()->id() : 0);
        $mode = Cache::get($this->modeCacheKey($resolvedUserId), self::MODE_AUTO);

        return in_array($mode, self::VALID_MODES, true) ? $mode : self::MODE_AUTO;
    }

    public function setMode(string $mode, ?int $userId = null): string
    {
        if (!in_array($mode, self::VALID_MODES, true)) {
            throw new \InvalidArgumentException("Invalid connectivity mode: {$mode}");
        }

        $resolvedUserId = $userId ?? (auth()->check() ? (int) auth()->id() : 0);
        Cache::forever($this->modeCacheKey($resolvedUserId), $mode);

        // Clear cached reachability probe so status reflects the switch immediately
        Cache::forget('connectivity:cloud_probe');

        return $mode;
    }

    /**
     * Build full connectivity, mode, and tenant-scoped pending queue status.
     */
    public function getStatus(bool $forceRefresh = false): array
    {
        $mode = $this->getMode();
        $dbConnected = $this->isDatabaseConnected();

        $firebaseConfigured = $this->firebaseConnectivity->isConfigured();
        $firestoreEnabled = (bool) config('firebase.firestore_enabled', false);
        $neonConfigured = !empty(config('database.connections.pgsql_prod.host'));

        $firebaseReachable = false;
        $neonReachable = false;

        // Never perform external network probes when manually forced into Offline mode
        if ($mode !== self::MODE_OFFLINE) {
            $probe = $this->probeCloudReachability($firebaseConfigured, $neonConfigured, $forceRefresh);
            $firebaseReachable = $probe['firebase_reachable'];
            $neonReachable = $probe['neon_reachable'];
        }

        $cloudAvailable = $firebaseReachable || $neonReachable;

        // Effective status:
        // - 'offline' if manual mode is offline or local DB is down
        // - 'online' if local DB is up and either cloud is reachable or no cloud is configured (LAN/local online)
        $effectiveStatus = 'offline';
        if ($mode !== self::MODE_OFFLINE && $dbConnected) {
            if ($firebaseConfigured || $neonConfigured) {
                $effectiveStatus = $cloudAvailable ? 'online' : 'offline';
            } else {
                $effectiveStatus = 'online';
            }
        }

        $queue = $this->getQueueSummary();

        return [
            'mode' => $mode,
            'effective_status' => $effectiveStatus,
            'local_db' => [
                'connected' => $dbConnected,
                'driver' => DB::getDriverName(),
            ],
            'cloud' => [
                'firebase_configured' => $firebaseConfigured,
                'firestore_enabled' => $firestoreEnabled,
                'firebase_reachable' => $firebaseReachable,
                'neon_configured' => $neonConfigured,
                'neon_reachable' => $neonReachable,
                'any_reachable' => $cloudAvailable,
            ],
            'queue' => $queue,
            'checked_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Trigger immediate synchronization for Firebase & Neon outboxes.
     */
    public function syncNow(): array
    {
        $mode = $this->getMode();
        if ($mode === self::MODE_OFFLINE) {
            return [
                'ok' => false,
                'blocked' => true,
                'message' => 'Manual Offline Mode is active. Switch to Auto or Online Mode to sync.',
                'status' => $this->getStatus(true),
            ];
        }

        $firebaseStats = [
            'enabled' => (bool) config('firebase.firestore_enabled', false),
            'claimed' => 0,
            'synced' => 0,
            'retried' => 0,
            'failed' => 0,
            'conflicts' => 0,
        ];

        if ($firebaseStats['enabled'] && Schema::hasTable('firebase_sync_outbox')) {
            $firebaseStats = $this->firebaseSyncWorker->processBatch(50);
        }

        $neonStats = [
            'processed' => 0,
            'synced' => 0,
            'failed' => 0,
            'errors' => [],
        ];

        if (!empty(config('database.connections.pgsql_prod.host')) && Schema::hasTable('sync_outbox')) {
            $neonStats = $this->tokenSync->syncPendingOutbox(50);
        }

        $totalSynced = (int) ($firebaseStats['synced'] ?? 0) + (int) ($neonStats['synced'] ?? 0);
        $totalFailed = (int) ($firebaseStats['failed'] ?? 0) + (int) ($neonStats['failed'] ?? 0);

        $status = $this->getStatus(true);
        $remaining = (int) ($status['queue']['total_pending'] ?? 0);

        $message = $this->buildSyncResultMessage($firebaseStats, $neonStats, $totalSynced, $totalFailed, $remaining);

        return [
            'ok' => true,
            'blocked' => false,
            'message' => $message,
            'firebase' => $firebaseStats,
            'neon' => $neonStats,
            'status' => $status,
        ];
    }

    protected function buildSyncResultMessage(
        array $firebaseStats,
        array $neonStats,
        int $totalSynced,
        int $totalFailed,
        int $remaining
    ): string {
        if ($totalSynced > 0) {
            return "Synced {$totalSynced} item(s). {$remaining} pending.";
        }

        if ($totalFailed > 0) {
            return "Sync completed with {$totalFailed} failure(s). Check queue details.";
        }

        if (!$firebaseStats['enabled'] && empty(config('database.connections.pgsql_prod.host'))) {
            return 'Cloud sync is currently disabled in configuration; local records remain safely queued.';
        }

        if (!empty($neonStats['errors']) && $remaining > 0) {
            return (string) $neonStats['errors'][0];
        }

        if ($remaining === 0) {
            return 'All records are up to date.';
        }

        return "Sync checked. {$remaining} item(s) still pending.";
    }

    protected function isDatabaseConnected(): bool
    {
        try {
            DB::select('SELECT 1');
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    protected function probeCloudReachability(bool $firebaseConfigured, bool $neonConfigured, bool $forceRefresh): array
    {
        if ($forceRefresh) {
            Cache::forget('connectivity:cloud_probe');
        }

        return Cache::remember('connectivity:cloud_probe', now()->addSeconds(15), function () use ($firebaseConfigured, $neonConfigured) {
            $firebaseReachable = $firebaseConfigured ? $this->firebaseConnectivity->isReachable() : false;
            $neonReachable = $neonConfigured ? $this->tokenSync->isCloudReachable() : false;

            return [
                'firebase_reachable' => $firebaseReachable,
                'neon_reachable' => $neonReachable,
            ];
        });
    }

    protected function getQueueSummary(): array
    {
        $firebasePending = 0;
        $firebaseFailed = 0;
        $firebaseSynced = 0;
        $lastSyncedAt = null;
        $recentItems = [];

        $pharmacyId = $this->tenantGuard->resolveAuthorizedPharmacyId();

        if ($pharmacyId !== null && Schema::hasTable('firebase_sync_outbox')) {
            $base = FirebaseSyncOutbox::where('pharmacy_id', $pharmacyId);

            $firebasePending = (clone $base)->whereIn('status', ['pending', 'retry', 'processing'])->count();
            $firebaseFailed = (clone $base)->whereIn('status', ['failed', 'conflict'])->count();
            $firebaseSynced = (clone $base)->where('status', 'synced')->count();
            $lastSyncedAt = (clone $base)->where('status', 'synced')->latest('synced_at')->value('synced_at');

            $items = (clone $base)
                ->whereIn('status', ['pending', 'retry', 'processing', 'failed', 'conflict'])
                ->orderByDesc('id')
                ->limit(10)
                ->get(['id', 'event_id', 'event_type', 'aggregate_type', 'aggregate_uuid', 'status', 'attempts', 'max_attempts', 'last_error', 'created_at']);

            foreach ($items as $item) {
                $recentItems[] = [
                    'source' => 'firebase',
                    'id' => $item->id,
                    'type' => $item->event_type,
                    'target' => $item->aggregate_type . ' #' . substr((string) $item->aggregate_uuid, 0, 12),
                    'status' => $item->status,
                    'attempts' => $item->attempts . '/' . $item->max_attempts,
                    'error' => $item->last_error,
                    'created_at' => optional($item->created_at)->diffForHumans(),
                ];
            }
        }

        $tokenPending = 0;
        $tokenFailed = 0;
        if (Schema::hasTable('sync_outbox')) {
            $tokenPending = SyncOutbox::whereIn('status', ['pending', 'retry', 'processing'])->count();
            $tokenFailed = SyncOutbox::where('status', 'failed')->count();

            if (count($recentItems) < 10) {
                $tokenItems = SyncOutbox::whereIn('status', ['pending', 'retry', 'processing', 'failed'])
                    ->orderByDesc('id')
                    ->limit(10 - count($recentItems))
                    ->get(['id', 'entity_type', 'entity_id', 'action', 'status', 'attempts', 'last_error', 'created_at']);

                foreach ($tokenItems as $tItem) {
                    $recentItems[] = [
                        'source' => 'token',
                        'id' => $tItem->id,
                        'type' => $tItem->entity_type . '.' . $tItem->action,
                        'target' => '#' . $tItem->entity_id,
                        'status' => $tItem->status,
                        'attempts' => (string) $tItem->attempts,
                        'error' => $tItem->last_error,
                        'created_at' => optional($tItem->created_at)->diffForHumans(),
                    ];
                }
            }
        }

        return [
            'firebase_pending' => $firebasePending,
            'firebase_failed' => $firebaseFailed,
            'firebase_synced' => $firebaseSynced,
            'token_pending' => $tokenPending,
            'token_failed' => $tokenFailed,
            'total_pending' => $firebasePending + $tokenPending,
            'total_failed' => $firebaseFailed + $tokenFailed,
            'last_synced_at' => $lastSyncedAt ? \Carbon\Carbon::parse($lastSyncedAt)->diffForHumans() : null,
            'recent_items' => $recentItems,
        ];
    }

    protected function modeCacheKey(int $userId): string
    {
        return "connectivity:mode:user:{$userId}";
    }
}
