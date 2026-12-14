# MGA-R2-008B1 — Provisional pre-WO transition ledger

A hotfix passed per user: 1280 tests / 12837 assertions / 403.16s on 141e6dd. 10 schema/projection tests passed per user: 1290 tests / 12922 assertions / 315.98s on 9bf1406. A–F design inputs per MAINTENANCE_R2_001_DECISION_AGENDA.md remain unchanged; D-10/D-11/D-13 formal PENDING. Development only, no approval of the remaining draft assumptions.

## Scope
New maintenance_request_transitions is an append-only pre-WO ledger with sequence_no unique per request, FK to original request and actor, from/to status, optional reviewed asset/company snapshot, reason, optional resolution note, UTC created_at, globally unique transition UUID and fingerprint. Original report remains unchanged; review may identify a different asset and PT than reported. No new status column. Restrictive FKs; immutable model update/delete guards; raw SQL/bulk bypass possible. Migration down refuses existing transition history. CHECK path restricts 1 requested->reviewed, 2 reviewed->approved/rejected, 3 approved->closed_without_wo. Review requires identified asset and company; no later scope override. No-WO closure requires nonblank resolution note and reason. SQLite uses BINARY/LENGTH, MySQL keeps utf8mb4_bin/CHAR_LENGTH, same constraint logic. Future migration must extend path check for cancellation and atomic WO conversions/replacements, not rewrite applied migration. No cancellation, priority enum, WO creation or external integration yet. Sequence/UUID unique prevent duplicate row insert, not an idempotent replay implementation.

## Projection
ResolveMaintenanceRequestState(request, server at) queries current ordered ledger, starting requested at original created_at. Fail closed unknown/request_history_inconsistent for missing/gapped/reversed/extra transitions, inconsistent scope or reason/resolution, nonmonotonic or future timestamps, or decider matching reviewer, recorder or known requester. This separation is a conservative provisional interpretation of mandatory independent approval and draft D-10, not a final actor matrix. Same-second events allowed, sequence is ordering. No fallback to earlier valid approval. Projection is not authorization or historical as-of query; a later-than-at event makes current history unreliable. Returned reviewed asset/owner is recorded scope only; actual asset active/ownership and PT authorization must be revalidated by future Actions. No automatic grant, current ownership inference, self approval bypass or public API. Row checks alone cannot enforce preceding state or maker/checker; future authorized write Actions must lock and validate BEFORE insertion, then verify ledger and append atomically. No transaction claim or real approval in schema tests.

## Next
B2 authorized intake/action foundation and replay semantics after clarifying source namespace and requester/scope permission boundaries; R2-009 transition APIs after confirmed actor/scope rules, R2-010 WO schema and R2-011 WO workflow. No business logic changes to Purchasing, Inventory, Finance, R1 or R2-007. All reminder switches remain false. Tests use MySQL purchasing_test rollback fixtures and SQLite memory migration. Runtime not executed by assistant.

```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan test --filter=MaintenanceRequestTransitionSchemaTest
php artisan test --filter=MaintenanceRequestTransitionSqliteSchemaTest
php artisan test --filter=DatabaseSeederTest
php artisan test
```
Full regression passed per user. Development/testing only; no production migration/reset/reseed.
