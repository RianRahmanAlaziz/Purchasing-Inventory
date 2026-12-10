# MGA-R1-010D2 — Compliance query/API

Baseline D1 745 passed / 6849 assertions (112.51s), user report on e704b42. Full regression user report: 759 passed / 6965 assertions (104.39s) on bba5336.

GET /api/v1/maintenance/operational-control/compliance?date=2026-12-10&company_id=1&obligation_status=overdue&per_page=15&page=1

Date required, WIB fixed; optional timezone only Asia/Jakarta. As-of server time, no future date. Company filter on effective enrollment calendar owner, fallback current owner if enrollment missing; not tenant authorization. Status filter accepts seven D1 statuses. Page 1..1000000, per_page 1..100. Gate requires active account and existing vehicle view, global vehicle view, meter view, operational.view. No grants. Existing preview remains unchanged.

Historical candidates: any enrolled profile or current vehicle with odometer/both, including inactive; exclude profiles known created after obligation day or as-of. Legacy absent effective enrollment remains unknown, even before auto enrollment begins; no retroactive obligation. Enrollment decides eligibility, linked calendar decides working day, verified holiday attestation required on working day. No current activity inference. Exemption uses C2 resolver. Meter timestamps use original created_at; latest_daily_reading is informational, not an as-of snapshot of corrected value. Calendar reason surfaced. PIC for obligation date and current follow_up_pic separately, availability current account state. Candidate only overdue + active assigned current PIC; no reminder send/record/count until E. Historical calendar owner and current master owner exposed separately. No production data verification.

Exact filtering and pagination use bounded candidate batches, final filters before slicing, stable profile ID order. DB read transaction; consistency depends on isolation configuration. Per-profile resolver queries and full scan for exact total intentionally reused for correctness, not optimized SQL status filter; benchmark fleet scale and improve at F before release. No arbitrary data caps, no materialized daily status. No database writes/migrations, no frontend change. D-10/D-11, lifecycle, official holiday data, GA sign-off, concurrency/release remain open.

Run:
```bash
php artisan test --filter=MaintenanceComplianceApiTest
php artisan test
```
Serial purchasing_test. No assistant runtime verification.
