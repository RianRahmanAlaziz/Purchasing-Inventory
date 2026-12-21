# MGA-R2-005B1 — Inspection history and document validity evaluator

R2-005A user reports 931/8694 (154.80s) on eeffda1. 7 schema cases and 40 unit cases passed per user: 978/8871 (155.18s) on 9c8049b.

## Schema
maintenance_document_checks: requirement_id, rule_version_id (same requirement composite FK), optional document_version_id (same requirement composite FK), actual WIB check_date, result, evidence_reference, notes, checked_by, created_at. Rule unique(requirement_id,id) added for FK. Decision table: requirement_id, check_id, checked_by (composite same proposal maker), approved/rejected, decided_by distinct actor, decided_at, nonblank reason; one final decision per check. Pending derived from no decision. Restrictive FKs, immutable ordinary Eloquent model events, destructive rollback guard before DDL. Raw/quiet/bulk writes bypass model immutability. No automatically created checks on upload/renewal. No schema-level assurance of actual rule approval, document approval, date chronology, eligibility, evidence authenticity or actor permissions; B2/transactional Actions must enforce those. No idempotent submission Action yet.

Technical result vocabulary: satisfactory (requires document reference), issues_found (completed inspection can report missing/expired document), unable_to_verify (incomplete inspection). Independently approved completed observations may establish periodic baseline; issues do not establish validity, and inability to verify returns unknown. No check approval may alter document validity. Future resolver must choose latest independently approved actual check date (tie policy fail closed for inconsistent same-day evidence), preserve issue result, and must not silently ignore a newer unreliable approved observation. Pending/rejected not treated as verified checks. No actual reset or current version pointer stored. This vocabulary and incomplete-inspection handling are implementation choices under confirmed D-04, not formal GA SOP.

## Pure evaluator
EvaluateDocumentValidity::evaluate(?array rule, ?array document, ?array check, CarbonImmutable asOf). Caller must supply trusted independently approved applicable/effective rule, selected accepted document version and verified check snapshot. No DB reads, authorization, current/historical selection, evidence review, upload, notifications or mutations. Unknown applicability/no rule -> both unknown; independently approved not_required -> both not_required. Required/no selected approved doc -> missing; B2 distinguishes pending/rejected/ambiguous lineage and not-yet-effective renewal. Missing/invalid actual start/end -> unknown. Date-only inclusive WIB, actual expiry next midnight; exact UTC start inclusive/end exclusive, consistent source-local date and valid PHP timezone identifier, warning target date in WIB. End exact instant reached -> expired even same day; before instant on expiry WIB date -> expires_today. Actual start not reached -> not_yet_valid. Known reached deadline wins over bad warning config. No legal interpretation or automatic expiry calculation. Independent check: last approved completed actual WIB date + calendar months no overflow; exact day due, next day overdue; no workday postponement. Config warning integer 0..65535, check lead <28*months. Missing check/invalid result/date/interval -> unknown. Missing expiry does not hide check due and vice versa. Expiry status never affected by check; check never reset by document renewal. Rule selection/pinning and prospective changes not solved by pure evaluator: B2 must prevent prospective interval change erasing outstanding overdue, preserve history and ensure valid rule at check date, handle future renewal/invalid lineage/asset owner, exact timestamps. Until then no HTTP claim of live validity.

No API, permission definition/grant, notification, stock/finance or WO changes. R2-006 private storage/transactional authorization, R2-007 reminders. Actual evidence authenticity, GA formal approval and D-10/D-11 still pending.

## Run serial development and purchasing_test
```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan test --filter=MaintenanceDocumentCheckSchemaTest
php artisan test --filter=EvaluateDocumentValidityTest
php artisan test --filter=DatabaseSeederTest
php artisan test
```
No fresh/reset/reseed; no production merge/deploy. Runtime not executed by assistant; full regression passed per user.
