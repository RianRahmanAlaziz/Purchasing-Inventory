# MGA-R2-004C — Concurrency and preventive technical regression gate

B2 user reports 910 tests / 8347 assertions / 138.32s on 3605dd3. 9 additional cases; full regression passed per user: 919 / 8550 assertions / 195.34s on 3ed625d.

Eight tests MaintenanceServiceConcurrencyTest: separate PHP processes and MySQL connections with committed synthetic fixtures; shared file start barrier, not a proof that every scheduling interleaving occurs. Identical submission key replay, global key collision on different plans, identical approval replay, independent verifier conflict, competing submissions same cycle, approve/reject competition, concurrent future version publication, injected failure AFTER decision insert with rollback and independent worker retry. Verify only one decision/service successor, old cycle close links, independent actor, prior overdue snapshot, no inventory count changes. Cleanup targeted fixture IDs in FK order; restore temporary RBAC snapshots. Worker and parent refuse non-testing, non-mysql or non-purchasing_test. Serial only, no parallel PHPUnit, no production data, no destructive reset. Process startup uses existing repository pattern. These exercise Actions, not concurrent HTTP transport or concurrent role revocation.

One extra test in MaintenanceServiceScheduleApiTest: 120 synthetic plans on one profile, shared reading 51000, alternating baseline 40000/45000, 60 overdue / 60 normal. Status filter before pagination, exact total and last ID across 100-row batches, <=400 query budget, print measured wall/SQL time. This intentionally tests multiple tasks on one vehicle, not 120 distinct vehicles or a representative production load. Current per-plan lookup remains; no optimization or latency guarantee. Need actual benchmark line, representative fleet and acceptance threshold for production capacity.

No runtime code changes, migrations, grants or deploy. Previous HTTP suite and pure/transaction tests remain. Formal GA approval, D-10/D-11, active tightening, correction reconciliation, stale evidence policy, commissioning, real file evidence, WO linkage, role revocation, production UAT/backup/monitoring remain open. R2-005 vehicle documentation ERD requires D-04 check cadence vs actual expiry decision; do not infer legal expiry from check frequency. Technical completion of this checkpoint does not finalize business or deployment gates.

## Run serially from backend
```bash
php artisan optimize:clear
php artisan test --filter=MaintenanceServiceConcurrencyTest
php artisan test --filter=MaintenanceServiceScheduleApiTest
php artisan test
```
No migrate/seed/fresh/reset. Runtime not executed by assistant.

## Meter worker startup hotfix
Full regression reported 918 passed / 1 failed (8535 assertions, 245.31s) on d4ab781. Failure was the pre-existing MaintenanceMeterReadingConcurrencyTest equivalent timestamp case, before release of the start barrier. All nine new cases passed. Exact startup cause not confirmed. Old meter parent polled without clearstatcache and had a 20s startup deadline. Refresh per-worker readiness metadata, use monotonic bounded startup 60s, worker wait 75s and process timeout 120s; show per-worker readiness and elapsed time on failure. No retries, skips, changed outcomes or production code. Hotfix full regression passed per user: 919 / 8550 assertions / 195.34s on 3ed625d. Run php artisan test --filter=MaintenanceMeterReadingConcurrencyTest (4 cases), then php artisan test serially. If it recurs, capture readiness diagnostics; investigate local PHP startup, DB connection and filesystem before further changes.

## Technical checkpoint closure
Full regression 919 passed after meter harness hotfix. All ten preventive checkpoints now have user-reported passing regression. Actual benchmark line (queries/wall/SQL time) not supplied; production capacity, repeatability and formal GA/UAT gates remain open. Do not mark D-02/D-03/D-10/D-11 as formally signed off. D-04 agenda prepared before R2-005 schema.
