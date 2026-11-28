<?php

namespace App\Jobs;

use App\Services\Firebase\FirebaseSyncWorkerService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessFirebaseSyncBatchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $batchSize = 50)
    {
    }

    public function handle(FirebaseSyncWorkerService $workerService): void
    {
        $workerService->processBatch($this->batchSize);
    }
}

