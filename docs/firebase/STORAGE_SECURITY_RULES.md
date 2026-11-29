# Firebase Cloud Storage Security Rules

Implemented in `storage.rules`:

1. **Deny by Default:** `match /{allPaths=**} { allow read, write: if false; }`
2. **Isolated Paths & Limits:**
   - `/pharmacies/{pharmacyId}/documents/{fileName}` — Pharmacy-scoped, `<= 10 MB`, `application/pdf` or `image/(png|jpeg|jpg|webp)`.
   - `/logos/{pharmacyId}/{fileName}` — Pharmacy-scoped, `<= 2 MB`, `image/(png|jpeg|jpg|webp)` only (SVG blocked).
   - `/pharmacies/{pharmacyId}/branches/{branchId}/documents/{fileName}` — Branch-scoped, `<= 10 MB`, PDF/images.
   - `/pharmacies/{pharmacyId}/branches/{branchId}/products/{fileName}` — Branch-scoped product images, `<= 2 MB`.
   - `/pharmacies/{pharmacyId}/branches/{branchId}/reports/{fileName}` — Branch-scoped reports, `<= 25 MB`, PDF/CSV/XLSX.
   - `/pharmacies/{pharmacyId}/branches/{branchId}/attachments/{fileName}` — Branch-scoped clinical/pharmacy attachments, `<= 10 MB`.
   - `/backups/{pharmacyId}/{branchId}/{fileName}` — Admin or `sync_agent` only, `< 100 MB`, strictly `.enc` or `.manifest.json`.

