# MGA-R2-003A — Pure preventive due engine

Baseline user report 807 passed / 7508 assertions / 132.93s, a94b3a1. 47 unit cases passed in user-reported full regression 854 passed / 7714 assertions (156.82s), 47dd63c. No migration, grants, endpoints, writes, stock/finance changes or automatic reminders.

## Contract
EvaluateServiceDue::evaluate(array $rule, ?array $baseline, array $current, CarbonImmutable $asOf): array. Caller supplies the immutable pinned cycle version (NOT latest version), verified baseline service_date (local WIB Y-m-d) and baseline meter snapshot, latest trusted as-of meter values for correct profile and type. Fixed-point strings matching DECIMAL(18,3), null means missing or not reliable. This pure evaluator does not validate source identity, reading timestamps, verifier or permissions, and does not itself fetch any rows. Future resolver must handle time ordering, correction evidence, current account and company access, missing/stale data policies and historical/as-of scope. No baseline/date invalid -> unknown on enabled triggers; no trigger -> unknown; meter reversal -> unknown; no implicit zero. Explicit verified zero is valid.

Integer thousandths (64-bit PHP; no float), reject out-of-range targets, exact warning/due boundary. KM maximum 10000. Calendar uses Asia/Jakarta and calendar months without overflow; due whole day, overdue next day including weekends; no workday shifting. Null warning = no early warning (defaults to be set by publication Action). Invalid interval/lead fails closed; a proven reached target is not masked by bad warning or another unknown trigger. Combined OR status precedence overdue > due > unknown > due_soon > normal; per-trigger reason, target/current, signed remaining_meter (calendar null). This is computed status at supplied evidence, not a persisted due history.

## Open gates
- R2-003B: verified service evidence acceptance, same-profile/type/timestamp, maker/verifier, audit, idempotency, parent locks Asset -> Profile -> Plan -> Cycle, close + new cycle atomic, service history and preservation of overdue evidence. No auto reset from daily input or unverified WO. D-10/D-11 scope and permissions still pending; formal sign-off and release blocked.
- Current cycle tightening on version publication: do not silently extend or hide overdue. Pinned rule alone does not capture historical crossing if readings corrected; resolver/reconciliation and event evidence required. Shorter intervals and existing cycles need explicit policy before publication API. No meter reset/rollover assumed. No stale-reading time limit invented.
- D-04 separate review for documents. No deploy or merge.

## Run
```bash
php artisan optimize:clear
php artisan test --filter=EvaluateServiceDueTest
php artisan test
```
Serial testing only. No migration/seed. Runtime not run by assistant; full regression passed per user.
