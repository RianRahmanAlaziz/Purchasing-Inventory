# MGA-R1-010F3 — Security, performance & release review

F2 baseline user report 789 passed / 7310 assertions (113.45s), 53acc05. F3 adds 3 tests; user reports 792 passed / 7349 assertions (125.16s) on 89e0230. All 13 A1–F3 subtasks pass local regression. Actual benchmark output (query count, elapsed, SQL time) was not supplied. Synthetic query-budget test passed as part of reported full suite, not a production capacity sign-off.

## Review findings and changes
- Compliance exact count scans all candidates in 100-row batches. Prior code repeated calendar/version/holiday lookups for every profile. Memoize calendar and day evidence by effective enrollment calendar ID, within one date/report transaction only. Preserve unknown/no calendar, distinct company/date, stable sorting, exact filtering and total. Never use cache for mutation currentRead; reminder locks unchanged. Per-profile enrollment, exemptions, readings, PIC and count still query individually; not constant query complexity. Historical report query snapshot depends on MySQL isolation; cache does not create full snapshot guarantees. No change to business logic or API shape.
- Benchmark synthetic 120 enrolled same-PT candidates, two batches, page six filtered overdue; assert exact 120/20, last ID, one query each for version/holiday set/holiday, <=650 service queries. Prints measured elapsed/SQL time, no arbitrary latency threshold. This is a small synthetic baseline, not production capacity or load test; real roster size and acceptance latency must be supplied before release. Cache freshness test uses synthetic direct writes only.
- Register 17 web permission definitions used by vehicle/meter/operational/calendar/exemption/reminder policies via idempotent ModulePermissionRegistrar migration. No role, pivot, user assignment or automatic grant, no seeder changes. Down intentionally retains definitions/grants like existing Inventory registration. This covers operational prerequisites, not every possible maintenance permission. Test repeated up/down with unchanged RBAC snapshots.
- Security review: D2 requires global vehicle view, meter view, operational view; history additionally reminder view; record also global manage and record permission. Scoped nested profile routes, FormRequest unknown field rejection, current actor/recipient, UUID fingerprint and replay; 401/403/409/422 test coverage. No auto dispatch. Calendar publisher/approval/assignment and reminder/meter independent races now reported passing. No assertion of complete concurrency or penetration test. Permission recheck uses existing Gate/Spatie; concurrent role revocation, full tenant boundaries and lifecycle remain release concerns. Report count is visible to authorized compliance readers; note text remains restricted by reminder history permission.

## Commands (development and purchasing_test only)
```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan test --filter=MaintenanceOperationalPermissionRegistrationTest
php artisan test --filter=MaintenanceComplianceApiTest
php artisan test
```
No fresh/reset or reseed. Record actual benchmark line, full pass count/assertions, server/isolation and representative roster size before capacity decision. Run serial; do not migrate production. Runtime not verified by assistant.

## Remaining release gates
| Gate | Status |
|---|---|
| Technical F3 regression & synthetic query budget | passed per user; actual benchmark metrics and representative capacity acceptance pending |
| R0-004 23 requirements GA validation, R0-005 decision register | pending formal approval |
| D-01 asset classification, D-10 matrix actor/permission, D-11 owner PT/scope | pending; global permission is not tenant authorization |
| D-13 Request/WO state machine | pending; prerequisite R2-001 with D-10 |
| Lifecycle changes atomic with prospective enrollment | open; do not infer historical data |
| Official national holidays, per-PT working calendar, legacy reconciliation, PIC availability | require real verified data and GA UAT |
| Production copy audit, backup/restore, migration/grants review, capacity/monitoring, UAT, SYNC-003 | open |

Operational Control technical completion does not imply production approval. No deployment/merge main or R2 implementation until relevant gates are closed. Retain user decisions about cutoff 16:00 WIB inclusive, original created_at, prospective calendar/exemption, PIC per vehicle/manual reminders and no automatic dispatch. Revisit current PIC vs historical recipient, post-resolution log and exception extensions/revocations with GA; no new SOP assumed.
