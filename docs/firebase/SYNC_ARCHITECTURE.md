# Asynchronous Sync Architecture (Phase 2 Foundation)

**Status:** Design & Foundation Only — **No Active Sync Worker Enabled in Phase 2**

## 1. Outbox & Logs (`sync_outbox`, `sync_logs`)
- Business transactions write an immutable event to `sync_outbox` inside the same MariaDB `DB::transaction()`.
- **Event Naming:** `<aggregate>.<action>` (e.g., `sale.created`, `purchase.created`, `stock_movement.recorded`, `medicine.updated`).
- **Stable Event IDs:** Each outbox row carries a UUIDv4 `uuid` (`event_uuid`) used as the Firestore idempotency key.

## 2. States, Retries & Conflict Handling
- **States:** `pending` -> `synced` | `failed` (with exponential backoff `min(3600, 15 * 2^attempts)` seconds, max 10 attempts -> `dead_letter`).
- **No Last-Write-Wins for Financials/Stock:** `sales`, `purchases`, and `stock_movements` are append-only immutable events.
- **Ownership:** Every event includes `pharmacy_uuid`, `branch_uuid`, `terminal_id`, `version`, and `created_at` (ISO-8601 UTC).

