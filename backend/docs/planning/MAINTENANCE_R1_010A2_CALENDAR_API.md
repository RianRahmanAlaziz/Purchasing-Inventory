# MGA-R1-010A2 — Calendar publication API & resolver

Baseline A1: user-reported 660 passed / 6134 assertions (138.48s), 3c877f6. A2 full regression dilaporkan pengguna pada 5156309: 676 passed / 6315 assertions (107.20s). No new migration. No role grants or official holiday seed.

## Authorization
Read: maintenance.calendars.view + maintenance.vehicles.view-all-companies.
Write: maintenance.calendars.manage + maintenance.vehicles.manage-all-companies.
Active account middleware and Gate policy; Actions reauthorize inside transaction using fresh actor. No auto grant. Existing global scope remains provisional D-10/D-11; filter or default_company_id is not authorization. Register only definitions via ModulePermissionRegistrar if needed in authorized development environment, not production before release.

## API (prefix /api/v1/maintenance)
| Method | Path | Result |
|---|---|---|
| GET | /operational-calendars | paginated master, optional company_id |
| POST | /operational-calendars | create master and first version atomically, 201 |
| GET | /operational-calendars/{calendar}/versions | paginated versions newest first + audit |
| POST | /operational-calendars/{calendar}/versions | append future version, 201 |
| GET | /national-holiday-sets | paginated year/version summaries, year filter |
| GET | /national-holiday-sets/{holidaySet} | dataset detail |
| POST | /national-holiday-sets | publish snapshot, 201 |

GET page/per_page (1..100). Create calendar request example:
```json
{"company_id":1,"effective_from":"2027-01-01","reason":"Konfigurasi awal jadwal perusahaan."}
```
working_days optional only during create, default [1,2,3,4,5,6]. Version payload:
```json
{"effective_from":"2027-02-01","working_days":[1,2,3,4,5],"reason":"Perubahan hari kerja perusahaan."}
```
Dates examples only, must be in future local WIB at request time. Days ISO 1..7, list 1..7 unique, normalized ascending integer values. Version date must be later than newest published version, even if future. No same-day/backdate, replace/delete, or insertion before a scheduled future version. Duplicate submission returns 409 (natural-key conflict, not replay); read history before retry. 401/403 authorization, 422 invalid payload, 409 conflicting state. No version publishing for calendar missing initial version or soft-deleted owner.

Holiday publication example, **synthetic only, do not use as real national dataset**:
```json
{"year":2027,"effective_from":"2027-01-01","source_reference":"Referensi resmi yang telah diperiksa petugas (contoh placeholder)","verified_complete":true,"reason":"Publikasi dataset terverifikasi.","holidays":[{"holiday_date":"2027-01-04","name":"Contoh sintetis"}]}
```
Snapshot full year, dates unique and same year; effective_from same year and strictly future, append-only. Only national holidays, not collective leave automatically. verified_complete is explicit accepted attestation from authorized publisher, not independent external verification. Empty list allowed only explicitly with attestation and source; cannot infer accuracy/completeness from request validation. First set covers from effective_from, not prior days. No seed official dates, no external API. Source reference is stored text, never fetched by backend. Historical snapshot provenance uses publisher/time/reason/source and immutable rows.

## Integrity and resolver
Company -> calendar -> version locks, same Company parent as delete guard. Holiday year insertOrIgnore unique parent + current lock serializes publication. Transaction retries 3. Calendar version + audit atomic; holiday year + set + details atomic. Published rows only append via exposed API, no raw DB tamper-proof guarantee. Resolver internal ResolveOperationalCalendarDay::resolve(companyId,date), selects greatest effective_from <= date, national holiday override, nonworking day not_required, scheduled working day with missing/unverified holiday set unknown. No company-calendar fallback; date before first version unknown. Uses Asia/Jakarta. Does not evaluate vehicle eligibility, exemption, cutoff, or overdue. Existing preview unchanged.

## Test
```bash
php artisan optimize:clear
php artisan test --filter=MaintenanceOperationalCalendarApiTest
php artisan test
```
16 feature tests: auth/scope, calendar default/version/history/conflict/local midnight, validation/spoof, holiday publication/validation/versions, resolver historical/sunday/unknown, rollback audit & details. Full regression 676 passed dilaporkan pengguna; serial on purchasing_test. Independent concurrent publisher tests still required at F (not claimed tested here). No new schema. B enrollment/PIC next after runtime passes. Open: calendar correction/cancellation of future version, cuti bersama, internal holidays, source review, D-10/D-11, GA sign-off, audit production, release. No production deploy.
