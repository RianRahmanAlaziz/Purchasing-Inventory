# MGA-R2-007E2 — Performance and final backend regression

E1 hotfix passed per user: 1265 tests / 12450 assertions / 205.79s on 64731b2. Two new MySQL integration benchmark tests passed per user: 1267 tests / 12720 assertions / 371.98s on 4335a4c. R2-007 backend development complete; production gates remain open. No production behavior changes.

## Benchmark scope
- 120 actual signals/intent collections from synthetic profiles/companies with one common eligible GA. 60 actual database sends, 40 pristine pending, 20 initial queued. 30 of the 60 inbox rows marked read in fixture setup. Status/late page counts, sort order and relation access checked against fixture IDs. History queries measured separately from auth/controller and fixture setup; no N+1 on signal kind. Statement budgets 4 for filtered delivery page, 3 for signal page, 4 for unread inbox page plus count, 3 for full inbox page. Stable UUID tie-breaker on equal timestamps.
- 12 old queued intents, 11 jobs still present and one removed deliberately. Actual recovery action called for each under test transaction manager, one new job and audit only, rerun does not duplicate. Statement budget 298 per batch (24 per candidate + 10 margin). No full scheduled roster scan or daemon benchmark. No query optimization or indexing change based on unmeasured timings. MySQL query log counts statements, not rows scanned, locks, execution plan or disk I/O. Print actual elapsed milliseconds for diagnostic use; no machine-dependent time threshold. Recovery JSON routing-tag lookup remains non-indexed per intent; high-volume cost may grow with queue size. These tests are bounded integration regressions, not a production load certification.

## Completion and release boundaries
A–F user-approved business rules preserved. Existing R1 worker restored and E1 preventive worker has separate name. Full regression must pass before marking R2-007 backend checkpoint complete or implementing R2-008. Keep three global switches false. No automatic role grants or frontend changes. R2-008 request management uses approved R2-001 state machine but must inspect current code and decision register before implementation.

Production approval remains separate: formal GA sign-off and D-04/D-10/D-11, explicit company/tenant authorization (current global read provisional), legacy evidence reconciliation, private file storage/malware/orphan/retention checks from R2-006, hosting cron and dedicated worker/PCNTL timeout, shared cache lock validation, actual daemon crash/timeout and concurrent permission changes, failed_jobs provider logging race and retention, queue lag/throughput/EXPLAIN with representative workload, missed 08:00 scan SOP (manual catch-up only), shutdown/resume drill, UAT and deployment approval. No change to Purchasing/Inventory/Finance queues or business flow. No production activation. Runtime not executed by assistant.

```bash
php artisan optimize:clear
php artisan test --filter=PreventiveReminderPerformanceTest
php artisan test
```
Full regression passed per user. No migration/reset/reseed. Capture Reminder benchmark lines if possible for review.
