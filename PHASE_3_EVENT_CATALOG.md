# PHASE 3 — FIREBASE EVENT CATALOG

All events are stored in `firebase_sync_outbox` with UUIDv4 `event_id`, `pharmacy_id`, `branch_id`, `aggregate_uuid`, `version`, and sanitized `payload` (passwords, tokens, and secrets stripped).

| Event Type | Aggregate Type | Firestore Document Path | Semantics |
| :--- | :--- | :--- | :--- |
| `medicine.created` | `medicine` | `pharmacies/{pid}/branches/{bid}/medicines/{uuid}` | Upsert operational product |
| `medicine.updated` | `medicine` | `pharmacies/{pid}/branches/{bid}/medicines/{uuid}` | Upsert operational product |
| `sale.created` | `sale` | `pharmacies/{pid}/branches/{bid}/sales/{uuid}` | Immutable POS sale header |
| `purchase.created` | `purchase` | `pharmacies/{pid}/branches/{bid}/purchases/{uuid}` | Immutable supplier purchase |
| `stock_movement.created` | `stock_movement` | `pharmacies/{pid}/branches/{bid}/stock_movements/{uuid}` | Immutable stock ledger entry |
| `supplier.created` | `supplier` | `pharmacies/{pid}/branches/{bid}/suppliers/{uuid}` | Upsert supplier |
| `supplier.updated` | `supplier` | `pharmacies/{pid}/branches/{bid}/suppliers/{uuid}` | Upsert supplier |
| `customer.created` | `customer` | `pharmacies/{pid}/branches/{bid}/customers/{uuid}` | Upsert customer |
| `customer.updated` | `customer` | `pharmacies/{pid}/branches/{bid}/customers/{uuid}` | Upsert customer |
| `pharmacy.updated` | `pharmacy` | `pharmacies/{pid}` | Upsert pharmacy profile |
| `branch.updated` | `branch` | `pharmacies/{pid}/branches/{bid}` | Upsert branch profile |

