# MGA-R2-002A — Maintenance plan schema foundation

User confirms seven preventive rules on 10 December 2026. Baseline 792/7349 (89e0230). Development/test-only schema foundation, not permission to deploy or formal GA approval. 7 feature tests passed in user-reported full regression: 799 passed / 7424 assertions (158.29s), b499af3.

## ERD / technical choices
maintenance_vehicle_profiles 1:N maintenance_plans 1:N maintenance_plan_versions. Profile already belongs to one maintenance_asset, so do not duplicate asset/company identifiers. Plan identity = unique profile + stable service_code, allowing separate service tasks. No is_active flag yet: lifecycle cannot silently erase obligation. Version unique plan/effective_from, service_name, interval_km/interval_months/interval_hours, warning_km/days/hours, publisher, publication time, reason. NULL disables trigger; any enabled trigger uses OR. Decimal 18,3 same as existing readings. Row-local CHECK: at least one positive interval, maximum 10000 for any KM trigger, warnings nonnegative and lower than associated KM/hour interval, warning requires matching trigger, text nonblank. Calendar warning bound depends on actual month/date and must be validated in Action. Defaults 10000 KM / 2 months and 1000 KM /14 days belong to future authorized publication Action, not schema defaults; hour interval and warning must be explicitly configured. No default plan or baseline. Restrictive FKs, ordinary model update/delete refused; raw/quiet/bulk bypass model events, not DB immutability. Down checks history before any DDL.

## Next package B
Proposed separate service cycle and verified baseline/history with pinned plan_version_id. New version must not rewrite existing cycle/overdue target. Conservative proposal: use effective version for next verified cycle, current cycle retains original; shorter new interval tightening on active cycle needs explicit safety rule (do not silently delay). Store actual verified service date/meter snapshot, reading ID, evidence, actor/verification, future unique WO linkage after WO exists; no fake historical WO. Design initial commissioning/legacy, correction/reset, active cycle uniqueness and concurrency before schema. No assumption of zero or retroactive history. A alone does NOT implement actual due, publication authorization, prospective dates, asset/type/mode compatibility, audit transitions, scope PT, baseline, scheduler, plan activation/deactivation or WO integration. Version actor/reason/time are history fields, not separate event audit yet. F3 release gates and D-10/D-11 remain open. No stock/finance/GRN/PO mutations or changes to R1 logic. No role/permission additions.

## Run development/test only
```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan test --filter=MaintenancePlanSchemaTest
php artisan test --filter=DatabaseSeederTest
php artisan test
```
No fresh/reset/reseed, no parallel, verify DB names. SQLite in-memory seeder compatibility uses LENGTH/TRIM like E1. Runtime not executed by assistant; user reports 799 passed; formal GA D-02/D-03 pending, no main merge/deploy.
