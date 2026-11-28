# Firestore Data Architecture & Collection Schema

**Status:** Phase 2 Foundation (Schema & Security Only — No Bulk Data Synced Yet)

## Tenant & Reference Hierarchy
- `global/manufacturers/{uuid}` — Normalized pharmaceutical manufacturers (read-only to clients).
- `global/generics/{uuid}` — Normalized generic ingredients (read-only to clients).
- `global/medicine_master/{uuid}` — Master DRAP/reference catalogue (`medicine_id`, `medicine_name`, `brand_name`, `generic_name`, `strength`, `dosage_form`, `manufacturer`, `registration_number`, `verification_status`, `created_at`, `updated_at`).
- `pharmacies/{pharmacy_uuid}` — Root tenant (`account_name`, `currency`, `timezone`, `schema_version`, `created_at`, `updated_at`).
- `pharmacies/{pharmacy_uuid}/users/{user_uuid}` — Staff metadata (`name`, `email`, `role`, `status`, `firebase_uid`, `deleted_at`, `created_at`, `updated_at`). **Password hashes are strictly prohibited.**
- `pharmacies/{pharmacy_uuid}/branches/{branch_uuid}` — Branch metadata (`name`, `address`, `is_active`, `created_at`, `updated_at`).

## Branch-Scoped Operational Collections (`pharmacies/{pid}/branches/{bid}/...`)
- `medicines/{uuid}` — Operational products (`medicine_master_uuid`, `name`, `barcode`, `unit_price`, `purchase_price`, `deleted_at`, `version`).
- `suppliers/{uuid}` — Suppliers (`name`, `phone`, `gst_number`, `opening_balance`).
- `customers/{uuid}` — Minimal customer reference (`name`, `phone`, `email`).
- `sales/{uuid}` — Immutable sales (`invoice_number`, `idempotency_key`, `terminal_id`, `subtotal`, `discount`, `tax`, `total_amount`, `paid_amount`, `payment_status`, `created_at`).
- `purchases/{uuid}` — Immutable purchases (`invoice_number`, `supplier_uuid`, `grand_total`, `purchase_date`).
- `stock_movements/{uuid}` — Immutable stock ledger (`medicine_uuid`, `batch_uuid`, `type`, `base_quantity`, `previous_stock`, `new_stock`, `created_at`).
- `audit_logs/{uuid}` — Immutable audit trail (`user_uuid`, `action`, `description`, `created_at`).
- `sync_metadata/{doc}` — Sync checkpoints (`last_pushed_event_uuid`, `last_master_pull_at`, `schema_version`).

## Composite Indexes (`firestore.indexes.json`)
- `sales`: `(payment_status ASC, created_at DESC)`
- `purchases`: `(supplier_uuid ASC, purchase_date DESC)`
- `stock_movements`: `(medicine_uuid ASC, created_at DESC)`
- `medicines`: `(deleted_at ASC, name ASC)`
- `medicine_master`: `(verification_status ASC, medicine_name ASC)`

