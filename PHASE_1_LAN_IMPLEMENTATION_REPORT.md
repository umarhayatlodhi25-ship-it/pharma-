# PHASE 1 — CENTRAL LAN SERVER & DATABASE ARCHITECTURE IMPLEMENTATION REPORT

**Date:** 2026-11-29  
**Branch:** `feature/phase-1-lan-foundation` (branched from `security/phase-0-hardening`)  
**Status:** Complete — Ready for Review Before Phase 2 (Firebase Synchronization)

---

## 1. Executive Summary

Phase 1 establishes the Central LAN Server & Database Architecture for **1 Dedicated Windows Server + 2 Windows 10/11 Client PCs** operating 100% offline over a local area network, with MariaDB 10.11+ as the central authoritative database and Laravel 12 as the sole database access layer.

### Key Deliverables Implemented
- **Atomic Invoice & Hold Numbering:** `App\Services\InvoiceNumberService` + `invoice_sequences` table using `DB::transaction()` and `lockForUpdate()` (`INV-YYYYMMDD-0001`, `HOLD-YYYYMMDD-0001`), eliminating `INV-{time()}` and `HOLD-{rand()}` collisions.
- **Duplicate Billing Prevention:** Added `idempotency_key` and `terminal_id` to `sales` and `purchase_invoices` (`terminal_id` to `hold_invoices`) and wired `checkoutIdempotencyKey` in `PosCounter::checkout()`.
- **Discount & Tax Persistence Fix:** Fixed `PosCounter::checkout()` omitting `discount` and `tax` when creating `Sale` records, and removed hardcoded fallback `User::create(['id' => 1])`.
- **LAN Health & Terminal API:** Added `config/lan.php`, `App\Http\Controllers\Api\LanHealthController`, `/api/lan/health`, and `/api/lan/status` with `X-Device-Id` terminal tracking.
- **Secure Electron LAN Client:** Added `desktop/preload.cjs` (`contextIsolation: true`, `nodeIntegration: false`, `sandbox: true`), `desktop/offline.html` (auto-retry & configurable Server IP), and updated `desktop/main.cjs` to support LAN `client` mode + `standalone` fallback.

---

## 2. Server Architecture Diagram

```mermaid
flowchart TB
    subgraph ServerPC["Dedicated Windows Server PC (192.168.1.10)"]
        Nginx["Nginx for Windows / IIS (Port 8000, LAN-Bound)"]
        PHPFPM["PHP 8.2+ FastCGI Pool (php-cgi.exe via WinSW)"]
        Laravel["Laravel 12 + Livewire 4 Application"]
        Queue["Laravel Queue Worker (WinSW Service)"]
        Sched["Laravel Scheduler (Windows Task Scheduler, 1m)"]
        MariaDB[("Central MariaDB 10.11+ (127.0.0.1:3306 Only)")]
        Storage["Local Storage & Automated Backups (D:\\PharmaBackups)"]
    end

    Nginx -->|FastCGI 127.0.0.1:9000| PHPFPM
    PHPFPM --> Laravel
    Laravel <-->|ACID Transactions + lockForUpdate| MariaDB
    Queue --> Laravel
    Sched --> Laravel
    Laravel --> Storage
```

---

## 3. LAN Network Diagram

```mermaid
flowchart LR
    subgraph LAN["Pharmacy Private LAN (192.168.1.0/24)"]
        C1["Client PC 1 (Windows 10/11)\nElectron Thin Client\nX-Device-Id: POS-01"]
        C2["Client PC 2 (Windows 10/11)\nElectron Thin Client\nX-Device-Id: POS-02"]
        Switch["Gigabit LAN Switch / Router\n(No Internet Required)"]
        Server["Dedicated Windows Server\n192.168.1.10:8000\nMariaDB 3306 Firewalled"]
    end

    C1 -->|HTTP :8000| Switch
    C2 -->|HTTP :8000| Switch
    Switch -->|TCP :8000 Only| Server
    C1 -.->|Port 3306 BLOCKED| Server
    C2 -.->|Port 3306 BLOCKED| Server
```

---

## 4. Database Compatibility Report (51 Existing Migrations -> MariaDB 10.11+)

All 51 existing migrations were audited for MariaDB 10.11+ compatibility:
- **PostgreSQL-Specific DDL Guards:** Migrations `2026_10_19_080000`, `2026_10_23_110000`, and `2026_10_27_180224` already guard PostgreSQL-only statements (`DROP CONSTRAINT IF EXISTS`, `ADD COLUMN IF NOT EXISTS`) behind `DB::getDriverName() === 'pgsql'`.
- **`patient_tokens.status` ENUM Mismatch (Fixed in Phase 1):** Migration `2026_09_27_223633` created `status` as `ENUM('waiting','called','completed','cancelled')`, which would reject `'in_consultation'`, `'held'`, and `'skipped'` on MariaDB. Migration `2026_11_29_000002` safely widens `patient_tokens.status` to `VARCHAR(30)` when running on `mysql`/`mariadb`.
- **`hospital_services` Seeder Boolean:** `2026_09_30_100000` uses `DB::raw('true')`, which MariaDB 10.11+ accepts as alias for `1`.
- **SQLite vs MariaDB Concurrency:** MariaDB InnoDB provides true row-level locking (`SELECT ... FOR UPDATE`), eliminating SQLite's database-wide write locks across 3 concurrent terminals.
- **Connection Config:** `config/database.php` already defines the `mariadb` connection (`charset => utf8mb4`, `collation => utf8mb4_unicode_ci`, `strict => true`).

---

## 5. Multi-Client Concurrency Report

| Concurrency Hazard | Previous Behavior | Phase 1 Fix |
| :--- | :--- | :--- |
| **Invoice Number Collision** | `'INV-' . time()` in `PosCounter.php:800` | `InvoiceNumberService::nextNumber('INV')` using `DB::transaction()` + `lockForUpdate()` on `invoice_sequences` (`INV-YYYYMMDD-0001`). |
| **Hold Reference Collision** | `'HOLD-' . rand(1000, 9999)` in `PosCounter.php:96` | `InvoiceNumberService::nextNumber('HOLD')` (`HOLD-YYYYMMDD-0001`). |
| **Duplicate Billing / Double-Click** | No idempotency check | Added `checkoutIdempotencyKey` (UUID) checked against unique `sales.idempotency_key` inside `DB::transaction()`. |
| **Concurrent Stock Overselling** | `lockForUpdate()` present on `Medicine` & `MedicineBatch` | Preserved `lockForUpdate()` + FEFO (`allocateBatchesFefo()`) + verified via two-client concurrent test. |
| **Missing Discount & Tax** | `PosCounter::checkout()` omitted `discount` and `tax` | Explicitly persisted `discount` and `tax` on `Sale::create()`. |
| **Hardcoded Fallback User** | `PosCounter::checkout()` auto-created User ID `1` with `'password'` | Removed; checkout now fails closed if `auth()->id()` is null. |

---

## 6. Required Migration Files (Created in Phase 1)

1. `database/migrations/2026_11_29_000001_create_invoice_sequences_table.php`
   - Creates `invoice_sequences` (`id`, `prefix`, `sequence_date`, `current_number`, unique `(prefix, sequence_date)`).
2. `database/migrations/2026_11_29_000002_add_lan_concurrency_fields_and_indexes.php`
   - Adds nullable `idempotency_key` (unique) and `terminal_id` to `sales` and `purchase_invoices`; adds `terminal_id` to `hold_invoices`; widens `patient_tokens.status` to `VARCHAR(30)` on `mysql`/`mariadb`.
   - **Zero destructive changes:** No tables dropped, no columns removed, no existing data modified.

---

## 7. Electron Client Architecture

- **`desktop/preload.cjs`:** Secure `contextBridge` (`contextIsolation: true`, `nodeIntegration: false`, `sandbox: true`) exposing `window.pharmaDesktop` (`getDeviceInfo`, `getServerConfig`, `setServerConfig`, `checkHealth`, `retryConnection`, `printReceipt`).
- **`desktop/main.cjs`:**
  - Supports **LAN Client Mode** (default: connects to configurable `serverUrl` in `userData/lan-config.json` or `PHARMA_SERVER_URL`, injects `X-Device-Id` header on requests, falls back to `desktop/offline.html` on load failure) and **Standalone Mode** (`PHARMA_DESKTOP_MODE=standalone`).
  - Zero direct MariaDB access from Electron.
- **`desktop/offline.html`:** Auto-polls `/api/lan/health` every 5 seconds and allows updating the Server IP/URL cleanly if the server IP changes.

---

## 8. Windows Server Installation Guide

1. **Install MariaDB 10.11+ (Windows x64 MSI):**
   - Bind MariaDB strictly to `127.0.0.1` (Port `3306`) in `my.ini` (`bind-address=127.0.0.1`).
   - Create database `pharma_db` and least-privilege user `pharma_app`@`localhost`.
2. **Install PHP 8.2+ NTS (Windows x64 Zip):**
   - Enable extensions in `php.ini`: `pdo_mysql`, `mysqli`, `mbstring`, `openssl`, `curl`, `fileinfo`, `gd`, `zip`, `intl`, `bcmath`.
3. **Install Nginx for Windows + WinSW (Windows Service Wrapper):**
   - Run `php-cgi.exe -b 127.0.0.1:9000` as a Windows Service (`PharmaPHP`) with `PHP_FCGI_CHILDREN=4`.
   - Run `nginx.exe` as a Windows Service (`PharmaNginx`) listening on `0.0.0.0:8000` -> `public/index.php`.
   - Run `php artisan queue:work --sleep=3 --tries=3` as a Windows Service (`PharmaQueue`).
4. **Configure Laravel `.env`:**
   - Set `DB_CONNECTION=mariadb`, `DB_HOST=127.0.0.1`, `DB_PORT=3306`, `DB_DATABASE=pharma_db`, `SESSION_DRIVER=database`, `CACHE_STORE=database`, `QUEUE_CONNECTION=database`.
   - Run `php artisan migrate --force` and `npm run build`.
5. **Windows Task Scheduler:**
   - Schedule `php artisan schedule:run` every 1 minute.
   - Schedule `mysqldump --single-transaction` daily backup to `D:\PharmaBackups\`.
6. **Windows Defender Firewall:**
   - Allow inbound TCP port `8000` on **Private** network profile only.
   - Keep TCP port `3306` **blocked** on all external interfaces.

---

## 9. Windows Client Installation Guide (Client PCs 1 & 2)

1. Build the Windows NSIS installer on a dev machine: `npm run desktop:build` (outputs `dist-desktop-offline/Pharma-System-Offline-*-Setup.exe`).
2. Run the installer on Client PC 1 and Client PC 2.
3. On first launch, if the server URL differs from `http://192.168.1.10:8000`, enter the Server PC's LAN URL (e.g. `http://192.168.1.10:8000`) in the connection screen and click **Save & Connect**.
4. Configure the USB thermal printer as the Windows default printer (for `window.print()` / `pharmaDesktop.printReceipt()`) and plug in the USB-HID barcode scanner.

---

## 10. Test Results

Executed after the final Phase 1 edit:
- Command: `php artisan test tests/Feature/Phase1LanFoundationTest.php tests/Feature/Phase0SecurityHardeningTest.php tests/Feature/PosCounterTest.php tests/Feature/PosStockAvailabilityTest.php --compact`
- Result: **31 passed, 0 failed** (185 assertions, 9.88s):
  - `Phase1LanFoundationTest`: **7/7 passed** (atomic invoice sequence, two-client concurrent FEFO sales, idempotency duplicate-billing prevention, discount/tax persistence, transaction rollback, offline local login, `/api/lan/health` & `/api/lan/status`).
  - `Phase0SecurityHardeningTest`: **12/12 passed**.
  - `PosCounterTest`: **1/1 passed**.
  - `PosStockAvailabilityTest`: **11/11 passed**.

---

## 11. Rollback Instructions

1. Switch back to Phase 0: `git checkout security/phase-0-hardening`.
2. If the 2 Phase 1 migrations were executed, roll them back safely without touching existing tables:
   `php artisan migrate:rollback --step=2`
3. Restart `PharmaPHP` and `PharmaNginx` Windows services.

---

## 12. Phase 2 Firebase Integration Readiness Report

- **Local Identity Mapping:** Local `users` records are 100% independent of Firebase during POS/login. In Phase 2, adding a nullable `firebase_uid` + `uuid` column to `users` will map cloud identities to existing local users without altering primary keys or passwords.
- **Outbox Foundation:** `sync_outbox` and `sync_logs` tables already exist, and `sales`/`purchase_invoices`/`hold_invoices` now carry `idempotency_key` and `terminal_id`, providing clean event traceability for Phase 2 asynchronous Firestore synchronization.
- **Ready for Phase 2:** Pending user review and approval of Phase 1.

