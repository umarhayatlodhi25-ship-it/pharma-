<?php

namespace App\Console\Commands;

use App\Services\Firebase\FirebaseSyncWorkerService;
use Illuminate\Console\Command;

class SyncFirebaseOutboxCommand extends Command
{
    protected $signature = 'sync:firebase {--limit=50 : Maximum events to process per batch}';
    protected $description = 'Process pending Firebase asynchronous sync outbox events';

    public function handle(FirebaseSyncWorkerService $workerService): int
    {
        $limit = max(1, min(500, (int) $this->option('limit')));
        $stats = $workerService->processBatch($limit);

        if (!$stats['enabled']) {
            $this->info('Firebase Firestore sync is disabled (FIREBASE_FIRESTORE_ENABLED=false).');
            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Claimed: %d | Synced: %d | Retry: %d | Failed: %d | Conflicts: %d',
            $stats['claimed'],
            $stats['synced'],
            $stats['retried'],
            $stats['failed'],
            $stats['conflicts']
        ));

        return self::SUCCESS;
    }
}

