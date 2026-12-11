# MGA-R2-006B5A — Document concurrency regression

B4B passed per user: 1096 tests / 10418 assertions / 186.25s on 734cb33. Eight added tests passed per user: 1104 tests / 10579 assertions / 243.50s on cfe0bf6.

Independent PHP workers boot Laravel in testing and verify MySQL purchasing_test and outer transaction level zero. Committed synthetic fixtures, isolated shared real local disk root in unique OS temporary directory, worker validates root and barrier, no production storage or credentials logged. Parent and workers use the same frozen UTC clock. Barrier readiness after boot and upload fixture creation; monotonic deadlines, per-path stat cache clearing, diagnostics, 120s process timeout. Both operations may execute in either order; assertions accept only valid serialized outcomes. Not proof of every possible interleaving or simultaneous lock acquisition. No retries at test harness level. Existing Action transaction retry semantics unchanged.

Tests: identical upload replay 200/201, different bytes 201/409 (winner bytes/hash/one audit); upload vs approval (approve before upload conflicts, retry after upload; or approval succeeds after upload); upload vs reject (reject succeeds, file either stored first or absent); competing same-date rule approvals, competing renewal branches, competing same-day checks; identical submission and decision replay. Nine paired races total. File assertions refer to files/ only, separate from control markers and temporary upload inputs. Cleanup scoped to synthetic IDs and unique disk after workers stopped; verifies role/permission IDs and inventory table counts restored (not full inventory content audit). No production changes, no migration or grant. Prior tests cover rollback injection; B5B adds monitoring benchmark and final regression. Global scope D-11, file authenticity/scanning, orphan reconciliation, production FS and crash consistency, and formal GA approvals remain pending.

Run serially from backend:
```bash
php artisan optimize:clear
php artisan test --filter=MaintenanceDocumentConcurrencyTest
php artisan test
```
No migration/reset/reseed. Runtime not executed by assistant; full regression passed per user.
