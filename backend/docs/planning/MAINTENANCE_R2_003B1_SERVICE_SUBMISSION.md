# MGA-R2-003B1 — Immutable candidate service evidence

A baseline user report 854 passed / 7714 assertions / 156.82s, 47dd63c. 10 feature cases passed: user reports 864 passed / 7806 assertions (129.12s) on 761a2c3. Development/test only.

## Why split
B1 is maker submission, not verified service. B2 will append an independent decision and, only on approval, create verified evidence and atomically close/open cycles. No decision can be fabricated by supplying verifier ID. Pending is implicit until B2 decision exists, not a mutable status. No endpoints registered. Candidate source verified_service is a proposed actual-service classification, not verification.

## Schema and Action
maintenance_service_submissions has immutable payload, expected effective version and expected open cycle (nullable for initialization), same-plan composite restrictive FKs, source, service date, optional exact decimal snapshots and reading references, required evidence reference and notes, server submitted_by/created_at, global UUID/fingerprint. Added composite unique on cycles, guarded rollback. Model-level guards, not raw-SQL immutability. Permission definition maintenance.services.submit registered with no grants; require active actor, existing vehicle global view/manage, meter view plus submit. D-11 provisional global scope, no per-PT grant assumed.

SubmitServiceEvidence::submit(int planId,array data,User actor): array{row,replayed}. Auth before validation and fresh actor reauthorization under locks Asset -> Profile -> Plan -> children (company/actor shared reads). Expected version is latest published, effective at submission local date, expected cycle current open ID; previous cycle rule remains pinned. B2 must recheck both. Same payload/key/actor/plan replay canonical, mismatches conflict; no duplicate submission for same key. Different keys can submit competing evidence; B2 must guard against stale/double acceptance. Reject inactive assets/owner, unsupported current meter modes, future date, bad references, cross-profile/type, differing snapshot, different WIB date, unreliable/future timestamps. Source historical_service/commissioning only on no existing record or cycle; current cycle requires actual new service candidate with strictly later date. Same-day repeat service (date-only evidence) and meter replacement/reset need separate review. Manual snapshots without reading IDs and missing meter allowed as unverified documentary candidates only; B2 must enforce sufficient evidence before replacing a known obligation. No implicit zero. This does not prove evidence is authentic, nor that service occurred. Evidence reference is text, not automatic file/network access. No due or cycle write, no stock, finance, meter updates, automatic WO, notifications or grant. Replay before state recheck but after authorization, no claims of complete concurrent role revocation protection.

## B2 remaining
Independent authorized verifier recorded by server, rejection audit, candidate immutable decision unique, revalidate current evidence and version/cycle, actual service eligibility, same-profile chronology, meter correction/reconciliation, snapshot prior due result and preserve history; atomic create evidence + close/open + audit, idempotent decision and race/rollback tests. No approval of commissioning/legacy policy, missing active-cycle evidence, same-day service, standalone WO/role mapping or cycle tightening assumed. D-10/D-11/formal GA and production gates remain pending. No merge/deploy.

## Run
```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan test --filter=SubmitServiceEvidenceTest
php artisan test --filter=DatabaseSeederTest
php artisan test
```
Dev/test only, serial, no fresh/reset/reseed. Runtime not executed by assistant; user reports full regression pass.
