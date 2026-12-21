# MGA-R2-009 — Provisional request cancellation before WO conversion

Baseline user 1356 tests / 13481 assertions (227.21s) on a6e59dc, checkpoint b27b00c. Development only. R2-001 user design preference ordinary cancellation only before in_progress; this slice is strictly pre-conversion. Formal D-07/D-10/D-11/D-13 still pending.

POST /api/v1/maintenance/requests/{id}/cancel accepts reason (required max 2000) and UUID idempotency_key. Own requester needs view + cancel-own, only requested; no asset scope required; own-only IDOR returns 404. Non-owner officer requires explicit cancel plus existing global request and asset read scope; requested/reviewed/approved. Conservative provisional choice: even globally authorized owner cannot cancel own report after review; own cancellation requires cancel-own. Cancellation does not recertify or mutate current asset master (including inactive assets); recorded review scope and approval remain unchanged. Local own-intake only. Cancelled terminal, no reopen. Fresh authorization on replay, canonical reason fingerprint, same actor/key only. No role grants.

Additive migration expands named path CHECK in one MySQL/MariaDB ALTER. SQLite transactional rebuild retains existing schema constraints, IDs, explicit indexes and sequence; fails if dependent FK tables exist. Down refuses cancellation history. Current-state resolver adds allowed cancellation edges; review now uses current locking ledger projection. Actor -> request -> ledger lock order; no current asset master locks needed for cancellation. Future WO conversion must share request lock and block cancellation after conversion; no WO table yet.

11 API tests + 1 SQLite migration test target 1368 full, runtime not verified. Run actual schema migrations in both local and purchasing_test before testing (DDL must not be run inside rollback fixtures). Further multi-process concurrency, final company scope, external/delegated intake, WO conversion and formal approval remain open. No stock, finance, reminders or production changes.

```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan test --filter=MaintenanceRequestCancellationApiTest
php artisan test --filter=MaintenanceRequestTransitionSqliteSchemaTest
php artisan test
```

## Fixture snapshot hotfix
User reported focused Cancellation API 10 passed / 1 failed (106 assertions, 26.90s) on be3da8c. The inactive-asset cancellation returned HTTP 200, but the unchanged-master assertion compared an in-memory newly saved model with a database-hydrated row (nullable defaults, attribute order and boolean storage representation differed). Hotfix reads the before snapshot from the database too, preserving strict assertSame across all columns. No production Action, permission, schema or migration changed. Full regression passed per user: 1368 tests / 13583 assertions (272.50s) on 8f9dc25.

## Next checkpoint
R2-010 provisional Work Order ERD and schema foundation, preserving one non-cancelled WO per request, replacement history and immutable asset/owner scope. Workflow and conversion require subsequent implementation and tests. No production approval.
