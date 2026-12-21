# MGA-R2-004B2 — Service evidence and verification API

B1 user report 898 passed / 8177 assertions / 126.66s on 667455b. 12 API cases passed: user reports 910/8347 (138.32s) on 3605dd3.

## Contract
Prefix /api/v1/maintenance; auth:sanctum and EnsureActiveAccount. Eight routes:
- GET /service-submissions (global queue; plan_id/company_id/vehicle_profile_id/status optional).
- GET/POST /maintenance-plans/{plan}/service-submissions (GET optional status).
- GET /service-submissions/{submission}
- POST /service-submissions/{submission}/approve and /reject
- GET /maintenance-plans/{plan}/service-records
- GET /maintenance-plans/{plan}/service-cycles (optional open/closed status).

List page 1..1000000, per_page 1..100. Pending = no decision; approved/rejected derived from immutable decision; filters before SQL pagination, submissions ID desc, records service date desc/id desc, cycles opened_at desc/id desc. No historical as-of list guarantee; concurrent list counts/pages can change. Existing global vehicle view + global scope + meter view + new maintenance.services.view. Separate from schedule view, no auto grants. HTTP writes also require history view plus existing action submit/decide (and global manage); independent verifier. Existing Actions recheck write authorization and data under parent locks; new history-view check at HTTP entry only, not a claim of atomic concurrent permission revocation. D-11 provisional global access; company filter not authorization. No maker-only visibility restriction invented; explicit global history permission is privileged.

Submit payload uses existing Action rules including expected_version_id, expected_cycle_id explicit nullable, actual service_date, source, optional exact meter snapshots/references, evidence_reference/notes, UUID. Approve/reject accepts reason only; strict unknown fields rejected; 201 first write, 200 same replay (submission replay shows current decision), 409 stale/conflicting, 401/403/404/422 normal framework/Action handling. No PATCH/delete. No manual status, verifier, actor or reset inputs. Decision response includes immutable previous_due, record and successor IDs; history links to decision where available; legacy raw fixtures/records without decision show null, not retroactive audit fabrication. Explicit response fields; no fingerprint/key/user object. Text evidence reference is not an upload/download or verified file; treat as potentially sensitive and grant view only to authorized staff. No external URL dereference. No modifications to Actions, cycle calculation, inventory/finance, WO, reminders. Separate migration registers one permission definition; no role assignment. Dev/test only. Remaining active tightening, evidence authenticity/commissioning, corrections, tenant scope, C separate-process concurrency/performance, D-10/11 and GA formal gate. No main merge/deploy.

## Run
```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan route:list --path=service-submissions
php artisan test --filter=MaintenanceServiceEvidenceApiTest
php artisan test --filter=DatabaseSeederTest
php artisan test
```
Serial development/test only; no fresh/reset/reseed. Runtime not executed by assistant; user reports full regression passed.
