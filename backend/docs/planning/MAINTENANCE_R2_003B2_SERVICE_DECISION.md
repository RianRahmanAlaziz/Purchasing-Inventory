# MGA-R2-003B2 — Independent service decision and atomic cycle reset

B1 user reports 864 tests / 7806 assertions / 129.12s on 761a2c3. 12 additional feature cases passed; user reports 876 passed / 7927 assertions (131.43s), 35c4845. Development/test only.

## Schema and authorization
maintenance_service_decisions: unique submission, immutable approve/reject, verifier/time/reason, same-plan restrictive links to submission/service record/successor, unique record/successor, previous_due JSON. Rejected has no record/cycle/assessment. Model guards ordinary update/delete, not raw/quiet/bulk SQL immutability. Composite index on submission; rollback guarded. New web permission maintenance.services.decide is definition only, no grants; existing global view/manage/meter view required, active verifier, no maker self-approval or self-rejection. D-11 remains provisional global access. No endpoint.

DecideServiceEvidence::decide(int submissionId,bool approve,array data,User actor): array{row,replayed}. Strict reason only, normalized trim. Natural idempotency unique decision/submission: same actor+decision+reason replay after reauthorization; conflicting decision fails. Parent locks Asset -> Profile -> Plan -> submission/decision/children, transaction retries 3. Approval rechecks current published effective version and open cycle, active asset/company, actual date strictly after prior baseline, candidate source, mode, meter snapshot, linked reading correct profile/type/day/current value/timestamps, correction after submission, prior linked baseline discrepancy and date-neighbor chronology. Rejection allowed even for stale/inactive asset for authorized verifier, no cycle change. Candidate source commissioning cannot be approved until policy; historical/actual-service initialization can be approved with documentary evidence by authorized verifier; missing meter remains null and corresponding trigger unknown, not assumed zero. Active closure requires meter evidence for prior/new triggers and retains any known baseline meter; manual documentary snapshot is not proof of authenticity, verifier accountable. No same-day repeat or meter replacement/reset. Corrections with same-second unchanged final values are not independently detected; full reconciliation policy pending.

On approval record copies immutable submitted evidence, server maker and verifier/time; prior cycle pinned version unchanged, close links record, successor pins version effective at verification date and uses actual service date/meter baseline. Previous_due assessment uses old pinned rule and service snapshot on actual service date (not verification date or complete historical crossing history); preserves known lateness at serviced meter/date; no claim of reconstruction of historical overdue if data later corrected. Atomic decision insert is audit; injected failure after successor insert rolls back all. No service performed proof from text alone; authorized human verifies supporting evidence. No WO closure integration yet, no automated approval, stock, finance, operational KM or notifications. Existing pending submissions are not auto-approved. No new API, grant or merge/deploy.

## Remaining
Publication policy: new versions must not delay active due targets; shorter interval/current-cycle tightening still unresolved; current engine pins version, not automatic tighter trigger. D-10/D-11 and formal GA signoff, commissioning/legacy evidence rules, trusted file upload, meter corrections/rollover, current evidence resolver and stale reading, WO atomic linkage and verification, concurrency independently tested in R2-004C. B2 does not finalize these gates. Tests use synthetic fixtures; sequential competition and injected rollback, not separate-process race proof.

## Run
```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan test --filter=DecideServiceEvidenceTest
php artisan test --filter=SubmitServiceEvidenceTest
php artisan test --filter=DatabaseSeederTest
php artisan test
```
Development/test databases only; serial; no migrate:fresh, reset or seeder. Runtime not run by assistant; user reports full regression passed.
