# MGA-R2-007C1 — Reminder configuration publication

B passed per user: 1144 tests / 10947 assertions / 225.94s on ab47de9. A–F confirmed; formal GA and D-11 remain open. Split C into C1 config publication, C2 actual signal/recipient/delivery intent, C3 HTTP and histories. 12 tests passed per user: 1156 / 11073 assertions / 172.85s on 82bb229.

## Permissions (registered only)
maintenance.preventive-reminders.config.view: active eligible account + global vehicle view.
maintenance.preventive-reminders.config.manage: config view + global vehicle manage.
maintenance.preventive-reminders.receive: active eligible account + existing global service schedule and document monitoring view. Conservative temporary rule: even PIC needs existing authorized read scope before receiving, not an automatic grant or proof of owner-PT membership. Explicit per-PT GA mapping is an instruction to select among authorized users, never an entitlement to data. D-11 must be resolved before narrow tenant/PIC-only access or production rollout. Account eligibility matches EnsureActiveAccount (active web role or active employee). No implicit grants.

## Publication
PublishPreventiveReminderConfig::publish(companyId,data,actor) returns row/replayed. Strict payload effective_from, enabled, max_attempts 1..10, ga_user_ids distinct list max 100, reason. Server stamps publisher/UTC and fixed in_app, Asia/Jakarta, 08:00, 7-day repeat. Enabled requires at least one eligible GA; disabled may use empty list. All mapped recipients checked even when disabled. No inferred default company, roles, automatic receiver. Lock Company then fresh actor and recipient rows; reauthorize, transaction retry 3; full config and mappings commit together. Future reminder Action locks must coordinate same company row, avoid lock order cycles with existing Asset/Profile workflows. Same PT/date + same publisher/normalized payload is idempotent replay (canonical sorted recipient IDs, typed scalars, trimmed reason); other changes conflict. No separate UUID; identity is PT/date. Replay acknowledges history, not current recipient eligibility, no permission grants. New versions strictly later than today WIB and latest published effective date; disable by new future version, no retroactive rewriting. This means immediate emergency shutdown or replacing a scheduled future version is not implemented; operational global kill switch before scheduler activation and future correction SOP remain release gates. No deletion/edit. No self-approval requirement added because approved A–F did not define configuration maker-checker; publishing is separately authorized/audited.

ResolvePreventiveReminderConfig::resolve(companyId,asOf) is internal read-only query returning status missing/invalid/disabled/enabled + reason_code and version. Current effective date WIB; newest effective row selected; fail closed on retroactive publication, future publication, inconsistent policy or empty enabled mapping. Do not fall back from malformed newer history. Future versions not selected. It does not authorize recipients or claim delivery; C2 must revalidate active user, role, permissions, current owner, active PIC and config at intent creation, D again at delivery. No automatic send at effective time. No HTTP routes yet, no inbox changes or notification data. Existing purchasing and manual operational reminders unchanged. Same-stage re-entry, repeat after successful delivery, failure/manual review, outbox and concurrency gate remain C2/D/E.

## Tests
12 MySQL integration cases with DatabaseTransactions, purchasing_test guard, explicit isolated roles and synthetic companies/users, effective boundary WIB, no dispatch, config replay, strict input, recipient and publisher permission, fail-closed history and rollback. Runtime not executed by assistant. No production change.

```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan test --filter=PublishPreventiveReminderConfigTest
php artisan test --filter=DatabaseSeederTest
php artisan test
```
Full regression passed per user. No migrate:fresh/reset/reseed.
