# MGA-R2-004C — Concurrency and preventive technical regression gate

B2 user reports 910 tests / 8347 assertions / 138.32s on 3605dd3. 9 additional cases; target 919 pending local runtime.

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
