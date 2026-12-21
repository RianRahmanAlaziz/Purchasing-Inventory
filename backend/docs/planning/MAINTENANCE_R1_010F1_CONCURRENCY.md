# MGA-R1-010F1 — Independent operational concurrency

E2 user baseline 779 passed / 7148 assertions (117.51s), 023bb85. Five new cases passed in user's full regression: 784 passed / 7225 assertions (139.12s) on 9b977eb. F1 is test-only; no changes to migration, application workflow, permissions or production.

| Race | Expected invariant |
|---|---|
| Initial calendar vs initial calendar | one master/version/event, 201 + 409 |
| Same effective calendar version | one new version and matching audit snapshot, 201 + 409 |
| First holiday set for same synthetic year | one parent/set/detail, 201 + 409 |
| Same effective PIC date | one assignment, 201 + 409 |
| Overlapping exemption approvals | one approved, other requested, three total events, 200 + 409 |

Two independent PHP processes bootstrap Laravel, check testing + mysql + purchasing_test and wait for shared file barrier. Parent commits fixtures before spawn; fixed clock shared with workers; status is Action/Gate result mapped to HTTP-style codes, not transport testing. No DatabaseTransactions or --parallel. Unique role/users/company, unused synthetic year (2090..2099) and ID-scoped cleanup; verify existing roles, permissions and inventory counts unchanged. No real holiday publication. Barrier creates concurrent start, does not guarantee a particular DB lock acquisition order; any unexpected worker failure fails test. No assertion that every interleaving is exhausted.

Run from backend:
```bash
php artisan optimize:clear
php artisan test --filter=MaintenanceOperationalControlConcurrencyTest
php artisan test
```

F2 still needs reminder vs reading, same key across profiles, replay, rollback tests; F3 benchmark/query scale, security review, final documentation, D-10/D-11, lifecycle, official calendar and formal GA sign-off. No merge/deploy/R2 yet.
