# MGA-R2-007D2A — Bounded durable database delivery retry

D1B passed per user: 1209 tests / 11747 assertions / 231.34s on 6fdb2cc. 13 new integration tests passed per user: 1222 tests / 11856 assertions / 238.80s on affa424. D2 split into A durable attempt ledger and B Laravel Queue adapter/handoff. A–F unchanged.

## Delivery retry
Internal DeliverPreventiveReminder::deliverWithRetry(deliveryId) reuses D1A fresh revalidation, lock order, terminal replay and global switch. Original delivery config max_attempts (1..10, default 3) is pinned; effective current config and recipient still checked. Existing one-shot deliver() remains compatible with D1A tests, cannot bypass retry ledger. D2B must exclusively use bounded method. No client-controlled attempt number, delay or public endpoint.

Nonterminal history must be optional queued event then contiguous attempt_started/retryable_failure pairs in order with nondecreasing timestamps, within limit and prior backoff. Incomplete/inconsistent history fails closed for reconciliation. Backoff after failure timestamp: 60 seconds after attempt 1, 300 after 2, 900 after 3 and later. Before deadline return backoff/retry_at, no event or budget consumed. Disabled global switch leaves ledger untouched; due-date checks still apply. At retry, recheck owner, effective config, current recipient and semantic signal. Suppress stale initial at attempt 0; after previous failure at next prospective attempt number without attempt_started (no write attempted). Terminal sent/failed/suppressed replay does not consume new attempt.

## Transaction semantics
Outer Asset/Profile/Company/recipient/signal/delivery locks, attempt_started persists only with committed outcome. Nested DB transaction savepoint for inbox + sent. On known write failure (SQLSTATE class 22/23 or application RuntimeException excluding PDO/deadlock exceptions), require transaction nesting restored and PDO transaction active, append retryable_failure or terminal failed in outer transaction. Fixed reason code, no exception payload or credentials. On success, inbox UUID and sent remain atomic. Failed outcome never claims notification ID. Failure event write failure rolls back entire outer transaction. Unknown errors, deadlock, lost connection, rollback/commit ambiguity propagate instead of fabricating outcome; existing outer DB transaction retries for deadlocks. No guarantee that failure is recorded while DB is unavailable; worker infrastructure failure/recovery is D2B/D3. No external I/O. Savepoint behavior to be verified in MySQL test environment, cross-process concurrency E pending. No new schema, permissions, API or notification types.

Tests use actual resolver/collector and synthetic write/audit errors in MySQL DatabaseTransactions. Success, durable failure, exact backoff, terminal limit, pinned config, capped delay, revocation, disabled switch, unknown errors, audit rollback, legacy bypass, incomplete history, queued handoff. No scheduler or dispatch activated. Production worker timeout/retry_after, queue transport and role/tenant gates remain pending. Runtime not executed by assistant.

```bash
php artisan optimize:clear
php artisan test --filter=PreventiveReminderRetryTest
php artisan test --filter=DeliverPreventiveReminderTest
php artisan test
```
Full regression passed per user. No migration/reset/reseed.
