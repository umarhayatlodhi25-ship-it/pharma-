# PHASE 2 — SECURITY REMEDIATION REPORT

**Date:** 2026-11-29  
**Branch:** `feature/phase-2-firebase-foundation`  
**Status:** Remediation Complete — Stopped for Independent Review Before Phase 3

---

## 1. Executive Summary

All three HIGH-priority findings (`HIGH-01`, `HIGH-02`, `HIGH-03`) and applicable MEDIUM-priority findings (`MED-01`, `MED-02`, `MED-03` preparation) from `PHASE_2_INDEPENDENT_REVIEW_REPORT.md` have been resolved on `feature/phase-2-firebase-foundation`. Local MariaDB/LAN/POS operations remain 100% offline-capable, Firebase feature flags remain `false` by default, and no production data or rules were deployed.

---

## 2. Remediations Implemented

| Finding | Fix Implemented | Evidence / File |
| :--- | :--- | :--- |
| **FIX-01 (HIGH-01)** | Replaced `belongsToBranch(pharmacyId, branchId) \|\| hasRole(['admin'])` with `(belongsToPharmacy(pharmacyId) && hasRole(['admin']))` on branch `documents`, `products`, and `attachments`. | `storage.rules:59, 66, 86` |
| **FIX-02 (HIGH-02)** | Enforced `config('firebase.auth_enabled', false)` at the start of `AuthController::firebaseLogin()`. Returns HTTP `503` without verifying tokens or linking/creating users when disabled. | `app/Http/Controllers/AuthController.php:138-145` |
| **FIX-03 (HIGH-03)** | Created `FirebaseTenantPathGuard` and integrated it into `FirestoreService` and `FirebaseStorageService`. Derives `authorizedPharmacyId` from server-side `auth()->user()->pharmacy_id` or `config('firebase.pharmacy_id')`, fails closed if missing, blocks path traversal/encoded sequences/cross-pharmacy paths, allows `global/medicine_master` read-only, and blocks all writes to `global/*`. | `app/Services/Firebase/FirebaseTenantPathGuard.php`, `FirestoreService.php`, `FirebaseStorageService.php` |
| **FIX-04 (MED-01)** | Added `'firebase_linked_at' => 'datetime'` to `User::casts()`. | `app/Models/User.php:63` |
| **FIX-05 (MED-02)** | Added `emulators` configuration (`firestore: 8080`, `storage: 9199`) to `firebase.json` and created reproducible emulator rules test suite `tests/rules/firebase-rules.test.mjs`. | `firebase.json`, `tests/rules/firebase-rules.test.mjs` |
| **FIX-06 (MED-03)** | Verified `2026_11_29_000003_add_firebase_identity_and_tenant_uuids.php` uses MariaDB 10.11+-compatible `Schema::table` + `hasColumn` guards, nullable unique indexes, and `chunkById(100)` UUID backfill. | `database/migrations/2026_11_29_000003_add_firebase_identity_and_tenant_uuids.php` |

---

## 3. Files Changed

### Created
- `app/Services/Firebase/FirebaseTenantPathGuard.php`
- `tests/rules/firebase-rules.test.mjs`
- `PHASE_2_SECURITY_REMEDIATION_REPORT.md`

### Modified
- `storage.rules`
- `app/Http/Controllers/AuthController.php`
- `app/Services/Firebase/FirestoreService.php`
- `app/Services/Firebase/FirebaseStorageService.php`
- `app/Models/User.php`
- `firebase.json`
- `tests/Feature/Phase0SecurityHardeningTest.php`
- `tests/Feature/Phase2FirebaseFoundationTest.php`

---

## 4. Exact Test Commands & Results

Command executed:
```bash
php artisan test tests/Unit/FirebasePayloadEncodingTest.php tests/Feature/Phase2FirebaseFoundationTest.php tests/Feature/Phase1LanFoundationTest.php tests/Feature/Phase0SecurityHardeningTest.php tests/Feature/PosCounterTest.php tests/Feature/PosStockAvailabilityTest.php tests/Feature/ExpiryReportTest.php tests/Feature/DiscountReportTest.php --compact
```

**Result:** **45 passed, 0 failed** (277 assertions, 15.86s):
- `FirebasePayloadEncodingTest` (Unit): **1/1 passed**
- `Phase2FirebaseFoundationTest` (Feature): **11/11 passed** (including `firebase_auth_disabled_returns_503_and_never_links_user`, `firestore_and_storage_services_enforce_server_side_tenant_path_validation`, `user_firebase_linked_at_is_cast_to_datetime`)
- `Phase1LanFoundationTest` (Feature): **7/7 passed**
- `Phase0SecurityHardeningTest` (Feature): **12/12 passed**
- `PosCounterTest` (Feature): **1/1 passed**
- `PosStockAvailabilityTest` (Feature): **11/11 passed**
- `ExpiryReportTest` (Feature): **1/1 passed**
- `DiscountReportTest` (Feature): **1/1 passed**

---

## 5. Tests NOT Executed (Explicitly Marked)

1. **Firebase Emulator Suite Rules Tests (`tests/rules/firebase-rules.test.mjs`):** **NOT EXECUTED** (`@firebase/rules-unit-testing` is not installed in `node_modules`).
   - Setup & Run Commands:
     ```bash
     npm install --save-dev @firebase/rules-unit-testing
     firebase emulators:exec --only firestore,storage "node --test tests/rules/firebase-rules.test.mjs"
     ```
2. **Live MariaDB 10.11+ Migration Execution:** **NOT EXECUTED** (no `mariadb`/`mysql` binary or server is running in this environment; PHPUnit executes against SQLite `:memory:`).

---

## 6. Remaining Risks & Deployment Prerequisites

1. Run `tests/rules/firebase-rules.test.mjs` against the Firebase Emulator Suite before deploying `firestore.rules` or `storage.rules`.
2. Execute `php artisan migrate` against a disposable MariaDB 10.11+ staging database before production cutover.
3. Keep `FIREBASE_AUTH_ENABLED=false`, `FIREBASE_FIRESTORE_ENABLED=false`, and `FIREBASE_STORAGE_ENABLED=false` until Phase 3 is approved.

