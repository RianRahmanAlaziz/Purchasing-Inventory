# MGA-R2-007B — Preventive reminder history and configuration

A passed per user 1132 tests / 10802 assertions / 224.22s on 245a213, recorded 67de313. User confirmed A–F 11 Dec 2026. Formal GA and D-11 scope sign-off remain open. RPD FR-04/05 basis; schema is technical proposal, not manual wording.

## Confirmed policy
Designated GA per owner PT plus active vehicle PIC; in-app only initially; scan daily 08:00 Asia/Jakarta including holidays; once per stage per recipient/channel, repeat overdue/expired every 7 calendar days; missing/unknown manual follow-up; queue after commit, bounded retry and failure history. No production activation in B. Existing R1 manual operational reminders and Purchasing notifications unchanged.

## Schema
- maintenance_reminder_config_versions: company and unique effective date, enabled defaults false, confirmed channel/timezone/scan_time/repeat_days fixed by row-local checks; max_attempts default 3, allowed 1..10 (technical choice); publisher/time/reason. No default rows; future config publication must be atomic with complete GA mapping, prospective dates and special permission. Config disable uses new version. No automatic recipients.
- maintenance_reminder_ga_recipients: explicit user membership per config version, unique config/user. Existing PIC assignment reused, not copied. No guessing from default company, role or all admins.
- maintenance_reminder_signals: immutable first observed signal metadata, SHA256 length + unique hash and natural identity uniqueness for service plan/cycle, requirement/document version, requirement/check; typed nullable FKs and shape CHECK; same profile/asset/source constrained via six additional parent unique keys. owner_company_id historical snapshot, not FK to mutable current ownership. Details JSON internal only; no storage secrets, later Action only accepts projected allowlist. Current validity, approved evidence, hash recomputation and ownership are Action checks.
- maintenance_reminder_deliveries: immutable recipient/channel/slot intent, unique signal+recipient+channel+repeat_slot across configs. Slot 0 initial stage; positive only overdue/expired. Same company config and signal scope, GA source mapped to config/user, PIC source must match profile/assignment/user, both may be present to dedupe same person. Scheduled_for is local date, created_at UTC. Actual active recipient, current effective assignment/config, valid company scope and seven-day interval enforced in later Action. No mutable send status; derive from events.
- maintenance_reminder_events: append-only queued, attempt_started, retryable_failure, sent, failed, suppressed; blocked_no_recipient signal-level event (one per WIB day, no delivery). Unique per delivery/event/attempt, outcome per attempt and terminal result slot. Sent requires UUID snapshot, other results cannot claim notification ID. No FK to existing notifications because inbox retention separate; later in-app delivery must atomically create actual inbox row and sent event with deterministic ID, no fictional delivery. Row-local checks do not enforce event order, existence of prior attempt, max_attempts matching config, repeat cadence, actual send or queue handoff. These are explicit C/D gates. No retry after terminal without new approved policy; same-stage re-entry retains grouping identity. Repeat slot semantics proposed: initial successful delivery, subsequent successful deliveries spaced at least 7 local calendar days; no backfill burst. Finalize in C/D, including failed initial delivery and reassignment. 
All models guarded and ordinary Eloquent update/delete refused. Raw/bulk writes bypass model guards; restrictive FKs and CHECKs supplement but not replace controlled Actions. Down checks all new tables empty before dropping any (MySQL DDL non-atomic). Portable LENGTH checks for SQLite seeder; MySQL is authoritative for constraints. No new permissions, routes, inbox changes, jobs, scheduler, seed or file access. Existing NotificationController filters PurchaseOrderNotification::TYPE; Maintenance inbox integration later must remain isolated and authorize current recipient scope. No legal expiry inference, no stock changes.
 
## Tests
12 MySQL schema tests with DatabaseTransactions and purchasing_test guard: no implicit rows, defaults and versioning, policy CHECK, GA mapping, source identity, service scope, dedupe, recipient binding, blocked history, attempts and terminal slots, wrong signal, immutable history/down refusal. Schema fixtures are synthetic, including sent UUID without actual inbox row; not proof of delivery. C/D must prove real transactional delivery, no duplicate, revalidation, retry, failure, and fresh authorization. Runtime not executed by assistant.

Run serially from backend:
```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan test --filter=MaintenancePreventiveReminderSchemaTest
php artisan test --filter=DatabaseSeederTest
php artisan test
```
User reports full regression passed: 1144 tests / 10947 assertions / 225.94s on ab47de9. All 12 schema tests passed per user. No migrate:fresh/reset/reseed. Formal GA/D-10/D-11 and production gates remain pending.
