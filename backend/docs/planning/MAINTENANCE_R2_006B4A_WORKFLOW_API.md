# MGA-R2-006B4A — Document workflow REST API

B3 user reports 1072 tests / 9900 assertions / 161.46s on a4dffa6. 12 HTTP feature tests passed per user: 1084 / 10151 assertions / 180.56s on 27bd8e6. Split B4 into A workflow JSON and B private file HTTP + monitoring/report.

## Routes (prefix /api/v1/maintenance)
GET /vehicle-profiles/{profile}/document-requirements
GET /document-requirements/{requirement}
POST /vehicle-profiles/{profile}/document-rules/{type}
GET /document-requirements/{requirement}/rules
GET /document-rules/{rule}
POST /document-rules/{rule}/approve or /reject
GET/POST /document-requirements/{requirement}/versions
GET /document-versions/{version}
POST /document-versions/{version}/approve or /reject
GET/POST /document-requirements/{requirement}/checks
GET /document-checks/{check}
POST /document-checks/{check}/approve or /reject

Existing auth:sanctum and EnsureActiveAccount middleware, typed implicit model binding; viewDocuments policy on all reads, action-specific policy and no self-decision in shared FormRequest; linked check and evidence approval require existing download permission. Action revalidates and reauthorizes under locks. No new permission/grant/migration. Global provisional scope; no tenant restriction until D-11. POST only request body, strict unknown fields, rules reused from existing Actions, 201 new/200 replay with meta.replayed, 409 workflow conflict, storage exception safe status, standard 401/403/404/422; no update/delete routes. Detail rejects query. History filters page 1..1000000, per_page 1..100, status pending/approved/rejected; version change_kind; check result; requirement document_type. Filters applied before pagination, ordering existing relations (rules effective_from desc/id desc, versions id desc, checks date desc/id desc, requirements id asc). Existing requirements only; missing slots will be represented by monitoring B4B. Count and data reads not a cross-request snapshot.

Explicit resource list/detail shapes. List omits document number/holder, evidence references, notes and reason text; authorized detail and write responses include these fields for review (sensitive, viewDocuments permission). Never return raw user/model, file storage key, checksum, UUID/fingerprint; file metadata only ID/MIME/size/uploader/time, not proof that bytes exist. JSON success and mapped domain errors private no-store; middleware/framework errors follow existing conventions. No HTTP file delivery yet; file-bound approval tests use existing upload Action directly with fake private disk. No UI. No global queue yet; B4B will add monitoring (and evaluate queue scope). No approval behavior changes, stock, finance, notification, legal or production sign-off. Cross-process race tests B5, storage malware/orphan/host and tenant gates still open.

## Test serial
```bash
php artisan optimize:clear
php artisan route:list --path=api/v1/maintenance
php artisan test --filter=MaintenanceDocumentWorkflowApiTest
php artisan test
```
No migrations, seed, reset or storage:link. Runtime not executed by assistant; full regression passed per user.
