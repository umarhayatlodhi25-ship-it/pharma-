<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FirebaseSyncOutbox;
use App\Services\Firebase\FirebaseSyncWorkerService;
use Illuminate\Http\Request;

class FirebaseSyncController extends Controller
{
    public function index(Request $request)
    {
        $statusFilter = $request->query('status', 'all');

        $counts = [
            'pending' => FirebaseSyncOutbox::where('status', 'pending')->count(),
            'processing' => FirebaseSyncOutbox::where('status', 'processing')->count(),
            'synced' => FirebaseSyncOutbox::where('status', 'synced')->count(),
            'retry' => FirebaseSyncOutbox::where('status', 'retry')->count(),
            'failed' => FirebaseSyncOutbox::where('status', 'failed')->count(),
            'conflict' => FirebaseSyncOutbox::where('status', 'conflict')->count(),
        ];

        $lastSyncedAt = FirebaseSyncOutbox::where('status', 'synced')
            ->latest('synced_at')
            ->value('synced_at');

        $query = FirebaseSyncOutbox::query()->orderByDesc('id');
        if (in_array($statusFilter, ['pending', 'processing', 'synced', 'retry', 'failed', 'conflict'], true)) {
            $query->where('status', $statusFilter);
        }

        $events = $query->paginate(25)->withQueryString();

        return view('admin.sync.firebase', [
            'counts' => $counts,
            'lastSyncedAt' => $lastSyncedAt,
            'events' => $events,
            'statusFilter' => $statusFilter,
            'firestoreEnabled' => (bool) config('firebase.firestore_enabled', false),
        ]);
    }

    public function retry(int $id, FirebaseSyncWorkerService $workerService)
    {
        $retried = $workerService->retryEvent($id);

        return redirect()->route('admin.firebase-sync.index')
            ->with($retried ? 'success' : 'error', $retried ? 'Event queued for retry.' : 'Event is not eligible for retry.');
    }

    public function retryAll()
    {
        $count = FirebaseSyncOutbox::where('status', 'failed')
            ->update([
                'status' => 'pending',
                'next_retry_at' => now(),
                'locked_at' => null,
                'locked_by' => null,
            ]);

        return redirect()->route('admin.firebase-sync.index')
            ->with('success', "{$count} failed event(s) re-queued for sync.");
    }
}

