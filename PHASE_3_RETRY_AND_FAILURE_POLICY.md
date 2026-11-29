# PHASE 3 — RETRY, BACKOFF & CRASH RECOVERY POLICY

## 1. Outbox Lifecycle States
- `pending` — Enqueued atomically inside MariaDB transaction, awaiting worker claim.
- `processing` — Claimed by a worker (`locked_at`, `locked_by` set via `lockForUpdate()`).
- `synced` — Idempotently written to Firestore (`synced_at` recorded, `success` log created).
- `retry` — Transient failure (network/5xx/missing credentials); scheduled via `next_retry_at`.
- `failed` — Exhausted `max_attempts` (default `10`); eligible for Admin manual retry.
- `conflict` — Stale event version or tenant path validation failure; requires Admin investigation.

## 2. Exponential Backoff Formula
`backoff_seconds = min(3600, 15 * (2 ^ min(10, attempts - 1)))`
- Attempt 1: 15s, Attempt 2: 30s, Attempt 3: 60s, ..., capped at 3600s (1 hour).

## 3. Crash Recovery & Error Sanitization
- `FirebaseSyncWorkerService::recoverStaleProcessing(5)` resets any `processing` row whose `locked_at` is older than 5 minutes back to `retry`.
- `sanitizeError()` redacts `Bearer ...` tokens and `key=...` parameters before persisting `last_error` or `firebase_sync_logs.message`.

