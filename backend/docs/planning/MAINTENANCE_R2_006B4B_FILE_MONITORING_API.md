# MGA-R2-006B4B — Private file and document monitoring REST API

B4A user reports 1084 tests / 10151 assertions / 180.56s on 27bd8e6. 12 HTTP feature cases passed per user: 1096 / 10418 assertions / 186.25s on 734cb33.

## Routes /api/v1/maintenance
POST /document-versions/{version}/file (multipart field file only; max 10240 KiB, existing actual-byte inspector authoritative)
GET /document-versions/{version}/file/download
GET /document-versions/{version}/file/events (event filter + page/per_page)
GET /document-monitoring

Existing auth:sanctum and EnsureActiveAccount, typed model binding. Upload FormRequest maker and upload policy, strict unknown fields and no query, Action revalidates and reauthorizes under lock. 201 new/200 replay with meta.replayed, safe metadata only; 409 conflict, 404 missing bytes, 503 storage failure, framework validation/auth statuses. Download permission plus global document view, existing Action returns verified byte snapshot and security headers after audit commits. No query, HEAD refused 405 (no audit side effect). JSON mapped file errors include safe errors.reason_code, private no-store. File events requires same download permission as content (conservative design choice), list only id/file_id/actor_id/event/reason_code/created_at, id desc, event filter before exact pagination. File event reads do not create additional events. No file replacement/deletion, public/signed URL, original filename, storage key or hash exposed. No new permissions/grants/migrations. Framework failures keep existing middleware behavior. PHP/web server upload limits may return 413 before controller; infrastructure setup needed.

Monitoring reuses ResolveDocumentMonitoring with server UTC as-of, Asia/Jakarta date, no user historical as-of. Global view policy (active eligible account, vehicle view/view-all-companies, documents.view); no manage/download required. Existing vehicle/heavy_equipment profiles created by as-of, including inactive asset, all four document types in declared order (KIR, STNK registration, STNK annual, insurance). Not a legal applicability inference: missing requirements/rules unknown, explicit approved exemption not_required, approved metadata validity independent of check. No profiles for unregistered assets; no auto requirement creation. Current asset code/name/type/owner/active and resolver allowlisted fields, no document number/holder/free text/file storage metadata. Metadata-based, no continuous filesystem verification; file download independently verifies bytes. Filters company_id, vehicle_profile_id, asset_type, asset_active=0/1, document_type, applicability, validity_status, check_status, page 1..1e6, per_page 1..100; unknown filters rejected. AND filters, status evaluated before pagination, stable profile ID then declared type order. DB transaction, lazyById(100), exact total, page buffer bounded but history scans/query count not bounded and cross-request snapshot not guaranteed. B5 benchmark required. No global pending approval queue yet; requirement scoped histories available from B4A. No automatic reminder or new business status.

Tests committed synthetic purchasing_test fixtures with Storage::fake, real HTTP multipart and approval/download, audit fail closed, filters, inactive/missing slots, two profiles in rollback-only report test. Serial only. B5 independent process races and performance/regression, R2-007 reminders, formal GA/D-04/D-10/D-11 tenant scope, production malware scanning/retention/orphan and host storage gates remain pending. No production deployment, stock/Purchasing/Finance changes.

## Run serially from backend
```bash
php artisan optimize:clear
php artisan route:list --path=api/v1/maintenance
php artisan test --filter=MaintenanceDocumentFileMonitoringApiTest
php artisan test
```
No migrations, reseed, reset or storage:link. Runtime not executed by assistant; full regression passed per user.
