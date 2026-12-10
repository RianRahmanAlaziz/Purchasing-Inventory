# MGA-R1-010E1 — Manual reminder schema

D2 baseline: user reports 759 passed / 6965 assertions (104.39s) on bba5336. E split into E1 schema and E2 workflow. E1 adds one table, guarded model, profile relation and 8 schema tests; target 767 pending runtime.

Each row records one human follow-up, not a dispatch job. Restrictive foreign keys for vehicle profile, obligation calendar version, PIC assignment, recipient account and actor. Date is WIB obligation date; timestamps UTC. Channel is a free label (50 chars), note required; final channel vocabulary and note validation deferred to E2. No messaging integration. Unique global UUID key, 64-character fingerprint column, composite history index. CHECK reminded_at <= created_at and nonblank channel/note (spaces); DB checks do not validate UUID or hash syntax, actor/recipient eligibility, matching profile/calendar/assignment or current overdue. E2 must derive these and recheck under locks. Distinct keys permit repeated real reminders. No row update/delete through ordinary Eloquent instance events; bulk queries, quiet events or privileged SQL can bypass this protection; no API write route yet. No DB-level immutability claim. Rollback refuses existing history, no implicit destructive down.

E2: existing vehicle scope plus dedicated reminder permissions, active actor, validated current PIC recipient, server-owned timestamp, no self/recipient spoofing, transactional overdue recheck under Asset -> Profile locks; review lock strategy for calendar/holiday/PIC changes. Idempotent same actor and same payload replay, mismatch conflict, race on global key. Separate history endpoint and daily count. No automatic reminder. Audit row itself is append-only evidence, not proof that a message reached recipient. Review recording after resolution and current PIC policy with GA. D-10/D-11, lifecycle, formal GA sign-off, F concurrency and benchmark gates remain open. No production merge/deploy.

Run from backend after verifying development and purchasing_test connections. Do not migrate production:
```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan test --filter=MaintenanceOperationalReminderSchemaTest
php artisan test
```
Migration adds only one empty table. Runtime not verified by assistant; no destructive reset.

## SQLite compatibility correction
Initial E1 full regression reported by user: 762 passed, 5 failed / 6997 assertions (110.81s). All five DatabaseSeederTest failures occur during SQLite in-memory migration because CHAR_LENGTH is unavailable. Replace CHAR_LENGTH with LENGTH for the nonblank CHECK; retain constraint names and semantics. Existing MySQL tables with the original equivalent constraint need no rollback or migration rerun. No seeder changes or new tests; rerun DatabaseSeederTest, MaintenanceOperationalReminderSchemaTest and full serial regression. Target remains 767; E2 blocked until pass.

Retest user report on 328b12e: 767 passed / 7030 assertions (107.43s); E1 runtime gate passed, including SQLite seeder regression.
