# MGA-R2-008A — Provisional maintenance request intake schema

14 December 2026. R2-007 passed per user: 1267 tests / 12720 assertions / 371.98s on 4335a4c; backend development complete, release blocked. R2-008A development-only schema proposal, 11 MySQL tests target 1278 pending. R2-001 six confirmed design preferences (10 Dec) unchanged. D-10/D-11/D-13 formal still PENDING; no approval/grants/API or production deployment. RPD FR-06/VEH-10/AST-03 support logging/import of maintenance requests and status tracking; table details here are technical proposals, not approved manual facts.

## ERD / original report
maintenance_requests belongs to users twice (nullable requester_id and required recorded_by), optionally maintenance_assets via reported_asset_id and companies via reported_company_id. User ID of external requester may be unresolved; preserve reported_requester text, never invent a User. Asset may be unidentified for triage if original reported_asset_text is nonblank; if linked, reported company is required. These are original reported identities, NOT current verified asset, owner or authorization. No composite current asset/company FK because an immutable historical report must survive future lawful asset ownership changes; authorized capture/review Actions must check actual current ownership and scope under locks. No standalone asset master or Work Order creation. Original description and optional original UTC reported_at separated from server created_at; actual time conversion and validation are later Actions. request_no unique string up to 80; no approved public numbering convention yet; generation later, test uses synthetic numbers only.

Source_system technical enum local/smart_salary, local requires ERP requester ID and no external reference. Smart Salary requires original requester text, may optionally map known ERP requester. Optional external_namespace/external_ref pair (case-sensitive utf8mb4_bin; surrounding spaces rejected with length check). Namespace identifies trusted source instance, not PT input authorization; actual mapping and canonicalization still pending D-07/D-11. Unique source + namespace + reference blocks duplicate insert across actors; missing reference permits distinct reports (no fuzzy matching). Global UUID idempotency_key unique and fingerprint char64 hidden; next Action defines canonical payload, validated hash, server actor and authorized replay vs conflict; unique constraints alone do not return prior ticket or prove idempotent import. No CSV or external API yet.

Immutable original row Eloquent guarded, explicit relations, updating/deleting forbidden; raw SQL/bulk operations can bypass model guards. Restrictive FKs; migration down refuses nonempty table. CHECK constraints source/identity, external pair, asset presence and nonblank content. No status column at this stage: new intake represents requested; future append-only transition ledger and authoritative reviewed asset/owner/priority will define current state; do not infer approval from original fields. No client mutation or API. No changes to existing role, stock, due, notification, Purchasing/Inventory/Finance, or production. No auto grants. Exact actor matrix, self/on-behalf rules, triage of unidentified assets, state projection, cancellation/approval policy and external scope must be reviewed before workflow API. No assumption of formal sign-off or confirmed unapproved draft options.

## Tests and next
11 schema tests: field boundary, local/unknown asset, unresolved external identity, external dedupe and namespace/nullable refs, independent UUID/number uniqueness, invalid source and requester, pair and nonblank checks, FK and immutable history. MySQL purchasing_test rollback fixtures. No real import/approval/concurrency claims yet. R2-008B design/action foundation for workflow ledger and authorized intake subject to decision review; R2-009 transition API, R2-010 WO, R2-011 WO API, R2-012 audit, R2-013 regression. R2-007 production safety switches remain false. Runtime not executed by assistant.

```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan test --filter=MaintenanceRequestIntakeSchemaTest
php artisan test --filter=DatabaseSeederTest
php artisan test
```
Target 1278. Local development only; no production migration, reseed, reset or activation.

## Compatibility hotfix — SQLite in-memory
User reported DatabaseSeederTest 5 failed / 0 assertions (6.52s) on 0d53826: SQLite rejects utf8mb4_bin during CREATE TABLE. Choose BINARY collation and LENGTH() only for SQLite, retaining original MySQL SQL and all four named CHECK constraints. Two dedicated SQLite schema regression tests cover case-sensitive source reference uniqueness, nullable refs and all checks. Existing MySQL installations that successfully applied the original migration have identical schema and require no rollback or new migration; rerun fresh SQLite tests normally. No production changes or permission grants. Target full regression 1280 (11 MySQL + 2 SQLite additions over 1267); runtime pending.
