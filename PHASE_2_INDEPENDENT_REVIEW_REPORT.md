# PHASE 2 — INDEPENDENT SECURITY & IMPLEMENTATION REVIEW REPORT

**Review Date:** 2026-11-29  
**Reviewed Branch:** `feature/phase-2-firebase-foundation`  
**Review Mode:** Read-Only Technical Audit (Zero source code, migrations, or database changes made)

---

## 1. Executive Verdict

**Verdict: APPROVED WITH CONDITIONS**

The Phase 2 Firebase Cloud Foundation is well-structured, preserves 100% offline LAN/POS operation, enforces strong identity mapping protections (no password hash sync, no admin auto-provisioning, duplicate UID prevention), and includes deny-by-default Firestore rules. However, **three High-priority issues** were identified during read-only inspection—most notably a **cross-pharmacy read bypass in `storage.rules`**—that must be fixed before deploying Firebase rules or starting Phase 3 synchronization.

---

## 2. Critical Vulnerabilities

**None identified.**  
- `firestore.rules` enforces `allow read, write: if false;` by default and properly scopes `isAdmin(pharmacyId)` via `belongsToPharmacy(pharmacyId)`.
- `AuthController::firebaseLogin()` verifies RS256 ID tokens server-side (`FirebaseService::verifyIdToken`) and never auto-provisions admin accounts.
- `User.php` and `FirebaseIdentityService.php` never sync password hashes.

---

## 3. High-Priority Issues

| ID | File & Line | Finding | Impact |
| :--- | :--- | :--- | :--- |
| **HIGH-01** | `storage.rules:59, 66, 86` | **Cross-Pharmacy Read Bypass in Storage Rules:** Branch-level `documents`, `products`, and `attachments` allow `read: if belongsToBranch(pharmacyId, branchId) || hasRole(['admin']);`. Because `hasRole(['admin'])` does not verify `belongsToPharmacy(pharmacyId)`, an `admin` from Pharmacy B can read Pharmacy A's branch files. | Cross-tenant data exposure in Firebase Cloud Storage. |
| **HIGH-02** | `app/Http/Controllers/AuthController.php:138-170` | **`FIREBASE_AUTH_ENABLED` Flag Not Enforced:** `config/firebase.php` defines `auth_enabled` (default `false`), but `AuthController::firebaseLogin()` does not check `config('firebase.auth_enabled')` before processing requests. | Firebase login remains active even when explicitly disabled via `FIREBASE_AUTH_ENABLED=false`. |
| **HIGH-03** | `app/Services/Firebase/FirestoreService.php:25, 63`; `FirebaseStorageService.php:25` | **Missing Server-Side Tenant Path Scoping:** Because Service Account OAuth2 tokens bypass Firestore and Storage security rules, `FirestoreService` and `FirebaseStorageService` accept arbitrary document/object paths without verifying that paths stay within `pharmacies/{pharmacy_id}/...` or `backups/{pharmacy_id}/...`. | Risk of cross-tenant writes if future Phase 3 callers pass unvalidated paths. |

---

## 4. Medium-Priority Issues

| ID | File & Line | Finding | Impact |
| :--- | :--- | :--- | :--- |
| **MED-01** | `app/Models/User.php:90-96` | `firebase_linked_at` is in `$fillable` but not cast to `'datetime'` in `User::casts()`. | Minor type inconsistency when formatting `firebase_linked_at`. |
| **MED-02** | `firebase.json` & `tests/` | **No Firebase Emulator Rules Test Suite:** `firebase.ps1` CLI is installed locally, but `firebase.json` lacks an `emulators` block and no `@firebase/rules-unit-testing` suite exists to execute live rule evaluations against Firestore/Storage emulators. | Rule behavior is verified by static inspection/assertions rather than live emulator execution. |
| **MED-03** | `phpunit.xml` | **MariaDB 10.11+ Not Executed Live:** All automated tests run against SQLite `:memory:`; `2026_11_29_000003` has not been executed against a live MariaDB 10.11+ instance. | MariaDB DDL behavior is inferred from Laravel schema builder compatibility, not live execution. |

---

## 5. Files Inspected
- `app/Services/FirebaseIdentityService.php`
- `app/Services/FirebaseService.php`
- `app/Services/Firebase/FirebaseAuthService.php`
- `app/Services/Firebase/FirestoreService.php`
- `app/Services/Firebase/FirebaseStorageService.php`
- `app/Services/Firebase/FirebaseHealthService.php`
- `app/Services/Firebase/FirebaseConnectivityService.php`
- `app/Services/Firebase/CloudBackupService.php`
- `app/Http/Controllers/AuthController.php`
- `app/Models/User.php`
- `config/firebase.php`, `config/services.php`, `firebase.json`, `firestore.rules`, `firestore.indexes.json`, `storage.rules`
- `database/migrations/2026_11_29_000003_add_firebase_identity_and_tenant_uuids.php`
- `tests/Unit/FirebasePayloadEncodingTest.php`, `tests/Feature/Phase2FirebaseFoundationTest.php`

---

## 6. Tests Executed and Results

Command executed (read-only):
`php artisan test tests/Unit/FirebasePayloadEncodingTest.php tests/Feature/Phase2FirebaseFoundationTest.php tests/Feature/Phase1LanFoundationTest.php tests/Feature/Phase0SecurityHardeningTest.php tests/Feature/PosCounterTest.php tests/Feature/PosStockAvailabilityTest.php tests/Feature/ExpiryReportTest.php tests/Feature/DiscountReportTest.php --compact`

**Result:** **42 passed, 0 failed** (253 assertions, 8.32s)
- `FirebasePayloadEncodingTest` (Unit): **1/1 passed**
- `Phase2FirebaseFoundationTest` (Feature): **8/8 passed**
- `Phase1LanFoundationTest` (Feature): **7/7 passed**
- `Phase0SecurityHardeningTest` (Feature): **12/12 passed**
- `PosCounterTest` (Feature): **1/1 passed**
- `PosStockAvailabilityTest` (Feature): **11/11 passed**
- `ExpiryReportTest` (Feature): **1/1 passed**
- `DiscountReportTest` (Feature): **1/1 passed**

---

## 7. Tests NOT Executed (Explicitly Marked)
- **Firebase Emulator Suite — Firestore Rules Tests:** **NOT EXECUTED** (no `emulators` configuration or `@firebase/rules-unit-testing` suite present).
- **Firebase Emulator Suite — Storage Rules Tests:** **NOT EXECUTED** (same reason).
- **Firebase Emulator Suite — Unauthorized Pharmacy/Branch & Role Escalation Rule Tests:** **NOT EXECUTED** (same reason).
- **Live MariaDB 10.11+ Migration Execution:** **NOT EXECUTED** (PHPUnit uses SQLite `:memory:`).

---

## 8. Required Fixes (Before Phase 3 / Rule Deployment)

1. **Fix `storage.rules:59, 66, 86` (HIGH-01):** Replace `|| hasRole(['admin'])` with `|| (belongsToPharmacy(pharmacyId) && hasRole(['admin']))`.
2. **Enforce `config('firebase.auth_enabled')` in `AuthController::firebaseLogin()` (HIGH-02):** Return `503` when `FIREBASE_AUTH_ENABLED` is `false`.
3. **Add Tenant Path Guard in `FirestoreService` & `FirebaseStorageService` (HIGH-03):** Reject paths outside the configured `pharmacy_id` scope unless explicitly targeting `global/medicine_master` (read-only).
4. **Cast `firebase_linked_at => 'datetime'` in `User.php` (MED-01).**
5. **Add & Run Firebase Emulator Rules Tests (MED-02)** before deploying `firestore.rules` or `storage.rules` to production.

---

## 9. Phase 3 Readiness Decision

**Decision: APPROVED WITH CONDITIONS**  
Phase 2's offline reliability, identity mapping, and Firestore rules architecture are sound, and all 42 executed unit/feature tests pass. Phase 3 (Synchronization Engine) may proceed **only after** resolving **HIGH-01**, **HIGH-02**, and **HIGH-03** above.

