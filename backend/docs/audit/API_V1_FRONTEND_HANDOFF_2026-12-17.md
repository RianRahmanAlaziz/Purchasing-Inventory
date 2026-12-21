# API v1 — handoff dan access review (baseline statis 17 Desember 2026)

> Rujukan: `backend/routes/api/v1.php`, `routes/api/inventory.php`, `routes/api/item-import.php`; branch `feat/maintenance-backend` SHA `faa1417`. Ini **indeks awal**, bukan OpenAPI final atau bukti akses per-PT. Semua URL berawalan `/api/v1` kecuali route system `/up`. Periksa route exact dengan `php artisan route:list --path=api/v1 --json` sebelum frontend memakai contract.

## Konvensi

- Login: `POST /auth/login` (throttle `5,1`), lalu gunakan Bearer token Sanctum. `GET /auth/me`, `POST /auth/logout` memerlukan `auth:sanctum` dan akun aktif.
- Semua endpoint di group protected memakai Sanctum dan `EnsureActiveAccount`. `GET /health` adalah pemeriksaan aplikasi, **bukan** pemeriksaan database/queue.
- Response error API dibentuk oleh `bootstrap/app.php`: HTTP 401 unauthorized, 403 forbidden, 404 missing, 405 method, 422 validation dan 429 rate-limit. Business conflict mungkin 409. Jangan menafsirkan 404 sebagai indikasi hak baca pada data PT lainnya.
- Query pagination yang diperiksa pada Finance/Documents memakai `per_page` integer 1–100 dengan default 15. Tidak mengasumsikan parameter sama untuk modul lain.

## Katalog domain — endpoint yang telah diperiksa pada routes

| Domain | Endpoint/aksi | Akses route yang tampak | Catatan |
|---|---|---|---|
| Authentication | `POST /auth/login`, `GET /auth/me`, `POST /auth/logout` | login public throttled; lainnya authenticated active | token lifecycle harus diuji |
| Application catalog | `GET /erp/apps` | authenticated active | isi bergantung permission aktual |
| Inventory | `GET /inventory/companies`, `GET /inventory/overview`, `POST /inventory/reconcile` | inventory/role permission di route | reconcile berpotensi mutasi; audit replay |
| Transfers | `GET/POST /inventory-transfers`, `GET/PATCH /inventory-transfers/{id}`, `POST /send`, `/receive`, `/cancel` | `inventory.transfer.view/create/send/receive` | multi-PT transfer = perpindahan lokasi, bukan otomatis ownership |
| Assets | `GET /assets`, `GET /assets/{id}`, `POST /assets/{id}/assign|reassign|return|condition` | `assets.view/manage` | OfficeAsset canonical untuk unit Inventory |
| Documents | `GET/POST /documents`, `GET/PATCH/DELETE /documents/{id}`, `GET /documents/{id}/download`, `POST /documents/{id}/send|receive|verify` | `documents.view/manage/send/receive/verify` | private file controller, per-PT access belum terbukti |
| Invoices | `GET/POST /invoices`, `GET/PATCH/DELETE /invoices/{id}`, `GET /invoices/{id}/download` | `invoices.view/manage` | invoice independen PO diperbolehkan |
| Payments | `GET/POST /payments`, `GET/PATCH/DELETE /payments/{id}`, `POST /payments/{id}/verify|reject` | `payments.view/manage/verify` | paid hanya setelah total terverifikasi |
| Purchasing | `/purchase-orders`, `/orders`, `/goods-receipts` | per-action permissions pada route/controller | status & item contract lihat source dan manual |
| Distribution | `/distributions`, `/{id}/approve|reject|prepare|send|receive` | sebagian route memakai `distribution.*`; self-receive action ownership | stock-out saat send; lihat status existing API |
| Maintenance | `/maintenance/requests`, `/maintenance/work-orders`, `/maintenance/vehicle-loans`, `/maintenance/vehicle-profiles`, `/maintenance/operational-calendars`, `/maintenance/service-schedules`, `/maintenance/document-versions`, `/maintenance/atk/*` | permission sering di policies/actions, **jangan anggap route tanpa middleware public** | perlu enumerasi matrix semua methods + 403/ownership test |

## Status utama — jangan ubah tanpa keputusan bisnis

- **PO**: Draft → Pending Approval → Approved → Sent → Received by Supplier; rejected/cancelled alternatif. Approval menghasilkan satu Order.
- **Order**: pending, confirmed, partially received, completed, cancelled.
- **GRN**: Pending tanpa stock movement; confirmation menghitung `received - damaged`, bisa parsial/berulang.
- **Payment**: Unpaid, Partially Paid, Pending Verification, Paid, Overdue. Verifikasi penuh sebelum Paid.
- **Dokumen**: Not Uploaded → Uploaded → Sent → Received → Verified; tidak boleh send tanpa upload valid.
- **Distribusi**: Requested → Approved → Preparing → Sent → Received by Employee; rejected/cancelled sesuai flow. Untuk status internal aktual, baca workflow existing karena beberapa endpoint lama mempertahankan compatibility.
- **Maintenance**: jangan menyatakan state machine final sebelum keputusan GA/owner dan PT disahkan; gunakan resolver/status dari source terkini.

## Matriks RBAC review, bukan klaim implementasi global

| Operasi | Permission route yang dapat dikonfirmasi | Verification tambahan |
|---|---|---|
| Invoice baca/kelola | `invoices.view` / `invoices.manage` | cek supplier/PO dan company scope |
| Payment baca/kelola/verifikasi | `payments.view` / `payments.manage` / `payments.verify` | anti self-approval bila disepakati; transaction+lock |
| Document baca/download/kelola | `documents.view` / `documents.manage` | request file private, deny forbidden |
| Document kirim/terima/verifikasi | `documents.send` / `documents.receive` / `documents.verify` | transition order & upload existence |
| Transfer baca/buat/kirim/terima | `inventory.transfer.view/create/send/receive` | company/source/asset authorization |
| Aset OfficeAsset | `assets.view` / `assets.manage` | owner/location divergence |
| Maintenance loan, WO, request | policies/actions Maintenance | no self approval, actor identity, company scope |
| Distribution receiver | action validates authenticated employee/recipient | reject other employee even with guessed ID |

**Peran dari manual** adalah Admin, Purchasing, Approver, Finance, Warehouse, Employee. Nama role yang saat ini digunakan repo tidak boleh diremap otomatis ke peran tersebut. Permission dibentuk oleh Spatie dan migration; ambil snapshot aktor-permission dari database test secara eksplisit. Dokumen ini tidak menyatakan role usulan sebagai fakta manual.

## Frontend integration gate

Sebelum frontend:
1. Ekspor `php artisan route:list --path=api/v1 --json` dari **release SHA** lalu buat skema OpenAPI berdasarkan FormRequest, Resources, policy/action, dan feature tests. Lint `operationId` unik, response 401/403/404/409/422 serta pagination.
2. Uji minimal satu aktor berizin dan satu tidak berizin per route, serta dua PT berbeda untuk operasi yang diputuskan scoped.
3. Tandai fitur experimental/disabled seperti AssetConflictGuard dan rancangan disposal R4-005. Jangan expose tombol tanpa izin backend.
4. Tandai waktu status stock mutation dan paid verification di frontend; UI tidak boleh menghitung stock sendiri.
5. Sertakan release SHA dan migration baseline pada artefak OpenAPI; stale docs tidak boleh dianggap kontrak terbaru.

## Referensi lanjutan

- `backend/docs/planning/MAINTENANCE_BACKEND_MASTER_TODO.md` (living decisions, beberapa masih pending)
- `backend/docs/planning/MAINTENANCE_R4_003_PRODUCTION_COMPATIBILITY_AUDIT.md`
- `backend/docs/planning/MAINTENANCE_R4_004A_INTEGRATION_DESIGN.md`
- `backend/docs/audit/BACKEND_RELEASE_AUDIT_2026-12-17.md`
