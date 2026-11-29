# Firestore Security Rules Specification

Implemented in `firestore.rules`:

1. **Deny by Default:** `match /{document=**} { allow read, write: if false; }`
2. **Authentication Required:** All rules require `request.auth != null && request.auth.token != null`.
3. **Pharmacy & Branch Isolation:** Custom claims `pharmacy_id` and `branch_id` are verified on every tenant/branch read and write (`belongsToPharmacy`, `belongsToBranch`).
4. **Role-Based Authorization:** Enforces `admin`, `pharmacist`, `assistant_admin`, `cashier`, `hospital`, `doctor`, and `sync_agent == true`.
5. **Immutable Financial & Stock Records:** `sales`, `purchases`, `stock_movements`, and `audit_logs` forbid `update` and `delete` (`allow update, delete: if false;`).
6. **Password & Role Escalation Prevention:** `users` collection forbids storing `password` fields (`!('password' in request.resource.data)`) and restricts `users` writes to `admin` or `sync_agent`.

