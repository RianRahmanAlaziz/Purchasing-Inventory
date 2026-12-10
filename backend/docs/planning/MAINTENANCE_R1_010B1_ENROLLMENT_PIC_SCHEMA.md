# MGA-R1-010B1 — Vehicle enrollment & PIC schema

Baseline A2: 676 passed / 6315 assertions (107.20s), reported by user on 5156309. B1 full regression dilaporkan pengguna pada 7265f3e: 684 passed / 6386 assertions (102.98s).

## Schema
- maintenance_operational_enrollments: profile FK, calendar FK, effective_from DATE local WIB, eligible bool, changed_by FK, reason, created_at; unique profile/effective_from.
- maintenance_vehicle_pic_assignments: profile FK, nullable user_id FK (explicit unassignment), effective_from DATE, changed_by FK, reason, created_at; unique profile/effective_from.
- Restrictive FKs protect parent/actor/PIC hard deletion. User deactivation does not erase historical assignment. New relations: profile.operationalEnrollments / picAssignments ordered by date desc, calendar.enrollments, child parent/actor/PIC relations.
- Rollback rejects if either table contains rows before dropping any table. No backfill/seeds. No automatic enrollment or PIC from existing Inventory holder.

## Boundaries
Each version is intended as append-only history with actor, reason, time. Schema uniqueness ensures one row per profile/date, not that history is immutable or a calendar belongs to the correct owner. B2 must enforce rules with Action/Gate, Asset -> Profile -> relevant parent/child locks, date validation, active recipient and calendar owner policy. User deactivation requires resolver to flag unavailable PIC, not rewrite history. No auto-grants. No physical delete endpoint or assignment overwrite introduced.

B2 should distinguish new eligible profiles (obligation begins next working day) from legacy profiles (explicit verified prospective enrollment, no historical guesses). Existing SaveMaintenanceVehicleProfile changes meter mode before first meter; add protection against incompatible enrolled mode, or atomic history transition after review. Existing asset metadata API prohibits changing active/type/owner; no active lifecycle API now. Future lifecycle must integrate enrollment history, not silently infer historical roster from current active status. Calendar scope uses owner PT as provisional proposal; D-11 still open. No official compliance status or manual reminders yet; old preview and meter API unchanged.

## Test
Verify testing/mysql/purchasing_test via Tinker --env=testing before migration. From backend:
```bash
php artisan migrate --env=testing
php artisan test --filter=MaintenanceOperationalEnrollmentSchemaTest
php artisan test
```
Target 8 focused, 684 full. No --parallel, migrate:fresh, production migration, or manual seeding. Fixtures intentionally direct-write schema rows, not evidence of Action workflow enforcement. No stock changes. Next B2: permission and publication/enrollment/PIC endpoints, prospective dates, calendar selection, missing PIC and mode consistency, tests. D-10/D-11, formal GA sign-off and production release gates remain pending.
