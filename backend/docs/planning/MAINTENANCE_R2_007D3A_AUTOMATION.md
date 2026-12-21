# MGA-R2-007D3A — Guarded daily collection and pristine outbox recovery

D2B passed per user 1235 tests / 11982 assertions / 212.70s on 7fcd29b. 11 integration tests passed per user: 1246 tests / 12106 assertions / 215.38s on 396e5b5. A–F remain unchanged. Split D3 into A daily collection/pristine handoff and B queued-orphan recovery and operational stop procedure.

## Command and scheduler
maintenance:preventive-reminders collects active registered vehicle/heavy-equipment profiles after 08:00 WIB using current resolvers and effective company config, then requests handoff for all due pristine delivery intents. --pending-only skips collection and may recover older due pristine intents before 08:00. Both require strict true of automation_enabled AND delivery_enabled (default false). Register daily 08:00 Asia/Jakarta (all calendar days) and pending recovery every five minutes. No cron/worker start or .env activation. Manual run after 08:00 can recover missed daily collection, not historical backfill. No automatic daily catch-up if cron misses the entire 08:00 minute; operational monitoring/decision D3B. No send directly from command.

Per-profile collector transaction and separate handoff transaction; no roster-wide transaction. ID upper bound at start of each phase, ascending keyset chunks 100. Current active profile filter at scan, authoritative revalidation inside existing Actions. Pending recovery selects due delivery with no events, regardless of asset activity, then worker revalidates. Already queued/nonterminal ledger with events, terminal and future intents excluded. Common cache lock TTL 3600 seconds across modes and scheduler/manual entry, plus scheduler withoutOverlapping 60 minutes per entry; requires shared atomic-lock cache for multi-host use, TTL is not fencing. Domain row locks and uniqueness remain correctness guard after lock expiry. Recheck switches between records; no instantaneous cross-process kill guarantee. Collection stops if local date changes during scan. Each profile/handoff error isolated, logs only ID and exception class; command nonzero exit if record errors. Query/lock infrastructure failure may propagate, not claim success. Output counters distinguish committed queue handoff from afterCommit deferral; no delivery success claim. No automatic queue redrive or terminal reset, no changes to Purchasing queues, HTTP, migrations, stock or grants. No persistent daily run ledger or global scan query budget yet. Large roster benchmark, shared cache, cron and worker verification remain E/release gates.

## Tests
11 MySQL integration tests using existing actual collector, queue and rolled-back fixtures: dual switch, Saturday 08:00 boundary, multiple PT and idempotent rerun, older pending-only, queued/terminal/future exclusion, inactive suppression, blocked history, shared lock, per-profile/intent rollback and scheduler expressions. Laravel test transaction manager simulates after-commit under fixture; production daemon and cross-process locks not yet verified. D3B must distinguish queued orphan from reserved/delayed jobs and failed transport, bound redrive, document pause/recovery. Runtime not executed by assistant.

```bash
php artisan optimize:clear
php artisan schedule:list
php artisan test --filter=PreventiveReminderAutomationTest
php artisan test --filter=PreventiveReminderQueueTest
php artisan test
```
Full regression passed per user. No migration/reseed/reset. Do not enable either switch, configure cron or start production maintenance worker yet.
