# MGA-R2-007D3B — Bounded orphan queue recovery and operational shutdown

D3A passed per user: 1246 tests / 12106 assertions / 215.38s on 396e5b5. 11 MySQL integration tests passed per user: 1257 tests / 12255 assertions / 220.32s on 513bb59. A–F unchanged.

## Recovery policy
Separate opt-in MAINTENANCE_PREVENTIVE_REMINDER_ORPHAN_RECOVERY_ENABLED defaults false; requires automation and delivery switches true. Existing daily/pending-only commands add optional recovery phase, no new cron cadence. Existing shared orchestration lock plus root Asset/Profile/Signal/Delivery locks. Due nonterminal queued intents with no ledger event newer than 900 seconds, keyset chunks 100. Grace is from latest committed event, not independently measured time since disappearance. Recheck chronology and original attempt budget with same nextAttempt validator as delivery Action. No fabricated queued/attempt/terminal events. Never reset stage or repeat slot. Initial request remains initial only. Check actual dedicated queue rows by exact JSON displayName class:ID, no deserialization; ready/delayed/reserved/expired-reservation all count as existing. Let Laravel reclaim expired reservation. Same DB queue and failure store required; configured database failure store with matching connection/queue/tag blocks redrive. Failure store unavailable fails closed; malformed/imported job payloads not reliably identifiable, require reconciliation. Existing inbox UUID without terminal blocks recovery. No retry of failed_jobs automatically.

One automatic redrive per delivery, persisted in maintenance_reminder_queue_recoveries (primary FK delivery_id, historical job_id and UTC created_at). Job and audit written in one transaction after prior intent commit. No duplicate queued event. Redrive preserves durable domain attempt count; transport job budget starts anew only once. No second automatic redrive even if audit job removed. Recovery audit is internal append-only through controlled Action (raw SQL can bypass); migration rollback refuses nonempty history. No API or new permissions. Command reports counters (in testing afterCommit deferrals are not claims of recovery). Existing recovery budget can be reported as review even while recovered job exists; review counts are not definitive orphan counts. Exact JSON tag query not an indexed per-delivery lookup; E performance gate. Laravel failure logging happens separately from removal of failed transport row; there is a race gap and recovery may race it, bounded by one redrive and idempotent domain locks. Not guaranteed to detect manually pruned or malformed failed job records. No automatic queue clear, deletion, failed retry, terminal reset, or bulk requeue. Preserve failure records until reconciliation. Failed job diagnostics access restricted.

## Operational shutdown (deployment SOP, not activated)
1. Disable new Maintenance-specific cron/worker launches in deployment process manager (do not stop Purchasing/default worker or shared scheduler globally). Set all three environment switches false. Rebuild config cache using php artisan config:cache in backend; do not rely on .env edit alone.
2. Stop only the dedicated Maintenance queue worker/process launcher using its supervisor/hosting controls, allow in-flight transactions to finish or confirm rollback. Ensure any running Maintenance collection process exits. No instantaneous distributed kill guarantee; old processes hold cached config. Do not use queue:clear, queue:flush, queue:retry all, or global queue:restart for isolated stop.
3. Verify fresh process config values and no Maintenance worker/command still running; preserve jobs, failed_jobs, reminder events, recovery ledger and notifications. Existing inbox is still readable by authorized owners. For an emergency requiring immediate interruption, use operator-controlled process shutdown and reconcile last commit; never claim unsent solely because a process exited.
4. Before resume inspect pending/queued/terminal history, actual jobs including reserved/delayed and failed_jobs, recovery audit, scope and current data. Resolve failures manually under authorized SOP. Keep orphan recovery off until audit verified. After formal production approval, configure shared cache locks, cron schedule:run each minute and dedicated worker queue:work maintenance_reminders --queue=maintenance-reminders --timeout=60 (retry_after 120); confirm host PHP CLI supports timeout/PCNTL or alternate hosting controls. Restart only intended worker after config cache update. Enable delivery and automation deliberately, orphan switch separately. If daily 08:00 scan missed, authorized operator runs maintenance:preventive-reminders after 08:00 current WIB day. No automatic catch-up of missed daily scan; no historical backfill. Monitor nonzero exit/logs, failed transport and ledger, queue lag, review counts. No production changes in this commit.

## Tests
11 integration tests, database queue pop/fire under rollback fixtures, exact grace, one redrive, ready/delayed/reserved jobs, failed transport and unavailable store, durable retry, unfinished attempts, pause/resume, atomic rollback, terminal/future/default queue isolation. No actual daemon crash, concurrent reservation/failure-provider race or production performance proof; E and formal GA/D-11 release gates remain. Runtime not executed by assistant.

```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan test --filter=PreventiveReminderOrphanRecoveryTest
php artisan test --filter=PreventiveReminderAutomationTest
php artisan test --filter=PreventiveReminderQueueTest
php artisan test --filter=DatabaseSeederTest
php artisan test
```
Full regression passed per user. No migrate:fresh/reset/reseed. Keep all switches false.
