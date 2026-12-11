# MGA-R2-006A1 — Private storage foundations

R2-005B2 passed per user 995/8975 (207.03s) on 134b414. 6 schema + 9 inspection/config tests and one SQLite regression passed per user: 1011/9149 (195.28s) on 3694f17.

Dedicated local disk maintenance_private root storage/app/maintenance-private, separate sibling of storage/app/private (local serve=true) and storage/app/public; private visibility, serve=false, throw=true, no public URL or symlink. Existing purchasing document disk untouched. Production webroot must be public/ only, verify host configuration, permissions, backup and storage capacity. No new routes or serving methods.

maintenance_document_files immutable metadata: requirement/document version composite FK, one primary file per version, unique server storage key, MIME PDF/JPEG/PNG, 1..10485760 bytes, SHA-256 hex, uploader and time. Hidden storage_key and sha256 in Eloquent serialization (explicit resource allowlist still mandatory); no original name stored. Identical content may be separate files, no cross-version content dedupe. DB checks MIME/size/hex/nonblank key; key grammar/path containment and actual content correspondence are future Action responsibilities. One upload audit event per file (nullable unique upload_slot), repeat download_authorized/download_failed events by known actor with reason code/time. No audit event emitted yet. download_authorized means bytes authorized/prepared, not proof user received bytes. No blanket guarantee of denied-attempt logging. Restrictive FK, ordinary model guards, rollback refusal before DDL; raw/bulk SQL bypass guards. No automatic file on approval, no changes to prior resolver. Existing legacy approved metadata without file remains historical evidence, not a claim of uploaded proof; R2-006 workflow must define mandatory primary file before new approval.

InspectMaintenanceDocumentFile reads actual bytes from valid UploadedFile at most MAX+1, fileinfo MIME allowlist, matching client extension (jpg/jpeg permitted), basic PDF header/EOF or PNG/JPEG marker and header dimensions (max 10000 per side and 40M pixels). No GD dependency, not full file parsing/decoding, malware scanner, PDF sanitization or proof of authenticity. 10 MiB and dimensions are proposed technical limits. Returned internal bytes, size, SHA-256, MIME, canonical extension must be used directly for exact storage, never serialize bytes. Real temp byte fixtures rather than reported fake sizes; PDF samples test format detection only, not full valid PDF rendering. PHP fileinfo required; upload_max_filesize/post_max_size and reverse-proxy limits must accommodate multipart size. Need malware scanning/review, retention, encryption/access policy, production UAT before release.

A2: transactional authorized write and read with scope, active account check, version locks, one primary pending document version binding, no file replace/delete, generated path and collision check, compensation and orphan reconciliation, integrity verification and access event before returning attachment, no public URL. Idempotent replay and strict permission checks. B: document/rule/check workflows, approval bound to real evidence, monitoring API, concurrency/HTTP tests. No storage write, download, permissions/grants, auto notification, stock/finance changes in A1. Formal D-10/D-11/GA pending.

## Run serially in development and purchasing_test only
```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan test --filter=MaintenanceDocumentFileSchemaTest
php artisan test --filter=InspectMaintenanceDocumentFileTest
php artisan test --filter=DatabaseSeederTest
php artisan test
```
No fresh/reset/reseed or storage:link. Runtime not executed by assistant.

## SQLite migration compatibility hotfix
User reported all five DatabaseSeederTest cases failed at migration before seeding (SQLite no such function CHAR_LENGTH); MySQL-specific UNHEX would also be unavailable. Use SQLite LENGTH/HEX/GLOB constraint only on SQLite, keep original MySQL predicate unchanged (including deployed development/test migration semantics). One new SQLite migration/insertion regression tests invalid length, nonhex, whitespace, NUL, non-ASCII and valid lower/uppercase. No seeder, role or business changes. Full regression passed per user: 1011 / 9149 assertions / 195.28s on 3694f17. Existing migrated MySQL databases need no rollback or fresh migration. Run DatabaseSeederTest, MaintenanceDocumentFileSqliteSchemaTest, MaintenanceDocumentFileSchemaTest, InspectMaintenanceDocumentFileTest and full suite serially.
