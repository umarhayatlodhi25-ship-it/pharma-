<?php

namespace App\Services\Firebase;

use App\Models\FirebaseSyncLog;
use App\Models\FirebaseSyncOutbox;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FirebaseSyncWorkerService
{
    public function __construct(
        protected FirestoreService $firestore,
        protected FirebaseTenantPathGuard $pathGuard
    ) {
    }

    /**
     * Recover events left in 'processing' state after a worker crash.
     */
    public function recoverStaleProcessing(int $staleMinutes = 5): int
    {
        return FirebaseSyncOutbox::where('status', 'processing')
            ->where('locked_at', '<', now()->subMinutes($staleMinutes))
            ->update([
                'status' => 'retry',
                'locked_at' => null,
                'locked_by' => null,
                'next_retry_at' => now(),
                'last_error' => 'Recovered stale processing lock after worker timeout.',
            ]);
    }

    /**
     * Atomically claim a batch of eligible pending/retry events using row-level locks.
     */
    public function claimBatch(string $workerId, int $limit = 50): Collection
    {
        return DB::transaction(function () use ($workerId, $limit) {
            $now = now();

            $events = FirebaseSyncOutbox::where(function ($q) use ($now) {
                $q->where('status', 'pending')
                    ->orWhere(function ($rq) use ($now) {
                        $rq->where('status', 'retry')
                            ->where(function ($tq) use ($now) {
                                $tq->whereNull('next_retry_at')
                                    ->orWhere('next_retry_at', '<=', $now);
                            });
                    });
            })
                ->orderBy('id', 'asc')
                ->limit($limit)
                ->lockForUpdate()
                ->get();

            if ($events->isEmpty()) {
                return collect();
            }

            $ids = $events->pluck('id')->all();
            FirebaseSyncOutbox::whereIn('id', $ids)->update([
                'status' => 'processing',
                'locked_at' => $now,
                'locked_by' => $workerId,
            ]);

            return FirebaseSyncOutbox::whereIn('id', $ids)->orderBy('id', 'asc')->get();
        });
    }

    /**
     * Process a batch of outbox events asynchronously.
     *
     * @return array{enabled: bool, claimed: int, synced: int, retried: int, failed: int, conflicts: int}
     */
    public function processBatch(int $limit = 50, ?string $workerId = null): array
    {
        if (!config('firebase.firestore_enabled', false)) {
            return [
                'enabled' => false,
                'claimed' => 0,
                'synced' => 0,
                'retried' => 0,
                'failed' => 0,
                'conflicts' => 0,
            ];
        }

        $workerId = $workerId ?: ('worker_' . Str::random(8));
        $this->recoverStaleProcessing();

        $events = $this->claimBatch($workerId, $limit);
        $stats = [
            'enabled' => true,
            'claimed' => $events->count(),
            'synced' => 0,
            'retried' => 0,
            'failed' => 0,
            'conflicts' => 0,
        ];

        foreach ($events as $event) {
            $start = microtime(true);

            // 1. Idempotency check: already synced with same event_id
            $alreadySynced = FirebaseSyncLog::where('event_id', $event->event_id)
                ->where('status', 'success')
                ->exists();

            if ($alreadySynced) {
                $event->update([
                    'status' => 'synced',
                    'synced_at' => $event->synced_at ?? now(),
                    'locked_at' => null,
                    'locked_by' => null,
                ]);
                $stats['synced']++;
                continue;
            }

            // 2. Conflict check: newer version of same aggregate already synced
            $newerSynced = FirebaseSyncOutbox::where('aggregate_uuid', $event->aggregate_uuid)
                ->where('pharmacy_id', $event->pharmacy_id)
                ->where('status', 'synced')
                ->where('version', '>', $event->version)
                ->exists();

            if ($newerSynced) {
                $this->markConflict($event, 'Stale event version: a newer version is already synced.', $start);
                $stats['conflicts']++;
                continue;
            }

            // 3. Server-side tenant path validation
            $pathCheck = $this->pathGuard->validateFirestorePath($event->document_path, 'write', $event->pharmacy_id);
            if (!$pathCheck['ok']) {
                $this->markConflict($event, 'Tenant path validation failed: ' . $pathCheck['error'], $start);
                $stats['conflicts']++;
                continue;
            }

            // 4. Execute idempotent Firestore write (document ID = aggregate_uuid)
            $payload = is_array($event->payload) ? $event->payload : [];
            $payload['event_id'] = $event->event_id;
            $payload['synced_at'] = now()->toIso8601String();

            $result = $this->firestore->setDocument($event->document_path, $payload, $event->pharmacy_id);
            $durationMs = (int) round((microtime(true) - $start) * 1000);

            if ($result['ok']) {
                $event->update([
                    'status' => 'synced',
                    'synced_at' => now(),
                    'locked_at' => null,
                    'locked_by' => null,
                    'last_error' => null,
                ]);

                FirebaseSyncLog::create([
                    'outbox_id' => $event->id,
                    'event_id' => $event->event_id,
                    'pharmacy_id' => $event->pharmacy_id,
                    'status' => 'success',
                    'http_status' => 200,
                    'message' => 'Replicated to Firestore.',
                    'duration_ms' => $durationMs,
                    'created_at' => now(),
                ]);

                $stats['synced']++;
                continue;
            }

            // 5. Transient/permanent failure with exponential backoff
            $attempts = $event->attempts + 1;
            $isPermanent = $attempts >= $event->max_attempts;
            $backoffSec = min(3600, 15 * (2 ** min(10, $attempts - 1)));
            $sanitizedError = $this->sanitizeError((string) ($result['error'] ?? 'Unknown sync error'));

            $event->update([
                'status' => $isPermanent ? 'failed' : 'retry',
                'attempts' => $attempts,
                'next_retry_at' => $isPermanent ? null : now()->addSeconds($backoffSec),
                'locked_at' => null,
                'locked_by' => null,
                'last_error' => $sanitizedError,
            ]);

            FirebaseSyncLog::create([
                'outbox_id' => $event->id,
                'event_id' => $event->event_id,
                'pharmacy_id' => $event->pharmacy_id,
                'status' => $isPermanent ? 'failed' : 'retry',
                'http_status' => null,
                'message' => $sanitizedError,
                'duration_ms' => $durationMs,
                'created_at' => now(),
            ]);

            if ($isPermanent) {
                $stats['failed']++;
            } else {
                $stats['retried']++;
            }
        }

        return $stats;
    }

    public function retryEvent(int $outboxId): bool
    {
        $event = FirebaseSyncOutbox::find($outboxId);
        if (!$event || !in_array($event->status, ['failed', 'retry'], true)) {
            return false;
        }

        $event->update([
            'status' => 'pending',
            'next_retry_at' => now(),
            'locked_at' => null,
            'locked_by' => null,
        ]);

        return true;
    }

    protected function markConflict(FirebaseSyncOutbox $event, string $reason, float $start): void
    {
        $durationMs = (int) round((microtime(true) - $start) * 1000);
        $sanitized = $this->sanitizeError($reason);

        $event->update([
            'status' => 'conflict',
            'locked_at' => null,
            'locked_by' => null,
            'last_error' => $sanitized,
        ]);

        FirebaseSyncLog::create([
            'outbox_id' => $event->id,
            'event_id' => $event->event_id,
            'pharmacy_id' => $event->pharmacy_id,
            'status' => 'conflict',
            'http_status' => 409,
            'message' => $sanitized,
            'duration_ms' => $durationMs,
            'created_at' => now(),
        ]);
    }

    public function sanitizeError(string $error): string
    {
        $clean = preg_replace('/Bearer\s+[A-Za-z0-9._-]+/i', 'Bearer [REDACTED]', $error);
        $clean = preg_replace('/key=[A-Za-z0-9_-]+/i', 'key=[REDACTED]', (string) $clean);
        return Str::limit(trim((string) $clean), 500);
    }
}

