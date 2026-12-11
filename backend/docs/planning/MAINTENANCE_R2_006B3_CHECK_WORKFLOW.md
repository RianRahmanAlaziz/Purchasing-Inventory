# MGA-R2-006B3 — Periodic document check workflow

B2 user report 1056 tests / 9712 assertions / 216.55s on 3296940. 16 integration tests passed per user: 1072 / 9900 assertions / 161.46s on a4dffa6.

Two migrations: nullable global unique UUID and fingerprint pair on check proposals (legacy both null, portable length CHECK, rollback refuses used keys); define maintenance.documents.checks.submit and maintenance.documents.checks.decide without grants. Model hides keys. Existing active account, document view and global vehicle manage required. Linked document additionally requires download permission for maker and approving reviewer, not rejection. No self approval/rejection.

ManageDocumentChecks::submit(requirementId,data,actor) and decide(checkId,approve,data,actor) return row/replayed. Strict payload: rule_version_id, present nullable document_version_id, actual check_date, result, evidence_reference, notes, UUID. Trim text; strict unknown keys. Date >=1000 and no future WIB. Server stamps checker/decision time. Global canonical key actor/requirement/payload; reauthorize prior to replay, 1062 key race retry. Immutable decisions, same reviewer/outcome/reason replay, different conflict. DB transactions retry 3, common Asset -> Profile -> Requirement -> Check (decision) -> actor lock order; no external writes. Approve revalidates, reject stale/inactive candidate with reason.

Validate actual inspection using existing read-only resolver at end of actual WIB day capped by recorded_at, not decision date. Date-only precision cannot prove exact moment of inspection; same-day evidence known by recording time allowed, later approval cannot supply retrospective proof. Historical requirement/rule must be approved effective required on actual day; current applicability required and no intervening exemption/unknown, current asset eligible. Linked doc must be selected started approved version with known validity at observation, not future/unapproved/foreign or unknown. Satisfactory additionally requires known valid/expiring soon/expires today and linked document. Issues_found or unable_to_verify may omit link (e.g. missing evidence). This is metadata observation, not file verification again: no check-specific upload, no automatic evidence authenticity, no new file audit. Human must review actual evidence; separate document approval requires verified bytes. Current owner applied; not historical ownership reconstruction.

Conservative chronology: one approved observation per requirement/date through locked Action; approved newer/same-day date blocks approval/submission of older/equal date, competing pending allowed, stale candidates reject. No added DB unique approved-day constraint; raw legacy writes can still conflict and resolver fails closed. Same-day reinspection and backfill of older approved observations need explicit reconciliation/SOP; no silent overwrite. Pending and rejected don't reset. Completed satisfactory/issues_found establish next deadline only after approval; unable_to_verify makes check unknown, no new deadline. Rule pinned to actual check date, future interval change only at next verified completed observation. No explicit previous due snapshot ledger beyond immutable historic dates/decisions, no closure of issues. Validity and expiry unchanged.

Integration tests use committed fixture with fake private disk and actual existing evidence Actions, serial purchasing_test, ID scoped cleanup; no cross-process race tests yet. No REST routes, automatic notification, new grants, per-PT enforcement, production deploy or changes to stock/Purchasing/Finance. B4 HTTP APIs, B5 independent race/regression, R2-007 reminders. Formal D-04/D-10/D-11, orphan reconciliation and file safety release gates remain pending.

## Run serially from backend
```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan test --filter=ManageDocumentChecksTest
php artisan test --filter=DatabaseSeederTest
php artisan test
```
No fresh/reset/reseed or storage:link. Runtime not executed by assistant; full regression passed per user.
