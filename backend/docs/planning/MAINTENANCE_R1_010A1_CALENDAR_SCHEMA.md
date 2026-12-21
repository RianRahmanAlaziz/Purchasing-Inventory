# MGA-R1-010A1 — Calendar schema foundation

Baseline 650 passed / 6044 assertions (f6410d3), reported by user. Full regression reported by user on 3c877f6: 660 passed / 6134 assertions (138.48s).
A1 implements six tables and six guarded models, plus Company deletion protection. A2 will implement authorized publication, future-effective rules, input validation, audit atomicity, resolver and concurrency. No new routes or grants in A1.

## Schema
- maintenance_operational_calendars: unique company_id, creator/timestamp.
- maintenance_operational_calendar_versions: calendar FK, effective_from DATE, working_days JSON, actor/time/reason, unique (calendar_id,effective_from).
- maintenance_operational_calendar_events: calendar/version/actor FKs, before/after JSON, action/reason/time, unique version_id. Action A2 must ensure calendar_id matches version and event is written atomically.
- maintenance_national_holiday_years: year primary key, stable parent for publication locks even before the first set.
- maintenance_national_holiday_sets: year FK, effective_from DATE, source_reference, verified_complete default false, publisher/time/reason, unique (year,effective_from). No independent verifier workflow is claimed; A2 must validate completeness attestation and source.
- maintenance_national_holidays: set FK, date/name, unique (holiday_set_id,holiday_date).
- Restrictive FK deletion. Company soft-delete Action also rejects any calendar reference; UserController currently updates/deactivates users, no delete endpoint. FK protects audit actor on hard deletion. Rollback refuses to drop any table if any of the six tables contains data. No seed/default PT or national holidays populated automatically.

## Boundaries
A1 schema does not enforce all workflow rules: weekday array values, valid year/date, future-effective append-only publishing, no historical rewrite, audit consistency and RBAC belong to A2. Guarded models prevent mass assignment, not direct authorized code writes. No actual national holiday dataset has been verified. Existing preview stays unchanged; no compliance status or reminder. Proposed default [1,2,3,4,5,6] constant is only initial value, not permanent calendar. No change Inventory stock or roles.

## Test procedure
First verify testing environment / mysql / purchasing_test through Tinker --env=testing. Then run (from backend):
```bash
php artisan migrate --env=testing
php artisan test --filter=MaintenanceOperationalCalendarSchemaTest
php artisan test
```
Target 10 focused and 660 total, serial (no --parallel). Do not run migration on production. Do not use migrate:fresh or destructive rollback. If testing environment uses only phpunit.xml rather than .env.testing, set/verify the same test DB connection explicitly before migration. A1 tests use synthetic holiday data, not official dates. Test DB fixture uses DatabaseTransactions; no committed RBAC records.

Next: A2 publication Action + API and Gate, source/complete attestation, resolver by local date, tests for 401/403/409/422, atomic audit and concurrency. D-10/D-11, GA sign-off, production audit, release gate remain open.
