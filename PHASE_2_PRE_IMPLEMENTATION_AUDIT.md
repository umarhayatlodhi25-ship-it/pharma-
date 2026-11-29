# PHASE 2 — PRE-IMPLEMENTATION AUDIT

**Date:** 2026-11-29  
**Base Branch:** `feature/phase-1-lan-foundation`  
**Target Branch:** `feature/phase-2-firebase-foundation`

---

## 1. Existing Phase 0 & Phase 1 State
- **Phase 0 Security Hardening:** Unauthenticated destructive routes (`/admin/setup`, `/run-migrations-live`, `/cleanup-dummy`, `/api/setup`, etc.) removed; CSRF restored on auth and API routes; `/register` restricted to `cashier`; `forgot-password` / `reset-password` secured with hashed expiring tokens; SVG logo uploads blocked; Vite assets bundled locally.
- **Phase 1 LAN Architecture:** `InvoiceNumberService` + `invoice_sequences` table prevent invoice collisions; `idempotency_key` & `terminal_id` added to `sales`/`purchase_invoices`; `PosCounter::checkout()` persists `discount`/`tax` and fails closed when unauthenticated; `/api/lan/health` and Electron `preload.cjs` / `offline.html` / `main.cjs` LAN client mode implemented.

## 2. Existing Firebase & Sync Infrastructure
- **`app/Services/FirebaseService.php`:** Implements server-side RS256 ID token verification (`verifyIdToken()`) using Google's cached X.509 certificates. Legacy RTDB user-hash sync was decoupled in Phase 0.
- **`firestore.rules` & `firestore.indexes.json`:** Deny-by-default rules implemented in Phase 0; composite indexes still empty (`[]`). No `storage.rules` exists yet.
- **`sync_outbox` & `sync_logs` (`2026_11_18_000001`):** Existing tables currently used only by `TokenSyncService` for Neon PostgreSQL (`pgsql_prod`), not yet wired for Firebase Firestore.
- **Identity (`users` & `account_profiles`):** `users` lacks `uuid`, `firebase_uid`, `firebase_linked_at`, `pharmacy_id`, and `branch_id`. `account_profiles` lacks `pharmacy_uuid` and `branch_uuid`.

## 3. Missing Components & Required Backward-Compatible Migrations
1. `config/firebase.php` with optional feature flags (`FIREBASE_AUTH_ENABLED`, `FIREBASE_FIRESTORE_ENABLED`, `FIREBASE_STORAGE_ENABLED`) so Laravel runs cleanly without credentials.
2. Backward-compatible migration adding `uuid`, `firebase_uid`, `firebase_linked_at`, `pharmacy_id`, `branch_id` to `users` and `pharmacy_uuid`, `branch_uuid` to `account_profiles`.
3. `FirebaseIdentityService`, `FirebaseAuthService`, `FirestoreService`, `FirebaseStorageService`, `FirebaseConnectivityService`, and `CloudBackupService`.
4. `storage.rules` + `firestore.indexes.json` + `docs/firebase/*` documentation suite.

