# MGA-R1-010B2 — Vehicle enrollment and PIC API

Baseline B1 684 passed / 6386 assertions (102.98s), user reported at 7265f3e. Full regression reported by user at 2008a7d: 698 passed / 6527 assertions (141.70s). No migration.

## API
Prefix /api/v1/maintenance/vehicle-profiles/{profile}.
| Method | Path | Permission addition |
|---|---|---|
| GET | /operational-enrollments | maintenance.operational.view |
| POST | /operational-enrollments | maintenance.operational.manage-enrollment |
| GET | /pic-assignments | maintenance.operational.view |
| POST | /pic-assignments | maintenance.operational.manage-pic |

Read also requires maintenance.vehicles.view + maintenance.vehicles.view-all-companies. Write requires maintenance.vehicles.manage + maintenance.vehicles.manage-all-companies. Active user, Gate + action reauthorization; no automatic grants. Global scope remains provisional D-10/D-11. Filter/assignment is not permission.

Enrollment payload:
```json
{"calendar_id":1,"effective_from":"2027-01-01","eligible":true,"reason":"Verifikasi kewajiban kendaraan oleh GA."}
```
Calendar must belong to owner PT (provisional D-11), not current inventory location. Eligible true requires active vehicle with odometer/both; false only for actual ineligible state with prior history, not discretionary suspension. Initial explicit enrollment is prospective only, no prior days inferred. Same state or dates <= last version conflict. Dates must be after today's local WIB. No PATCH/DELETE. Actor/time server-owned, reason required. 201, 401/403, 409, 422.

PIC payload:
```json
{"user_id":24,"effective_from":"2027-01-01","reason":"Penugasan PIC pencatatan kilometer."}
```
User must be active when assigned, vehicle eligible. Explicit null unassigns existing assignment. No same state, backdating or overwrite. Assignment is not role grant, not holder Inventory. A later inactive account is unavailable, not silently replaced. GET history pagination and optional date (default today WIB) returns full paginated history plus meta.effective for selected date, including future configured dates. PIC availability reflects current user activity, not historic status. Unknown before initial row. No fallback recipient. 

## Lifecycle and limitations
New eligible profiles and transition hourmeter-only to odometer/both initialize eligibility tomorrow WIB if owner calendar master exists, as system side effect of authorized profile mutation inside its transaction; does not require separate manage-enrollment permission. Calendar version and holiday completeness evaluated separately; effective_from is eligibility lower bound, not necessarily first working day. If calendar missing no auto row and explicit prospective enrollment needed; cannot claim coverage before enrollment. No auto-backfill old profiles. Existing master creation/metadata response unchanged. Mode removal blocked if any true enrollment history, even inactive historical enrollment; conservative integrity guard until lifecycle review. Existing meter history guard remains. No public asset active/type/owner lifecycle API exists; direct fixture deactivation is not a production workflow. Manual closure is prospective, no active suspension. Before release any future lifecycle action must atomically maintain enrollment and reconcile current-day behavior, scheduled versions and missing calendar cases. Resolver only recorded history, not compliance or exemption. Asset -> Profile locks serialize history and mode changes; PIC user locked at assignment. Concurrency independent tests deferred F. No automatic PIC/reminder/stock changes.

## Tests
```bash
php artisan optimize:clear
php artisan test --filter=MaintenanceVehicleOperationalHistoryApiTest
php artisan test
```
14 tests: auth/scope, explicit enrollment, foreign owner/date/spoof, eligibility, closure, auto initialization, missing calendar, mode guard, PIC history/unassignment/permissions, validation, inactive PIC, atomic rollback and inventory invariants. Full regression 698 passed reported by user; serial purchasing_test, no migration or seeder. R1-010C next after pass. Formal GA sign-off, D-10/D-11, lifecycle policy, official holidays, release gates remain open.
