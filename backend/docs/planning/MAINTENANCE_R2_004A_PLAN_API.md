# MGA-R2-004A — Maintenance plan management API

B2 user reports 876 passed / 7927 assertions (131.43s), 35c4845. 10 feature cases passed: user reports 886 passed / 8042 assertions (143.08s) on 011285a. Development/test only.

## Contract
Prefix /api/v1/maintenance, auth:sanctum and active account.
GET/POST /vehicle-profiles/{profile}/maintenance-plans; GET/POST /maintenance-plans/{plan}/versions. View requires global vehicle view + meter view + maintenance.plans.view. Write adds global vehicle manage + maintenance.plans.manage. Definitions only; no grants. No tenant isolation claim D-11. Strict FormRequest and Action input; actor/time from server. 201 new; 409 duplicate code/stale date/tightening; 422 invalid; 401/403; no PATCH/delete. Duplicate creation/version requests are conflicts, not idempotent replay. Row lock Asset -> Profile -> Plan -> version/cycle, transaction retries; no separate-process test yet.

Create: service_code lowercase snake identifier, service_name, prospective effective_from, reason; vehicle default 10000 KM, optional calendar; heavy default 2 months, optional hourmeter if profile supports. Vehicle requires KM and no hours, heavy requires calendar and no KM (technical MVP interpretation of confirmed choices). New short KM interval allowed; default warning 1000 KM, 14 days, explicit smaller/null when necessary; hour warning explicit optional. No calendar shift. Warning days < 28 * months conservative validation to avoid date-specific invalid lead. Publish requires all three interval fields explicitly (nullable where applicable), warning defaults as create, full replacement not partial patch. Exact decimal strings. Plan/version master immutable; publication history actor/time/reason and prior version records constitute audit, no separate publication event table. No default plan, baseline or cycle creation.

## Safety gate
Versions effective after today WIB and strictly after last published version. Existing cycle remains pinned even after new version effective; successor uses effective version at verification per B2. Temporary deny tightening (shorter interval or additional trigger) relative to last published and pinned version, even before first activation (avoids scheduled future tightening becoming effective on an intervening cycle). Loosening/removing optional trigger does not change current cycle; next verified cycle only. No mechanism yet for immediate stricter target, plan deactivation, schedule amendments, or correction. This restriction is intentionally conservative and requires business/product review before release; shorter intervals still configurable on initial plan. No bypass by creating a duplicate code. Distinct service code is distinct task; does not replace current plan. No auto grant/dispatch/WO/stock/finance. Read list exposes effective version separately from pinned, no calculation, per-plan lookup bounded by pagination (N+1 remaining). No claim of consistent as-of snapshot during concurrent list read.

## Remaining
B due resolver and service evidence/decision API with authorization, current meter and correction evidence. C independent concurrency and rollback verification. D-10/D-11, commissioning, meter reconciliation, active tightening policy, formal GA, production release gates remain open. No main merge/deploy.

## Test
```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan test --filter=MaintenancePlanApiTest
php artisan test --filter=DatabaseSeederTest
php artisan test
```
Dev/test DB only, serial, no fresh/reset/reseed. Runtime not executed by assistant; user reports full regression passed.

## Test fixture hotfix (011285a)
Initial 10 API cases failed 403 because the test actor had direct permissions but no web role/active employee. Fixed isolated empty web role in test fixture and explicit negative account-access assertion; no production auth changes. Full regression 886/8042 passed per user.
