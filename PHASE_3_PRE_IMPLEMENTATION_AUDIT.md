# PHASE 3 — PRE-IMPLEMENTATION AUDIT

**Date:** 2026-11-29  
**Base Branch:** `feature/phase-2-firebase-foundation`  
**Target Branch:** `feature/phase-3-sync-engine`

---

## 1. Existing Sync Infrastructure (`sync_outbox` & `sync_logs`)
- **Migration:** `database/migrations/2026_11_18_000001_create_token_queue_system_tables.php`
- **Models:** `app/Models/SyncOutbox.php`, `app/Models/SyncLog.php`
- **Service:** `app/Services/TokenSyncService.php`
- **Purpose:** Synchronizes OPD `patient_tokens` and `token_call_logs` to Neon PostgreSQL (`pgsql_prod`).
- **Isolation Decision:** To guarantee zero disruption to existing Neon PostgreSQL synchronization, Phase 3 will **not** alter `sync_outbox` or `sync_logs` for Firebase. Instead, dedicated tables `firebase_sync_outbox` and `firebase_sync_logs` will isolate Firebase replication cleanly.

## 2. Entity UUID Readiness
- `users` and `account_profiles` already have `uuid`, `pharmacy_id`/`pharmacy_uuid`, and `branch_id`/`branch_uuid` (added in Phase 2).
- `patient_tokens` already has `uuid`.
- Operational tables `medicines`, `medicine_batches`, `stock_movements`, `sales`, `purchase_invoices`, `suppliers`, and `customers` currently lack `uuid` columns and require a backward-compatible additive migration with safe backfill and `creating` UUID generation.

## 3. Security & Offline Constraints
- `FIREBASE_FIRESTORE_ENABLED` remains `false` by default.
- POS checkout (`PosCounter::checkout()`) and `StockLedgerService` must **never** perform Firebase HTTP requests; they only insert into `firebase_sync_outbox` inside the existing `DB::transaction()`.
- Every cloud write must pass `FirebaseTenantPathGuard` with explicit job-scoped `pharmacy_id` validation.

