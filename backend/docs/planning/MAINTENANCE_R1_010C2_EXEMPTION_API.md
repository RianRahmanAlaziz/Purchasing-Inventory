# MGA-R1-010C2 — Vehicle Exemption API

Baseline C1 user report: 706 passed / 6593 assertions (129.47s) on db5d099. Target 722 (16 new tests), runtime pending. No migration.

## API
Prefix /api/v1/maintenance.
| Method | Path | Permission addition |
|---|---|---|
| GET | /vehicle-exemptions | maintenance.exemptions.view |
| GET | /vehicle-exemptions/{exemption} | maintenance.exemptions.view |
| POST | /vehicle-exemptions | maintenance.exemptions.request |
| POST | /vehicle-exemptions/{exemption}/approve | maintenance.exemptions.decide |
| POST | /vehicle-exemptions/{exemption}/reject | maintenance.exemptions.decide |

Read requires existing vehicle view + view-all-companies, write requires vehicle manage + manage-all-companies; active user, Gate and transaction authorization. No role grants. D-10/D-11 still open; global scope is not final PT isolation. GET list filters vehicle_profile_id, owner company_id, status, date (inclusive overlap), page/per_page 1..100; detail includes audit. Request:
```json
{"vehicle_profile_id":7,"from_date":"2027-01-04","to_date":"2027-01-06","reason":"Kendaraan sedang servis di bengkel."}
```
Decision: {"reason":"Hasil pemeriksaan petugas berwenang."}. Dates/IDs illustrative. Actor, timestamps and status server-owned. Request 201; decision 200; unauthorized 401/403; invalid payload 422; conflicts 409; missing resource 404.

## Invariants
Request and approval require active vehicle, odometer/both, active owner PT, eligible enrollment covering entire date range with owner calendar; no need to prove each date is a working day (D applies calendar/holiday and eligibility first). No past inference. Both request and approve must occur before or at inclusive 16:00:00 WIB on start date. Later approval is rejected, not shortened automatically; rejection may close expired request. No self-decision (including rejection, conservative implementation), even with both permissions. requested -> approved/rejected terminal; no edit/delete/revoke/extend. Pending overlap permitted, any approved overlap inclusive rejected on request and approval. Adjacent nonoverlap allowed. Repeated terminal decision returns 409, not idempotent replay. No arbitrary maximum duration imposed; review duration/category and revocation with GA before release.

Asset -> Profile -> Exemption, enrollment current reads under parent locks; reauthorize and recheck status/eligibility/cutoff under transaction. Audit before/after snapshot in same transaction. Rejection does not need current eligibility so old requests may close. Resolver ResolveVehicleExemption checks approved, range, distinct actors, decision <= as_of, cutoff and chronology; null on ambiguity. Resolver evidence only, no official daily compliance yet, must use calendar/enrollment in D. No changes to meter, stock, enrollment or existing preview.

## Tests
```bash
php artisan optimize:clear
php artisan test --filter=MaintenanceVehicleExemptionApiTest
php artisan test
```
16 feature tests, target 722. Auth/scope, pending, payload, interval eligibility, cutoff, self-decision, approval/rejection, overlap, state recheck, terminal, pagination, audit rollback, unrelated table invariants. Serial purchasing_test. No migration or seeder. Independent concurrency still F; full regression has not been run by assistant. No production deploy, GA sign-off, final RBAC/tenant scope or lifecycle policy approval. Next D Compliance Engine after runtime passes.
