# PHASE 3 — CONFLICT RESOLUTION POLICY

1. **MariaDB Authority:** Local MariaDB is always the single source of truth. **Zero** Firebase-to-MariaDB operational writes exist.
2. **Idempotent Delivery:** Every outbox event carries a unique `event_id` (UUIDv4) and deterministic `aggregate_uuid` document ID. Before calling Firestore, the worker checks `firebase_sync_logs` for an existing `success` entry for `event_id`.
3. **Stale Version Detection:** If a higher `version` for the same `(pharmacy_id, aggregate_uuid)` is already `synced`, the older event is **never** silently discarded—it is marked `status = 'conflict'` and logged in `firebase_sync_logs` (`http_status = 409`) for Admin review.
4. **Tenant Path Tampering:** Any outbox row whose `document_path` fails `FirebaseTenantPathGuard::validateFirestorePath($path, 'write', $event->pharmacy_id)` is immediately marked `conflict` and blocked from reaching Firestore.

