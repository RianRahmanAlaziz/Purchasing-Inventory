# MGA-R2-010A — Provisional Work Order header and event schema

Baseline per user: 1368 tests / 13583 assertions (272.50s) on 8f9dc25; checkpoint c14b163. Development only. FR-07/FR-17 and R2-001 draft; user confirmed one non-cancelled WO per request, cancelled replacements retained, independent verifier, internal PIC for vendor work and cancellation only before work starts. D-10/D-11/D-13 formal pending; standalone authorization and rework details remain proposals.

## ERD
```mermaid
erDiagram
    MAINTENANCE_REQUESTS o|--o{ MAINTENANCE_WORK_ORDERS : historical_orders
    MAINTENANCE_ASSETS ||--o{ MAINTENANCE_WORK_ORDERS : asset
    COMPANIES ||--o{ MAINTENANCE_WORK_ORDERS : owner_snapshot
    USERS ||--o{ MAINTENANCE_WORK_ORDERS : creator
    MAINTENANCE_WORK_ORDERS ||--o{ MAINTENANCE_WORK_ORDER_EVENTS : history
    USERS ||--o{ MAINTENANCE_WORK_ORDER_EVENTS : actor
    USERS o|--o{ MAINTENANCE_WORK_ORDER_EVENTS : assignment_pic
```

## Header
Identity, optional request FK, asset and owner company snapshot, creator, UTC creation time, proposed work type (corrective/preventive/inspection), scope description, status default draft, unique creation UUID and fingerprint. Generated nullable non_cancelled_request_id unique when status is not cancelled. Closed remains reserved; cancelled releases the key; standalone NULL request permits multiple records. MySQL/MariaDB and SQLite use inline CHECK and restrictive FKs. No status column added to request. Model guards mass assignment, rejects non-draft creation, update and deletion at this foundation stage. Future workflow must explicitly implement controlled status update inside locked transaction with audit. Raw/bulk writes bypass model guards; schema tests use raw SQL solely for constraint proof.

## Event foundation
Header creation is original record; sequence starts 1. Append-only model, unique WO/sequence and event UUID, fingerprint, actor, reason, server time. Fixed candidate event/from/to combinations, assignment and reassignment carry internal user PIC, planned time and execution mode internal/vendor. Non-assignment events cannot spoof assignment fields. Reason required for all events is a conservative technical proposal. No vendor account, no automatic integration. No event projection, chronological/cross-row validation, maker-checker or authorization in this slice. Future resolver must fail closed for mismatch between cached header status and full history; all transition Actions must validate/lock both, enforce independent verifier and preserve rework history. FK existence alone does not certify asset owner or approved request; no creation Action/API yet. Raw schema fixtures deliberately may link an unapproved request or insert event without updating header; not allowed operational workflow.

## Next
R2-010B/R2-011: state projection, atomic approved-request conversion, extended request ledger with WO link and repeat conversions after pre-start cancellation, shared request locks with existing closure/cancel, explicit permissions, assignment/start/complete/verify/cancel Actions, evidence and activity history. Completion data, private evidence attachments, vendor identity details and optional cost estimates/actuals deferred until their rules/design are validated; no stock, meter, preventive, Finance or role effects. Do not use raw inserts in production. Rollback refuses any existing history, including cancelled WO.

10 MySQL + 2 SQLite tests target 1380 full; runtime not verified. Verify purchasing_test before test migration. No reset or reseed.

```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan test --filter=MaintenanceWorkOrderSchemaTest
php artisan test --filter=MaintenanceWorkOrderSqliteSchemaTest
php artisan test
```

## Legacy intake regression hotfix
User reported full regression 1379 passed / 1 failed (13700 assertions, 242.48s) on 06510d4. Legacy intake schema test still asserted that maintenance_work_orders did not exist, which conflicts with intentional R2-010A schema addition. Hotfix preserves absence of mutable request status/approved_by, asserts absence of mutable work_order_id on request, asserts separate WO request_id, and verifies a new original intake has neither WO nor transition rows. No production code, schema, migration, or permission changed. All 12 added schema tests passed in the reported full run; Full regression passed per user: 1380 tests / 13710 assertions (251.82s) on 4ef1a90.
