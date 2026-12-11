# MGA-R2-006B5B — Monitoring performance and final regression

B5A passed per user: 1104 tests / 10579 assertions / 243.50s on cfe0bf6. Three added cases passed per user: 1107 tests / 10737 assertions / 263.07s on fd9b4a9. Existing resolver tests also compare full outputs of both read paths.

## Query design
ListDocumentMonitoring scans current roster in chunks of 100 profiles inside existing report transaction. ResolveDocumentMonitoring::resolveBatch explicitly loads asset, relevant requirement slots, approved rule/document/check histories whose decisions are at or before the fixed UTC cutoff and their decisions. Includes approved records with impossible creation chronology for existing fail-closed logic. Correlated EXISTS flags preserve pending/visible document semantics without fetching every pending/rejected candidate. No shared cache, no reuse in write Actions. Existing single-profile resolve() still queries fresh histories and uses the same evaluation logic. Owner lookup in batch uses loaded profile relation; current ownership only. Same stable profile ID/type order, exact status filtering before pagination, bounded page buffer, unchanged response fields. Missing requirements stay unknown. No file reads on report. Batch size bounds profile count, not total history rows; large histories, many concurrent requests and actual production workload still need load tests/index review. Snapshot consistency depends on database isolation; no historical reconstruction or guarantee across HTTP pages.

## Benchmark and regression
Synthetic 120 profiles in one PT, 120 required KIR rules, 60 expired approved metadata versions, 60 pending, 120 verified checks, 360 absent slots. Rollback fixture restricted to purchasing_test, no actual files. Three measured report calls (filtered page 6 crossing batch boundary, unfiltered page 48 of 480 slots, pending KIR page 6), each budget <=24 logged database queries; expected approximately 18 selects on this fixture, not a measured claim. Prints query count and elapsed ms; no machine-dependent latency assertion. Existing 17 resolver cases exercise parity via common helper (missing requirement also covered by existing HTTP and benchmark tests). New parity cases ensure future-created approved evidence is not silently discarded and decision as-of vs pending visibility preserved. Full suite includes existing HTTP and independent concurrency tests. No changes to schema, permissions, approval, storage or notification. D-04/D-10/D-11, actual malware scanning/retention/orphan recovery, storage hosting, formal GA and production load/UAT remain open. R2-006 technical regression passed per user, including benchmark assertions; actual individual query counts and elapsed lines not supplied. No measured numbers inferred. Formal GA and release gates remain open.

Run serially:
```bash
php artisan optimize:clear
php artisan test --filter=ResolveDocumentMonitoringTest
php artisan test --filter=MaintenanceDocumentMonitoringPerformanceTest
php artisan test --filter=MaintenanceDocumentFileMonitoringApiTest
php artisan test
```
No migrations, reset, reseed or storage:link. Runtime not executed by assistant.
