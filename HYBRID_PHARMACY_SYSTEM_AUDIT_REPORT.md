# PHARMACY MANAGEMENT SYSTEM — COMPLETE TECHNICAL AUDIT & HYBRID FIREBASE MIGRATION ASSESSMENT

**Audit Date:** 2026-11-28  
**Repository:** `d:\pharma-` (`https://github.com/umarhayatlodhi25-ship-it/pharma-`)  
**Target Architecture:** 1 Dedicated Windows Server + 2 Windows 10/11 Client PCs (LAN-first Offline Operations + Firebase Cloud Sync & Backup)  
**Audit Mode:** Read-Only Inspection (Zero source code, database, or migration modifications performed)

---

## Priority Legend

- **P0 — Critical blocker or immediate security risk:** Must be resolved immediately before any LAN, desktop, or cloud rollout.
- **P1 — Must fix before migration:** Architectural, data-integrity, or offline-compatibility blockers that will break multi-PC or offline operation.
- **P2 — Required for migration:** Core capabilities needed for Hybrid Offline + Firebase synchronization and 100k+ catalogue scale.
- **P3 — Improvements after migration:** Post-migration optimizations, UX enhancements, and observability.

---

## 1. Executive Summary

The audited repository is a **Laravel 12 + Livewire 4** Pharmacy & Hospital OPD Management System with an experimental **Electron 45** desktop wrapper (`desktop/main.cjs`) and partial **Firebase Realtime Database (RTDB)** user-sync hooks. While the core pharmacy inventory engine (batch tracking, FEFO allocation, multi-level packaging hierarchy, and immutable stock ledger) and hospital/OPD billing modules are feature-rich, the system is **not ready for production multi-computer LAN deployment or Firebase cloud synchronization** in its current state.

### Key Audit Conclusions

| Dimension | Current State | Readiness | Key Finding |
| :--- | :--- | :--- | :--- |
| **Security** | **Critical Risk (P0)** | **Not Ready** | Unauthenticated destructive routes (`/admin/setup`, `/run-migrations-live`, `/run-clear-medicines-live`, `/cleanup-dummy`, `/api/setup`), unverified `/login/firebase` (auto-assigns `admin`), self-registration as `admin`, unauthenticated password reset, and completely open `firestore.rules` (`allow read, write: if true`). |
| **Offline Desktop** | **Partial (P1)** | **Not Ready** | `desktop/main.cjs` spawns single-PC `127.0.0.1` PHP built-in server with SQLite (`pharma.sqlite`)—cannot serve 2 LAN clients. Blade layouts load Tailwind CSS, FontAwesome, Google Fonts, UI Avatars, and Firebase JS SDK from internet CDNs. |
| **Database & Concurrency** | **47+ Tables (P1)** | **Needs Work** | Good `DB::transaction` + `lockForUpdate()` in `PosCounter::checkout()`, but `INV-{time()}` invoice numbers will collide under concurrent cashiers; dangerous `cascadeOnDelete()` on `categories`, `suppliers`, and `medicines`; no `uuid` or `branch_id` on financial/inventory tables. |
| **Medicine Catalogue** | **40k–100k+ Target (P2)** | **Needs Work** | `medicine_master` exists, but search uses leading-wildcard `LIKE '%term%'` (full table scans) and `MedicineSearchController` + `PosCounter` load all operational `Medicine` names into PHP memory on every search. |
| **Firebase Integration** | **Legacy RTDB Only (P1)** | **Not Ready** | `FirebaseService.php` uses unauthenticated REST calls to Firebase RTDB storing password hashes; `firestore.rules` is wide open; no Firestore sync engine, no outbox for sales/purchases/stock, and `User` model hooks block offline saves for 4 seconds. |

---

## 2. Repository Overview

The codebase combines **two major domains** in a single Laravel monolith:
1. **Pharmacy POS & Inventory Management:** Medicines, general store items, multi-level packaging (`Box -> Pack -> Strip -> Tablet`), FEFO batch inventory, purchases, sales, returns, hold invoices, supplier/customer ledgers, and expiry alerts.
2. **Hospital / OPD & Doctor Portal:** Patients, OPD token queue & LCD display (`token_counters`, `token_call_logs`), doctors, hospital services, split-revenue billing (`hospital_bills`, `doctor_ledgers`, `doctor_settlements`), and a dedicated Doctor Portal (`prescriptions`, `doctor_registration_requests`).

### Top-Level Directory Structure (Verified)
- `app/` — Controllers (29+ including `Admin/`, `DoctorPortal/`, `Api/`), Livewire components (10), Models (44), Services (13), Console Commands (6), Jobs (1), Middleware (2).
- `database/` — 51 migration files, 8 seeders, `production.sqlite` snapshot.
- `desktop/` — `main.cjs` (Electron 45 main process).
- `docker/` — `nginx.conf`, `supervisord.conf`.
- `docs/` — Architecture/import guides (`MEDICINE_OFFLINE_SYNC.md`, `MEDICINE_IMPORT_GUIDE.md`, etc.).
- `resources/views/` — Blade templates for Admin, POS, OPD, Doctor Portal, Auth, Reports, and `partials/firebase.blade.php`.
- `routes/` — `web.php` (719 lines), `api.php` (37 lines), `console.php`.
- `tests/` — 32 PHPUnit test files (`Feature/` and `Unit/`).

---

## 3. Current Architecture Diagram

```mermaid
flowchart TB
    subgraph Client["Client Browser / Electron Window (127.0.0.1)"]
        UI["Blade + Livewire 4 UI"]
        CDN["Internet CDNs: Tailwind Play, FontAwesome, Google Fonts, Firebase JS v9"]
        UI -.->|Requires Internet| CDN
    end

    subgraph LocalServer["Laravel 12 Monolith (php artisan serve / Vercel / Docker)"]
        WebRoutes["routes/web.php & api.php"]
        Auth["AuthController (Session + Unverified Firebase Login)"]
        POS["PosCounter (Livewire) + StockLedgerService"]
        Cat["MedicineSearchController + MedicineMasterService"]
        TokenSync["TokenSyncService (SyncOutbox -> pgsql_prod)"]
        FBService["FirebaseService (Unauthenticated RTDB REST)"]
    end

    subgraph Data["Databases & External Services"]
        SQLite[("Local SQLite / Desktop pharma.sqlite")]
        Neon[("Neon PostgreSQL (pgsql / pgsql_prod)")]
        RTDB[("Firebase RTDB (users/{md5})")]
        Gemini["Google Gemini API (gemini-3.6-flash)"]
        ExtAPI["External Medicine API (127.0.0.1:8001)"]
    end

    UI -->|HTTP / Livewire AJAX| WebRoutes
    WebRoutes --> Auth
    WebRoutes --> POS
    WebRoutes --> Cat
    POS --> SQLite
    Cat --> SQLite
    Cat -.->|Fallback| ExtAPI
    Cat -.->|Normalization| Gemini
    Auth -->|Sync on Login & Model Events| FBService
    FBService -.->|HTTP PUT/GET/DELETE| RTDB
    TokenSync -.->|Direct SQL| Neon
```

---

## 4. Technology Stack

| Layer | Technology / Package | Version / Evidence | Source File |
| :--- | :--- | :--- | :--- |
| **Language** | PHP | `^8.2` | `composer.json` |
| **Backend Framework** | Laravel Framework | `^12.0` | `composer.json` |
| **Reactive UI** | Livewire | `^4.4` | `composer.json` |
| **PDF Generation** | `barryvdh/laravel-dompdf` | `^3.1` | `composer.json` |
| **Excel / CSV** | `rap2hpoutre/fast-excel` | `*` | `composer.json` |
| **Permissions Package** | `spatie/laravel-permission` | `*` (installed, **unused** by `CheckRole` / `User`) | `composer.json`, `app/Models/User.php` |
| **Desktop Wrapper** | Electron + Electron Builder | `^45.4.1` / `^26.18.0` | `package.json`, `desktop/main.cjs` |
| **Build Tool** | Vite + `laravel-vite-plugin` | `^7.0.7` / `^2.0.0` | `package.json`, `vite.config.js` |
| **CSS Framework** | Tailwind CSS (`@tailwindcss/vite` + CDN) | `^4.0.0` (bundled) + Play CDN in Blade | `package.json`, `resources/views/layouts/app.blade.php` |
| **Testing** | PHPUnit + Playwright (dev) | `^11.5.50` / `^1.65.1` | `composer.json`, `package.json`, `phpunit.xml` |
| **Databases** | SQLite (default), PostgreSQL (`pgsql_prod`), MySQL/MariaDB supported | Configured in `config/database.php` | `config/database.php` |
| **Cloud / AI** | Firebase RTDB (REST), Firebase JS SDK v9, Google Gemini API | `Http::` calls + CDN script | `app/Services/FirebaseService.php`, `app/Services/AiNormalizationService.php` |

---

## 5. Database Inventory

Verified across all **51 migration files** in `database/migrations/` and **44 models** in `app/Models/`.

### 5.1 Core System & Auth Tables

| Table | Purpose | PK | Foreign Keys | Key Columns | Indexes / Uniques | Soft Deletes | Sensitivity | Migration Risks |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| `users` | Staff & Doctor accounts | `id` | None | `name`, `email`, `password`, `role`, `status` | `email` UNIQUE; `status` INDEX | **Yes** (`deleted_at`) | **Critical** (PII, credentials) | No `uuid`; `role` is string instead of FK; `User` model hooks trigger Firebase HTTP calls. |
| `roles` | Custom RBAC roles | `id` | None | `name`, `slug` | `name`, `slug` UNIQUE | No | Medium | `spatie/laravel-permission` is installed in `composer.json` but unused; custom `roles` table used instead. |
| `role_permissions` | Feature permissions per role | `id` | `role_id -> roles.id` (CASCADE) | `role_id`, `feature` | `(role_id, feature)` UNIQUE | No | Medium | Good structure; needs `uuid` if synced to cloud. |
| `sessions` | Laravel DB sessions | `id` (string) | `user_id` (no FK constraint) | `payload`, `last_activity` | `user_id`, `last_activity` INDEX | No | High | **Local-only** (must never sync to Firestore). |
| `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `password_reset_tokens` | Framework infra | `key`/`id` | None | Standard Laravel schema | Standard PKs/indexes | No | Low–High | **Local-only** (never sync to cloud). |
| `account_profiles` | Pharmacy/Hospital branding & LCD/print settings | `id` | None | `account_name`, `logo`, `currency` (`PKR`), `timezone` (`Asia/Karachi`), `queue_scope`, `voice_*` | None | No | Medium | Single-tenant (`AccountProfile::current()`); needs `pharmacy_id` / `branch_id` for multi-branch. |

### 5.2 Medicine Catalogue & Inventory Tables

| Table | Purpose | PK | Foreign Keys | Key Columns | Indexes / Uniques | Soft Deletes | Sensitivity | Migration Risks |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| `categories` | Product categories | `id` | None | `name`, `slug`, `description` | `name`, `slug` UNIQUE | No | Low | **Dangerous `cascadeOnDelete()`** to `medicines`. |
| `units` | Measurement units (`tablet`, `strip`, `pack`, `box`, etc.) | `id` | None | `unit_id`, `name`, `symbol`, `allow_decimal`, `status` | `unit_id` UNIQUE | No | Low | Seeded in migration; safe to preserve. |
| `medicine_master` | Master reference catalogue (DRAP/external) | `id` | None | `medicine_id`, `medicine_name`, `brand_name`, `generic_name`, `composition`, `strength`, `dosage_form`, `manufacturer`, `registration_number`, `pack_size`, `stock_unit`, `source`, `source_reference`, `verification_status` | `medicine_id` UNIQUE; composite & standalone B-tree indexes on names, `manufacturer`, `verification_status`, `source_reference` | No | Low | Missing `manufacturer_id`, `generic_id`, `import_batch_id`, `duplicate_hash`; leading-wildcard `LIKE '%x%'` bypasses B-tree indexes at 100k+ rows. |
| `medicines` | Operational pharmacy products | `id` | `category_id -> categories.id` (CASCADE), `base_unit_id -> units.id` | `product_type`, `name`, `generic_name`, `brand`, `strength`, `dosage_form`, `base_unit`, `unit_price`, `purchase_price`, `manufacturer`, `barcode`, `sku`, `alert_quantity`, `reorder_level`, `has_expiry`, `track_batches` | `barcode` UNIQUE (nullable) | **Yes** (`deleted_at`) | Medium | **No `uuid`**, no `medicine_master_id` FK; `cascadeOnDelete()` from `categories`; `sku` not unique-indexed. |
| `medicine_packaging` | Multi-level packaging hierarchy per medicine | `id` | `medicine_id -> medicines.id` (CASCADE), `unit_id -> units.id` (CASCADE), `parent_packaging_id -> self` (NULL) | `quantity_in_parent`, `conversion_to_base`, `display_name`, `barcode`, `purchase_price`, `sale_price`, `allow_purchase`, `allow_sale` | `barcode` INDEX | No | Medium | Table name is singular `medicine_packaging` (Note: `routes/web.php:237` wrongly queries `medicine_packagings`). |
| `medicine_batches` | Batch/lot stock & expiry tracking | `id` | `medicine_id -> medicines.id` (CASCADE), `supplier_id` (added later) | `batch_number`, `quantity`, `expiry_date`, `purchase_price`, `selling_price`, `status` | None explicit beyond PK/FK | No | High | **No `uuid`**; `cascadeOnDelete()` from `medicines` risks wiping batch history if force-deleted; `quantity` is integer in base migration (later decimal in movements). |
| `inventory` | Denormalized stock summary per medicine | `id` | `medicine_id -> medicines.id` (CASCADE, UNIQUE) | `total_base_quantity`, `reserved_base_quantity`, `available_base_quantity` | `medicine_id` UNIQUE | No | High | Derived from `SUM(medicine_batches.quantity)` in `StockLedgerService::syncInventory()`. |
| `stock_movements` | Immutable stock audit ledger | `id` | `medicine_id` (CASCADE), `batch_id` (NULL), `selected_unit_id` (NULL), `user_id` (NULL) | `type` (`PURCHASE`, `SALE`, `SALE_RETURN`, `PURCHASE_RETURN`, `ADJUSTMENT_*`, `DAMAGE`, `EXPIRED`, `OPENING_STOCK`), `reference_id`, `reference_type`, `quantity`, `conversion_to_base`, `base_quantity`, `previous_stock`, `new_stock` | None explicit | No (Immutable) | **High** | **No `uuid`**, no `branch_id`; `user_id` defaults to `1` in `StockLedgerService` if unauthenticated. |
| `product_audit_logs` | Bulk product deletion/action logs | `id` | `user_id -> users.id` (NULL) | `action`, `description`, `ip_address`, `affected_product_ids` (JSON), `summary` (JSON), `status` | None | No | Medium | `routes/web.php:119` creates `JSONB` on Postgres; standard `json` in migration. |

### 5.3 Procurement, Sales & Financial Tables

| Table | Purpose | PK | Foreign Keys | Key Columns | Indexes / Uniques | Soft Deletes | Sensitivity | Migration Risks |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| `suppliers` | Medicine suppliers / distributors | `id` | None | `name`, `contact_person`, `phone`, `email`, `gst_number`, `opening_balance` | None | No | High | **Dangerous `cascadeOnDelete()`** to `purchases`, `purchase_invoices`, `purchase_returns`. |
| `purchases` | Legacy single-item purchase table | `id` | `supplier_id` (CASCADE), `medicine_id` (CASCADE) | `batch_number`, `quantity`, `purchase_price`, `total_amount`, `purchase_date` | None | No | High | Legacy table alongside `purchase_invoices`; clarify if deprecated before sync. |
| `purchase_invoices` | Multi-item supplier purchase invoices | `id` | `supplier_id -> suppliers.id` (CASCADE) | `invoice_number`, `purchase_date`, `subtotal`, `tax_amount`, `grand_total` | None (`invoice_number` not unique!) | No | **High** | **No `uuid`**, no `invoice_number` unique constraint, `cascadeOnDelete()` from `suppliers`. |
| `purchase_invoice_items` | Line items for purchase invoices | `id` | `purchase_invoice_id` (CASCADE), `medicine_id` (CASCADE) | `batch_number`, `quantity`, `purchase_price`, `selling_price`, `expiry_date`, `tax_percent`, `total` | None | No | High | **No `uuid`**; `cascadeOnDelete()` from `medicines`. |
| `purchase_returns` & `purchase_return_items` | Supplier return headers & items | `id` | `purchase_invoice_id` (CASCADE), `supplier_id` (CASCADE), `medicine_id` (CASCADE), `batch_id` (CASCADE) | `return_number`, `return_date`, `total_amount`, `quantity`, `unit_price`, `subtotal` | `return_number` UNIQUE | No | High | **No `uuid`**; cascading deletes on financial returns. |
| `customers` | Walk-in / credit customers | `id` | None | `name`, `phone`, `email`, `address` | None | No | High (PII) | **No `uuid`**, no unique index on `phone`. |
| `sales` | POS sales invoices | `id` | `user_id -> users.id` | `invoice_number`, `customer_id` (**NO FK**), `subtotal`, `discount`, `tax`, `total_amount`, `paid_amount`, `change_amount`, `payment_method` (enum), `payment_status` (enum) | `invoice_number` UNIQUE | No | **Critical** | **No `uuid`**, missing FK on `customer_id`; `INV-{time()}` collision risk under 2+ POS terminals; `enum` columns hinder SQLite alterations. |
| `sale_items` | POS sale line items | `id` | `sale_id` (CASCADE), `medicine_id -> medicines.id`, `batch_id -> medicine_batches.id` | `quantity`, `base_quantity`, `unit_price`, `subtotal`, packaging fields | None | No | **Critical** | **No `uuid`**. |
| `customer_payments` | Customer credit/partial payments | `id` | `customer_id` (CASCADE), `sale_id` (CASCADE), `user_id` | `amount`, `payment_method` (enum), `payment_date`, `remarks` | None | No | **Critical** | **No `uuid`**. |
| `sales_returns` & `sales_return_items` | Customer return headers & items | `id` | `sale_id` (CASCADE), `customer_id` (NULL), `sale_item_id` (CASCADE), `medicine_id` (CASCADE), `batch_id` (CASCADE) | `return_number`, `return_date`, `total_amount`, `quantity`, `unit_price`, `subtotal` | `return_number` UNIQUE | No | **Critical** | **No `uuid`**. |
| `hold_invoices` | Parked POS carts | `id` | None (no FK on `user_id` or `customer_id`) | `reference_number`, `cart_data` (JSON), `subtotal`, `discount`, `tax`, `total_amount`, `status` | `reference_number` UNIQUE | No | Medium | `HOLD-{rand(1000,9999)}` collision risk across 2+ terminals. |

### 5.4 Hospital / OPD / Doctor Portal & Sync Tables

| Table | Purpose | PK | Foreign Keys | Key Columns | Indexes / Uniques | Soft Deletes | Sensitivity | Migration Risks |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| `patients` | Hospital patients | `id` | None | `patient_number`, `name`, `father_husband_name`, `age`, `gender` (enum), `phone`, `cnic`, `address` | `patient_number` UNIQUE | No | **Critical (PHI/PII)** | **No `uuid`**; CNIC & medical linkage require strict encryption/access control. |
| `doctors` | Hospital doctors | `id` | `user_id -> users.id` (NULL, UNIQUE) | `name`, `specialization`, `consultation_fee`, `doctor_share_percentage`, `hospital_share_percentage`, `room_number`, `is_active` | `user_id` UNIQUE | No | High | **No `uuid`**. |
| `doctor_registration_requests` | Doctor self-registration approvals | `id` | `doctor_id` (NULL), `user_id` (NULL), `reviewed_by` (NULL) | `name`, `email`, `phone`, `license_number`, `status` | Indexes on `status`, `doctor_id`, `user_id`, `email`, `phone` | No | High (PII) | **No `uuid`**. |
| `patient_tokens` | OPD queue tokens & clinical vitals | `id` | `patient_id` (CASCADE) | `uuid`, `token_number`, `token_date`, `status` (CHECK constraint), `doctor_id`, `hospital_service_id`, `hospital_bill_id`, `symptoms`, `diagnosis`, `blood_pressure`, etc. | `(token_date, token_number)` UNIQUE; `(token_date, status)`, `(patient_id, token_date)` INDEX | No | **Critical (PHI)** | Has `uuid`! However, `2026_10_19_080000` & `2026_10_23_110000` run PostgreSQL-style `ALTER TABLE ... DROP CONSTRAINT IF EXISTS` which fails on MySQL/SQLite if not guarded. |
| `token_counters` | Daily OPD token sequence | `id` | None | `queue_key`, `token_date`, `current_number` | `queue_key`, `token_date` INDEX | No | Low | Needs transactional `lockForUpdate()` for multi-PC LAN. |
| `token_call_logs` | OPD token state transitions | `id` | `patient_token_id` (no FK constraint, indexed) | `action`, `from_status`, `to_status`, `doctor_id`, `user_id`, `called_at` | `patient_token_id` INDEX | No | Medium | Missing `uuid` (see `TokenSyncService` duplicate check workaround). |
| `hospital_services` | Configurable OPD/hospital services | `id` | None | `name`, `code`, `service_type`, `default_fee`, `doctor_share_percentage`, `hospital_share_percentage`, `is_active` | `service_type`, `is_active` INDEX | No | Medium | Migration uses `DB::raw('true')` in seeder block. |
| `hospital_bills`, `hospital_bill_items`, `hospital_bill_payments`, `hospital_bill_payment_allocations` | Hospital billing, installments & allocations | `id` | `patient_id` (CASCADE), `doctor_id` (NULL), `hospital_service_id` (NULL), `patient_token_id` (NULL), `hospital_bill_id` (CASCADE) | `bill_number`, `payment_number`, `total_amount`, `discount_amount`, `net_amount`, `paid_amount`, `due_amount`, `doctor_share`, `hospital_share`, `payment_status` | `bill_number`, `payment_number` UNIQUE; date/status/FK indexes | No | **Critical** | **No `uuid`** on billing/payment tables. |
| `doctor_settlements`, `doctor_ledgers`, `hospital_account_ledgers` | Double-entry financial ledgers & payouts | `id` | `doctor_id` (CASCADE), `patient_id` (CASCADE), `hospital_bill_id` (NULL), `hospital_bill_payment_id` (NULL), `doctor_settlement_id` (NULL) | `settlement_number`, `transaction_number`, `transaction_type`, `amount`, `balance_after`, `outstanding_balance` | `settlement_number`, `transaction_number` UNIQUE; date/type/FK indexes | No | **Critical** | **No `uuid`**. |
| `prescriptions` & `prescription_items` | Doctor prescriptions | `id` | `patient_id` (CASCADE), `doctor_id` (CASCADE), `patient_token_id` (NULL), `medicine_id` (NULL) | `prescription_number`, `diagnosis`, `status`, `is_finalized`, `dosage`, `frequency`, `duration`, `quantity` | `prescription_number` UNIQUE; FK/status/date indexes | No | **Critical (PHI)** | **No `uuid`**. |
| `sync_outbox` & `sync_logs` | Existing outbox for OPD tokens -> Neon | `id` | `sync_outbox_id` (indexed, no FK) | `uuid` (UNIQUE), `event_type`, `aggregate_type`, `aggregate_id`, `payload`, `status`, `attempts`, `last_error`, `synced_at` | `uuid` UNIQUE; `status` INDEX | No | Medium | Good foundation! Currently only used by `TokenSyncService` for `pgsql_prod`, not pharmacy sales/inventory or Firestore. |

> **Missing Tables Note:** There is currently **no `expenses` table** and **no `manufacturers` or `generics` normalized tables** in the schema.

---

## 6. Database Relationship Diagram

```mermaid
erDiagram
    categories ||--o{ medicines : "hasMany (CASCADE)"
    units ||--o{ medicines : "baseUnit"
    medicines ||--o{ medicine_packaging : "hasMany (CASCADE)"
    units ||--o{ medicine_packaging : "unit"
    medicines ||--o{ medicine_batches : "hasMany (CASCADE)"
    medicines ||--|| inventory : "hasOne (CASCADE)"
    medicines ||--o{ stock_movements : "hasMany (CASCADE)"
    medicine_batches ||--o{ stock_movements : "batch (SET NULL)"
    suppliers ||--o{ purchase_invoices : "hasMany (CASCADE)"
    purchase_invoices ||--o{ purchase_invoice_items : "hasMany (CASCADE)"
    medicines ||--o{ purchase_invoice_items : "hasMany (CASCADE)"
    users ||--o{ sales : "cashier"
    customers ||--o{ sales : "optional (NO FK)"
    sales ||--o{ sale_items : "hasMany (CASCADE)"
    medicines ||--o{ sale_items : "medicine"
    medicine_batches ||--o{ sale_items : "batch"
    sales ||--o{ customer_payments : "hasMany (CASCADE)"
    sales ||--o{ sales_returns : "hasMany (CASCADE)"
    patients ||--o{ patient_tokens : "hasMany (CASCADE)"
    doctors ||--o{ patient_tokens : "doctor"
    users ||--o| doctors : "user_id"
    patients ||--o{ hospital_bills : "hasMany (CASCADE)"
    hospital_bills ||--o{ hospital_bill_items : "hasMany (CASCADE)"
    hospital_bills ||--o{ hospital_bill_payments : "hasMany (CASCADE)"
    doctors ||--o{ doctor_ledgers : "hasMany (CASCADE)"
    patients ||--o{ prescriptions : "hasMany (CASCADE)"
    sync_outbox ||--o{ sync_logs : "hasMany"
```

---

## 7. Medicine Catalogue Audit

### Current Infrastructure
- **Master Table:** `medicine_master` (`database/migrations/2026_11_01_000001_create_medicine_master_table.php`, `app/Models/MedicineMaster.php`).
- **Operational Table:** `medicines` (`app/Models/Medicine.php`) with `medicine_packaging` (`app/Models/MedicinePackaging.php`) and `medicine_batches` (`app/Models/MedicineBatch.php`).
- **Services:** `MedicineMasterService.php`, `MedicineImportService.php` (1,451 lines using `FastExcel`), `ExternalMedicineApiService.php`, `AiNormalizationService.php`.
- **Search & Promotion:** `App\Http\Controllers\Api\MedicineSearchController` (`/api/medicines/search`, `/api/medicines/master`, `/api/medicines/promote`).

### Findings & Bottlenecks for 100,000+ Pakistani Pharmaceutical Products
1. **P1 — Full Table Scans on Search:** `MedicineSearchController::search()` (`app/Http/Controllers/Api/MedicineSearchController.php:116-133`), `MedicineMasterService::search()` (`app/Services/MedicineMasterService.php:193-207`), and `PosCounter::render()` (`app/Livewire/Pos/PosCounter.php:224-243`) use leading-wildcard `LIKE '%term%'` / `LOWER(col) LIKE '%term%'` across 4–8 columns. Standard B-tree indexes (`2026_11_09_000001`) **cannot** accelerate `%term%` queries; at 100,000+ rows, every keystroke in POS search will trigger a full table scan.
2. **P1 — Unbounded In-Memory Deduplication:** `MedicineSearchController::search()` (`:44-55`) and `PosCounter::render()` (`:208-219`) execute `Medicine::query()->get(['name', 'brand'])` on **every search request** to filter out already-promoted master items. Additionally, `MedicineSearchController.php:188` references an undefined variable `$promotedNames[$nameKey]` in Tier 3 external search.
3. **P2 — Missing Normalized Reference Tables & Import Tracking:** `medicine_master` stores `manufacturer` and `generic_name` as raw strings without `manufacturer_id` or `generic_id` FKs. `MedicineMasterService::buildDuplicateHash()` exists in PHP (`:57-71`) but is **never persisted** as an indexed/unique column in `medicine_master`. There is no `import_batches` or `import_errors` table for tracking CSV/Excel catalogue imports.
4. **P2 — Catalogue-Only Import Safety:** `MedicineImportService` is designed for operational inventory imports (with prices, stock, batch, expiry). Catalogue-only imports (DRAP / Pakistani pharma datasets) must go strictly into `medicine_master` (and normalized `manufacturers`/`generics`) and **never** write to `medicines`, `medicine_batches`, or `inventory`, ensuring stock = 0, purchase_price = 0, sale_price = 0, batch = empty, expiry = empty until promoted or purchased.

### Recommended Scalable Master-Data Architecture
- Add normalized `manufacturers` (`id`, `uuid`, `name`, `normalized_name`, `drap_license`, `country`) and `generics` (`id`, `uuid`, `name`, `normalized_name`).
- Add `duplicate_hash` (CHAR(32), UNIQUE), `manufacturer_id`, `generic_id`, `drap_reg_no`, `import_batch_id`, and `is_active` to `medicine_master`.
- Add `medicine_master_id` (nullable FK) to `medicines` so promotion is tracked by ID rather than loading all names into PHP memory.
- Enable **MySQL/MariaDB `FULLTEXT` index** on `(medicine_name, brand_name, generic_name, composition, manufacturer)` (or SQLite FTS5 if ever local-only) and prefix/exact indexes for instant `<15ms` search across 100k+ records.
- Create `catalogue_import_batches` and `catalogue_import_errors` tables for chunked background imports with row-level error reporting.

---

## 8. Authentication and Authorization Audit

- **Guards & Session:** Standard Laravel `web` session guard (`config/auth.php`, `SESSION_DRIVER=database` by default).
- **Middleware:** `CheckRole` (`app/Http/Middleware/CheckRole.php`) and `EnsureDoctorPortalAccess` (`app/Http/Middleware/EnsureDoctorPortalAccess.php`), registered in `bootstrap/app.php`.
- **RBAC Discrepancy:** `spatie/laravel-permission` is in `composer.json`, but **unused**. Authorization relies on `users.role` string (`admin`, `pharmacist`, `cashier`, `hospital`, `assistant_admin`, `doctor`) and custom `roles` + `role_permissions` tables checked via `User::hasPermission()` (`app/Models/User.php:186-202`).
- **Doctor Portal Isolation:** `EnsureDoctorPortalAccess` (`app/Http/Middleware/EnsureDoctorPortalAccess.php`) properly enforces `pending_approval`, `rejected`, `suspended` statuses and links `User` to `Doctor`.

---

## 9. Security Findings

| ID | Severity | File Path & Line | Description | Impact | Recommended Remediation |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **SEC-01** | **P0 Critical** | `routes/web.php:46-378`, `685-719`; `routes/api.php:15-37` | **Unauthenticated Destructive & Migration Routes:** `/admin/setup` (runs `migrate:fresh --force` + `db:seed`), `/run-migrations-live`, `/run-clear-medicines-live` (with `?force` deletes all batches, inventory, medicines), `/create-roles-tables`, `/cleanup-dummy` (deletes users from DB & Firebase, wipes patients/doctors/tokens), `/seed-medicines`, `/seed-master-medicines`, `/api/setup`, `/test-gemini` (leaks API key prefix). | Any unauthenticated user on LAN/internet can **wipe the entire database**, reset admin credentials, or dump user lists. | **Delete** all temporary setup/migration/cleanup routes immediately, or lock behind CLI-only Artisan commands. |
| **SEC-02** | **P0 Critical** | `app/Http/Controllers/AuthController.php:129-164` | **Unverified Firebase Login & Auto-Admin Escalation:** `firebaseLogin()` accepts raw `email`, `name`, `uid` from JSON without verifying a Firebase ID Token. If the email does not exist, it creates a new user with `'role' => 'admin'` (`:151`). | Complete authentication bypass; any attacker can log in as any existing user or mint a new Super Admin account. | Verify Firebase ID tokens server-side using Google's public keys / Firebase Admin SDK, **never** auto-assign `admin`, and remove from offline LAN mode. |
| **SEC-03** | **P0 Critical** | `app/Http/Controllers/AuthController.php:107-126` | **Self-Registration as Admin:** `register()` validates `'role' => 'required|in:admin,cashier'` and is publicly accessible. | Any unauthenticated user can register themselves as `admin`. | Disable public `/register` in production/LAN; restrict user creation to authenticated Admins via `UserManagementController`. |
| **SEC-04** | **P0 Critical** | `app/Http/Controllers/AuthController.php:183-232` | **Unauthenticated Password Reset:** `processForgotPassword()` redirects directly to `/reset-password/{email}` and `processResetPassword()` updates any user's password with **zero** token, OTP, or email verification. | Account takeover of any Admin, Pharmacist, or Doctor account by knowing their email address. | Remove unverified reset flow; require Admin-initiated password reset for offline LAN users, or signed/expiring tokens when online. |
| **SEC-05** | **P0 Critical** | `firestore.rules:1-52` | **Completely Open Firestore Rules:** Every collection (`medicines`, `batches`, `hold_invoices`, `sales`, `customers`, `users`, `{document=**}`) has `allow read, write: if true;`. | Total public read/write/delete exposure of all pharmacy sales, customer PII, and user records in Firestore. | Replace with strict tenant-scoped (`pharmacy_id` / `branch_id`) rules requiring `request.auth != null` and custom claims / role checks. |
| **SEC-06** | **P0 Critical** | `app/Services/FirebaseService.php:16, 30-44, 69-83, 148, 175` | **Unauthenticated RTDB & Password Hash Exposure:** Reads/writes `users/{md5(email)}.json` over unauthenticated HTTP REST, syncing bcrypt `password` hashes to RTDB; falls back to hardcoded password `'admin123'`. | Password hashes exposed if RTDB rules are open; hardcoded default admin credentials. | Decommission RTDB user-hash sync; use local bcrypt/Argon2id auth offline + Firebase Auth ID tokens for cloud sync only. |
| **SEC-07** | **P1 High** | `routes/web.php:381-391`; `app/Http/Controllers/Admin/MigrationController.php:14-31` | **Migration Routes Outside `auth` Middleware:** `/admin/migration/*` relies solely on `env('MIGRATION_TEST_TOKEN')` and `throttle:10,1`. If `MIGRATION_TEST_TOKEN` is unset/empty, `checkToken()` behavior is fragile and lacks user auth. | Unauthorized access to DB migration triggers. | Wrap inside `['auth', 'role:admin']` or remove web migration UI in favor of CLI. |
| **SEC-08** | **P1 High** | `bootstrap/app.php:20-29` | **Broad CSRF Exemptions:** `login`, `register`, `quick-admin-login`, `login/firebase`, `logout`, `api/*`, `livewire/*`, `livewire-*/*` are excluded from CSRF validation. | Enables CSRF attacks on login/logout and API endpoints. | Keep CSRF enabled on `login`, `logout`, `register`, and session-authenticated `/api/*` routes (`EnsureFrontendRequestsAreStateful` / standard web CSRF). |
| **SEC-09** | **P1 High** | `config/services.php:45-54`; `resources/views/partials/firebase.blade.php:4-12` | **Hardcoded Firebase Config & Secrets Hygiene:** `config/services.php` embeds default Firebase project/API key values directly in tracked source code. | Credential/project-config exposure in version control. | Move all keys to `.env` (`.env.example` with empty placeholders); never commit live keys. |
| **SEC-10** | **P1 High** | `app/Http/Controllers/SettingsController.php:121` | **SVG Upload Allowed on Public Disk:** `'logo' => 'nullable|image|mimes:jpeg,png,jpg,webp,svg|max:2048'` stored on `public` disk. | Malicious SVG containing `<script>` tags can execute Stored XSS on the same origin. | Restrict logo uploads to `jpeg,png,jpg,webp` (remove `svg`) or sanitize SVGs. |
| **SEC-11** | **P2 Medium** | `app/Livewire/Pos/PosCounter.php:781-788`; `app/Services/StockLedgerService.php:77` | **Hardcoded Fallback User ID `1` & Auto-Creation:** `PosCounter::checkout()` auto-creates User ID 1 with password `'password'` if missing; `StockLedgerService` falls back to `user_id = 1`. | Weak default credentials and inaccurate audit trail if session expires. | Fail closed (`throw AuthenticationException`) if `auth()->id()` is null during POS checkout or stock mutation. |

---

## 10. API Inventory

### `routes/api.php`
| Method | URI | Middleware | Controller / Handler | Purpose | Risk |
| :--- | :--- | :--- | :--- | :--- | :--- |
| `GET` | `/api/medicines/search` | `web`, `auth` | `MedicineSearchController@search` | 3-tier search (inventory, master, external) | P1: Full table scan + in-memory load |
| `GET` | `/api/medicines/master` | `web`, `auth` | `MedicineSearchController@masterSearch` | Paginated master catalogue search | P1: Full table scan |
| `GET` | `/api/medicines/stats` | `web`, `auth` | `MedicineSearchController@stats` | Catalogue counts | Low |
| `POST` | `/api/medicines/promote` | `web`, `auth`, `role:admin,pharmacist,cashier` | `MedicineSearchController@promote` | Promote master/external item to `medicines` | Low |
| `GET` | `/api/setup` | **None** | Closure | Runs `migrate --force` & `db:seed` | **P0 Critical** |

### Public APIs in `routes/web.php`
- `GET /token-display/live` & `GET /api/token-display/live` — Public LAN polling for LCD waiting-room display (acceptable for LAN, should be IP/LAN-restricted or read-only token-scoped).
- `POST /login/firebase` — Unverified Firebase login (**P0 Critical**).
- `GET /admin/setup`, `/run-migrations-live`, `/run-clear-medicines-live`, `/create-roles-tables`, `/cleanup-dummy`, `/test-gemini`, `/seed-medicines`, `/seed-master-medicines` — Unauthenticated (**P0 Critical**).

---

## 11. Existing Firebase Integration

1. **Realtime Database User Sync (`app/Services/FirebaseService.php`):** Uses `Http::timeout(4)` to `PUT`/`GET`/`DELETE` user records (including bcrypt password hashes) at `/users/{md5(email)}.json`. Triggered synchronously on `AuthController::showLogin()`, `AuthController::login()`, `AuthController::processForgotPassword()`, `AuthController::processResetPassword()`, and `User` model `saved`/`deleted`/`restored` events (`app/Models/User.php:17-55`).
2. **Client-Side Auth & Role Listener (`resources/views/partials/firebase.blade.php`):** Loads Firebase SDK v9 compat from `gstatic.com` on `auth/login.blade.php` for Google Sign-In, and attaches `db.ref('users/' + userEmailHash + '/role').on('value', ...)` on every authenticated page via `layouts/app.blade.php:304` and `layouts/admin.blade.php:296`.
3. **Firestore Config (`firebase.json`, `firestore.rules`, `firestore.indexes.json`):** Present in repo, but **no PHP or JS code currently reads/writes Firestore**, and `firestore.rules` is completely open (`allow read, write: if true`).

---

## 12. External Dependencies (Internet-Dependent)

| Dependency | Location | Impact When Offline |
| :--- | :--- | :--- |
| **Tailwind CSS Play CDN** (`cdn.tailwindcss.com`) | `layouts/app.blade.php:7`, `layouts/admin.blade.php:7`, `auth/*.blade.php`, `token-display.blade.php`, `receipt.blade.php`, `doctor-portal/*.blade.php` | **Severe:** Complete loss of UI styling when offline. |
| **FontAwesome CDN** (`cdnjs.cloudflare.com`) | `layouts/app.blade.php:8`, `layouts/admin.blade.php:8`, `token-display.blade.php:16` | **Medium:** All sidebar/button icons disappear. |
| **Google Fonts / Bunny Fonts** | `auth/login.blade.php:8-10`, `token-display.blade.php:18-20`, `welcome.blade.php:10-11` | **Low:** Falls back to system fonts. |
| **UI Avatars API** (`ui-avatars.com`) | `layouts/app.blade.php:284` | **Low:** Broken avatar image in topbar. |
| **Firebase JS SDK & RTDB** (`gstatic.com`, `firebaseio.com`) | `auth/login.blade.php:13-15`, `partials/firebase.blade.php`, `FirebaseService.php` | **High:** Login/user-save stalls 4s per request; Google Sign-In fails. |
| **Google Gemini API** (`generativelanguage.googleapis.com`) | `app/Services/AiNormalizationService.php:41` | **Low:** AI search normalization fails (5s timeout) if called. |
| **External Medicine API** (`MEDICINE_API_BASE_URL`) | `app/Services/ExternalMedicineApiService.php:30` | **Low:** Tier-3 search fallback fails if `include_external=true`. |
| **Neon PostgreSQL** (`pgsql_prod`) | `app/Services/TokenSyncService.php:15` | **Low:** Gracefully skips when `isCloudReachable()` is false. |

---

## 13. Offline Compatibility Assessment

### What Can Be Preserved
- **Core Laravel 12 + Livewire 4 Backend:** All POS, Purchase, Return, Batch, Packaging, Stock Ledger, Reporting, and Hospital/OPD controllers and Livewire components work 100% locally.
- **Database Transactions & FEFO:** `PosCounter::checkout()` uses `DB::transaction()` + `lockForUpdate()`, which is ideal for a shared local MySQL/MariaDB server.
- **Outbox Pattern Foundation:** `sync_outbox` and `sync_logs` tables already exist (`2026_11_18_000001`).

### What Must Change
1. **Asset Bundling (P1):** Replace all `cdn.tailwindcss.com`, `cdnjs.cloudflare.com`, Google Fonts, and `ui-avatars.com` references with local Vite-bundled CSS/JS (`@vite(['resources/css/app.css', 'resources/js/app.js'])`) and locally installed `@fortawesome/fontawesome-free`.
2. **Decouple Firebase from Request Lifecycle (P1):** Remove synchronous `FirebaseService` calls from `AuthController` and `User` model observers. All auth and CRUD must commit locally in `<50ms` with zero internet dependency.
3. **Database Engine for 3 PCs (P1):** `desktop/main.cjs` currently uses SQLite (`pharma.sqlite`) on `127.0.0.1`. For **1 Server + 2 LAN Clients**, the dedicated server must run **MySQL 8.0 or MariaDB 10.11+** (not SQLite, which lacks multi-writer network concurrency and row-level locking).
4. **Collision-Free Invoice & Reference Numbers (P1):** Replace `'INV-' . time()` (`PosCounter.php:800`) and `'HOLD-' . rand(1000,9999)` (`PosCounter.php:96`) with terminal-prefixed atomic sequences or UUID/ULID-backed invoice numbers (e.g., `INV-YYYYMMDD-{TERMINAL}-{SEQ}`).
5. **Printing & Barcode Scanning:** Browser `window.print()` thermal receipt views (`admin/sales/receipt.blade.php`) and USB-HID keyboard-wedge barcode scanners work offline in Electron; Electron `webContents.print({ silent: true })` can optionally enable silent thermal printing.

---

## 14. Desktop Conversion Assessment (Electron)

### Current `desktop/main.cjs` Evaluation
- **Strengths:** `contextIsolation: true`, `nodeIntegration: false` (`desktop/main.cjs:139`) — good baseline security. Bundles PHP runtime (`runtime/php/php.exe`) and Laravel source, auto-generates `APP_KEY`, and provides a File -> Backup Database menu.
- **Critical Gaps for 1 Server + 2 Clients:**
  1. **Single-PC Loopback Only:** Spawns `php artisan serve --host=127.0.0.1` (`:121`). LAN clients cannot connect.
  2. **Built-in PHP Server Concurrency:** `php artisan serve` is single-threaded/poor for concurrent Livewire requests from 3 computers. The Windows Server must run **Nginx + PHP-CGI (or Apache/IIS/FrankenPHP)** + **MySQL/MariaDB** as Windows Services.
  3. **No Preload Script:** `preload.js` is missing for safe IPC (silent printing, local server health check, sync status indicator, Windows firewall/LAN discovery).
  4. **Data Directory Copying:** On version bump, `main.cjs:25-29` deletes and re-copies `app-source` into `userData`. Any `storage/` uploads (logos, backups) must live outside `app-source` in a persistent `data/` folder.

### Recommended Electron Architecture (1 Server + 2 Clients)
- **Dedicated Windows Server PC:**
  - Runs **MariaDB/MySQL** (bound to `127.0.0.1` or LAN-restricted with TLS/credentials), **Nginx + PHP-FPM/CGI** on LAN IP (e.g., `http://192.168.1.10:8080` or `https://pharma.local`), **Laravel Queue Worker** (`php artisan queue:work`), **Laravel Scheduler** (Task Scheduler every 1 minute), and **Sync Daemon**.
  - Runs Electron in **Server/Admin Mode** (or thin client pointing to `http://127.0.0.1:8080`) with a system-tray/health monitor for MariaDB, Nginx, and Firebase Sync.
- **2 Windows 10/11 Client PCs:**
  - Run **thin Electron Client** (`contextIsolation: true`, `nodeIntegration: false`, `preload.cjs`) pointing to the Server PC's LAN URL (`http://<SERVER_LAN_IP>:8080`), with local printer access via `preload.cjs` IPC and automatic LAN reconnect screen if the server restarts.
- **Windows Packaging & Networking:**
  - NSIS installer (`electron-builder`) with separate **Server Installer** (bundles MariaDB/Nginx/PHP + Windows Service registration via NSSM/WinSW) and **Client Installer** (lightweight Electron shell + server IP config).
  - Windows Defender Firewall rule: Allow inbound TCP `8080` (HTTP) strictly on **Private/Domain** network profile; keep MySQL `3306` closed to external LAN if clients connect via HTTP/Livewire to Laravel on the server.

---

## 15. Proposed Hybrid Architecture

```mermaid
flowchart TB
    subgraph LAN["Pharmacy Local Area Network (100% Offline Capable)"]
        C1["Client PC 1 (Electron Thin Client)"]
        C2["Client PC 2 (Electron Thin Client)"]
        
        subgraph ServerPC["Dedicated Windows Server PC"]
            Nginx["Nginx / PHP-FPM (Port 8080)"]
            Laravel["Laravel 12 App + Livewire 4"]
            DB[("Local MariaDB / MySQL (Authoritative)")]
            Outbox[("sync_outbox + sync_logs")]
            Worker["Queue Worker + Sync Service"]
            Backup["Automated Local Backup (mysqldump + zip)"]
        end
    end

    subgraph Cloud["Google Firebase Cloud (Async Sync When Online)"]
        FBAuth["Firebase Auth (Device/Admin Tokens)"]
        Firestore[("Cloud Firestore (Encrypted/Scoped)")]
        FBStorage["Firebase Cloud Storage (DB Backups & Logos)"]
        Functions["Cloud Functions (Idempotent Ingestion & Aggregations)"]
    end

    C1 -->|LAN HTTP| Nginx
    C2 -->|LAN HTTP| Nginx
    Nginx --> Laravel
    Laravel <-->|ACID Transactions + Row Locks| DB
    Laravel -->|Atomic Write in Same DB Tx| Outbox
    Worker -->|Poll Pending Events| Outbox
    Worker -->|HTTPS + Exponential Backoff| Functions
    Worker -->|Upload Daily Snapshot| FBStorage
    Functions -->|Idempotent Write| Firestore
    DB --> Backup
```

---

## 16. Local Server Architecture

1. **Web & App Tier:** Nginx + PHP 8.2+ (FastCGI pool of 4–8 workers) serving Laravel 12 + Vite-bundled static assets.
2. **Database Tier:** MariaDB 10.11+ / MySQL 8.0+ with InnoDB (`innodb_flush_log_at_trx_commit = 1` for crash safety) and row-level locking.
3. **Storage:** `storage/app/public` (logos) and `storage/backups` persisted outside Electron's versioned `app-source`.
4. **Local Auth:** Standard bcrypt/Argon2id authentication against local `users` table; zero internet dependency.
5. **Sync Outbox & Worker:** Every committed financial/inventory/clinical transaction writes an immutable event to `sync_outbox` **inside the same `DB::transaction()`** as the business record. A background worker (`php artisan sync:firebase`) drains `sync_outbox` when internet is available.

---

## 17. Firebase Architecture

| Service | Role in Hybrid Architecture | Offline Dependency? |
| :--- | :--- | :--- |
| **Firebase Authentication** | Authenticates the Pharmacy Server Sync Agent & Admin Cloud Dashboard (using Service Account / Custom Claims: `pharmacy_id`, `branch_id`, `role`). | **No** (Local POS uses local Laravel auth). |
| **Cloud Firestore** | Stores synced operational records, master catalogue updates, and audit logs for cloud backup, owner remote dashboard, and multi-branch visibility. | **No** (Never queried during local POS/billing). |
| **Firebase Cloud Storage** | Stores encrypted daily/hourly `mysqldump` archives and uploaded logos/documents. | **No**. |
| **Cloud Functions (2nd Gen)** | Optional/recommended for validating incoming sync batches, enforcing idempotency (`event_id`), and computing cloud-side summaries. | **No**. |
| **Firebase Security Rules** | Strict tenant isolation: `request.auth != null && request.auth.token.pharmacy_id == pharmacyId`. Deny all unauthenticated access. | N/A (Cloud-side). |
| **GCP IAM & Billing Controls** | Dedicated least-privilege Service Account for the Windows Server; GCP Budget Alerts + Firestore daily read/write quotas to prevent runaway billing. | N/A. |

---

## 18. Synchronization Architecture

### Core Principles
- **Local-First Authority:** Local MariaDB is the sole source of truth for POS, stock, and billing.
- **No Last-Write-Wins (LWW) for Financial or Inventory Data:** Sales, purchases, returns, payments, and stock movements are **append-only immutable events** keyed by `event_uuid`.
- **Transactional Outbox:** Events are inserted into `sync_outbox` inside the same `DB::transaction()` as `Sale`, `PurchaseInvoice`, `StockMovement`, etc.

### Sync Sequence Diagram

```mermaid
sequenceDiagram
    participant Cashier as Client PC (POS)
    participant Laravel as Server Laravel + MariaDB
    participant Outbox as sync_outbox Table
    participant Worker as Sync Worker
    participant Cloud as Firebase (Firestore / Functions)

    Cashier->>Laravel: Checkout Sale (Cart)
    activate Laravel
    Laravel->>Laravel: BEGIN TRANSACTION + lockForUpdate()
    Laravel->>Laravel: Deduct MedicineBatch + Insert Sale, SaleItems, StockMovements
    Laravel->>Outbox: Insert Event (event_uuid, aggregate_uuid, payload, status='pending')
    Laravel->>Laravel: COMMIT TRANSACTION
    Laravel-->>Cashier: Receipt Printed (Instant, Offline-Safe)
    deactivate Laravel

    loop Every 30s (When Online)
        Worker->>Outbox: Fetch pending events (batch=50)
        Worker->>Cloud: POST /ingestSyncBatch (event_uuid, idempotency_key)
        alt Internet Offline / Timeout
            Cloud--xWorker: Network Error
            Worker->>Outbox: Increment attempts, set next_retry_at (Exponential Backoff)
        else Success / Already Processed (Idempotent)
            Cloud-->>Worker: 200 OK { ack: [event_uuid] }
            Worker->>Outbox: Mark status='synced', synced_at=NOW()
        end
    end
```

### Conflict, Retry & Versioning Rules
- **Idempotency:** Firestore documents use deterministic `uuid` as Document ID; `sync_events/{event_uuid}` records processed events so retries never double-deduct stock or duplicate sales.
- **Exponential Backoff:** `next_retry_at = now() + min(3600, 15 * 2^attempts)` seconds; after `attempts >= 10`, mark `dead_letter` and alert Admin in UI.
- **Cloud-to-Local Sync:** Only **reference/master data** (`medicine_master`, `manufacturers`, `generics`, remote price/config updates) pulls down via checkpoint (`last_pulled_at` / `schema_version`), never overwriting local active stock quantities.
- **Soft Deletes:** Propagated via `deleted_at` timestamp + `version` integer increment.

---

## 19. Firestore Data Model

All operational collections are scoped under `pharmacies/{pharmacy_id}/branches/{branch_id}/...` (using UUIDs as document IDs), while global reference data sits at `global/medicine_master/{medicine_uuid}`.

| Collection Path | Document ID | Sync Direction | Key Fields |
| :--- | :--- | :--- | :--- |
| `global/medicine_master/{uuid}` | `uuid` | Cloud -> Local | `medicine_id`, `medicine_name`, `brand_name`, `generic_name`, `strength`, `dosage_form`, `manufacturer_id`, `drap_reg_no`, `verification_status`, `version`, `updated_at` |
| `pharmacies/{pid}` | `pharmacy_id` | Bidirectional | `account_name`, `currency`, `timezone`, `schema_version`, `updated_at` |
| `pharmacies/{pid}/branches/{bid}` | `branch_id` | Bidirectional | `name`, `address`, `is_active`, `server_machine_id` |
| `pharmacies/{pid}/users/{uuid}` | `user_uuid` | Local -> Cloud | `name`, `email`, `role`, `status`, `deleted_at`, `version` (**NO password hashes**) |
| `pharmacies/{pid}/branches/{bid}/medicines/{uuid}` | `medicine_uuid` | Local -> Cloud | `medicine_master_uuid`, `name`, `generic_name`, `barcode`, `unit_price`, `purchase_price`, `deleted_at`, `version` |
| `pharmacies/{pid}/branches/{bid}/batches/{uuid}` | `batch_uuid` | Local -> Cloud | `medicine_uuid`, `batch_number`, `quantity`, `expiry_date`, `status`, `version` |
| `pharmacies/{pid}/branches/{bid}/stock_movements/{uuid}` | `movement_uuid` | Local -> Cloud (Append-Only) | `medicine_uuid`, `batch_uuid`, `type`, `base_quantity`, `previous_stock`, `new_stock`, `reference_uuid`, `created_at` |
| `pharmacies/{pid}/branches/{bid}/sales/{uuid}` | `sale_uuid` | Local -> Cloud (Append-Only) | `invoice_number`, `customer_uuid`, `subtotal`, `discount`, `tax`, `total_amount`, `paid_amount`, `payment_status`, `items[]`, `created_at` |
| `pharmacies/{pid}/branches/{bid}/purchases/{uuid}` | `purchase_uuid` | Local -> Cloud (Append-Only) | `invoice_number`, `supplier_uuid`, `grand_total`, `items[]`, `purchase_date` |
| `pharmacies/{pid}/branches/{bid}/patients/{uuid}` | `patient_uuid` | Local -> Cloud | `patient_number`, `name`, `phone`, `age`, `gender`, `updated_at` |
| `pharmacies/{pid}/branches/{bid}/hospital_bills/{uuid}` | `bill_uuid` | Local -> Cloud | `bill_number`, `patient_uuid`, `doctor_uuid`, `net_amount`, `paid_amount`, `due_amount`, `payment_status` |
| `pharmacies/{pid}/branches/{bid}/audit_logs/{uuid}` | `log_uuid` | Local -> Cloud (Append-Only) | `user_uuid`, `action`, `description`, `summary`, `created_at` |
| `pharmacies/{pid}/branches/{bid}/sync_metadata/{doc}` | `checkpoint` | Local <-> Cloud | `last_pushed_event_uuid`, `last_master_pull_at`, `schema_version` |

**Local-Only (Never Synced):** `sessions`, `cache`, `cache_locks`, `jobs`, `failed_jobs`, `password_reset_tokens`, `token_counters`, `hold_invoices` (ephemeral), and raw `users.password` hashes.

---

## 20. Migration Strategy (18-Stage Backward-Compatible Plan)

All stages preserve existing tables, primary keys (`id`), and live inventory.

| Stage | Tasks | Dependencies | Risks | Acceptance Criteria | Rollback Strategy |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **1. Full Backup** | Snapshot `database.sqlite` / `pgsql`, `storage/`, `.env`. | None | Unverified backup | Checksummed backup restored to test DB. | Restore snapshot. |
| **2. Repo Audit** | Complete audit report (this document) & freeze feature PRs. | Stage 1 | Missed routes/tables | All P0/P1 findings catalogued. | N/A. |
| **3. Data Inventory** | Count rows, detect duplicate medicines/barcodes/emails. | Stage 1 | Dirty legacy data | Inventory count sheet signed off. | N/A. |
| **4. Schema Mapping** | Map 47+ SQL tables to Firestore + `pharmacy_id`/`branch_id`/`uuid`. | Stage 3 | Missing FKs (`sales.customer_id`) | Mapping spec approved. | N/A. |
| **5. Compatibility Migrations** | Fix `cascadeOnDelete()` -> `restrictOnDelete()`, guard Postgres-only `ALTER TABLE` SQL, add missing indexes. | Stage 4 | SQLite/MySQL syntax diffs | `php artisan migrate` passes on MySQL & SQLite. | `migrate:rollback`. |
| **6. UUID Introduction** | Add nullable `uuid` (CHAR(36)) + `branch_id` to business tables; backfill existing rows; make NOT NULL + UNIQUE. | Stage 5 | Long table locks | 100% rows have unique UUIDs; existing `id` FKs intact. | Drop added columns. |
| **7. Firebase Config** | Create Firebase project, Service Account, strict `firestore.rules`, GCP budget alerts. | Stage 4 | Open rules | Rules simulator denies unauthenticated reads/writes. | Disable project/keys. |
| **8. Auth Integration** | Remove P0 routes, fix `/register` & `/reset-password`, remove unverified `/login/firebase`, decouple RTDB. | Stage 7 | User lockout | Local login works 100% offline; Admin manages users. | Revert auth commit. |
| **9. Cloud Data Model** | Deploy Firestore indexes & Cloud Functions (`ingestSyncBatch`). | Stage 7 | Index build time | Test batch ingested idempotently. | Delete Cloud Functions. |
| **10. Sync Engine** | Expand `sync_outbox` (`next_retry_at`, `event_uuid`) + `SyncFirebaseCommand` + backoff. | Stages 6, 9 | Duplicate events | Disconnecting internet queues events; reconnecting syncs once. | Disable scheduled sync job. |
| **11. Data Migration** | Migrate SQLite -> Local MariaDB 10.11+ on Server PC; initial seed push to Firestore. | Stages 6, 10 | Encoding/type mismatch | Row counts & stock totals match 100%. | Switch `.env` back to SQLite backup. |
| **12. Verification** | Reconcile `SUM(medicine_batches.quantity)` vs `inventory` vs Firestore totals. | Stage 11 | Rounding drift | Zero discrepancy across all medicines & ledgers. | Re-run reconciliation. |
| **13. Desktop Packaging** | Bundle Vite CSS/FA icons locally; build Electron Server & Client NSIS installers with `preload.cjs`. | Stage 8 | Missing PHP extensions | App renders identically with Wi-Fi/Ethernet unplugged. | Use browser access. |
| **14. LAN Installation** | Install MariaDB + Nginx/PHP on Windows Server; configure Firewall & 2 Client PCs. | Stage 13 | Port 8080 blocked | All 3 PCs load POS & share live stock. | Point clients to backup host. |
| **15. Testing** | Execute Phase 9 test matrix (concurrent POS, LAN drop, offline sync). | Stage 14 | Race conditions | All P0/P1 test cases pass. | Fix before pilot. |
| **16. Pilot Deployment** | 1-week parallel/monitored run at pharmacy counter with daily verification. | Stage 15 | Staff workflow friction | Zero lost sales or stock mismatches. | Revert to prior build. |
| **17. Production Rollout** | Full cutover, enable automated local + Firebase Storage backups. | Stage 16 | Backup failure | Automated backups verified. | Restore Stage 1/16 backup. |
| **18. Rollback Plan** | Documented 15-minute recovery runbook for Server PC & Cloud. | Stage 17 | Hardware failure | Tested cold-restore on spare PC. | Execute runbook. |

---

## 21. Data Integrity Risks

1. **P1 — Invoice & Hold Reference Collisions:** `PosCounter.php:800` generates `'INV-' . time()` and `:96` generates `'HOLD-' . rand(1000, 9999)`. Two cashiers checking out in the same second will hit a `UNIQUE` constraint failure on `sales.invoice_number`.
2. **P1 — Missing `discount` & `tax` Persistence in `PosCounter::checkout()`:** `PosCounter.php:799-808` passes `subtotal`, `total_amount`, `paid_amount`, `change_amount`, `payment_status` to `Sale::create()`, omitting `discount` and `tax`.
3. **P1 — Dangerous Cascading Deletes:** Deleting a `Category`, `Supplier`, or `Medicine` (force-delete) cascades to `medicines`, `medicine_batches`, `purchase_invoices`, `purchase_invoice_items`, `stock_movements`, and `sales_returns`.
4. **P1 — Missing FK on `sales.customer_id`:** `sales.customer_id` has no foreign key constraint to `customers.id`.
5. **P2 — Dual Purchase Tables (`purchases` vs `purchase_invoices`):** Legacy `purchases` table coexists with `purchase_invoices`; must confirm whether `purchases` is unused before syncing.

---

## 22. Catalogue Import Strategy (100,000+ Pakistani Products)

1. **Staging & Batch Tracking:** Upload CSV/Excel -> create `catalogue_import_batches` record (`total_rows`, `processed_rows`, `failed_rows`, `status`).
2. **Chunked Queue Processing:** Process in chunks of 500–1,000 rows via `SyncMedicineChunkJob` / Artisan command (never in a single HTTP request).
3. **Normalization & Deduplication:** Normalize `manufacturer` -> `manufacturers` table, `generic_name` -> `generics` table; compute `duplicate_hash = md5(brand|generic|strength|dosage_form|pack_size|manufacturer)` and upsert by `duplicate_hash` or `drap_reg_no`.
4. **Strict Separation from Operational Inventory:** Catalogue-only imports write **only** to `medicine_master` (zero writes to `medicines`, `medicine_batches`, `inventory`). When promoted to operational inventory, `stock = 0`, `purchase_price = 0`, `sale_price = 0`, `batch_number = null`, `expiry_date = null`.
5. **Error Reporting:** Persist invalid rows (row number, raw data, validation error) into `catalogue_import_errors` for downloadable CSV error reports.

---

## 23. Backup and Disaster Recovery

- **Local Automated Backups (Windows Server):** Windows Task Scheduler runs daily (and every 4 hours during business hours) `mysqldump --single-transaction` + `storage/app/public` zip to a secondary local drive / NAS (`D:\PharmaBackups\`), retaining 30 days.
- **Cloud Backups:** When internet is available, the Sync Worker encrypts (AES-256) the latest `.sql.gz` archive and uploads it to **Firebase Cloud Storage** (`gs://<bucket>/backups/{pharmacy_id}/{date}.sql.gz.enc`).
- **Server Failure Recovery:** Install MariaDB + PHP + Electron Server on a replacement Windows PC, restore the latest local/cloud `.sql.gz`, and point the 2 Client PCs to the new server LAN IP.

---

## 24. Testing Strategy

| Category | Test Scenarios | Expected Result |
| :--- | :--- | :--- |
| **Functional** | Login/logout, role permissions (`CheckRole`), medicine search (100k+ rows), catalogue import (0 stock/price), purchases, POS sales, sales/purchase returns, FEFO batch deduction, expiry alerts, stock adjustments, USB barcode scan, thermal receipt print, P&L/stock/expiry reports. | All workflows complete locally in `<200ms` without internet. |
| **Multi-Computer (LAN)** | Client 1 & Client 2 simultaneous POS checkout on the **same** medicine batch; simultaneous purchase + sale; LAN cable unplugged on Client 2; Server PC reboot; Client PC reboot. | Row-level locking prevents negative stock; no `invoice_number` collisions; Client 2 shows reconnect prompt and recovers cleanly. |
| **Offline & Sync** | Unplug internet for 24h -> perform 100 sales/purchases -> reconnect internet; simulate Firebase 500/timeout; replay duplicate `event_uuid`; soft-delete medicine offline. | Zero POS blocking; `sync_outbox` drains with exponential backoff; Firestore has exactly 100 sales (zero duplicates). |
| **Security** | Probe removed `/admin/setup`, `/run-migrations-live`, `/cleanup-dummy`; test unauthenticated `/login/firebase`; test `/register` admin escalation; test `firestore.rules` with unauthenticated/cross-tenant tokens; upload `.svg` logo. | All dangerous endpoints return `404`/`401`/`403`; Firestore denies unauthorized access; SVG rejected. |
| **Backup & Recovery** | Automated `mysqldump`; encrypted upload to Firebase Storage; full restore onto clean Windows Server; verify `SUM(medicine_batches.quantity) == inventory.total_base_quantity`. | 100% data & ledger integrity after restore. |

---

## 25. Deployment Plan

1. **Windows Server PC:** Install MariaDB 10.11+, PHP 8.2+ (NTS/FastCGI), Nginx, and Electron Server package; register MariaDB, Nginx, Queue Worker, and Sync Worker as Windows Services; configure static LAN IP (e.g., `192.168.1.10`) and Private-network firewall rule for port `8080`.
2. **Client PCs (x2):** Install Electron Client NSIS package; set Server URL (`http://192.168.1.10:8080`); configure thermal printer & USB barcode scanner.
3. **Firebase:** Deploy `firestore.rules`, `firestore.indexes.json`, and Cloud Functions; place Service Account JSON in a restricted server-only directory outside `public/`.

---

## 26. Rollback Plan

- **Code/App Rollback:** Keep previous release directory + Electron installer; stop Nginx/Worker services, switch symlink/folder back, restart services (`< 5 min`).
- **Database Rollback:** Stop writes, restore pre-migration `mysqldump` or `database.sqlite` snapshot (`< 10 min`).
- **Cloud Sync Rollback:** Disable `sync:firebase` scheduled task/worker; local pharmacy operations continue unaffected.

---

## 27. Prioritized Development Roadmap

| Priority | Workstream | Key Deliverables |
| :--- | :--- | :--- |
| **P0** | **Security Hardening** | Remove `/admin/setup`, `/run-migrations-live`, `/run-clear-medicines-live`, `/create-roles-tables`, `/cleanup-dummy`, `/api/setup`, `/test-gemini`; fix `/register`, `/reset-password`, `/login/firebase`; lock down `firestore.rules`; remove SVG logo upload; strip hardcoded secrets. |
| **P1** | **Offline & LAN Readiness** | Bundle Tailwind CSS + FontAwesome via Vite (zero CDN dependency); decouple synchronous `FirebaseService` calls from `AuthController` & `User` hooks; fix `INV-{time()}` & `HOLD-{rand()}` collisions; persist `discount`/`tax` in `PosCounter`; guard Postgres-only DDL; migrate to MariaDB on Server PC + thin Electron Client. |
| **P2** | **Scalable Catalogue & Hybrid Sync** | Normalize `manufacturers`/`generics`, add `duplicate_hash` & `FULLTEXT` indexes on `medicine_master`, fix in-memory `Medicine::get(['name','brand'])`; add `uuid` + `branch_id` to all business tables; build `sync_outbox` -> Firestore/Functions sync worker + encrypted Firebase Storage backups. |
| **P3** | **Post-Migration Enhancements** | Owner Cloud Dashboard (read-only Firestore), multi-branch reporting, automated dead-letter sync alerts, silent Electron thermal printing. |

---

## 28. Estimated Development Complexity

| Phase | Complexity | Estimated Effort |
| :--- | :--- | :--- |
| **P0 Security Hardening** | Low–Medium | 2–3 days |
| **P1 Offline Assets, MariaDB & LAN Fixes** | Medium | 4–6 days |
| **P1/P2 Electron Server + 2-Client Packaging** | Medium–High | 5–7 days |
| **P2 100k+ Medicine Catalogue & Importer** | Medium | 4–5 days |
| **P2 Hybrid Firebase Sync Engine & Backups** | High | 7–10 days |
| **P2/P3 End-to-End Multi-PC & Offline QA** | Medium | 4–5 days |
| **Total Estimated Effort** | **High** | **~26–36 engineering days** |

---

## 29. Dependencies and Blockers

1. **Security Blocker (P0):** Repository cannot be exposed on any network until SEC-01 through SEC-06 are fixed.
2. **Offline UI Blocker (P1):** `cdn.tailwindcss.com` in Blade layouts breaks all styling without internet.
3. **Database Concurrency Blocker (P1):** SQLite (`desktop/main.cjs`) cannot safely serve 3 concurrent Windows PCs over LAN; MariaDB/MySQL is required.
4. **Firebase Credentials & Billing:** Need dedicated Firebase project with Blaze plan (for Cloud Functions/Storage) and Service Account JSON provisioned.

---

## 30. Recommendations

1. **Start immediately with Phase 0 (Security Hardening)** — delete all public setup/migration/cleanup routes and fix auth endpoints before anything else.
2. **Adopt MariaDB 10.11+ on the Dedicated Windows Server** and use Electron as a thin LAN client on the 2 client PCs (never SQLite over SMB/network shares).
3. **Bundle all frontend assets via Vite** (`npm run build`) and remove every CDN `<script>`/`<link>` from Blade layouts.
4. **Use the existing `sync_outbox` pattern** for all financial and inventory events with `event_uuid` idempotency, keeping Firebase strictly asynchronous and non-blocking.
5. **Re-index `medicine_master` with `FULLTEXT` + `duplicate_hash`** before importing the 100,000+ Pakistani pharmaceutical dataset.

