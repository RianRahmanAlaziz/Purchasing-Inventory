# MGA-R2-008B2A — Provisional authorized local own-intake

B1 passed per user: 1290 tests / 12922 assertions / 315.98s on 9bf1406. 12 MySQL tests passed in full regression per user: 1302 tests / 13029 assertions / 243.26s on 1569883. R2-001 A–F confirmed design inputs unchanged, formal D-10/D-11/D-13 PENDING. Development only. B2 split A local own-intake and B external/on-behalf after scope decisions.

## Internal Action and scope
CreateLocalMaintenanceRequest::create(array data, User actor), no route. Explicit MaintenanceRequestPolicy registered via AppServiceProvider. Permission definitions maintenance.requests.create and maintenance.requests.create-all-companies registered with existing registrar, no auto grants, migration down preserves administered grants. Active account + web role or active employee + create required. Text-only own report without asset/PT linkage permitted with create. Linking an identified asset requires additional explicit global intake permission and existing maintenance.assets.view + view-all-companies; no default-company/PIC inference and no tenant grant. This is a conservative provisional global authorization path, not final company isolation. A user with only create cannot link even their own PT asset until D-11. No on-behalf, external source/namespace or cross-actor replay. No general request read permission implied.

Strict input only asset_id (actual positive integer or null), reported_asset_text (nullable max1000), description (required max5000), idempotency_key UUID. Trim text, normalize null/empty optional asset text and lowercase key, unknown fields rejected. Unidentified asset requires nonblank text; no new asset master. Linked owner read from current master, active asset required for new submission. Server owns source local, requester_id/recorded_by same authenticated actor, created_at/reported_at UTC seconds and provisional opaque MR-ULID (not approved business numbering). No priority, status, review, WO, external source or time accepted from caller.

## Transaction and replay
Fresh authorization before validation and inside DB transaction. Lock asset shared -> company shared -> actor exclusive -> request key locking read. Re-read actor current role/permission, serialize own submissions; unique global idempotency key catches cross-actor contention. Canonical SHA256 over versioned operation, actor, asset ID, normalized asset text and description; compare actual stored fields and fingerprint for replay, not hash alone. Recheck current permission and linked company; if changed owner, conflict instead of returning old ticket. An inactive asset may replay original acknowledged report (not new eligibility); cannot create fresh linked intake. Generic conflict for key reuse/different payload/actor, no record ID or details disclosed. On unique constraint failure after rollback, re-read only under same authorization; absent matching key rethrow original error. DB transaction retries3; no guarantee against concurrent RBAC pivot changes without coordinated locks. No external I/O, stock movement, transitions, or notifications. No general HTTP serialization or status code mapping yet. Real cross-process duplicate submission tests pending R2-013.

## Tests and gates
12 MySQL integration tests cover permission registrar, own identity and clock, wrong permission/account, global linking, owner, invalid assets, spoofing, validation, normalized replay, cross actor conflict, reauthorization and rollback. Test-only role grants in rollback fixtures. No actual external import or final actor/scope sign-off. Next B2B requires trusted source namespace ownership, on-behalf eligibility and replay authorization decisions; do not infer from caller input. R2-009 review/decision API remains gated. No production changes or reminder activation. Runtime not executed by assistant.

```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan test --filter=CreateLocalMaintenanceRequestTest
php artisan test --filter=DatabaseSeederTest
php artisan test
```
Target 1302. Development/testing only. No reset or reseed.

## Test fixture hotfix
User reported 8 passed / 4 failed (91 assertions, 3.31s) on 54c16e6. Existing maintenance.assets.view and maintenance.assets.view-all-companies definitions are provided by RolePermissionSeeder, not guaranteed in a migration-only MySQL testing DB. Register those two existing definitions in CreateLocalMaintenanceRequestTest::setUp via ModulePermissionRegistrar inside DatabaseTransactions, following MaintenanceAssetApiTest. Do not seed roles, grant permissions to existing roles, or register the two new request permissions in fixture setup (their migration must still be tested). Production Action, policy, migrations and assertions unchanged. Full regression passed per user: 1302 tests / 13029 assertions / 243.26s on 1569883.
