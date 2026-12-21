# MGA-R1-010F2 — Reminder/meter concurrency and rollback

F1 user report 784 passed / 7225 assertions (139.12s), 9b977eb. Five test-only cases passed in user report: 789 passed / 7310 assertions (113.45s) on 53acc05.

| Scenario | Invariant |
|---|---|
| Same profile, same key/payload concurrently | 201 + 200, one immutable log, same ID |
| Different profiles, global key collision | 201 + 409, one log with winner's PIC snapshot |
| Reminder vs meter | meter commits; reminder may commit first or reject after meter; final late and count consistent |
| Earlier non-locking parent read, then independent meter commits | new reminder rejects using current read, even if a repeatable-read snapshot is stale |
| Exception after insert | whole reminder transaction rolls back, key reusable, subsequent identical replay has same ID |

Committed fixtures: two vehicle profiles, one owner calendar, active PIC, complete synthetic holiday set in unused year 2030..2036 (within MySQL TIMESTAMP range); fixed test clock 16:15 WIB. Worker checks testing/mysql/purchasing_test; file barrier, independent sessions, status mapped from Action not HTTP transport. Parent read-only transaction in fourth case deliberately precedes worker commit; actual snapshot behavior depends on configured isolation. Test-only event listener throws after INSERT and restores original dispatcher. No real holiday publication, no production writes. Cleanup by fixture IDs, compare role/permission IDs and inventory row counts. Run serially, never --parallel. Race order not forced in simultaneous cases; does not establish exhaustive interleavings, actual message delivery or complete isolation across tenant scope. No application logic, routes, migration or grant changes.

```bash
php artisan optimize:clear
php artisan test --filter=MaintenanceReminderConcurrencyTest
php artisan test
```

F3 remains performance and security review, benchmark, full regression and business/release blockers. No merge/deploy or R2 before relevant decisions and sign-off. Runtime not verified by assistant.
