# PHASE 2.1 — FINAL TENANT CONTEXT HARDENING REPORT

**Date:** 2026-11-29  
**Branch:** `feature/phase-2-firebase-foundation`  
**Status:** Complete — Stopped for Independent Review Before Phase 3

---

## 1. Objective & Summary

Resolved the tenant-context fallback condition identified in `PHASE_2_FINAL_VERIFICATION_REPORT.md` so that authenticated users can **never** fall back to `config('firebase.pharmacy_id')` and background jobs **must** supply an explicit validated tenant context.

### Rules Enforced in `FirebaseTenantPathGuard::resolveAuthorizedPharmacyId(?string $jobPharmacyId = null)`
1. **Authenticated Context (`auth()->check()`):** Exclusively reads `auth()->user()->pharmacy_id`. If `null`, empty, or invalid (`/^[a-zA-Z0-9_-]{3,64}$/`), fails closed (`return null`). Never falls back to `config('firebase.pharmacy_id')` and ignores any `$jobPharmacyId` argument.
2. **Background / CLI Context (`!auth()->check()`):** Requires an explicit validated `$jobPharmacyId`; fails closed (`return null`) if omitted or invalid.
3. **Global Read-Only Exception Preserved:** `global/medicine_master/{id}` (and `global/manufacturers`, `global/generics`) remains `read`-only; all writes/updates/deletes to `global/*` are rejected.

---

## 2. Files Changed

- `app/Services/Firebase/FirebaseTenantPathGuard.php` — Hardened `resolveAuthorizedPharmacyId(?string $jobPharmacyId = null)`, `validateFirestorePath()`, and `validateStoragePath()`.
- `app/Services/Firebase/FirestoreService.php` — Added optional `?string $jobPharmacyId = null` parameter (ignored when `auth()->check()` is true) to `getDocument()` and `setDocument()`.
- `app/Services/Firebase/FirebaseStorageService.php` — Added optional `?string $jobPharmacyId = null` parameter (ignored when `auth()->check()` is true) to `uploadObject()`.
- `app/Services/Firebase/CloudBackupService.php` — Passes explicit `$pharmacyId` context to `FirebaseStorageService::uploadObject()`.
- `tests/Feature/Phase2FirebaseFoundationTest.php` — Added `test_authenticated_user_tenant_isolation_never_falls_back_to_config()` and updated background-job tenant context assertions.
- `PHASE_2_1_TENANT_HARDENING_REPORT.md` — This report.

---

## 3. Regression & Verification Test Results

Executed command:
```bash
php artisan test tests/Unit/FirebasePayloadEncodingTest.php tests/Feature/Phase2FirebaseFoundationTest.php tests/Feature/Phase1LanFoundationTest.php tests/Feature/Phase0SecurityHardeningTest.php tests/Feature/PosCounterTest.php tests/Feature/PosStockAvailabilityTest.php tests/Feature/ExpiryReportTest.php tests/Feature/DiscountReportTest.php --compact
```

**Result:** **46 passed, 0 failed** (285 assertions, 8.32s):
- `FirebasePayloadEncodingTest`: **1/1 passed**
- `Phase2FirebaseFoundationTest`: **12/12 passed** (including authenticated null/empty `pharmacy_id` denial, Pharmacy A vs B isolation, config override rejection, background job with/without explicit context, `global/medicine_master` read-only)
- `Phase1LanFoundationTest`: **7/7 passed**
- `Phase0SecurityHardeningTest`: **12/12 passed**
- `PosCounterTest`: **1/1 passed**
- `PosStockAvailabilityTest`: **11/11 passed**
- `ExpiryReportTest`: **1/1 passed**
- `DiscountReportTest`: **1/1 passed**

All Firebase feature flags (`FIREBASE_AUTH_ENABLED`, `FIREBASE_FIRESTORE_ENABLED`, `FIREBASE_STORAGE_ENABLED`) remain `false` by default.

---

## 4. Remaining Limitations

1. **Firebase Emulator Suite (`tests/rules/firebase-rules.test.mjs`):** **NOT EXECUTED** (`@firebase/rules-unit-testing` is not installed in `node_modules`).
2. **Live MariaDB 10.11+ Migration Execution (`2026_11_29_000003`):** **NOT EXECUTED** (no `mariadb`/`mysql` binary or server is running in this environment; PHPUnit executes against SQLite `:memory:`).

