# PHASE 3 — OPERATIONS GUIDE

## 1. Running the Sync Worker (When Approved & Enabled)
- **Manual / Scheduled CLI:** `php artisan sync:firebase --limit=50`
- **Queue Job:** Dispatch `App\Jobs\ProcessFirebaseSyncBatchJob` on the Windows Server queue worker (`php artisan queue:work --sleep=3 --tries=1`).
- **Disabled by Default:** When `FIREBASE_FIRESTORE_ENABLED=false`, `sync:firebase` exits immediately without claiming or modifying `pending` events.

## 2. Admin Monitoring & Manual Retry
- Navigate to `/admin/firebase-sync` (Admin role required).
- View counts for `pending`, `processing`, `synced`, `retry`, `failed`, and `conflict` events, `last_synced_at`, and sanitized error messages.
- Use **Retry** on individual `failed`/`retry` rows or **Retry All Failed** to re-queue eligible events.

## 3. Neon PostgreSQL Isolation
- Existing OPD token sync (`TokenSyncService`, `sync_outbox`, `sync_logs`) operates completely independently of `firebase_sync_outbox` and `firebase_sync_logs`.

