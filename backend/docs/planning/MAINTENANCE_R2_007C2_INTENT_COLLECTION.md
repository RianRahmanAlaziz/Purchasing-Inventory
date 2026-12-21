# MGA-R2-007C2 — Transactional reminder intent collection

C1 passed per user: 1156 tests / 11073 assertions / 172.85s on 82bb229. 13 added integration cases passed per user: 1169 tests / 11202 assertions / 209.20s on 8c88252.

CollectPreventiveReminderIntents::collect(profileId) internal trusted system method, no actor impersonation or public HTTP trigger. Caller must be authorized internal scheduler/orchestrator; never bind this method directly to route. Server clock only. Asset/Profile exclusive then Company shared locks, align existing profile writes and company config publication; lock recipient rows in ID order and existing signals/deliveries/events; DB transaction retry 3. Company deletion/other lock-order races and role pivot changes need E tests. Normal entry top-level transaction, first consistent read after roots locked; do not call inside previously established stale snapshot. Read actual direct service and document resolver, no client candidates, no new business calculations. Active vehicle/heavy equipment current profile only, configuration enabled, scan eligible at or after 08:00 WIB (not a scheduler, permits late catch-up). No inactive, missing/invalid/disabled config or unknown/missing obligation signal. Current-stage only, no backfill skipped stages. Existing approved legacy metadata used per resolver; production evidence reconciliation remains gate.

ResolvePreventiveReminderRecipients uses explicit GA membership for effective config plus latest effective prospective PIC assignment. Explicit removal or invalid/latest inactive PIC never falls back. Existing PIC assignment only covers eligible odometer vehicles through existing workflow; heavy equipment GA remains supported, new heavy PIC scope not added. Check fresh user active/eligible role or employee and existing global read/receive permissions, no automatic grant. Both sources retained for same user. D-11 company entitlement and recipient revalidation before actual send required. If none eligible, append one blocked_no_recipient per signal/WIB day, no delivery. If eligible later, allow first slot without deleting blocked history. No recipient inference from role or default PT.

Signal immutable first observation, existing key identity checked; natural unique/FKs from B. One pending intent per signal/recipient/channel/slot across config changes. New recipient gets slot 0. Nonrepeat stages once per stage; expired/overdue next slot only after last terminal sent event and at least 7 WIB calendar days from event date. Calendar-day semantics not 168 hours. No burst for missed scans; previous pending/failed/suppressed blocks repeat, manual review required; same-stage reentry retains key. Actual queue and retry transition checks in D; no auto cancellation of existing stale intents here. No queued or sent event written at collection; pending delivery is durable outbox. Worker must re-resolve current state/recipient/config and suppress stale intent; deterministic in-app row plus sent audit atomically. No production scheduler, kill switch or queue integration until D. No new migrations, permissions, HTTP or stock changes. 

Tests use actual resolvers with synthetic metadata and rollback fixtures; repeat tests synthetic terminal ledger events are NOT proof of inbox delivery. E cross-process concurrency, production scope, kill switch and throughput remain pending. Runtime not executed by assistant.

```bash
php artisan optimize:clear
php artisan test --filter=CollectPreventiveReminderIntentsTest
php artisan test
```
No migration/reseed/reset. Full regression passed per user.
