# MGA-R2-007D2B — Laravel database queue job and handoff

D2A passed per user 1222 tests / 11856 assertions / 238.80s on affa424. 13 integration tests passed per user: 1235 tests / 11982 assertions / 212.70s on 7fcd29b. A–F unchanged.

## Initial handoff
QueuePreventiveReminder::request(deliveryId) internal only. Global switch false => no action. Inside caller transaction register DB::afterCommit callback, return deferred_until_commit; rollback discards callback. Outside transaction invoke immediately. Handoff transaction uses Asset/Profile/Signal/Delivery locks, validates scope, current server clock and scheduled local day, only pristine intent. Terminal or already queued no-op, other nonterminal ledger conflict (not recovery). Dedicated Laravel DatabaseQueue connection maintenance_reminders, queue maintenance-reminders, same default DB instance and existing jobs table, retry_after 120s, after_commit false. Force beforeCommit on job ONLY inside second transaction after intent commit: actual queue row and queued audit commit atomically. No Redis/SQS/sync handoff support, no fake queue success, no job if audit fails. Callback failure does not roll back already committed intent; D3 recovers pristine intents. No collector wiring yet, no scheduler or public route. Existing default queue untouched.

## Job execution
DeliverPreventiveReminderJob serializes delivery ID, fixed connection/queue, displayName class:ID for reconciliation, 20 transport attempts and maxExceptions 3, timeout 60s, exception backoff 60/300/900. Job requires queued audit then calls deliverWithRetry only. retryable_failure/backoff release until persisted retry_at (minimum 1 second). Terminal sent/failed/suppressed return without release; domain attempt budget remains pinned to original config. Disabled/not_due complete transport job without ledger terminal; D3 must recover after pause/due date. Unknown exception propagates to Laravel, exhausted job failed() logs only ID and exception class, no fabricated sent/failed domain event. Laravel failed_jobs provider retains infrastructure diagnostics under existing config; cannot guarantee database failure logging during DB outage. Framework diagnostics may contain exception information; restrict access. No automatic requeue after exhaustion yet; D3 must implement safe recovery policy, avoid unbounded redrive of repeatedly failing transport jobs. Queue attempt budget is per transport job, not per domain delivery. No external I/O.

## Tests and gates
13 MySQL integration cases in DatabaseTransactions, nested application commit callbacks using Laravel test transaction manager, actual jobs table/DatabaseQueue pop+fire (not a full daemon/worker timeout test), synthetic known write failure and callback failures, duplicate job, terminal failure, global pause, revalidation, failed callback and missing handoff. No migration or seeding. D3 outbox recovery for orphan queued/pending and expired jobs, operational kill switch, scheduler 08:00 WIB, E committed cross-process tests/worker crash and timeout verification, formal GA/D-11 remain open. No production worker/cron activation. Runtime not executed by assistant.

```bash
php artisan optimize:clear
php artisan test --filter=PreventiveReminderQueueTest
php artisan test --filter=PreventiveReminderRetryTest
php artisan test
```
Full regression passed per user. No migration/reset/reseed. Do not enable global switch or start production queue worker. Future worker would use queue:work maintenance_reminders --queue=maintenance-reminders --timeout=60; verify runtime, hosting and scheduler at D3/E.
