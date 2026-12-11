# MGA-R2-006A2 — Authorized private file Actions

A1 + SQLite hotfix passed per user 1011 tests / 9149 assertions / 195.28s on 3694f17. 15 additional tests passed per user: 1026 / 9379 assertions / 211.14s on 47a4365.

## Permissions
Register maintenance.documents.view, maintenance.documents.files.upload, maintenance.documents.files.download via ModulePermissionRegistrar (no role grants; down preserves grants). Existing global vehicle view/view-all-companies required for both; upload also manage/manage-all-companies. Active account plus web role or active employee mirrors EnsureActiveAccount. Fresh user rechecked under lock. No per-PT enforcement until D-11; historical download allowed for globally authorized users including inactive asset, not a legal title claim. Permission pivot changes concurrently are not fully serialized by user shared lock; future RBAC revocation test needed.

## Actions
AccessMaintenanceDocumentFile::upload(versionId, UploadedFile, User): row/replayed. Top-level DB transaction only (no ambient transaction, one attempt to avoid repeat physical side effects). Lock order Asset -> Profile -> Requirement -> Version -> actor -> File/Decision. Initial authorization and locked reauthorization. Only version submitter can attach; new file requires active vehicle/heavy equipment, valid current owner, pending decision, chronology. File inspector returns bounded actual bytes; generated files/uuid.ext from canonical MIME, no original name/path. Exclusive local fopen xb prevents overwrite. Private visibility, server-owned root/files directory, reject symlink entries and unexpected parent; hostile filesystem admin or concurrent directory swaps outside threat model. Verify stored bytes length and SHA-256 before immutable metadata + upload audit commit. Natural idempotence version + same actor + exact size/MIME/hash, verifies existing bytes and upload audit, replay possible after decision. Different bytes conflict; no silent repair or file replacement. No arbitrary user key or separate idempotency token. No content deduplication across versions. No automatic approval/expiry/check reset.

If callback fails and rollback confirmed, check metadata absent on writer and delete only newly exclusively created file. Ambiguous commit or failed reconciliation retains object and emits restricted operational warning (storage key and version ID, no bytes); no automated orphan cleanup yet. Filesystem + DB are not truly atomic; crash window, process termination, disk failures, fsync/durability, backup/restore and manual reconciliation procedure remain production gates. Do not delete orphan candidates while transactions may be in progress. Use dedicated server-owned nonpublic disk; no storage:link.

AccessMaintenanceDocumentFile::download(versionId, User): Symfony attachment Response with exact previously checksum-verified bytes (bounded read max+1), safe generated filename, MIME, length, private no-store, nosniff, CSP sandbox. Top-level tx, same lock order and fresh permission. Requires metadata and original upload audit, strict key grammar/canonical extension/lowercase hash; missing or damaged bytes fail closed. Audit download_authorized committed before response; download_failed committed for recognized file read/integrity errors before exception thrown. Missing metadata/version or denied access not audited in file table; future separate security logs needed. Download authorization does not prove network delivery. Memory bounded per file, not concurrent load guarantee. Upload replay integrity failure does not create download event. No routes, HTTP error mapping or file access via public URLs. API stage must use only approved Actions and explicit safe resource fields.

Testing uses real committed synthetic fixtures scoped purchasing_test and Storage::fake, cleanup by IDs, serial only; ordinary model event injection for upload/download audit failure. Not concurrent workers; cross-process upload/decision race, actual production FS permissions and UAT pending. No malware scanning or complete format parse. New approval workflow must enforce actual file and independent reviewer, separate rules/checks. Formal D-04/D-10/D-11, retention, encryption, scanner, orphan reconciliation and release gates remain pending. No stock, Finance, Purchasing or WO changes.

## Run development and purchasing_test
```bash
php artisan optimize:clear
php artisan migrate
php artisan migrate --env=testing
php artisan test --filter=AccessMaintenanceDocumentFileTest
php artisan test --filter=DatabaseSeederTest
php artisan test
```
No fresh/reset/seed or storage:link. Runtime not executed by assistant; user reported full regression passed.
