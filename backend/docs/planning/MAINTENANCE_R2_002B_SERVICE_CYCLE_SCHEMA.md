# MGA-R2-002B — Verified service evidence & pinned service cycle schema

User report A baseline 799 passed / 7424 assertions (158.29s), b499af3. B adds 8 schema tests; user reports full regression 807 passed / 7508 assertions (132.93s) on a94b3a1. Development/test-only additive migration. No application workflow activated.

## ERD
- maintenance_plans 1:N maintenance_service_records, 1:N maintenance_service_cycles.
- maintenance_service_cycles references same-plan maintenance_plan_versions and same-plan baseline service. Nullable same-plan closing service references actual new evidence. Composite unique (plan_id,id) on versions/records supports composite FKs, no cross-plan linking.
- One open cycle enforced via unique (plan_id,open_slot), value 1 while open, NULL when closed. CHECK explicitly guards NULL semantics, requires closure record/time and prohibits same baseline/closing record or backwards closure timestamp. Unique baseline and unique closing service IDs; one closing record may be next cycle's baseline. This does not guarantee an open row exists or chain continuity across arbitrary SQL; Action must close+open atomically.
- Verified record fields: local service_date (no fabricated exact time), source historical_service / commissioning / verified_service, optional decimal 18,3 snapshots and optional restrictive reading references, evidence_reference, notes, recorded_by, verified_by, verified_at, created_at. Meter ID requires snapshot; snapshots may originate from historical documentary evidence without existing meter row. Unknown remains NULL, no zero defaults. Source is evidence classification, not a verification workflow or actual WO link. Row-local constraints for nonnegative values, source, nonblank evidence and verification <= insertion time. Same-profile/type/date/actual-service/independent verification/evidence adequacy require Action; no public write route. Schema fixture may use same actor for recorded/verified, not a business approval precedent.
- Cycle pins version and baseline, no stored mutable due target; future evaluator derives target from immutable inputs. New version alone cannot change pinned rule. Service record immutable at model level; cycle model only allows complete close transition once, no reopen, pin update or delete. Bulk/raw/quiet writes bypass model hooks; DB constraints are not complete history immutability. Down refuses when any evidence/cycle exists, then drops tables and added version index.
- No FK to nonexistent WO table; verified WO unique linkage designed later. No plan activation/deactivation, audit event table yet (evidence actor/time and version reason preserved), no automatic baseline, historical rebuild, reminder, stock, payment, PO/GRN or daily KM changes.

## R2-003A/B design gates
Pure evaluator must distinguish unknown missing baseline/evidence, pinned rule, exact decimals, no-overflow months, calendar WIB, OR severity. No normal from incomplete evidence. Version change: conservative pinning proposed; safety for shorter interval/current-cycle tightening must be resolved before publication Action, not silently delay servicing. Correction of linked reading must not mutate snapshot; discrepancies require review, no automatic reset. Initial commissioning/legacy evidence acceptance, verified service chronology, current scope D-10/D-11, permission and lifecycle remain review. Closure Action must verify actual qualifying service (not merely WO completed), same plan/profile, positive evidence for required triggers or explicit unknown, distinct verifier where required, parent locks Asset -> Profile -> Plan -> Cycle -> child and atomic audit/close/new cycle, idempotency. Preserve overdue history; no status erase. No formal GA sign-off implied.

## Run
```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan test --filter=MaintenanceServiceCycleSchemaTest
php artisan test --filter=DatabaseSeederTest
php artisan test
```
Development/testing only; check DB names, serial, no fresh/reset/reseed. MySQL and SQLite seeder compatibility must be verified. Runtime not run by assistant; local full regression passed per user. No main merge/deploy.
