# MGA-R1-010C1 — Vehicle Exemption schema

Baseline B2: 698 passed / 6527 assertions (141.70s), user reported on 2008a7d. C1 full regression reported by user on db5d099: 706 passed / 6593 assertions (129.47s).

## Schema
- maintenance_vehicle_exemptions: vehicle_profile_id, inclusive from_date/to_date (local WIB), status default requested, reason, requested_by/at, nullable decided_by/at/decision_reason. Restrictive foreign keys, index profile/status/from/to, CHECK from_date <= to_date and status requested/approved/rejected.
- maintenance_vehicle_exemption_events: exemption_id, actor_id, action, nullable before_payload JSON, after_payload JSON, reason and created_at; ordered history index and restrictive foreign keys.
- Two guarded models and profile.exemptions relation. No soft or physical deletion endpoints; rollback refuses existing history before any DDL. CHECK requires database version with enforced CHECK support (MySQL 8.0.16+ or compatible MariaDB); test explicitly checks actual enforcement. No migration against production.

## Boundary
C1 is a schema foundation; direct fixture writes are not proof of valid business approval. No new routes, permissions, grants, seeds, automatic exemption or calculation changes. CHECK constraints validate dates and status membership only; they do not prevent self-approval, inconsistent decision metadata, multiple overlapping approved rows or direct SQL modification. C2 must validate those using authorized Actions and atomic audit with Asset -> Profile -> Exemption locks, current reads, status recheck, inclusive start cutoff 16:00:00 WIB, no retroactive approval, eligible enrollment and active vehicle. Pending/rejected never excuse an obligation. Approval may only be by a different authorized user; no automatic role. Approved/rejected terminal for initial scope, no revoke/extension until policy decided. Details such as maximum period and condition category remain review items; reason required. No change to existing meter, calendar, enrollment, PIC or stock workflow. D compliance and E reminders remain pending.

## Tests
Verify testing/mysql/purchasing_test using Tinker --env=testing before running:
```bash
php artisan migrate --env=testing
php artisan test --filter=MaintenanceVehicleExemptionSchemaTest
php artisan test
```
8 focused tests, target 706 full. Run serial, no migrate:fresh, no production deploy or seeder. If migration fails at CHECK or DDL, inspect schema/database version before retrying; MySQL DDL is not transactional. Do not drop data blindly. C2 next after runtime passes. Formal GA sign-off, D-10/D-11, lifecycle and release gates remain open.
