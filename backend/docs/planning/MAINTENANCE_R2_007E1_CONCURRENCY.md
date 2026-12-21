# MGA-R2-007E1 — Committed concurrency and queue interruption regression

D3B passed per user: 1257 tests / 12255 assertions / 220.32s on 513bb59. Eight new tests; target 1265 pending. A–F unchanged. E split into E1 concurrency/interruption and E2 performance/final review. No production feature changes.

## Test approach
PreventiveReminderConcurrencyTest uses committed synthetic profile, document rule/evidence metadata, authorized GA, effective configuration and unique company/asset/role/users. Guard testing environment, mysql connection, database purchasing_test, zero outer transaction and empty dedicated Maintenance queue (fail rather than clear). Serial only; no simultaneous suite or test worker sharing this database. Before/after role/permission and Inventory table counts. Scoped cleanup in reverse FK order using fixture IDs, exact queue payload routing tags and deterministic notification IDs. No truncation, no default queue or unrelated notification deletion. If parent is forcibly interrupted before teardown, reconcile synthetic REM-RACE assets and dependent rows in purchasing_test only; do not apply cleanup to production.

Separate PHP processes bootstrap Laravel with test connection environment and frozen clock. DB credentials inherited via process environment, not argv or output. Worker validates DB guard, synthetic profile scope and isolated temporary directory, uses stdin JSON, ready/go file barrier with monotonic 60s parent/75s child readiness deadlines and 120s process timeout. Parent checks exit codes and stops child processes in finally. No harness retries masking contention. Worker handles only explicit internal test operations.

## Cases
1. Two concurrent collectors: one semantic signal and one intent.
2. Two initial handoffs: one committed jobs row and one queued event.
3. Duplicate job handlers in independent processes: one actual notification and terminal sent; actual queue acknowledgement replays.
4. Known failed write versus successful attempt: if success wins, replay; if failure wins, second process respects durable backoff and next attempt sends once.
5. Concurrent orphan recovery: one replacement job and one recovery audit; second recovery exhausted.
6. Worker process reserves actual database job and exits without executing/acknowledging; reclaim only after retry_after, then deliver.
7. Process commits domain send after reservation and exits before acknowledgement; later queue execution replays without duplicate notification.
8. Concurrent seven-day repeat collection after real sent event: one new repeat slot.

Cases 6/7 deliberately exit at controlled boundaries, not OS kill of a Laravel daemon in mid-transaction. Real MySQL connection and queue reservation, not a mock. No test of host signal handling, PCNTL timeout, actual daemon kill, RBAC pivot races, or the separate failed_jobs provider logging gap yet. These remain release verification limitations. E2 benchmarks history/inbox and recovery query costs, verifies full regression and records remaining deployment gates. No changes to scheduler switches, production, business logic, schema, APIs or permissions. Runtime not executed by assistant.

```bash
php artisan optimize:clear
php artisan test --filter=PreventiveReminderConcurrencyTest
php artisan test --filter=PreventiveReminderOrphanRecoveryTest
php artisan test
```
Target 1265. No migrations, reseed/reset or worker/cron activation. Keep all three switches false outside isolated testing.

## E1 regression hotfix — separate worker paths
User reported 1261 passed / 4 failed (12416 assertions, 249.12s) on 6d3c409. The four failures were legacy R1 MaintenanceReminderConcurrencyTest cases: E1 accidentally overwrote tests/Support/write_maintenance_reminder_race.php with a different CLI argument contract. Restore the original worker byte-for-byte from 513bb59, move the preventive worker to tests/Support/write_maintenance_preventive_reminder_race.php, and update only the preventive test launcher. No change to test assertions, production behavior or database schema. Re-run both suites and full regression (target 1265); runtime verification passed per user: 1265 tests / 12450 assertions / 205.79s on 64731b2.
