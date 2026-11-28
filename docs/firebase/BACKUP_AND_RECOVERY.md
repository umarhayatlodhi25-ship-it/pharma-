# Backup and Disaster Recovery Design

## 1. Local-First Backup (Works 100% Without Internet)
- **MariaDB Dump:** Automated `mysqldump --single-transaction --routines --triggers pharma_db` scheduled via Windows Task Scheduler (every 4 hours + nightly) to `D:\PharmaBackups\`.
- **Uploaded Files & Metadata:** `storage/app/public/` and `sync_outbox`/`sync_logs` metadata archived alongside SQL dumps.
- **Retention:** 30 daily local backups + 12 monthly archives.

## 2. Encrypted Cloud Backup (`CloudBackupService`)
- Compresses (`gzip`) and encrypts (`AES-256-CBC` + `HMAC-SHA256`) payloads before writing `.enc` + `.manifest.json` (with `sha256` checksum) to `storage/app/private/backups/`.
- Strips sensitive keys (`password`, `app_key`, `api_key`, `private_key`, `secret`, `firebase_credentials`) and **never** uploads `.env` or Service Account JSONs.
- Automatic cloud upload is **disabled by default** (`FIREBASE_STORAGE_ENABLED=false`) until Phase 3/4 approval.

## 3. Restore & Integrity Verification
1. Verify `sha256` of `.enc` against `.manifest.json`.
2. Decrypt with `CloudBackupService::decryptBytes()` and decompress.
3. Restore MariaDB dump on clean Windows Server and run `php artisan migrate --force`.

