# Kontrak API Maintenance — ERP Purchasing & Inventory

**Baseline source:** `6e04fad` (`feat/maintenance-backend`).  
**Index:** 150 route, 45 controller. Tanggal baseline: 18 Desember 2026.

Dokumen ini dibuat berdasarkan `docs/maintenance-routes.json` yang sudah di-commit dan class PHP pada commit yang sama. Ini adalah *developer reference* berbasis source, bukan OpenAPI yang telah divalidasi otomatis. Aturan dinamis, kombinasi policy, response yang diproyeksikan melalui service, transaksi, dan constraint database tetap mengikuti implementasi serta feature test. Snippet aturan dan field respons di bawah adalah bukti terambil dari source, bukan jaminan bahwa field yang tidak tertulis adalah opsional atau bahwa seluruh kondisi bisnis tercakup. Link mengarah pada versi source tetap. Jangan mengubah aturan bisnis berdasarkan dokumen ini.

## Konvensi integrasi frontend

- Prefix `/api/v1/maintenance`. Gunakan endpoint aktual dan route name dari inventaris JSON.
- Autentikasi Sanctum: `Authorization: Bearer <token>` untuk token API yang sah; `Accept: application/json`. Semua route Maintenance pada inventaris ini memakai autentikasi dan pemeriksaan akun aktif.
- Akses tidak boleh disimpulkan dari nama role atau menu. Permission, policy, status akun, kepemilikan/assignment, scope PT dan ledger diperiksa di backend. Permission route adalah **minimum pada middleware**, bukan otorisasi lengkap.
- Body JSON untuk mutasi yang meminta input JSON. Endpoint upload menggunakan multipart/form-data. Jangan kirim field internal (fingerprint, storage_key, actor, status hasil, owner hasil resolusi).
- Untuk operasi yang menerima `idempotency_key`, buat UUID per tindakan baru, simpan untuk retry payload yang sama. Jangan membuat key baru untuk mengulang permintaan yang hasilnya belum diketahui. `expected_sequence_no` hanya dikirim pada aksi yang mensyaratkannya.
- Waktu sistem/ledger UTC, tanggal operasional WIB (Asia/Jakarta) sesuai module. Jangan mengonversi tanggal kalender murni menjadi timestamp UTC secara otomatis.
- Jumlah (stok/part/amount) gunakan format desimal sesuai validator; jangan gunakan float untuk perhitungan persediaan/keuangan.
- File privat diunduh melalui endpoint berizin; jangan membentuk URL path penyimpanan. CSV dan file binary bukan envelope JSON.
- Status HTTP umum: 200 berhasil; 201 penciptaan baru jika endpoint menentukannya; 401 tanpa autentikasi; 403 tidak berizin; 404 record/rute tidak ditemukan; 409 konflik status/idempotensi (jangan retry buta); 422 input tidak memenuhi aturan. Endpoint dapat memakai status khusus lainnya.

### Envelope API

```json
{"success":true,"message":"Request successful","data":{}}
```

```json
{"success":false,"message":"Validasi gagal.","errors":{}}
```

`meta` hanya hadir jika endpoint menyediakannya. Pada banyak mutasi terbaru, `meta.replayed` menunjukkan replay dan `meta.pagination` memuat pagination list. Response aktual dapat berbeda pada endpoint khusus. Sumber: [ApiResponse.php](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Support/ApiResponse.php), [exception rendering](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/bootstrap/app.php).

## Panduan modul terbaru (kontrak ringkas)

### Asset Disposal

Prefix `/asset-disposals`. GET index menerima `company_id`, opsional `location_company_id` (default PT pemilik), `status`, `page`, `per_page`. GET detail memakai ID disposal. POST store: `asset_id`, `disposal_type` (`sale|scrap`), `reason`, `idempotency_key`. POST `/{disposal}/{operation}`: `expected_sequence_no` (0–1), `reason`, `idempotency_key`; khusus `complete` wajib `release_reference`. Aksi: approve, reject, cancel, complete. View dan permission tindakan wajib, dengan scope PT pemilik dan lokasi aktual. Tidak boleh self-approval. Integrasi disposal memerlukan flag konflik aset aktif. Response mutasi adalah record/event, 201 baru / 200 replay. Status `requested → approved → completed`, alternatif rejected/cancelled sesuai ledger.

### Facility Management

Prefix `/facility-checks`. Role web dan scope PT wajib, di samping permission berprefix `maintenance.facility-checks.`.

| Method | Path relatif | Permission dan input utama |
|---|---|---|
| GET | / | view atau view-assigned; company_id; opsional check_type, status, per_page, page |
| GET | /{check} | view atau view-assigned pada inspeksi sendiri |
| POST | / | view + schedule; company_id, asset_id opsional, assigned_to, check_type, location, scheduled_on, checklist[], idempotency_key |
| POST | /{check}/complete | inspect serta akses baca dan assignment sendiri; results[{item_no,outcome,note?}], idempotency_key |
| POST | /{check}/cancel | view + cancel; reason, idempotency_key |
| POST | /{check}/followup | view + followup; item_no, asset_id, idempotency_key; izin CreateLocalMaintenanceRequest juga berlaku |

Check type: cleanliness (mingguan), building_condition (kuartalan). Outcome pass/fail; fail wajib catatan. Semua item wajib diperiksa. Status scheduled → completed atau cancelled. Followup hanya temuan fail, menghasilkan request_id dan tidak langsung membuat WO. Response detail menyajikan checklist, result, dan followups; replay 200, pembuatan event 201.

### Building Rental

Prefix `/leases`. Role web, scope PT dan `maintenance.leases.view` wajib. Permission ekstra pada mutasi:

| Method | Path relatif | Permission tambahan / input |
|---|---|---|
| GET | / | company_id; per_page, page opsional |
| POST | / | create; company_id, asset_id?, location, provider, agreement_no?, start_date, end_date, currency?, terms[{due_date,amount?}], idempotency_key |
| GET | /due | company_id, from?, to?, per_page?, page? |
| GET | /{lease} | id sewa |
| POST | /{lease}/terms/{term}/monitor | monitor; event_type checked/reminder, note, recipient? (wajib reminder), idempotency_key |
| GET | /{lease}/terms/{term}/history | id sewa serta id termin |
| POST | /{lease}/files | files.upload; multipart file (maks 10 MiB), idempotency_key |
| GET | /{lease}/files/{file}/download | files.download; file wajib milik lease tersebut, tidak menerima parameter tambahan |

Tanggal `Y-m-d`, amount string desimal; monitoring bukan verifikasi pembayaran dan tidak mengubah Finance. File privat (pdf/jpg/png yang tervalidasi), download attachment. Response lease detail menyertakan terms dan files; metadata privat disembunyikan backend.

### GA Dashboard & Audit Report

- GET `/ga-dashboard` dan `/ga-dashboard/export`: `maintenance.ga-dashboard.view`, scope PT; query `company_id` wajib, `date_from`, `date_to`, `km_date` opsional. Dashboard adalah current snapshot, KM tanggal terpilih, facility periode jadwal, lease tanggal jatuh tempo (bukan paid/unpaid).
- GET `/ga-reports/audit` dan `/ga-reports/audit/export`: `maintenance.ga-reports.view`, scope PT; `company_id` wajib, `date_from`, `date_to`, `module`, `page`, `per_page` opsional.
- Semua export juga wajib `maintenance.ga-reports.export`. CSV private/no-store; audit maksimal 5.000 baris/export. Periode maksimal 366 hari; km_date tidak boleh masa depan.
- Module: request, work_order, vehicle_loan, asset_movement, disposal, atk, facility, lease, document.
- Audit response: module, event_id, subject_id, event_type, actor_id, before_value, after_value, from_company_id, to_company_id, occurred_at_utc. Request history yang tidak konsisten dikeluarkan dari audit (fail closed), sedangkan disposal dan mutasi antar-PT harus memenuhi scope yang relevan.

## Referensi per endpoint

Aturan di bawah berupa cuplikan validator, otorisasi, dan proyeksi yang ditemukan melalui handler & dependency yang dapat ditelusuri statis. Untuk conditional spread, parameter fungsi, konstanta, policy dan call dinamis, buka tautan source sebelum implementasi frontend. Read route tanpa body tidak berarti bebas filter. 

### MaintenanceAssetRegistrationController (2 route)

#### 1. `GET|HEAD /api/v1/maintenance/asset-candidates`

- Route: `v1.maintenance.asset-candidates.index`. Handler: [MaintenanceAssetRegistrationController::candidates()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetRegistrationController.php#L19).
- Middleware tambahan: `Illuminate\Auth\Middleware\Authorize:maintenance.assets.candidates.view`, `Illuminate\Auth\Middleware\Authorize:maintenance.assets.view-all-companies`

**Otorisasi yang terdeteksi:**
- [MaintenanceAssetRegistrationController::candidates()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetRegistrationController.php#L19): `->can( 'maintenance.assets.candidates.view' )`; `->can( 'maintenance.assets.view-all-companies' )`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceAssetRegistrationController::candidates()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetRegistrationController.php#L19)

```php
[
            'company_id' => [
                'sometimes',
                'integer',
                Rule::exists('companies', 'id'),
            ],
            'per_page' => [
                'sometimes',
                'integer',
                'between:1,100',
            ],
            'page' => [
                'sometimes',
                'integer',
                'min:1',
            ],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceAssetRegistrationController::candidates()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetRegistrationController.php#L19): `ApiResponse::success( data: $page->items(), message: 'Unit aset Inventory dari GRN confirmed berhasil diambil.', meta: [ 'pagination' => [ 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), ], ] )`.

**Source terkait:** [ListAssetCandidates::paginate()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ListAssetCandidates.php#L13).

#### 2. `POST /api/v1/maintenance/asset-registrations/from-grn`

- Route: `v1.maintenance.asset-registrations.from-grn`. Handler: [MaintenanceAssetRegistrationController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetRegistrationController.php#L71).
- Middleware tambahan: `Illuminate\Auth\Middleware\Authorize:maintenance.assets.register-from-receipt`, `Illuminate\Auth\Middleware\Authorize:maintenance.assets.manage-all-companies`

**Otorisasi yang terdeteksi:**
- [RegisterAssetsFromConfirmedGrn::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RegisterAssetsFromConfirmedGrn.php#L28): `->authorize($actor)`.
- [RegisterAssetsFromGrnRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/RegisterAssetsFromGrnRequest.php#L13): `->can('maintenance.assets.register-from-receipt')`; `->can('maintenance.assets.manage-all-companies')`.
- [RegisterAssetsFromConfirmedGrn::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RegisterAssetsFromConfirmedGrn.php#L462): `->can('maintenance.assets.register-from-receipt')`; `->can('maintenance.assets.manage-all-companies')`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[RegisterAssetsFromGrnRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/RegisterAssetsFromGrnRequest.php#L70)

```php
{
        return [
            'goods_receipt_item_id' => [
                'required',
                'integer',
                'min:1',
            ],

            'idempotency_key' => [
                'required',
                'uuid',
            ],

            'units' => [
                'required',
                'array',
                'list',
                'min:1',
                'max:50',
            ],

            'units.*' => [
                'required',
                'array:office_asset_id,asset_name,asset_type,serial_number',
            ],

            'units.*.office_asset_id' => ['required', 'integer', 'min:1', 'distinct'],

            'units.*.asset_name' => [
                'required',
                'string',
                'min:2',
                'max:200',
            ],

            'units.*.asset_type' => [
                'required',
                'string',
                Rule::in([
                    'vehicle',
                    'heavy_equipment',
                    'office_equipment',
                    'building',
                    'facility',
                ]),
            ],

            'units.*.serial_number' => [
                'sometimes',
                'nullable',
                'string',
                'max:120',
            ],

            'company_id' => ['prohibited'],
            'owner_company_id' => ['prohibited'],
            'location_company_id' => ['prohibited'],
            'location_company' => ['prohibited'],
            'inventory_status' => ['prohibited'],
            'location_source' => ['prohibited'],
            'asset_code' => ['prohibited'],
            'registered_units' => ['prohibited'],
            'office_asset_id' => ['prohibited'],
        ];
    }
```

**Response yang terdeteksi:**
- [MaintenanceAssetRegistrationController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetRegistrationController.php#L71): `ApiResponse::success( data: $result['data'], message: $result['replayed'] ? 'Registrasi lama dikembalikan tanpa membuat aset baru.' : 'Registrasi aset berhasil.', status: $result['replayed'] ? 200 : 201 )`; `ApiResponse::error( $exception->getMessage(), 409 )`.

**Source terkait:** [RegisterAssetsFromConfirmedGrn::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RegisterAssetsFromConfirmedGrn.php#L28), [RegisterAssetsFromGrnRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/RegisterAssetsFromGrnRequest.php#L70), [RegisterAssetsFromGrnRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/RegisterAssetsFromGrnRequest.php#L13), [RegisterAssetsFromGrnRequest::prepareForValidation()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/RegisterAssetsFromGrnRequest.php#L24), [RegisterAssetsFromConfirmedGrn::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RegisterAssetsFromConfirmedGrn.php#L462).

### MaintenanceAssetDisposalController (4 route)

#### 3. `GET|HEAD /api/v1/maintenance/asset-disposals`

- Route: `v1.maintenance.asset-disposals.index`. Handler: [MaintenanceAssetDisposalController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetDisposalController.php#L18).
- Middleware tambahan: `Illuminate\Auth\Middleware\Authorize:maintenance.asset-disposals.view`

**Otorisasi yang terdeteksi:**
- [MaintenanceAssetDisposalController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetDisposalController.php#L18): `->authorize($request->user(), 'view', $company, $location)`.
- [ManageMaintenanceAssetDisposal::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L143): `->can('maintenance.asset-disposals.view')`; `->can('maintenance.asset-disposals.'.$operation)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceAssetDisposalController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetDisposalController.php#L18)

```php
[
            'company_id' => ['required', 'integer', 'min:1'],
            'location_company_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', 'in:requested,approved,rejected,cancelled,completed'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceAssetDisposalController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetDisposalController.php#L18): `ApiResponse::success($rows, meta: ['pagination' => [ 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), ]])`.

**Source terkait:** [ManageMaintenanceAssetDisposal::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L143), [ManageMaintenanceAssetDisposal::state()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L168).

#### 4. `POST /api/v1/maintenance/asset-disposals`

- Route: `v1.maintenance.asset-disposals.store`. Handler: [MaintenanceAssetDisposalController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetDisposalController.php#L57).
- Middleware tambahan: `Illuminate\Auth\Middleware\Authorize:maintenance.asset-disposals.create`

**Otorisasi yang terdeteksi:**
- [ManageMaintenanceAssetDisposal::create()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L27): `->authorize($actor, 'create', $owner, $location)`; `->authorize($actor, 'create', (int) $prior->company_id, (int) $prior->location_company_id)`.
- [ManageMaintenanceAssetDisposal::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L143): `->can('maintenance.asset-disposals.view')`; `->can('maintenance.asset-disposals.'.$operation)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[ManageMaintenanceAssetDisposal::create()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L27)

```php
[
            'asset_id' => ['required', 'integer', 'min:1'],
            'disposal_type' => ['required', 'string', 'in:sale,scrap'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceAssetDisposalController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetDisposalController.php#L57): `ApiResponse::success($result['row']->toArray(), status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']])`.

**Source terkait:** [MaintenanceAssetDisposalController::requireBody()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetDisposalController.php#L75), [ManageMaintenanceAssetDisposal::create()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L27), [ManageMaintenanceAssetDisposal::coordinate()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L176), [ManageMaintenanceAssetDisposal::linkedOffice()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L182), [ManageMaintenanceAssetDisposal::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L143), [ManageMaintenanceAssetDisposal::state()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L168), [ManageMaintenanceAssetDisposal::assertNoOtherReservation()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L194).

#### 5. `GET|HEAD /api/v1/maintenance/asset-disposals/{disposal}`

- Route: `v1.maintenance.asset-disposals.show`. Handler: [MaintenanceAssetDisposalController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetDisposalController.php#L46).
- Middleware tambahan: `Illuminate\Auth\Middleware\Authorize:maintenance.asset-disposals.view`

**Otorisasi yang terdeteksi:**
- [MaintenanceAssetDisposalController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetDisposalController.php#L46): `->authorize($request->user(), 'view', (int) $row->company_id, (int) $row->location_company_id)`.
- [ManageMaintenanceAssetDisposal::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L143): `->can('maintenance.asset-disposals.view')`; `->can('maintenance.asset-disposals.'.$operation)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceAssetDisposalController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetDisposalController.php#L46): `ApiResponse::success($row->load('events')->toArray() + $state)`.

**Source terkait:** [ManageMaintenanceAssetDisposal::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L143), [ManageMaintenanceAssetDisposal::state()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L168).

#### 6. `POST /api/v1/maintenance/asset-disposals/{disposal}/{operation}`

- Route: `v1.maintenance.asset-disposals.transition`. Handler: [MaintenanceAssetDisposalController::transition()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetDisposalController.php#L66).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageMaintenanceAssetDisposal::transition()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L74): `->can('maintenance.asset-disposals.view')`; `->can('maintenance.asset-disposals.'.$operation)`; `->authorize($actor, $operation, (int) $row->company_id, (int) $row->location_company_id)`.
- [ManageMaintenanceAssetDisposal::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L143): `->can('maintenance.asset-disposals.view')`; `->can('maintenance.asset-disposals.'.$operation)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[ManageMaintenanceAssetDisposal::transition()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L74)

```php
[
            'expected_sequence_no' => ['required', 'integer', 'between:0,1'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
            ...($operation === 'complete' ? ['release_reference' => ['required', 'string', 'max:500']] : []),
        ]
```

**Response yang terdeteksi:**
- [MaintenanceAssetDisposalController::transition()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetDisposalController.php#L66): `ApiResponse::success($result['event']->toArray(), status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']])`.

**Source terkait:** [MaintenanceAssetDisposalController::requireBody()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetDisposalController.php#L75), [ManageMaintenanceAssetDisposal::transition()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L74), [ManageMaintenanceAssetDisposal::coordinate()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L176), [ManageMaintenanceAssetDisposal::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L143), [ManageMaintenanceAssetDisposal::state()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L168), [ManageMaintenanceAssetDisposal::eligible()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L206), [ManageMaintenanceAssetDisposal::release()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L227), [ManageMaintenanceAssetDisposal::assertNoOtherReservation()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L194), [ManageMaintenanceAssetDisposal::linkedOffice()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceAssetDisposal.php#L182).

### MaintenanceAssetController (3 route)

#### 7. `GET|HEAD /api/v1/maintenance/assets`

- Route: `v1.maintenance.assets.index`. Handler: [MaintenanceAssetController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetController.php#L21).
- Middleware tambahan: `Illuminate\Auth\Middleware\Authorize:maintenance.assets.view`

**Otorisasi yang terdeteksi:**
- [MaintenanceAssetController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetController.php#L21): `Gate::authorize( 'viewAny', MaintenanceAsset::class )`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceAssetController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetController.php#L21)

```php
[
            'search' => [
                'sometimes',
                'string',
                'max:100',
            ],

            'company_id' => [
                'sometimes',
                'integer',
                Rule::exists('companies', 'id'),
            ],

            // company_id remains the owner filter; location is a separate dimension.
            'location_company_id' => [
                'sometimes',
                'integer',
                Rule::exists('companies', 'id'),
            ],

            'asset_type' => [
                'sometimes',
                'string',
                'max:40',
            ],

            'is_active' => [
                'sometimes',
                'boolean',
            ],

            'per_page' => [
                'sometimes',
                'integer',
                'between:1,100',
            ],

            'page' => [
                'sometimes',
                'integer',
                'min:1',
            ],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceAssetController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetController.php#L21): `ApiResponse::success( data: $assets, message: 'Daftar aset berhasil diambil.', meta: [ 'pagination' => [ 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), ], ], )`.

#### 8. `GET|HEAD /api/v1/maintenance/assets/{asset}`

- Route: `v1.maintenance.assets.show`. Handler: [MaintenanceAssetController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetController.php#L171).
- Middleware tambahan: `Illuminate\Auth\Middleware\Authorize:maintenance.assets.view`

**Otorisasi yang terdeteksi:**
- [MaintenanceAssetController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetController.php#L171): `Gate::authorize('view', $asset)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceAssetController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetController.php#L171): `ApiResponse::success( data: (new MaintenanceAssetResource($asset)) ->toArray($request), message: 'Detail aset berhasil diambil.', )`.

#### 9. `PATCH /api/v1/maintenance/assets/{asset}`

- Route: `v1.maintenance.assets.update`. Handler: [MaintenanceAssetController::update()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetController.php#L191).
- Middleware tambahan: `Illuminate\Auth\Middleware\Authorize:maintenance.assets.manage`

**Otorisasi yang terdeteksi:**
- [UpdateMaintenanceAssetMetadata::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/UpdateMaintenanceAssetMetadata.php#L22): `->authorize( 'update', $asset )`.
- [UpdateMaintenanceAssetRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/UpdateMaintenanceAssetRequest.php#L15): `Gate::allows('update', $asset)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[UpdateMaintenanceAssetRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/UpdateMaintenanceAssetRequest.php#L54)

```php
{
        return [
            'asset_name' => [
                'sometimes',
                'required',
                'string',
                'max:200',
            ],

            'serial_number' => [
                'sometimes',
                'nullable',
                'string',
                'max:120',
            ],

            'location' => [
                'sometimes',
                'nullable',
                'string',
                'max:200',
            ],

            'notes' => [
                'sometimes',
                'nullable',
                'string',
                'max:5000',
            ],

            'reason' => [
                'required',
                'string',
                'min:10',
                'max:1000',
            ],

            // Tidak boleh mengubah identitas,
            // kepemilikan maupun sumber aset.
            'id' => ['prohibited'],
            'company_id' => ['prohibited'],
            'owner_company_id' => ['prohibited'],
            'location_company_id' => ['prohibited'],
            'location_company' => ['prohibited'],
            'inventory_status' => ['prohibited'],
            'location_source' => ['prohibited'],
            'sequence_number' => ['prohibited'],
            'asset_code' => ['prohibited'],
            'asset_type' => ['prohibited'],
            'item_id' => ['prohibited'],
            'office_asset_id' => ['prohibited'],
            'source_goods_receipt_item_id' => [
                'prohibited',
            ],

            'receipt_unit_ordinal' => ['prohibited'],
            'registration_source' => ['prohibited'],
            'registered_by' => ['prohibited'],
            'registered_at' => ['prohibited'],
            'is_active' => ['prohibited'],

            'created_at' => ['prohibited'],
            'updated_at' => ['prohibited'],
            'deleted_at' => ['prohibited'],
        ];
    }
```

**Response yang terdeteksi:**
- [MaintenanceAssetController::update()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssetController.php#L191): `ApiResponse::success( data: (new MaintenanceAssetResource($updated))->toArray($request), message: 'Metadata aset berhasil diperbarui.', )`.

**Source terkait:** [UpdateMaintenanceAssetMetadata::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/UpdateMaintenanceAssetMetadata.php#L22), [UpdateMaintenanceAssetRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/UpdateMaintenanceAssetRequest.php#L54), [UpdateMaintenanceAssetRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/UpdateMaintenanceAssetRequest.php#L15), [UpdateMaintenanceAssetRequest::prepareForValidation()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/UpdateMaintenanceAssetRequest.php#L23).

### MaintenanceAtkCountController (2 route)

#### 10. `POST /api/v1/maintenance/atk/counts`

- Route: `v1.maintenance.atk.counts.store`. Handler: [MaintenanceAtkCountController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkCountController.php#L23).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [RecordMaintenanceAtkCount::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RecordMaintenanceAtkCount.php#L25): `->can($permission)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceAtkCountController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkCountController.php#L23)

```php
[
            'item_id' => ['required', 'integer', 'min:1'],
            'company_id' => ['required', 'integer', 'min:1'],
            'expected_quantity' => ['required', 'string', $quantity],
            'counted_quantity' => ['required', 'string', $quantity],
            'count_type' => ['required', 'string', 'in:monthly,ad_hoc'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceAtkCountController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkCountController.php#L23): `ApiResponse::success($action->receipt($result['row']), status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']])`; `ApiResponse::error($e->getMessage(), 409)`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [RecordMaintenanceAtkCount::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RecordMaintenanceAtkCount.php#L160): `id, item_id, company_id, counted_by, count_type, unit, expected_quantity, counted_quantity, quantity_difference, result, stock_adjustment_id, movement_id, reason, created_at`.

**Source terkait:** [RecordMaintenanceAtkCount::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RecordMaintenanceAtkCount.php#L34), [RecordMaintenanceAtkCount::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RecordMaintenanceAtkCount.php#L160), [RecordMaintenanceAtkCount::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RecordMaintenanceAtkCount.php#L25), [RecordMaintenanceAtkCount::verify()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RecordMaintenanceAtkCount.php#L123).

#### 11. `GET|HEAD /api/v1/maintenance/atk/counts`

- Route: `v1.maintenance.atk.counts.index`. Handler: [MaintenanceAtkCountController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkCountController.php#L55).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [RecordMaintenanceAtkCount::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RecordMaintenanceAtkCount.php#L25): `->can($permission)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceAtkCountController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkCountController.php#L55)

```php
[
                    'company_id' => ['required', 'integer', 'min:1'],
                    'month' => ['required', 'string', 'date_format:Y-m'],
                    'item_id' => ['sometimes', 'integer', 'min:1'],
                    'count_type' => ['sometimes', 'string', 'in:monthly,ad_hoc'],
                    'page' => ['sometimes', 'integer', 'between:1,100000'],
                    'per_page' => ['sometimes', 'integer', 'between:1,100'],
                ]
```

**Response yang terdeteksi:**
- [MaintenanceAtkCountController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkCountController.php#L55): `ApiResponse::success($data, meta: [ 'company_id' => (int) $company->id, 'month' => $filters['month'], 'timezone' => 'Asia/Jakarta', 'pagination' => ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'per_page' => $rows->perPage(), 'total' => $rows->total()], ])`; `ApiResponse::error($e->getMessage(), 409)`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [RecordMaintenanceAtkCount::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RecordMaintenanceAtkCount.php#L160): `id, item_id, company_id, counted_by, count_type, unit, expected_quantity, counted_quantity, quantity_difference, result, stock_adjustment_id, movement_id, reason, created_at`.

**Source terkait:** [RecordMaintenanceAtkCount::verify()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RecordMaintenanceAtkCount.php#L123), [RecordMaintenanceAtkCount::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RecordMaintenanceAtkCount.php#L160), [RecordMaintenanceAtkCount::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RecordMaintenanceAtkCount.php#L25).

### MaintenanceAtkProcurementController (3 route)

#### 12. `GET|HEAD /api/v1/maintenance/atk/low-stock`

- Route: `v1.maintenance.atk.low-stock`. Handler: [MaintenanceAtkProcurementController::lowStock()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkProcurementController.php#L26).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [RecordMaintenanceAtkCount::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RecordMaintenanceAtkCount.php#L25): `->can($permission)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceAtkProcurementController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkProcurementController.php#L123)

```php
[
            'company_id' => ['required', 'integer', 'min:1'],
            'item_id' => ['sometimes', 'integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'between:1,100000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            ...($history ? ['month' => ['required', 'string', 'date_format:Y-m'],
                'proposal_type' => ['sometimes', 'string', 'in:monthly,urgent']] : []),
        ]
```

**Response yang terdeteksi:**
- [MaintenanceAtkProcurementController::lowStock()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkProcurementController.php#L26): `ApiResponse::success($data, meta: ['company_id' => (int) $company->id, 'balance_basis' => 'recorded_company_locations', 'as_of' => CarbonImmutable::now('UTC')->toISOString(), 'pagination' => $this->pagination($rows)])`.

**Source terkait:** [MaintenanceAtkProcurementController::authorizeRead()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkProcurementController.php#L116), [MaintenanceAtkProcurementController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkProcurementController.php#L123), [MaintenanceAtkProcurementController::pagination()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkProcurementController.php#L138), [RecordMaintenanceAtkCount::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RecordMaintenanceAtkCount.php#L25).

#### 13. `POST /api/v1/maintenance/atk/procurement-proposals`

- Route: `v1.maintenance.atk.procurement-proposals.store`. Handler: [MaintenanceAtkProcurementController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkProcurementController.php#L57).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [RecordMaintenanceAtkCount::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RecordMaintenanceAtkCount.php#L25): `->can($permission)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceAtkProcurementController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkProcurementController.php#L57)

```php
[
            'item_id' => ['required', 'integer', 'min:1'],
            'company_id' => ['required', 'integer', 'min:1'],
            'expected_stock' => ['required', 'string', $decimal],
            'quantity' => ['required', 'string', $decimal, 'not_in:0,0.0,0.00,0.000'],
            'proposal_type' => ['required', 'string', 'in:monthly,urgent'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceAtkProcurementController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkProcurementController.php#L57): `ApiResponse::success($action->receipt($result['row']), status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']])`; `ApiResponse::error($e->getMessage(), 409)`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [ProposeMaintenanceAtkProcurement::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ProposeMaintenanceAtkProcurement.php#L102): `id, reference, company_id, item_id, proposed_by, proposal_type, sku, unit, stock_snapshot, minimum_snapshot, quantity, reason, created_at, po_line_hint, notes`.

**Source terkait:** [ProposeMaintenanceAtkProcurement::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ProposeMaintenanceAtkProcurement.php#L24), [ProposeMaintenanceAtkProcurement::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ProposeMaintenanceAtkProcurement.php#L102), [RecordMaintenanceAtkCount::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RecordMaintenanceAtkCount.php#L25).

#### 14. `GET|HEAD /api/v1/maintenance/atk/procurement-proposals`

- Route: `v1.maintenance.atk.procurement-proposals.index`. Handler: [MaintenanceAtkProcurementController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkProcurementController.php#L89).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [RecordMaintenanceAtkCount::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RecordMaintenanceAtkCount.php#L25): `->can($permission)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceAtkProcurementController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkProcurementController.php#L123)

```php
[
            'company_id' => ['required', 'integer', 'min:1'],
            'item_id' => ['sometimes', 'integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'between:1,100000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            ...($history ? ['month' => ['required', 'string', 'date_format:Y-m'],
                'proposal_type' => ['sometimes', 'string', 'in:monthly,urgent']] : []),
        ]
```

**Response yang terdeteksi:**
- [MaintenanceAtkProcurementController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkProcurementController.php#L89): `ApiResponse::success($rows->getCollection()->map(fn ($row) => $action->receipt($row))->values()->all(), meta: ['company_id' => (int) $company->id, 'month' => $filters['month'], 'timezone' => 'Asia/Jakarta', 'pagination' => $this->pagination($rows)])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [ProposeMaintenanceAtkProcurement::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ProposeMaintenanceAtkProcurement.php#L102): `id, reference, company_id, item_id, proposed_by, proposal_type, sku, unit, stock_snapshot, minimum_snapshot, quantity, reason, created_at, po_line_hint, notes`.

**Source terkait:** [MaintenanceAtkProcurementController::authorizeRead()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkProcurementController.php#L116), [MaintenanceAtkProcurementController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkProcurementController.php#L123), [MaintenanceAtkProcurementController::pagination()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkProcurementController.php#L138), [ProposeMaintenanceAtkProcurement::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ProposeMaintenanceAtkProcurement.php#L102), [RecordMaintenanceAtkCount::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RecordMaintenanceAtkCount.php#L25).

### MaintenanceAtkReportController (2 route)

#### 15. `GET|HEAD /api/v1/maintenance/atk/movements`

- Route: `v1.maintenance.atk.movements`. Handler: [MaintenanceAtkReportController::movements()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkReportController.php#L30).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceAtkReportController::report()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkReportController.php#L35): `->can('inventory.view')`; `->can('maintenance.atk.view')`; `->can('maintenance.atk.view-all-companies')`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceAtkReportController::report()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkReportController.php#L35)

```php
[
                'company_id' => ['required', 'integer', 'min:1'],
                'date_from' => ['required', 'string', 'date_format:Y-m-d'],
                'date_to' => ['required', 'string', 'date_format:Y-m-d'],
                'item_id' => ['sometimes', 'integer', 'min:1'],
                'page' => ['sometimes', 'integer', 'between:1,100000'],
                'per_page' => ['sometimes', 'integer', 'between:1,100'],
                ...($summary ? [] : ['direction' => ['sometimes', 'string', 'in:in,out,neutral']]),
            ]
```

**Response yang terdeteksi:**
- [MaintenanceAtkReportController::report()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkReportController.php#L35): `ApiResponse::success($data, meta: [ 'company_id' => (int) $company->id, 'company_name' => $company->name, 'date_from' => $filters['date_from'], 'date_to' => $filters['date_to'], 'timezone' => 'Asia/Jakarta', 'classification_basis' => 'current_item_category', 'pagination' => ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'per_page' => $rows->perPage(), 'total' => $rows->total()], ])`.

**Source terkait:** [MaintenanceAtkReportController::report()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkReportController.php#L35).

#### 16. `GET|HEAD /api/v1/maintenance/atk/summary`

- Route: `v1.maintenance.atk.summary`. Handler: [MaintenanceAtkReportController::summary()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkReportController.php#L25).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceAtkReportController::report()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkReportController.php#L35): `->can('inventory.view')`; `->can('maintenance.atk.view')`; `->can('maintenance.atk.view-all-companies')`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceAtkReportController::report()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkReportController.php#L35)

```php
[
                'company_id' => ['required', 'integer', 'min:1'],
                'date_from' => ['required', 'string', 'date_format:Y-m-d'],
                'date_to' => ['required', 'string', 'date_format:Y-m-d'],
                'item_id' => ['sometimes', 'integer', 'min:1'],
                'page' => ['sometimes', 'integer', 'between:1,100000'],
                'per_page' => ['sometimes', 'integer', 'between:1,100'],
                ...($summary ? [] : ['direction' => ['sometimes', 'string', 'in:in,out,neutral']]),
            ]
```

**Response yang terdeteksi:**
- [MaintenanceAtkReportController::report()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkReportController.php#L35): `ApiResponse::success($data, meta: [ 'company_id' => (int) $company->id, 'company_name' => $company->name, 'date_from' => $filters['date_from'], 'date_to' => $filters['date_to'], 'timezone' => 'Asia/Jakarta', 'classification_basis' => 'current_item_category', 'pagination' => ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'per_page' => $rows->perPage(), 'total' => $rows->total()], ])`.

**Source terkait:** [MaintenanceAtkReportController::report()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAtkReportController.php#L35).

### MaintenancePreventiveReminderController (9 route)

#### 17. `GET|HEAD /api/v1/maintenance/companies/{company}/preventive-reminder-configs`

- Route: `v1.maintenance.preventive-reminder-configs.index`. Handler: [MaintenancePreventiveReminderController::configs()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L32).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenancePreventiveReminderController::configs()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L32): `Gate::authorize('viewPreventiveReminderConfig', MaintenanceVehicleProfile::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenancePreventiveReminderController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L145)

```php
['page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'], ...$extra]
```

**Response yang terdeteksi:**
- [MaintenancePreventiveReminderController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L178): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenancePreventiveReminderData::config()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenancePreventiveReminderData.php#L15): `id, company_id, effective_from, enabled, channel, timezone, scan_time, repeat_days, max_attempts, ga_user_ids, published_by, published_at, reason`.

**Source terkait:** [MaintenancePreventiveReminderController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L145), [MaintenancePreventiveReminderController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L165), [MaintenancePreventiveReminderData::config()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenancePreventiveReminderData.php#L15), [MaintenancePreventiveReminderController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L178), [MaintenancePreventiveReminderController::historyMeta()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L173).

#### 18. `POST /api/v1/maintenance/companies/{company}/preventive-reminder-configs`

- Route: `v1.maintenance.preventive-reminder-configs.store`. Handler: [MaintenancePreventiveReminderController::publish()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L58).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [PublishPreventiveReminderConfig::publish()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishPreventiveReminderConfig.php#L35): `->authorize('managePreventiveReminderConfig', MaintenanceVehicleProfile::class)`.
- [PublishPreventiveReminderConfigRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/PublishPreventiveReminderConfigRequest.php#L15): `Gate::allows('managePreventiveReminderConfig', MaintenanceVehicleProfile::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[PublishPreventiveReminderConfigRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/PublishPreventiveReminderConfigRequest.php#L20)

```php
{
        return PublishPreventiveReminderConfig::rules();
    }
```

**Response yang terdeteksi:**
- [MaintenancePreventiveReminderController::publish()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L58): `ApiResponse::error($exception->getMessage(), 409)`.
- [MaintenancePreventiveReminderController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L178): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenancePreventiveReminderData::config()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenancePreventiveReminderData.php#L15): `id, company_id, effective_from, enabled, channel, timezone, scan_time, repeat_days, max_attempts, ga_user_ids, published_by, published_at, reason`.

**Source terkait:** [MaintenancePreventiveReminderController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L178), [PublishPreventiveReminderConfig::publish()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishPreventiveReminderConfig.php#L35), [MaintenancePreventiveReminderData::config()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenancePreventiveReminderData.php#L15), [PublishPreventiveReminderConfigRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/PublishPreventiveReminderConfigRequest.php#L20), [PublishPreventiveReminderConfigRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/PublishPreventiveReminderConfigRequest.php#L15), [PublishPreventiveReminderConfig::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishPreventiveReminderConfig.php#L22).

#### 19. `GET|HEAD /api/v1/maintenance/companies/{company}/preventive-reminder-configs/effective`

- Route: `v1.maintenance.preventive-reminder-configs.effective`. Handler: [MaintenancePreventiveReminderController::effective()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L45).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenancePreventiveReminderController::effective()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L45): `Gate::authorize('viewPreventiveReminderConfig', MaintenanceVehicleProfile::class)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenancePreventiveReminderController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L178): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenancePreventiveReminderData::config()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenancePreventiveReminderData.php#L15): `id, company_id, effective_from, enabled, channel, timezone, scan_time, repeat_days, max_attempts, ga_user_ids, published_by, published_at, reason`.

**Source terkait:** [MaintenancePreventiveReminderController::noFilters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L158), [MaintenancePreventiveReminderController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L178), [ResolvePreventiveReminderConfig::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolvePreventiveReminderConfig.php#L14), [MaintenancePreventiveReminderData::config()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenancePreventiveReminderData.php#L15).

#### 20. `GET|HEAD /api/v1/maintenance/preventive-reminder-deliveries`

- Route: `v1.maintenance.preventive-reminder-deliveries.index`. Handler: [MaintenancePreventiveReminderController::deliveries()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L85).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenancePreventiveReminderController::authorizeHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L130): `Gate::authorize('viewPreventiveReminderHistory', MaintenanceVehicleProfile::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenancePreventiveReminderController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L145)

```php
['page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'], ...$extra]
```

**Response yang terdeteksi:**
- [MaintenancePreventiveReminderController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L178): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenancePreventiveReminderData::delivery()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenancePreventiveReminderData.php#L43): `id, signal_id, owner_company_id, vehicle_profile_id, kind, stage, config_version_id, recipient_user_id, ga_user_id, pic_assignment_id, channel, repeat_slot, scheduled_for, created_at, status`.

**Source terkait:** [MaintenancePreventiveReminderController::authorizeHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L130), [MaintenancePreventiveReminderController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L145), [MaintenancePreventiveReminderController::scopeRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L135), [MaintenancePreventiveReminderController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L165), [PreventiveReminderHistory::deliveries()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/PreventiveReminderHistory.php#L47), [MaintenancePreventiveReminderData::delivery()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenancePreventiveReminderData.php#L43), [MaintenancePreventiveReminderController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L178), [MaintenancePreventiveReminderController::historyMeta()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L173).

#### 21. `GET|HEAD /api/v1/maintenance/preventive-reminder-deliveries/{delivery}`

- Route: `v1.maintenance.preventive-reminder-deliveries.show`. Handler: [MaintenancePreventiveReminderController::delivery()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L98).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenancePreventiveReminderController::authorizeHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L130): `Gate::authorize('viewPreventiveReminderHistory', MaintenanceVehicleProfile::class)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenancePreventiveReminderController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L178): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenancePreventiveReminderData::delivery()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenancePreventiveReminderData.php#L43): `id, signal_id, owner_company_id, vehicle_profile_id, kind, stage, config_version_id, recipient_user_id, ga_user_id, pic_assignment_id, channel, repeat_slot, scheduled_for, created_at, status`.

**Source terkait:** [MaintenancePreventiveReminderController::authorizeHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L130), [MaintenancePreventiveReminderController::noFilters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L158), [MaintenancePreventiveReminderController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L178), [MaintenancePreventiveReminderController::historyMeta()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L173), [PreventiveReminderHistory::deliveries()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/PreventiveReminderHistory.php#L47), [MaintenancePreventiveReminderData::delivery()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenancePreventiveReminderData.php#L43).

#### 22. `GET|HEAD /api/v1/maintenance/preventive-reminder-deliveries/{delivery}/events`

- Route: `v1.maintenance.preventive-reminder-deliveries.events`. Handler: [MaintenancePreventiveReminderController::deliveryEvents()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L113).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenancePreventiveReminderController::authorizeHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L130): `Gate::authorize('viewPreventiveReminderHistory', MaintenanceVehicleProfile::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenancePreventiveReminderController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L145)

```php
['page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'], ...$extra]
```

**Response yang terdeteksi:**
- [MaintenancePreventiveReminderController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L178): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenancePreventiveReminderData::event()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenancePreventiveReminderData.php#L58): `id, signal_id, delivery_id, event, attempt_no, blocked_day, reason_code, created_at`.

**Source terkait:** [MaintenancePreventiveReminderController::authorizeHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L130), [MaintenancePreventiveReminderController::events()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L120), [MaintenancePreventiveReminderController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L145), [MaintenancePreventiveReminderController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L165), [MaintenancePreventiveReminderData::event()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenancePreventiveReminderData.php#L58), [MaintenancePreventiveReminderController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L178), [MaintenancePreventiveReminderController::historyMeta()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L173).

#### 23. `GET|HEAD /api/v1/maintenance/preventive-reminder-signals`

- Route: `v1.maintenance.preventive-reminder-signals.index`. Handler: [MaintenancePreventiveReminderController::signals()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L69).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenancePreventiveReminderController::authorizeHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L130): `Gate::authorize('viewPreventiveReminderHistory', MaintenanceVehicleProfile::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenancePreventiveReminderController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L145)

```php
['page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'], ...$extra]
```

**Response yang terdeteksi:**
- [MaintenancePreventiveReminderController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L178): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenancePreventiveReminderData::signal()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenancePreventiveReminderData.php#L28): `id, owner_company_id, asset_id, vehicle_profile_id, kind, stage, plan_id, cycle_id, requirement_id, document_version_id, check_id, as_of_date, created_at, deliveries_count, blocked_events_count`.

**Source terkait:** [MaintenancePreventiveReminderController::authorizeHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L130), [MaintenancePreventiveReminderController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L145), [MaintenancePreventiveReminderController::scopeRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L135), [MaintenancePreventiveReminderController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L165), [PreventiveReminderHistory::signals()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/PreventiveReminderHistory.php#L25), [MaintenancePreventiveReminderData::signal()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenancePreventiveReminderData.php#L28), [MaintenancePreventiveReminderController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L178), [MaintenancePreventiveReminderController::historyMeta()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L173).

#### 24. `GET|HEAD /api/v1/maintenance/preventive-reminder-signals/{signal}`

- Route: `v1.maintenance.preventive-reminder-signals.show`. Handler: [MaintenancePreventiveReminderController::signal()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L77).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenancePreventiveReminderController::authorizeHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L130): `Gate::authorize('viewPreventiveReminderHistory', MaintenanceVehicleProfile::class)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenancePreventiveReminderController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L178): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenancePreventiveReminderData::signal()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenancePreventiveReminderData.php#L28): `id, owner_company_id, asset_id, vehicle_profile_id, kind, stage, plan_id, cycle_id, requirement_id, document_version_id, check_id, as_of_date, created_at, deliveries_count, blocked_events_count`.

**Source terkait:** [MaintenancePreventiveReminderController::authorizeHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L130), [MaintenancePreventiveReminderController::noFilters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L158), [MaintenancePreventiveReminderController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L178), [MaintenancePreventiveReminderController::historyMeta()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L173), [PreventiveReminderHistory::signals()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/PreventiveReminderHistory.php#L25), [MaintenancePreventiveReminderData::signal()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenancePreventiveReminderData.php#L28).

#### 25. `GET|HEAD /api/v1/maintenance/preventive-reminder-signals/{signal}/events`

- Route: `v1.maintenance.preventive-reminder-signals.events`. Handler: [MaintenancePreventiveReminderController::signalEvents()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L106).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenancePreventiveReminderController::authorizeHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L130): `Gate::authorize('viewPreventiveReminderHistory', MaintenanceVehicleProfile::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenancePreventiveReminderController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L145)

```php
['page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'], ...$extra]
```

**Response yang terdeteksi:**
- [MaintenancePreventiveReminderController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L178): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenancePreventiveReminderData::event()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenancePreventiveReminderData.php#L58): `id, signal_id, delivery_id, event, attempt_no, blocked_day, reason_code, created_at`.

**Source terkait:** [MaintenancePreventiveReminderController::authorizeHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L130), [MaintenancePreventiveReminderController::events()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L120), [MaintenancePreventiveReminderController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L145), [MaintenancePreventiveReminderController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L165), [MaintenancePreventiveReminderData::event()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenancePreventiveReminderData.php#L58), [MaintenancePreventiveReminderController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L178), [MaintenancePreventiveReminderController::historyMeta()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePreventiveReminderController.php#L173).

### MaintenanceDocumentWorkflowController (17 route)

#### 26. `GET|HEAD /api/v1/maintenance/document-checks/{check}`

- Route: `v1.maintenance.document-checks.show`. Handler: [MaintenanceDocumentWorkflowController::check()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L103).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::check()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L103): `Gate::authorize('viewDocuments', $check->requirement->vehicleProfile)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceDocumentWorkflowData::check()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L65): `id, requirement_id, rule_version_id, document_version_id, check_date, result, checked_by, created_at, status, decision`.

**Source terkait:** [MaintenanceDocumentWorkflowController::noFilters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L190), [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215), [MaintenanceDocumentWorkflowData::check()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L65).

#### 27. `POST /api/v1/maintenance/document-checks/{check}/approve`

- Route: `v1.maintenance.document-checks.approve`. Handler: [MaintenanceDocumentWorkflowController::approveCheck()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L149).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageDocumentChecks::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L108): `->authorize('decideDocumentCheck', $initial->requirement->vehicleProfile)`; `->authorize('decideDocumentCheck', $profile)`.
- [DocumentWorkflowRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L22): `Gate::allows($ability, $subject)`; `Gate::allows('downloadDocumentFile', $subject)`.
- [ManageDocumentChecks::authorizeLinked()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L162): `->authorize('downloadDocumentFile', $profile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[DocumentWorkflowRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L60)

```php
{
        return match ($this->route()->getActionMethod()) {
            'proposeRule' => ManageDocumentRules::proposalRules(),
            'submitVersion' => ManageDocumentEvidence::submissionRules(),
            'submitCheck' => ManageDocumentChecks::submissionRules(),
            'approveRule', 'rejectRule' => ManageDocumentRules::decisionRules(),
            'approveVersion', 'rejectVersion' => ManageDocumentEvidence::decisionRules(),
            'approveCheck', 'rejectCheck' => ManageDocumentChecks::decisionRules(),
            default => [],
        };
    }
```

**Response yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::command()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L159): `ApiResponse::error($exception->getMessage(), 409)`; `ApiResponse::error($exception->getMessage(), $exception->httpStatus)`.
- [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceDocumentWorkflowData::decision()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L77): `id, requirement_id, decision, decided_by, decided_at`.

**Source terkait:** [MaintenanceDocumentWorkflowController::command()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L159), [ManageDocumentChecks::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L108), [MaintenanceDocumentWorkflowData::decision()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L77), [DocumentWorkflowRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L60), [DocumentWorkflowRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L22), [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215), [ManageDocumentChecks::lockRequirement()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L169), [ManageDocumentChecks::authorizeLinked()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L162), [ManageDocumentChecks::assertEligible()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L182), [ManageDocumentChecks::assertObservation()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L190), [ManageDocumentRules::proposalRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L26), [ManageDocumentEvidence::submissionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L34), [ManageDocumentChecks::submissionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L29), [ManageDocumentRules::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L40), [ManageDocumentEvidence::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L54), [ManageDocumentChecks::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L42).

#### 28. `POST /api/v1/maintenance/document-checks/{check}/reject`

- Route: `v1.maintenance.document-checks.reject`. Handler: [MaintenanceDocumentWorkflowController::rejectCheck()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L154).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageDocumentChecks::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L108): `->authorize('decideDocumentCheck', $initial->requirement->vehicleProfile)`; `->authorize('decideDocumentCheck', $profile)`.
- [DocumentWorkflowRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L22): `Gate::allows($ability, $subject)`; `Gate::allows('downloadDocumentFile', $subject)`.
- [ManageDocumentChecks::authorizeLinked()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L162): `->authorize('downloadDocumentFile', $profile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[DocumentWorkflowRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L60)

```php
{
        return match ($this->route()->getActionMethod()) {
            'proposeRule' => ManageDocumentRules::proposalRules(),
            'submitVersion' => ManageDocumentEvidence::submissionRules(),
            'submitCheck' => ManageDocumentChecks::submissionRules(),
            'approveRule', 'rejectRule' => ManageDocumentRules::decisionRules(),
            'approveVersion', 'rejectVersion' => ManageDocumentEvidence::decisionRules(),
            'approveCheck', 'rejectCheck' => ManageDocumentChecks::decisionRules(),
            default => [],
        };
    }
```

**Response yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::command()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L159): `ApiResponse::error($exception->getMessage(), 409)`; `ApiResponse::error($exception->getMessage(), $exception->httpStatus)`.
- [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceDocumentWorkflowData::decision()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L77): `id, requirement_id, decision, decided_by, decided_at`.

**Source terkait:** [MaintenanceDocumentWorkflowController::command()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L159), [ManageDocumentChecks::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L108), [MaintenanceDocumentWorkflowData::decision()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L77), [DocumentWorkflowRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L60), [DocumentWorkflowRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L22), [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215), [ManageDocumentChecks::lockRequirement()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L169), [ManageDocumentChecks::authorizeLinked()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L162), [ManageDocumentChecks::assertEligible()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L182), [ManageDocumentChecks::assertObservation()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L190), [ManageDocumentRules::proposalRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L26), [ManageDocumentEvidence::submissionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L34), [ManageDocumentChecks::submissionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L29), [ManageDocumentRules::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L40), [ManageDocumentEvidence::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L54), [ManageDocumentChecks::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L42).

#### 29. `GET|HEAD /api/v1/maintenance/document-requirements/{requirement}`

- Route: `v1.maintenance.document-requirements.show`. Handler: [MaintenanceDocumentWorkflowController::requirement()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L43).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::requirement()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L43): `Gate::authorize('viewDocuments', $requirement->vehicleProfile)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceDocumentWorkflowData::requirement()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L18): `id, vehicle_profile_id, document_type, created_by, created_at`.

**Source terkait:** [MaintenanceDocumentWorkflowController::noFilters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L190), [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215), [MaintenanceDocumentWorkflowData::requirement()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L18).

#### 30. `GET|HEAD /api/v1/maintenance/document-requirements/{requirement}/checks`

- Route: `v1.maintenance.document-checks.index`. Handler: [MaintenanceDocumentWorkflowController::checks()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L90).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::checks()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L90): `Gate::authorize('viewDocuments', $requirement->vehicleProfile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceDocumentWorkflowController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L177)

```php
['page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'], ...$extra]
```

**Response yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceDocumentWorkflowData::check()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L65): `id, requirement_id, rule_version_id, document_version_id, check_date, result, checked_by, created_at, status, decision`.

**Source terkait:** [MaintenanceDocumentWorkflowController::historyFilters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L172), [MaintenanceDocumentWorkflowController::statusFilter()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L197), [MaintenanceDocumentWorkflowController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L206), [MaintenanceDocumentWorkflowData::check()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L65), [MaintenanceDocumentWorkflowController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L177), [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215).

#### 31. `POST /api/v1/maintenance/document-requirements/{requirement}/checks`

- Route: `v1.maintenance.document-checks.store`. Handler: [MaintenanceDocumentWorkflowController::submitCheck()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L123).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageDocumentChecks::submit()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L48): `->authorize('submitDocumentCheck', $initial->vehicleProfile)`; `->authorize('submitDocumentCheck', $profile)`.
- [DocumentWorkflowRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L22): `Gate::allows($ability, $subject)`; `Gate::allows('downloadDocumentFile', $subject)`.
- [ManageDocumentChecks::authorizeLinked()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L162): `->authorize('downloadDocumentFile', $profile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[DocumentWorkflowRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L60)

```php
{
        return match ($this->route()->getActionMethod()) {
            'proposeRule' => ManageDocumentRules::proposalRules(),
            'submitVersion' => ManageDocumentEvidence::submissionRules(),
            'submitCheck' => ManageDocumentChecks::submissionRules(),
            'approveRule', 'rejectRule' => ManageDocumentRules::decisionRules(),
            'approveVersion', 'rejectVersion' => ManageDocumentEvidence::decisionRules(),
            'approveCheck', 'rejectCheck' => ManageDocumentChecks::decisionRules(),
            default => [],
        };
    }
```

**Response yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::command()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L159): `ApiResponse::error($exception->getMessage(), 409)`; `ApiResponse::error($exception->getMessage(), $exception->httpStatus)`.
- [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceDocumentWorkflowData::check()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L65): `id, requirement_id, rule_version_id, document_version_id, check_date, result, checked_by, created_at, status, decision`.

**Source terkait:** [MaintenanceDocumentWorkflowController::command()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L159), [ManageDocumentChecks::submit()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L48), [MaintenanceDocumentWorkflowData::check()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L65), [DocumentWorkflowRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L60), [DocumentWorkflowRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L22), [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215), [ManageDocumentChecks::lockRequirement()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L169), [ManageDocumentChecks::authorizeLinked()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L162), [ManageDocumentChecks::assertEligible()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L182), [ManageDocumentChecks::assertObservation()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L190), [ManageDocumentRules::proposalRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L26), [ManageDocumentEvidence::submissionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L34), [ManageDocumentChecks::submissionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L29), [ManageDocumentRules::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L40), [ManageDocumentEvidence::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L54), [ManageDocumentChecks::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L42).

#### 32. `GET|HEAD /api/v1/maintenance/document-requirements/{requirement}/rules`

- Route: `v1.maintenance.document-rules.index`. Handler: [MaintenanceDocumentWorkflowController::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L51).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L51): `Gate::authorize('viewDocuments', $requirement->vehicleProfile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceDocumentWorkflowController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L177)

```php
['page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'], ...$extra]
```

**Response yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceDocumentWorkflowData::rule()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L27): `id, requirement_id, effective_from, applicability, check_interval_months, check_warning_days, expiry_warning_days, proposed_by, created_at, status, decision`.

**Source terkait:** [MaintenanceDocumentWorkflowController::historyFilters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L172), [MaintenanceDocumentWorkflowController::statusFilter()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L197), [MaintenanceDocumentWorkflowController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L206), [MaintenanceDocumentWorkflowData::rule()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L27), [MaintenanceDocumentWorkflowController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L177), [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215).

#### 33. `GET|HEAD /api/v1/maintenance/document-requirements/{requirement}/versions`

- Route: `v1.maintenance.document-versions.index`. Handler: [MaintenanceDocumentWorkflowController::versions()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L69).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::versions()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L69): `Gate::authorize('viewDocuments', $requirement->vehicleProfile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceDocumentWorkflowController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L177)

```php
['page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'], ...$extra]
```

**Response yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceDocumentWorkflowData::version()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L40): `id, requirement_id, change_kind, previous_version_id, owner_company_id, issued_on, valid_from, expires_on, valid_from_at_utc, valid_from_timezone, expires_at_utc, expiry_timezone, submitted_by, created_at, status, decision, file, mime_type, size_bytes, uploaded_by`.

**Source terkait:** [MaintenanceDocumentWorkflowController::historyFilters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L172), [MaintenanceDocumentWorkflowController::statusFilter()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L197), [MaintenanceDocumentWorkflowController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L206), [MaintenanceDocumentWorkflowData::version()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L40), [MaintenanceDocumentWorkflowController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L177), [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215).

#### 34. `POST /api/v1/maintenance/document-requirements/{requirement}/versions`

- Route: `v1.maintenance.document-versions.store`. Handler: [MaintenanceDocumentWorkflowController::submitVersion()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L117).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageDocumentEvidence::submit()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L60): `->authorize('submitDocumentEvidence', $initial->vehicleProfile)`; `->authorize('submitDocumentEvidence', $profile)`.
- [DocumentWorkflowRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L22): `Gate::allows($ability, $subject)`; `Gate::allows('downloadDocumentFile', $subject)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[DocumentWorkflowRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L60)

```php
{
        return match ($this->route()->getActionMethod()) {
            'proposeRule' => ManageDocumentRules::proposalRules(),
            'submitVersion' => ManageDocumentEvidence::submissionRules(),
            'submitCheck' => ManageDocumentChecks::submissionRules(),
            'approveRule', 'rejectRule' => ManageDocumentRules::decisionRules(),
            'approveVersion', 'rejectVersion' => ManageDocumentEvidence::decisionRules(),
            'approveCheck', 'rejectCheck' => ManageDocumentChecks::decisionRules(),
            default => [],
        };
    }
```

**Response yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::command()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L159): `ApiResponse::error($exception->getMessage(), 409)`; `ApiResponse::error($exception->getMessage(), $exception->httpStatus)`.
- [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceDocumentWorkflowData::version()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L40): `id, requirement_id, change_kind, previous_version_id, owner_company_id, issued_on, valid_from, expires_on, valid_from_at_utc, valid_from_timezone, expires_at_utc, expiry_timezone, submitted_by, created_at, status, decision, file, mime_type, size_bytes, uploaded_by`.

**Source terkait:** [MaintenanceDocumentWorkflowController::command()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L159), [ManageDocumentEvidence::submit()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L60), [MaintenanceDocumentWorkflowData::version()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L40), [DocumentWorkflowRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L60), [DocumentWorkflowRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L22), [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215), [ManageDocumentEvidence::validateDates()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L234), [ManageDocumentEvidence::lockRequirement()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L213), [ManageDocumentEvidence::assertEligible()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L226), [ManageDocumentEvidence::assertIssued()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L275), [ManageDocumentEvidence::approvedTail()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L330), [ManageDocumentEvidence::assertSuccessor()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L306), [ManageDocumentRules::proposalRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L26), [ManageDocumentEvidence::submissionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L34), [ManageDocumentChecks::submissionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L29), [ManageDocumentRules::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L40), [ManageDocumentEvidence::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L54), [ManageDocumentChecks::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L42), [ManageDocumentEvidence::snapshot()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L282), [ManageDocumentEvidence::start()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L295).

#### 35. `GET|HEAD /api/v1/maintenance/document-rules/{rule}`

- Route: `v1.maintenance.document-rules.show`. Handler: [MaintenanceDocumentWorkflowController::rule()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L61).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::rule()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L61): `Gate::authorize('viewDocuments', $rule->requirement->vehicleProfile)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceDocumentWorkflowData::rule()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L27): `id, requirement_id, effective_from, applicability, check_interval_months, check_warning_days, expiry_warning_days, proposed_by, created_at, status, decision`.

**Source terkait:** [MaintenanceDocumentWorkflowController::noFilters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L190), [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215), [MaintenanceDocumentWorkflowData::rule()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L27).

#### 36. `POST /api/v1/maintenance/document-rules/{rule}/approve`

- Route: `v1.maintenance.document-rules.approve`. Handler: [MaintenanceDocumentWorkflowController::approveRule()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L129).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageDocumentRules::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L125): `->authorize('decideDocumentRule', $initial->requirement->vehicleProfile)`; `->authorize('decideDocumentRule', $profile)`.
- [DocumentWorkflowRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L22): `Gate::allows($ability, $subject)`; `Gate::allows('downloadDocumentFile', $subject)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[DocumentWorkflowRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L60)

```php
{
        return match ($this->route()->getActionMethod()) {
            'proposeRule' => ManageDocumentRules::proposalRules(),
            'submitVersion' => ManageDocumentEvidence::submissionRules(),
            'submitCheck' => ManageDocumentChecks::submissionRules(),
            'approveRule', 'rejectRule' => ManageDocumentRules::decisionRules(),
            'approveVersion', 'rejectVersion' => ManageDocumentEvidence::decisionRules(),
            'approveCheck', 'rejectCheck' => ManageDocumentChecks::decisionRules(),
            default => [],
        };
    }
```

**Response yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::command()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L159): `ApiResponse::error($exception->getMessage(), 409)`; `ApiResponse::error($exception->getMessage(), $exception->httpStatus)`.
- [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceDocumentWorkflowData::decision()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L77): `id, requirement_id, decision, decided_by, decided_at`.

**Source terkait:** [MaintenanceDocumentWorkflowController::command()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L159), [ManageDocumentRules::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L125), [MaintenanceDocumentWorkflowData::decision()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L77), [DocumentWorkflowRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L60), [DocumentWorkflowRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L22), [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215), [ManageDocumentRules::lockProfile()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L180), [ManageDocumentRules::assertEligible()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L192), [ManageDocumentRules::assertFuture()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L219), [ManageDocumentRules::validatePayload()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L200), [ManageDocumentRules::assertAfterLatestApproved()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L226), [ManageDocumentRules::proposalRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L26), [ManageDocumentEvidence::submissionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L34), [ManageDocumentChecks::submissionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L29), [ManageDocumentRules::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L40), [ManageDocumentEvidence::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L54), [ManageDocumentChecks::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L42).

#### 37. `POST /api/v1/maintenance/document-rules/{rule}/reject`

- Route: `v1.maintenance.document-rules.reject`. Handler: [MaintenanceDocumentWorkflowController::rejectRule()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L134).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageDocumentRules::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L125): `->authorize('decideDocumentRule', $initial->requirement->vehicleProfile)`; `->authorize('decideDocumentRule', $profile)`.
- [DocumentWorkflowRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L22): `Gate::allows($ability, $subject)`; `Gate::allows('downloadDocumentFile', $subject)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[DocumentWorkflowRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L60)

```php
{
        return match ($this->route()->getActionMethod()) {
            'proposeRule' => ManageDocumentRules::proposalRules(),
            'submitVersion' => ManageDocumentEvidence::submissionRules(),
            'submitCheck' => ManageDocumentChecks::submissionRules(),
            'approveRule', 'rejectRule' => ManageDocumentRules::decisionRules(),
            'approveVersion', 'rejectVersion' => ManageDocumentEvidence::decisionRules(),
            'approveCheck', 'rejectCheck' => ManageDocumentChecks::decisionRules(),
            default => [],
        };
    }
```

**Response yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::command()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L159): `ApiResponse::error($exception->getMessage(), 409)`; `ApiResponse::error($exception->getMessage(), $exception->httpStatus)`.
- [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceDocumentWorkflowData::decision()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L77): `id, requirement_id, decision, decided_by, decided_at`.

**Source terkait:** [MaintenanceDocumentWorkflowController::command()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L159), [ManageDocumentRules::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L125), [MaintenanceDocumentWorkflowData::decision()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L77), [DocumentWorkflowRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L60), [DocumentWorkflowRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L22), [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215), [ManageDocumentRules::lockProfile()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L180), [ManageDocumentRules::assertEligible()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L192), [ManageDocumentRules::assertFuture()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L219), [ManageDocumentRules::validatePayload()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L200), [ManageDocumentRules::assertAfterLatestApproved()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L226), [ManageDocumentRules::proposalRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L26), [ManageDocumentEvidence::submissionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L34), [ManageDocumentChecks::submissionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L29), [ManageDocumentRules::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L40), [ManageDocumentEvidence::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L54), [ManageDocumentChecks::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L42).

#### 38. `GET|HEAD /api/v1/maintenance/document-versions/{version}`

- Route: `v1.maintenance.document-versions.show`. Handler: [MaintenanceDocumentWorkflowController::version()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L82).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::version()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L82): `Gate::authorize('viewDocuments', $version->requirement->vehicleProfile)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceDocumentWorkflowData::version()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L40): `id, requirement_id, change_kind, previous_version_id, owner_company_id, issued_on, valid_from, expires_on, valid_from_at_utc, valid_from_timezone, expires_at_utc, expiry_timezone, submitted_by, created_at, status, decision, file, mime_type, size_bytes, uploaded_by`.

**Source terkait:** [MaintenanceDocumentWorkflowController::noFilters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L190), [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215), [MaintenanceDocumentWorkflowData::version()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L40).

#### 39. `POST /api/v1/maintenance/document-versions/{version}/approve`

- Route: `v1.maintenance.document-versions.approve`. Handler: [MaintenanceDocumentWorkflowController::approveVersion()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L139).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageDocumentEvidence::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L132): `->authorize('decideDocumentEvidence', $initial->requirement->vehicleProfile)`; `->authorize('downloadDocumentFile', $initial->requirement->vehicleProfile)`; `->authorize('decideDocumentEvidence', $profile)`; `->authorize('downloadDocumentFile', $profile)`.
- [DocumentWorkflowRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L22): `Gate::allows($ability, $subject)`; `Gate::allows('downloadDocumentFile', $subject)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[DocumentWorkflowRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L60)

```php
{
        return match ($this->route()->getActionMethod()) {
            'proposeRule' => ManageDocumentRules::proposalRules(),
            'submitVersion' => ManageDocumentEvidence::submissionRules(),
            'submitCheck' => ManageDocumentChecks::submissionRules(),
            'approveRule', 'rejectRule' => ManageDocumentRules::decisionRules(),
            'approveVersion', 'rejectVersion' => ManageDocumentEvidence::decisionRules(),
            'approveCheck', 'rejectCheck' => ManageDocumentChecks::decisionRules(),
            default => [],
        };
    }
```

**Response yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::command()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L159): `ApiResponse::error($exception->getMessage(), 409)`; `ApiResponse::error($exception->getMessage(), $exception->httpStatus)`.
- [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceDocumentWorkflowData::decision()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L77): `id, requirement_id, decision, decided_by, decided_at`.

**Source terkait:** [MaintenanceDocumentWorkflowController::command()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L159), [ManageDocumentEvidence::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L132), [MaintenanceDocumentWorkflowData::decision()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L77), [DocumentWorkflowRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L60), [DocumentWorkflowRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L22), [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215), [ManageDocumentEvidence::lockRequirement()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L213), [ManageDocumentEvidence::assertEligible()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L226), [ManageDocumentEvidence::snapshot()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L282), [ManageDocumentEvidence::validateDates()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L234), [ManageDocumentEvidence::assertIssued()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L275), [ManageDocumentEvidence::approvedTail()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L330), [ManageDocumentEvidence::assertSuccessor()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L306), [ManageDocumentRules::proposalRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L26), [ManageDocumentEvidence::submissionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L34), [ManageDocumentChecks::submissionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L29), [ManageDocumentRules::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L40), [ManageDocumentEvidence::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L54), [ManageDocumentChecks::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L42), [ManageDocumentEvidence::start()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L295).

#### 40. `POST /api/v1/maintenance/document-versions/{version}/reject`

- Route: `v1.maintenance.document-versions.reject`. Handler: [MaintenanceDocumentWorkflowController::rejectVersion()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L144).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageDocumentEvidence::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L132): `->authorize('decideDocumentEvidence', $initial->requirement->vehicleProfile)`; `->authorize('downloadDocumentFile', $initial->requirement->vehicleProfile)`; `->authorize('decideDocumentEvidence', $profile)`; `->authorize('downloadDocumentFile', $profile)`.
- [DocumentWorkflowRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L22): `Gate::allows($ability, $subject)`; `Gate::allows('downloadDocumentFile', $subject)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[DocumentWorkflowRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L60)

```php
{
        return match ($this->route()->getActionMethod()) {
            'proposeRule' => ManageDocumentRules::proposalRules(),
            'submitVersion' => ManageDocumentEvidence::submissionRules(),
            'submitCheck' => ManageDocumentChecks::submissionRules(),
            'approveRule', 'rejectRule' => ManageDocumentRules::decisionRules(),
            'approveVersion', 'rejectVersion' => ManageDocumentEvidence::decisionRules(),
            'approveCheck', 'rejectCheck' => ManageDocumentChecks::decisionRules(),
            default => [],
        };
    }
```

**Response yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::command()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L159): `ApiResponse::error($exception->getMessage(), 409)`; `ApiResponse::error($exception->getMessage(), $exception->httpStatus)`.
- [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceDocumentWorkflowData::decision()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L77): `id, requirement_id, decision, decided_by, decided_at`.

**Source terkait:** [MaintenanceDocumentWorkflowController::command()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L159), [ManageDocumentEvidence::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L132), [MaintenanceDocumentWorkflowData::decision()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L77), [DocumentWorkflowRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L60), [DocumentWorkflowRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L22), [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215), [ManageDocumentEvidence::lockRequirement()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L213), [ManageDocumentEvidence::assertEligible()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L226), [ManageDocumentEvidence::snapshot()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L282), [ManageDocumentEvidence::validateDates()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L234), [ManageDocumentEvidence::assertIssued()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L275), [ManageDocumentEvidence::approvedTail()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L330), [ManageDocumentEvidence::assertSuccessor()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L306), [ManageDocumentRules::proposalRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L26), [ManageDocumentEvidence::submissionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L34), [ManageDocumentChecks::submissionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L29), [ManageDocumentRules::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L40), [ManageDocumentEvidence::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L54), [ManageDocumentChecks::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L42), [ManageDocumentEvidence::start()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L295).

#### 41. `GET|HEAD /api/v1/maintenance/vehicle-profiles/{profile}/document-requirements`

- Route: `v1.maintenance.document-requirements.index`. Handler: [MaintenanceDocumentWorkflowController::requirements()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L31).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::requirements()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L31): `Gate::authorize('viewDocuments', $profile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceDocumentWorkflowController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L177)

```php
['page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'], ...$extra]
```

**Response yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceDocumentWorkflowData::requirement()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L18): `id, vehicle_profile_id, document_type, created_by, created_at`.

**Source terkait:** [MaintenanceDocumentWorkflowController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L177), [MaintenanceDocumentWorkflowController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L206), [MaintenanceDocumentWorkflowData::requirement()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L18), [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215).

#### 42. `POST /api/v1/maintenance/vehicle-profiles/{profile}/document-rules/{type}`

- Route: `v1.maintenance.document-rules.store`. Handler: [MaintenanceDocumentWorkflowController::proposeRule()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L111).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageDocumentRules::propose()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L46): `->authorize('proposeDocumentRule', $initial)`; `->authorize('proposeDocumentRule', $profile)`.
- [DocumentWorkflowRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L22): `Gate::allows($ability, $subject)`; `Gate::allows('downloadDocumentFile', $subject)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[DocumentWorkflowRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L60)

```php
{
        return match ($this->route()->getActionMethod()) {
            'proposeRule' => ManageDocumentRules::proposalRules(),
            'submitVersion' => ManageDocumentEvidence::submissionRules(),
            'submitCheck' => ManageDocumentChecks::submissionRules(),
            'approveRule', 'rejectRule' => ManageDocumentRules::decisionRules(),
            'approveVersion', 'rejectVersion' => ManageDocumentEvidence::decisionRules(),
            'approveCheck', 'rejectCheck' => ManageDocumentChecks::decisionRules(),
            default => [],
        };
    }
```

**Response yang terdeteksi:**
- [MaintenanceDocumentWorkflowController::command()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L159): `ApiResponse::error($exception->getMessage(), 409)`; `ApiResponse::error($exception->getMessage(), $exception->httpStatus)`.
- [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215): `ApiResponse::success($data, status: $status, meta: $meta + [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceDocumentWorkflowData::rule()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L27): `id, requirement_id, effective_from, applicability, check_interval_months, check_warning_days, expiry_warning_days, proposed_by, created_at, status, decision`.

**Source terkait:** [MaintenanceDocumentWorkflowController::command()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L159), [ManageDocumentRules::propose()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L46), [MaintenanceDocumentWorkflowData::rule()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceDocumentWorkflowData.php#L27), [DocumentWorkflowRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L60), [DocumentWorkflowRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DocumentWorkflowRequest.php#L22), [MaintenanceDocumentWorkflowController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentWorkflowController.php#L215), [ManageDocumentRules::validatePayload()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L200), [ManageDocumentRules::lockProfile()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L180), [ManageDocumentRules::assertEligible()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L192), [ManageDocumentRules::assertFuture()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L219), [ManageDocumentRules::assertAfterLatestApproved()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L226), [ManageDocumentRules::proposalRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L26), [ManageDocumentEvidence::submissionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L34), [ManageDocumentChecks::submissionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L29), [ManageDocumentRules::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentRules.php#L40), [ManageDocumentEvidence::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentEvidence.php#L54), [ManageDocumentChecks::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageDocumentChecks.php#L42).

### MaintenanceDocumentMonitoringController (1 route)

#### 43. `GET|HEAD /api/v1/maintenance/document-monitoring`

- Route: `v1.maintenance.document-monitoring.index`. Handler: [MaintenanceDocumentMonitoringController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentMonitoringController.php#L22).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceDocumentMonitoringController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentMonitoringController.php#L22): `Gate::authorize('viewDocumentMonitoring', MaintenanceVehicleProfile::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceDocumentMonitoringController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentMonitoringController.php#L22)

```php
[
            'company_id' => ['sometimes', 'integer', 'min:1'],
            'vehicle_profile_id' => ['sometimes', 'integer', 'min:1'],
            'asset_type' => ['sometimes', Rule::in(['vehicle', 'heavy_equipment'])],
            'asset_active' => ['sometimes', 'boolean'],
            'document_type' => ['sometimes', Rule::in(MaintenanceDocumentRequirement::TYPES)],
            'applicability' => ['sometimes', Rule::in(['required', 'not_required', 'unknown'])],
            'validity_status' => ['sometimes', Rule::in(['valid', 'expiring_soon', 'expires_today', 'expired',
                'not_yet_valid', 'missing', 'unknown', 'not_required'])],
            'check_status' => ['sometimes', Rule::in(['normal', 'due_soon', 'due', 'overdue', 'unknown', 'not_required'])],
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceDocumentMonitoringController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentMonitoringController.php#L22): `ApiResponse::success($page->items(), 'Monitoring dokumen berhasil diambil.', meta: [ 'timezone' => 'Asia/Jakarta', 'as_of_utc' => $asOf->toIso8601String(), 'scope' => 'global_read_provisional', 'evaluation_basis' => 'current_snapshot_not_historical_reconstruction', 'roster_basis' => 'existing_vehicle_profiles_all_document_types_including_inactive_assets', 'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()], ])`.

**Source terkait:** [ListDocumentMonitoring::paginate()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ListDocumentMonitoring.php#L19).

### MaintenanceDocumentFileController (3 route)

#### 44. `POST /api/v1/maintenance/document-versions/{version}/file`

- Route: `v1.maintenance.document-files.store`. Handler: [MaintenanceDocumentFileController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentFileController.php#L25).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [UploadMaintenanceDocumentFileRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/UploadMaintenanceDocumentFileRequest.php#L15): `Gate::allows('uploadDocumentFile', $version->requirement->vehicleProfile)`.
- [AccessMaintenanceDocumentFile::initial()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceDocumentFile.php#L169): `->authorize($ability, $doc->requirement->vehicleProfile)`.
- [AccessMaintenanceDocumentFile::locked()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceDocumentFile.php#L177): `->authorize($ability, $profile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[UploadMaintenanceDocumentFileRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/UploadMaintenanceDocumentFileRequest.php#L24)

```php
{
        return ['file' => ['required', 'file', 'max:'.(MaintenanceDocumentFile::MAX_BYTES / 1024)]];
    }
```

**Response yang terdeteksi:**
- [MaintenanceDocumentFileController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentFileController.php#L25): `ApiResponse::success($this->metadata($result['row']), status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']])`.
- [MaintenanceDocumentFileController::failure()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentFileController.php#L100): `ApiResponse::error($exception->getMessage(), $exception->httpStatus, ['reason_code' => $exception->reasonCode])`.

**Source terkait:** [MaintenanceDocumentFileController::metadata()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentFileController.php#L90), [MaintenanceDocumentFileController::failure()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentFileController.php#L100), [AccessMaintenanceDocumentFile::upload()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceDocumentFile.php#L40), [UploadMaintenanceDocumentFileRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/UploadMaintenanceDocumentFileRequest.php#L24), [UploadMaintenanceDocumentFileRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/UploadMaintenanceDocumentFileRequest.php#L15), [AccessMaintenanceDocumentFile::requireTopLevel()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceDocumentFile.php#L162), [AccessMaintenanceDocumentFile::initial()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceDocumentFile.php#L169), [AccessMaintenanceDocumentFile::locked()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceDocumentFile.php#L177), [AccessMaintenanceDocumentFile::event()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceDocumentFile.php#L196).

#### 45. `GET|HEAD /api/v1/maintenance/document-versions/{version}/file/download`

- Route: `v1.maintenance.document-files.download`. Handler: [MaintenanceDocumentFileController::download()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentFileController.php#L37).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceDocumentFileController::download()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentFileController.php#L37): `Gate::authorize('downloadDocumentFile', $version->requirement->vehicleProfile)`.
- [AccessMaintenanceDocumentFile::initial()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceDocumentFile.php#L169): `->authorize($ability, $doc->requirement->vehicleProfile)`.
- [AccessMaintenanceDocumentFile::locked()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceDocumentFile.php#L177): `->authorize($ability, $profile)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceDocumentFileController::failure()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentFileController.php#L100): `ApiResponse::error($exception->getMessage(), $exception->httpStatus, ['reason_code' => $exception->reasonCode])`.
- [AccessMaintenanceDocumentFile::download()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceDocumentFile.php#L121): `new Response($result['bytes'], 200, [ 'Content-Type' => $file->mime_type, 'Content-Length' => (string) $file->size_bytes, 'Content-Disposition' => 'attachment; filename="'.$name.'"', 'Cache-Control' => 'private, no-store, max-age=0', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "sandbox; default-src 'none'", ])`.

**Source terkait:** [MaintenanceDocumentFileController::failure()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentFileController.php#L100), [AccessMaintenanceDocumentFile::download()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceDocumentFile.php#L121), [AccessMaintenanceDocumentFile::requireTopLevel()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceDocumentFile.php#L162), [AccessMaintenanceDocumentFile::initial()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceDocumentFile.php#L169), [AccessMaintenanceDocumentFile::locked()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceDocumentFile.php#L177), [AccessMaintenanceDocumentFile::event()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceDocumentFile.php#L196).

#### 46. `GET|HEAD /api/v1/maintenance/document-versions/{version}/file/events`

- Route: `v1.maintenance.document-files.events`. Handler: [MaintenanceDocumentFileController::events()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentFileController.php#L53).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceDocumentFileController::events()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentFileController.php#L53): `Gate::authorize('downloadDocumentFile', $version->requirement->vehicleProfile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceDocumentFileController::events()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentFileController.php#L53)

```php
[
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'event' => ['sometimes', Rule::in(['uploaded', 'download_authorized', 'download_failed'])],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceDocumentFileController::events()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentFileController.php#L53): `ApiResponse::success($page->getCollection()->map(fn (MaintenanceDocumentFileEvent $event) => [ 'id' => $event->id, 'file_id' => $event->file_id, 'actor_id' => $event->actor_id, 'event' => $event->event, 'reason_code' => $event->reason_code, 'created_at' => $event->created_at->toIso8601String(), ])->values()->all(), meta: [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', 'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()], ])`.
- [MaintenanceDocumentFileController::failure()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentFileController.php#L100): `ApiResponse::error($exception->getMessage(), $exception->httpStatus, ['reason_code' => $exception->reasonCode])`.

**Source terkait:** [MaintenanceDocumentFileController::failure()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceDocumentFileController.php#L100).

### MaintenanceFacilityCheckController (6 route)

#### 47. `GET|HEAD /api/v1/maintenance/facility-checks`

- Route: `v1.maintenance.facility-checks.index`. Handler: [MaintenanceFacilityCheckController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceFacilityCheckController.php#L21).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageMaintenanceFacilityChecks::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L491): `->can(self::PREFIX.'view')`; `->can(self::PREFIX.'view-assigned')`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceFacilityCheckController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceFacilityCheckController.php#L21)

```php
[
            'company_id' => ['required', 'integer', 'min:1'],
            'check_type' => ['sometimes', 'in:cleanliness,building_condition'],
            'status' => ['sometimes', 'in:scheduled,completed,cancelled'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceFacilityCheckController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceFacilityCheckController.php#L21): `ApiResponse::success( $result['data'], meta: ['pagination' => $result['pagination']] )`.

**Source terkait:** [ManageMaintenanceFacilityChecks::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L491), [ManageMaintenanceFacilityChecks::assertScope()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L582), [ManageMaintenanceFacilityChecks::publicRow()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L629).

#### 48. `POST /api/v1/maintenance/facility-checks`

- Route: `v1.maintenance.facility-checks.store`. Handler: [MaintenanceFacilityCheckController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceFacilityCheckController.php#L44).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageMaintenanceFacilityChecks::schedule()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L32): `->authorize($fresh, $companyId, 'schedule')`; `->authorize($fresh, $companyId, 'view')`; `->authorize($assignee, $companyId, 'inspect')`; `->can(self::PREFIX.'view')`; `->can(self::PREFIX.'view-assigned')`.
- [ManageMaintenanceFacilityChecks::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L593): `->can(self::PREFIX.$ability)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[ManageMaintenanceFacilityChecks::schedule()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L32)

```php
[
            'company_id' => ['required', 'integer', 'min:1'],
            'asset_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'assigned_to' => ['required', 'integer', 'min:1'],
            'check_type' => ['required', 'in:cleanliness,building_condition'],
            'location' => ['required', 'string', 'max:200'],
            'scheduled_on' => ['required', 'date_format:Y-m-d'],
            'checklist' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'checklist.*' => ['required', 'string', 'max:500'],
            'idempotency_key' => ['required', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceFacilityCheckController::respond()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceFacilityCheckController.php#L84): `ApiResponse::success( $result['data'], status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']] )`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [ManageMaintenanceFacilityChecks::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L649): `data, replayed`.

**Source terkait:** [MaintenanceFacilityCheckController::requireBody()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceFacilityCheckController.php#L93), [MaintenanceFacilityCheckController::respond()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceFacilityCheckController.php#L84), [ManageMaintenanceFacilityChecks::schedule()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L32), [ManageMaintenanceFacilityChecks::fingerprint()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L657), [ManageMaintenanceFacilityChecks::write()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L669), [ManageMaintenanceFacilityChecks::coordinate()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L662), [ManageMaintenanceFacilityChecks::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L593), [ManageMaintenanceFacilityChecks::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L649), [ManageMaintenanceFacilityChecks::validateAsset()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L571), [ManageMaintenanceFacilityChecks::find()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L614), [ManageMaintenanceFacilityChecks::assertScope()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L582), [ManageMaintenanceFacilityChecks::publicRow()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L629).

#### 49. `GET|HEAD /api/v1/maintenance/facility-checks/{check}`

- Route: `v1.maintenance.facility-checks.show`. Handler: [MaintenanceFacilityCheckController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceFacilityCheckController.php#L37).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageMaintenanceFacilityChecks::assertVisible()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L600): `->can(self::PREFIX.'view')`; `->can(self::PREFIX.'view-assigned')`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceFacilityCheckController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceFacilityCheckController.php#L37): `ApiResponse::success( $this->action->show($check, $request->user()) )`.

**Source terkait:** [ManageMaintenanceFacilityChecks::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L525), [ManageMaintenanceFacilityChecks::find()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L614), [ManageMaintenanceFacilityChecks::assertVisible()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L600), [ManageMaintenanceFacilityChecks::publicRow()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L629), [ManageMaintenanceFacilityChecks::assertScope()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L582).

#### 50. `POST /api/v1/maintenance/facility-checks/{check}/cancel`

- Route: `v1.maintenance.facility-checks.cancel`. Handler: [MaintenanceFacilityCheckController::cancel()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceFacilityCheckController.php#L62).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageMaintenanceFacilityChecks::finish()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L237): `->authorize($fresh, $companyId, 'inspect')`; `->authorize($fresh, $companyId, 'view')`; `->authorize($fresh, $companyId, 'cancel')`.
- [ManageMaintenanceFacilityChecks::assertVisible()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L600): `->can(self::PREFIX.'view')`; `->can(self::PREFIX.'view-assigned')`.
- [ManageMaintenanceFacilityChecks::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L593): `->can(self::PREFIX.$ability)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[ManageMaintenanceFacilityChecks::cancel()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L220)

```php
[
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
            'idempotency_key' => ['required', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceFacilityCheckController::respond()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceFacilityCheckController.php#L84): `ApiResponse::success( $result['data'], status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']] )`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [ManageMaintenanceFacilityChecks::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L649): `data, replayed`.

**Source terkait:** [MaintenanceFacilityCheckController::requireBody()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceFacilityCheckController.php#L93), [MaintenanceFacilityCheckController::respond()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceFacilityCheckController.php#L84), [ManageMaintenanceFacilityChecks::cancel()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L220), [ManageMaintenanceFacilityChecks::finish()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L237), [ManageMaintenanceFacilityChecks::fingerprint()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L657), [ManageMaintenanceFacilityChecks::write()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L669), [ManageMaintenanceFacilityChecks::coordinate()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L662), [ManageMaintenanceFacilityChecks::find()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L614), [ManageMaintenanceFacilityChecks::assertVisible()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L600), [ManageMaintenanceFacilityChecks::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L593), [ManageMaintenanceFacilityChecks::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L649).

#### 51. `POST /api/v1/maintenance/facility-checks/{check}/complete`

- Route: `v1.maintenance.facility-checks.complete`. Handler: [MaintenanceFacilityCheckController::complete()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceFacilityCheckController.php#L53).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageMaintenanceFacilityChecks::finish()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L237): `->authorize($fresh, $companyId, 'inspect')`; `->authorize($fresh, $companyId, 'view')`; `->authorize($fresh, $companyId, 'cancel')`.
- [ManageMaintenanceFacilityChecks::assertVisible()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L600): `->can(self::PREFIX.'view')`; `->can(self::PREFIX.'view-assigned')`.
- [ManageMaintenanceFacilityChecks::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L593): `->can(self::PREFIX.$ability)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[ManageMaintenanceFacilityChecks::complete()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L180)

```php
[
            'results' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'results.*' => ['required', 'array:item_no,outcome,note'],
            'results.*.item_no' => ['required', 'integer', 'min:1', 'distinct'],
            'results.*.outcome' => ['required', 'in:pass,fail'],
            'results.*.note' => ['nullable', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceFacilityCheckController::respond()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceFacilityCheckController.php#L84): `ApiResponse::success( $result['data'], status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']] )`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [ManageMaintenanceFacilityChecks::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L649): `data, replayed`.

**Source terkait:** [MaintenanceFacilityCheckController::requireBody()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceFacilityCheckController.php#L93), [MaintenanceFacilityCheckController::respond()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceFacilityCheckController.php#L84), [ManageMaintenanceFacilityChecks::complete()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L180), [ManageMaintenanceFacilityChecks::finish()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L237), [ManageMaintenanceFacilityChecks::fingerprint()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L657), [ManageMaintenanceFacilityChecks::write()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L669), [ManageMaintenanceFacilityChecks::coordinate()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L662), [ManageMaintenanceFacilityChecks::find()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L614), [ManageMaintenanceFacilityChecks::assertVisible()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L600), [ManageMaintenanceFacilityChecks::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L593), [ManageMaintenanceFacilityChecks::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L649).

#### 52. `POST /api/v1/maintenance/facility-checks/{check}/followup`

- Route: `v1.maintenance.facility-checks.followup`. Handler: [MaintenanceFacilityCheckController::followup()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceFacilityCheckController.php#L71).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageMaintenanceFacilityChecks::followup()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L346): `->authorize($fresh, (int) $check->company_id, 'view')`; `->authorize($fresh, (int) $check->company_id, 'followup')`.
- [ManageMaintenanceFacilityChecks::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L593): `->can(self::PREFIX.$ability)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[ManageMaintenanceFacilityChecks::followup()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L346)

```php
[
            'item_no' => ['required', 'integer', 'min:1'],
            'asset_id' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceFacilityCheckController::followup()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceFacilityCheckController.php#L71): `ApiResponse::error($exception->getMessage(), 409)`.
- [MaintenanceFacilityCheckController::respond()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceFacilityCheckController.php#L84): `ApiResponse::success( $result['data'], status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']] )`.

**Source terkait:** [MaintenanceFacilityCheckController::requireBody()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceFacilityCheckController.php#L93), [MaintenanceFacilityCheckController::respond()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceFacilityCheckController.php#L84), [ManageMaintenanceFacilityChecks::followup()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L346), [ManageMaintenanceFacilityChecks::fingerprint()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L657), [ManageMaintenanceFacilityChecks::write()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L669), [ManageMaintenanceFacilityChecks::coordinate()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L662), [ManageMaintenanceFacilityChecks::find()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L614), [ManageMaintenanceFacilityChecks::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L593), [ManageMaintenanceFacilityChecks::validateAsset()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L571), [ManageMaintenanceFacilityChecks::assertScope()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceFacilityChecks.php#L582).

### MaintenanceGaReportingController (4 route)

#### 53. `GET|HEAD /api/v1/maintenance/ga-dashboard`

- Route: `v1.maintenance.ga-dashboard.show`. Handler: [MaintenanceGaReportingController::dashboard()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L28).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceGaReportingController::authorizeCompany()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L215): `->can($permission)`; `->can('maintenance.ga-reports.export')`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceGaReportingController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L256)

```php
[
            'company_id' => ['required', 'integer', 'min:1'],
            'date_from' => ['sometimes', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'date_format:Y-m-d'],
            ...($dashboard ? [
                'km_date' => ['sometimes', 'date_format:Y-m-d'],
            ] : [
                'module' => [
                    'sometimes',
                    Rule::in(BuildMaintenanceGaAuditReport::MODULES),
                ],
                'per_page' => ['sometimes', 'integer', 'between:1,100'],
                'page' => ['sometimes', 'integer', 'between:1,100000'],
            ]),
        ]
```

**Response yang terdeteksi:**
- [MaintenanceGaReportingController::dashboardResponse()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L42): `ApiResponse::success($result)`.
- [MaintenanceGaReportingController::csv()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L305): `new Response($content, 200, [ 'Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$filename.'"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [BuildMaintenanceGaDashboard::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/BuildMaintenanceGaDashboard.php#L18): `company_id, timezone, as_of_utc, period, from, to, km_compliance, date, statuses, evaluated_obligations, on_time_percent, service, plan_statuses, assets_due_or_overdue, documents, validity_statuses, check_statuses, requests, work_orders, open, assets, total, active, active_by_type, vehicle_loans, disposals, atk, total_skus, low_stock_skus, facility, leases, terms_in_period, due_today, date_passed, checked_in_period, basis, km, other_statuses`.

**Source terkait:** [MaintenanceGaReportingController::dashboardResponse()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L42), [MaintenanceGaReportingController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L256), [MaintenanceGaReportingController::authorizeCompany()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L215), [MaintenanceGaReportingController::period()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L277), [MaintenanceGaReportingController::csv()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L305), [BuildMaintenanceGaDashboard::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/BuildMaintenanceGaDashboard.php#L18), [BuildMaintenanceGaDashboard::increment()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/BuildMaintenanceGaDashboard.php#L289).

#### 54. `GET|HEAD /api/v1/maintenance/ga-dashboard/export`

- Route: `v1.maintenance.ga-dashboard.export`. Handler: [MaintenanceGaReportingController::dashboardExport()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L35).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceGaReportingController::authorizeCompany()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L215): `->can($permission)`; `->can('maintenance.ga-reports.export')`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceGaReportingController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L256)

```php
[
            'company_id' => ['required', 'integer', 'min:1'],
            'date_from' => ['sometimes', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'date_format:Y-m-d'],
            ...($dashboard ? [
                'km_date' => ['sometimes', 'date_format:Y-m-d'],
            ] : [
                'module' => [
                    'sometimes',
                    Rule::in(BuildMaintenanceGaAuditReport::MODULES),
                ],
                'per_page' => ['sometimes', 'integer', 'between:1,100'],
                'page' => ['sometimes', 'integer', 'between:1,100000'],
            ]),
        ]
```

**Response yang terdeteksi:**
- [MaintenanceGaReportingController::dashboardResponse()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L42): `ApiResponse::success($result)`.
- [MaintenanceGaReportingController::csv()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L305): `new Response($content, 200, [ 'Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$filename.'"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [BuildMaintenanceGaDashboard::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/BuildMaintenanceGaDashboard.php#L18): `company_id, timezone, as_of_utc, period, from, to, km_compliance, date, statuses, evaluated_obligations, on_time_percent, service, plan_statuses, assets_due_or_overdue, documents, validity_statuses, check_statuses, requests, work_orders, open, assets, total, active, active_by_type, vehicle_loans, disposals, atk, total_skus, low_stock_skus, facility, leases, terms_in_period, due_today, date_passed, checked_in_period, basis, km, other_statuses`.

**Source terkait:** [MaintenanceGaReportingController::dashboardResponse()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L42), [MaintenanceGaReportingController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L256), [MaintenanceGaReportingController::authorizeCompany()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L215), [MaintenanceGaReportingController::period()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L277), [MaintenanceGaReportingController::csv()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L305), [BuildMaintenanceGaDashboard::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/BuildMaintenanceGaDashboard.php#L18), [BuildMaintenanceGaDashboard::increment()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/BuildMaintenanceGaDashboard.php#L289).

#### 55. `GET|HEAD /api/v1/maintenance/ga-reports/audit`

- Route: `v1.maintenance.ga-reports.audit`. Handler: [MaintenanceGaReportingController::audit()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L107).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceGaReportingController::authorizeCompany()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L215): `->can($permission)`; `->can('maintenance.ga-reports.export')`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceGaReportingController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L256)

```php
[
            'company_id' => ['required', 'integer', 'min:1'],
            'date_from' => ['sometimes', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'date_format:Y-m-d'],
            ...($dashboard ? [
                'km_date' => ['sometimes', 'date_format:Y-m-d'],
            ] : [
                'module' => [
                    'sometimes',
                    Rule::in(BuildMaintenanceGaAuditReport::MODULES),
                ],
                'per_page' => ['sometimes', 'integer', 'between:1,100'],
                'page' => ['sometimes', 'integer', 'between:1,100000'],
            ]),
        ]
```

**Response yang terdeteksi:**
- [MaintenanceGaReportingController::auditResponse()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L121): `ApiResponse::success( $page->items(), meta: [ 'company_id' => (int) $filters['company_id'], 'pagination' => [ 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), ], ] )`.
- [MaintenanceGaReportingController::csv()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L305): `new Response($content, 200, [ 'Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$filename.'"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', ])`.

**Source terkait:** [MaintenanceGaReportingController::auditResponse()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L121), [MaintenanceGaReportingController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L256), [MaintenanceGaReportingController::authorizeCompany()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L215), [MaintenanceGaReportingController::period()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L277), [MaintenanceGaReportingController::csv()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L305), [BuildMaintenanceGaAuditReport::query()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/BuildMaintenanceGaAuditReport.php#L27), [BuildMaintenanceGaAuditReport::project()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/BuildMaintenanceGaAuditReport.php#L259).

#### 56. `GET|HEAD /api/v1/maintenance/ga-reports/audit/export`

- Route: `v1.maintenance.ga-reports.audit.export`. Handler: [MaintenanceGaReportingController::auditExport()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L114).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceGaReportingController::authorizeCompany()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L215): `->can($permission)`; `->can('maintenance.ga-reports.export')`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceGaReportingController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L256)

```php
[
            'company_id' => ['required', 'integer', 'min:1'],
            'date_from' => ['sometimes', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'date_format:Y-m-d'],
            ...($dashboard ? [
                'km_date' => ['sometimes', 'date_format:Y-m-d'],
            ] : [
                'module' => [
                    'sometimes',
                    Rule::in(BuildMaintenanceGaAuditReport::MODULES),
                ],
                'per_page' => ['sometimes', 'integer', 'between:1,100'],
                'page' => ['sometimes', 'integer', 'between:1,100000'],
            ]),
        ]
```

**Response yang terdeteksi:**
- [MaintenanceGaReportingController::auditResponse()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L121): `ApiResponse::success( $page->items(), meta: [ 'company_id' => (int) $filters['company_id'], 'pagination' => [ 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), ], ] )`.
- [MaintenanceGaReportingController::csv()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L305): `new Response($content, 200, [ 'Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$filename.'"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', ])`.

**Source terkait:** [MaintenanceGaReportingController::auditResponse()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L121), [MaintenanceGaReportingController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L256), [MaintenanceGaReportingController::authorizeCompany()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L215), [MaintenanceGaReportingController::period()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L277), [MaintenanceGaReportingController::csv()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php#L305), [BuildMaintenanceGaAuditReport::query()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/BuildMaintenanceGaAuditReport.php#L27), [BuildMaintenanceGaAuditReport::project()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/BuildMaintenanceGaAuditReport.php#L259).

### MaintenanceItemClassificationController (1 route)

#### 57. `PATCH /api/v1/maintenance/item-classifications/{item}`

- Route: `v1.maintenance.item-classifications.update`. Handler: [MaintenanceItemClassificationController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceItemClassificationController.php#L16).
- Middleware tambahan: `Illuminate\Auth\Middleware\Authorize:maintenance.asset-items.classify`

**Otorisasi yang terdeteksi:**
- [UpdateItemAssetClassification::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/UpdateItemAssetClassification.php#L16): `->can('maintenance.asset-items.classify')`.
- [UpdateItemClassificationRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/UpdateItemClassificationRequest.php#L12): `->can('maintenance.asset-items.classify')`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[UpdateItemClassificationRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/UpdateItemClassificationRequest.php#L34)

```php
{
        return [
            'is_asset_trackable' => [
                'required',
                'boolean',
            ],
            'reason' => [
                'required',
                'string',
                'min:10',
                'max:1000',
            ],
        ];
    }
```

**Response yang terdeteksi:**
- [MaintenanceItemClassificationController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceItemClassificationController.php#L16): `ApiResponse::success( data: [ 'id' => $updated->id, 'sku' => $updated->sku, 'name' => $updated->name, 'is_asset_trackable' => (bool) $updated->is_asset_trackable, ], message: 'Klasifikasi aset berhasil diperbarui.', )`.

**Source terkait:** [UpdateItemAssetClassification::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/UpdateItemAssetClassification.php#L16), [UpdateItemClassificationRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/UpdateItemClassificationRequest.php#L34), [UpdateItemClassificationRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/UpdateItemClassificationRequest.php#L12), [UpdateItemClassificationRequest::prepareForValidation()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/UpdateItemClassificationRequest.php#L25).

### MaintenanceLeaseController (8 route)

#### 58. `GET|HEAD /api/v1/maintenance/leases`

- Route: `v1.maintenance.leases.index`. Handler: [MaintenanceLeaseController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L23).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageMaintenanceLeases::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L163): `->authorize($actor, $companyId, 'view')`.
- [ManageMaintenanceLeases::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L497): `->can(self::PREFIX.'view')`; `->can(self::PREFIX.$permission)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceLeaseController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L23)

```php
[
                'company_id' => ['required', 'integer', 'min:1'],
                'per_page' => ['sometimes', 'integer', 'between:1,100'],
                'page' => ['sometimes', 'integer', 'min:1'],
            ]
```

**Response yang terdeteksi:**
- [MaintenanceLeaseController::paginated()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L137): `ApiResponse::success( $result['data'], meta: ['pagination' => $result['pagination']] )`.

**Source terkait:** [MaintenanceLeaseController::paginated()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L137), [ManageMaintenanceLeases::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L163), [ManageMaintenanceLeases::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L497), [ManageMaintenanceLeases::publicRow()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L551), [ResolveMaintenanceCompanyScope::allows()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceCompanyScope.php#L12).

#### 59. `POST /api/v1/maintenance/leases`

- Route: `v1.maintenance.leases.store`. Handler: [MaintenanceLeaseController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L35).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageMaintenanceLeases::create()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L37): `->authorize($fresh, $companyId, 'create')`.
- [ManageMaintenanceLeases::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L497): `->can(self::PREFIX.'view')`; `->can(self::PREFIX.$permission)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[ManageMaintenanceLeases::create()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L37)

```php
[
            'company_id' => ['required', 'integer', 'min:1'],
            'asset_id' => ['nullable', 'integer', 'min:1'],
            'location' => ['required', 'string', 'max:255'],
            'provider' => ['required', 'string', 'max:255'],
            'agreement_no' => ['nullable', 'string', 'max:120'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'currency' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/D'],
            'terms' => ['required', 'array', 'list', 'min:1', 'max:120'],
            'terms.*' => ['required', 'array:due_date,amount'],
            'terms.*.due_date' => ['required', 'date_format:Y-m-d', 'distinct'],
            'terms.*.amount' => [
                'nullable',
                'string',
                'regex:/^(0|[1-9][0-9]{0,15})(\.[0-9]{1,2})?$/D',
            ],
            'idempotency_key' => ['required', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceLeaseController::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L128): `ApiResponse::success( $result['data'], status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']] )`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [ManageMaintenanceLeases::result()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L565): `data, replayed`.

**Source terkait:** [MaintenanceLeaseController::requireBody()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L145), [MaintenanceLeaseController::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L128), [ManageMaintenanceLeases::create()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L37), [ManageMaintenanceLeases::hash()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L560), [ManageMaintenanceLeases::write()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L570), [ManageMaintenanceLeases::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L497), [ManageMaintenanceLeases::result()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L565), [ManageMaintenanceLeases::leaseData()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L539), [ManageMaintenanceLeases::find()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L524), [ResolveMaintenanceCompanyScope::allows()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceCompanyScope.php#L12), [ManageMaintenanceLeases::publicRow()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L551).

#### 60. `GET|HEAD /api/v1/maintenance/leases/due`

- Route: `v1.maintenance.leases.due`. Handler: [MaintenanceLeaseController::due()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L51).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageMaintenanceLeases::due()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L195): `->authorize($actor, $companyId, 'view')`.
- [ManageMaintenanceLeases::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L497): `->can(self::PREFIX.'view')`; `->can(self::PREFIX.$permission)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceLeaseController::due()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L51)

```php
[
                'company_id' => ['required', 'integer', 'min:1'],
                'from' => ['sometimes', 'date_format:Y-m-d'],
                'to' => ['sometimes', 'date_format:Y-m-d'],
                'per_page' => ['sometimes', 'integer', 'between:1,100'],
                'page' => ['sometimes', 'integer', 'min:1'],
            ]
```

**Response yang terdeteksi:**
- [MaintenanceLeaseController::paginated()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L137): `ApiResponse::success( $result['data'], meta: ['pagination' => $result['pagination']] )`.

**Source terkait:** [MaintenanceLeaseController::paginated()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L137), [ManageMaintenanceLeases::due()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L195), [ManageMaintenanceLeases::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L497), [ResolveMaintenanceCompanyScope::allows()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceCompanyScope.php#L12).

#### 61. `GET|HEAD /api/v1/maintenance/leases/{lease}`

- Route: `v1.maintenance.leases.show`. Handler: [MaintenanceLeaseController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L44).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageMaintenanceLeases::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L186): `->authorize($actor, (int) $lease->company_id, 'view')`.
- [ManageMaintenanceLeases::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L497): `->can(self::PREFIX.'view')`; `->can(self::PREFIX.$permission)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceLeaseController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L44): `ApiResponse::success( $this->action->show($lease, $request->user()) )`.

**Source terkait:** [ManageMaintenanceLeases::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L186), [ManageMaintenanceLeases::find()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L524), [ManageMaintenanceLeases::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L497), [ManageMaintenanceLeases::leaseData()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L539), [ResolveMaintenanceCompanyScope::allows()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceCompanyScope.php#L12), [ManageMaintenanceLeases::publicRow()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L551).

#### 62. `POST /api/v1/maintenance/leases/{lease}/files`

- Route: `v1.maintenance.leases.files.upload`. Handler: [MaintenanceLeaseController::upload()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L84).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageMaintenanceLeases::upload()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L353): `->authorize($actor, (int) $lease->company_id, 'files.upload')`.
- [ManageMaintenanceLeases::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L497): `->can(self::PREFIX.'view')`; `->can(self::PREFIX.$permission)`.
- [ManageMaintenanceLeases::locked()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L509): `->authorize($fresh, (int) $lease->company_id, $permission)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceLeaseController::upload()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L84)

```php
[
            'file' => ['required', 'file', 'max:10240'],
            'idempotency_key' => ['required', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceLeaseController::upload()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L84): `ApiResponse::error( $exception->getMessage(), $exception->httpStatus )`.
- [MaintenanceLeaseController::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L128): `ApiResponse::success( $result['data'], status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']] )`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [ManageMaintenanceLeases::result()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L565): `data, replayed`.

**Source terkait:** [MaintenanceLeaseController::requireBody()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L145), [MaintenanceLeaseController::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L128), [ManageMaintenanceLeases::upload()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L353), [ManageMaintenanceLeases::find()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L524), [ManageMaintenanceLeases::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L497), [ManageMaintenanceLeases::locked()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L509), [ManageMaintenanceLeases::result()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L565), [ResolveMaintenanceCompanyScope::allows()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceCompanyScope.php#L12).

#### 63. `GET|HEAD /api/v1/maintenance/leases/{lease}/files/{file}/download`

- Route: `v1.maintenance.leases.files.download`. Handler: [MaintenanceLeaseController::download()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L108).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageMaintenanceLeases::locked()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L509): `->authorize($fresh, (int) $lease->company_id, $permission)`.
- [ManageMaintenanceLeases::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L497): `->can(self::PREFIX.'view')`; `->can(self::PREFIX.$permission)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceLeaseController::download()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L108): `ApiResponse::error( $exception->getMessage(), $exception->httpStatus )`.
- [ManageMaintenanceLeases::download()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L462): `new Response($result['bytes'], 200, [ 'Content-Type' => $file->mime_type, 'Content-Length' => (string) $file->size_bytes, 'Content-Disposition' => 'attachment; filename="lease-'.$id.'-'.$fileId.'.'.$extension.'"', 'Cache-Control' => 'private, no-store, max-age=0', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "sandbox; default-src 'none'", ])`.

**Source terkait:** [ManageMaintenanceLeases::download()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L462), [ManageMaintenanceLeases::locked()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L509), [ManageMaintenanceLeases::find()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L524), [ManageMaintenanceLeases::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L497).

#### 64. `GET|HEAD /api/v1/maintenance/leases/{lease}/terms/{term}/history`

- Route: `v1.maintenance.leases.history`. Handler: [MaintenanceLeaseController::history()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L77).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageMaintenanceLeases::history()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L326): `->authorize($actor, (int) $lease->company_id, 'view')`.
- [ManageMaintenanceLeases::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L497): `->can(self::PREFIX.'view')`; `->can(self::PREFIX.$permission)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceLeaseController::paginated()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L137): `ApiResponse::success( $result['data'], meta: ['pagination' => $result['pagination']] )`.

**Source terkait:** [MaintenanceLeaseController::paginated()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L137), [ManageMaintenanceLeases::history()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L326), [ManageMaintenanceLeases::find()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L524), [ManageMaintenanceLeases::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L497), [ManageMaintenanceLeases::publicRow()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L551), [ResolveMaintenanceCompanyScope::allows()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceCompanyScope.php#L12).

#### 65. `POST /api/v1/maintenance/leases/{lease}/terms/{term}/monitor`

- Route: `v1.maintenance.leases.monitor`. Handler: [MaintenanceLeaseController::monitor()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L65).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ManageMaintenanceLeases::locked()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L509): `->authorize($fresh, (int) $lease->company_id, $permission)`.
- [ManageMaintenanceLeases::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L497): `->can(self::PREFIX.'view')`; `->can(self::PREFIX.$permission)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[ManageMaintenanceLeases::monitor()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L247)

```php
[
            'event_type' => ['required', 'in:checked,reminder'],
            'note' => ['required', 'string', 'min:5', 'max:2000'],
            'recipient' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['required', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceLeaseController::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L128): `ApiResponse::success( $result['data'], status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']] )`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [ManageMaintenanceLeases::result()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L565): `data, replayed`.

**Source terkait:** [MaintenanceLeaseController::requireBody()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L145), [MaintenanceLeaseController::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceLeaseController.php#L128), [ManageMaintenanceLeases::monitor()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L247), [ManageMaintenanceLeases::hash()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L560), [ManageMaintenanceLeases::write()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L570), [ManageMaintenanceLeases::locked()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L509), [ManageMaintenanceLeases::result()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L565), [ManageMaintenanceLeases::publicRow()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L551), [ManageMaintenanceLeases::find()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L524), [ManageMaintenanceLeases::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ManageMaintenanceLeases.php#L497).

### MaintenanceServiceEvidenceController (8 route)

#### 66. `GET|HEAD /api/v1/maintenance/maintenance-plans/{plan}/service-cycles`

- Route: `v1.maintenance.service-cycles.index`. Handler: [MaintenanceServiceEvidenceController::cycles()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L126).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceServiceEvidenceController::authorizeHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L143): `Gate::authorize('viewServiceHistory', MaintenanceVehicleProfile::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceServiceEvidenceController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L148)

```php
[
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            ...$extra,
        ]
```

**Response yang terdeteksi:**
- [MaintenanceServiceEvidenceController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L164): `ApiResponse::success($page->getCollection()->map($map)->values()->all(), meta: [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', 'pagination' => [ 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), ], ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceServiceEvidenceData::cycle()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceServiceEvidenceData.php#L74): `id, plan_id, plan_version_id, baseline_service_id, closing_service_id, status, opened_at, closed_at`.

**Source terkait:** [MaintenanceServiceEvidenceController::authorizeHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L143), [MaintenanceServiceEvidenceController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L148), [MaintenanceServiceEvidenceController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L164), [MaintenanceServiceEvidenceData::cycle()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceServiceEvidenceData.php#L74).

#### 67. `GET|HEAD /api/v1/maintenance/maintenance-plans/{plan}/service-records`

- Route: `v1.maintenance.service-records.index`. Handler: [MaintenanceServiceEvidenceController::records()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L117).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceServiceEvidenceController::authorizeHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L143): `Gate::authorize('viewServiceHistory', MaintenanceVehicleProfile::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceServiceEvidenceController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L148)

```php
[
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            ...$extra,
        ]
```

**Response yang terdeteksi:**
- [MaintenanceServiceEvidenceController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L164): `ApiResponse::success($page->getCollection()->map($map)->values()->all(), meta: [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', 'pagination' => [ 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), ], ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceServiceEvidenceData::record()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceServiceEvidenceData.php#L53): `id, plan_id, service_date, source, odometer_reading_id, odometer_km, hourmeter_reading_id, hourmeter_hours, evidence_reference, notes, recorded_by, verified_by, verified_at, created_at, decision`.

**Source terkait:** [MaintenanceServiceEvidenceController::authorizeHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L143), [MaintenanceServiceEvidenceController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L148), [MaintenanceServiceEvidenceController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L164), [MaintenanceServiceEvidenceData::record()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceServiceEvidenceData.php#L53).

#### 68. `GET|HEAD /api/v1/maintenance/maintenance-plans/{plan}/service-submissions`

- Route: `v1.maintenance.service-submissions.for-plan`. Handler: [MaintenanceServiceEvidenceController::forPlan()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L32).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceServiceEvidenceController::authorizeHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L143): `Gate::authorize('viewServiceHistory', MaintenanceVehicleProfile::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceServiceEvidenceController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L148)

```php
[
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            ...$extra,
        ]
```

**Response yang terdeteksi:**
- [MaintenanceServiceEvidenceController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L164): `ApiResponse::success($page->getCollection()->map($map)->values()->all(), meta: [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', 'pagination' => [ 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), ], ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceServiceEvidenceData::submission()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceServiceEvidenceData.php#L15): `id, plan_id, expected_version_id, expected_cycle_id, service_date, source, odometer_reading_id, odometer_km, hourmeter_reading_id, hourmeter_hours, evidence_reference, notes, submitted_by, created_at, status, decision`.

**Source terkait:** [MaintenanceServiceEvidenceController::submissions()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L37), [MaintenanceServiceEvidenceController::authorizeHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L143), [MaintenanceServiceEvidenceController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L148), [MaintenanceServiceEvidenceController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L164), [MaintenanceServiceEvidenceData::submission()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceServiceEvidenceData.php#L15).

#### 69. `POST /api/v1/maintenance/maintenance-plans/{plan}/service-submissions`

- Route: `v1.maintenance.service-submissions.store`. Handler: [MaintenanceServiceEvidenceController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L75).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [SubmitServiceEvidence::submit()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SubmitServiceEvidence.php#L44): `->authorize('submitServiceEvidence', $initial->vehicleProfile)`; `->authorize('submitServiceEvidence', $profile)`.
- [SubmitServiceEvidenceRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SubmitServiceEvidenceRequest.php#L16): `Gate::allows('viewServiceHistory', MaintenanceVehicleProfile::class)`; `Gate::allows('submitServiceEvidence', $plan->vehicleProfile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[SubmitServiceEvidenceRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SubmitServiceEvidenceRequest.php#L25)

```php
{
        return SubmitServiceEvidence::rules();
    }
```

**Response yang terdeteksi:**
- [MaintenanceServiceEvidenceController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L75): `ApiResponse::success( MaintenanceServiceEvidenceData::submission($result['row']->load('decision')), 'Pengajuan bukti servis tersedia.', $result['replayed'] ? 200 : 201, ['replayed' => $result['replayed']], )`; `ApiResponse::error($exception->getMessage(), 409)`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceServiceEvidenceData::submission()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceServiceEvidenceData.php#L15): `id, plan_id, expected_version_id, expected_cycle_id, service_date, source, odometer_reading_id, odometer_km, hourmeter_reading_id, hourmeter_hours, evidence_reference, notes, submitted_by, created_at, status, decision`.

**Source terkait:** [SubmitServiceEvidence::submit()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SubmitServiceEvidence.php#L44), [MaintenanceServiceEvidenceData::submission()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceServiceEvidenceData.php#L15), [SubmitServiceEvidenceRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SubmitServiceEvidenceRequest.php#L25), [SubmitServiceEvidenceRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SubmitServiceEvidenceRequest.php#L16), [SubmitServiceEvidence::nullableId()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SubmitServiceEvidence.php#L163), [SubmitServiceEvidence::meterValue()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SubmitServiceEvidence.php#L168), [SubmitServiceEvidence::assertMeter()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SubmitServiceEvidence.php#L184), [SubmitServiceEvidence::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SubmitServiceEvidence.php#L26).

#### 70. `GET|HEAD /api/v1/maintenance/service-submissions`

- Route: `v1.maintenance.service-submissions.index`. Handler: [MaintenanceServiceEvidenceController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L27).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceServiceEvidenceController::authorizeHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L143): `Gate::authorize('viewServiceHistory', MaintenanceVehicleProfile::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceServiceEvidenceController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L148)

```php
[
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            ...$extra,
        ]
```

**Response yang terdeteksi:**
- [MaintenanceServiceEvidenceController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L164): `ApiResponse::success($page->getCollection()->map($map)->values()->all(), meta: [ 'scope' => 'global_read_provisional', 'timezone' => 'Asia/Jakarta', 'pagination' => [ 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), ], ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceServiceEvidenceData::submission()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceServiceEvidenceData.php#L15): `id, plan_id, expected_version_id, expected_cycle_id, service_date, source, odometer_reading_id, odometer_km, hourmeter_reading_id, hourmeter_hours, evidence_reference, notes, submitted_by, created_at, status, decision`.

**Source terkait:** [MaintenanceServiceEvidenceController::submissions()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L37), [MaintenanceServiceEvidenceController::authorizeHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L143), [MaintenanceServiceEvidenceController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L148), [MaintenanceServiceEvidenceController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L164), [MaintenanceServiceEvidenceData::submission()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceServiceEvidenceData.php#L15).

#### 71. `GET|HEAD /api/v1/maintenance/service-submissions/{submission}`

- Route: `v1.maintenance.service-submissions.show`. Handler: [MaintenanceServiceEvidenceController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L68).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceServiceEvidenceController::authorizeHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L143): `Gate::authorize('viewServiceHistory', MaintenanceVehicleProfile::class)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceServiceEvidenceController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L68): `ApiResponse::success(MaintenanceServiceEvidenceData::submission($submission->load('decision')))`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceServiceEvidenceData::submission()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceServiceEvidenceData.php#L15): `id, plan_id, expected_version_id, expected_cycle_id, service_date, source, odometer_reading_id, odometer_km, hourmeter_reading_id, hourmeter_hours, evidence_reference, notes, submitted_by, created_at, status, decision`.

**Source terkait:** [MaintenanceServiceEvidenceController::authorizeHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L143), [MaintenanceServiceEvidenceData::submission()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceServiceEvidenceData.php#L15).

#### 72. `POST /api/v1/maintenance/service-submissions/{submission}/approve`

- Route: `v1.maintenance.service-submissions.approve`. Handler: [MaintenanceServiceEvidenceController::approve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L91).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [DecideServiceEvidenceRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DecideServiceEvidenceRequest.php#L16): `Gate::allows('viewServiceHistory', MaintenanceVehicleProfile::class)`; `Gate::allows('decideServiceEvidence', $submission->plan->vehicleProfile)`.
- [DecideServiceEvidence::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/DecideServiceEvidence.php#L37): `->authorize('decideServiceEvidence', $initial->plan->vehicleProfile)`; `->authorize('decideServiceEvidence', $profile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[DecideServiceEvidenceRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DecideServiceEvidenceRequest.php#L26)

```php
{
        return DecideServiceEvidence::rules();
    }
```

**Response yang terdeteksi:**
- [MaintenanceServiceEvidenceController::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L101): `ApiResponse::success( MaintenanceServiceEvidenceData::decision($result['row']), 'Keputusan bukti servis tersedia.', $result['replayed'] ? 200 : 201, ['replayed' => $result['replayed']], )`; `ApiResponse::error($exception->getMessage(), 409)`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceServiceEvidenceData::decision()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceServiceEvidenceData.php#L37): `id, plan_id, submission_id, decision, decided_by, decided_at, reason, service_record_id, successor_cycle_id, previous_due`.

**Source terkait:** [MaintenanceServiceEvidenceController::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L101), [DecideServiceEvidenceRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DecideServiceEvidenceRequest.php#L26), [DecideServiceEvidenceRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DecideServiceEvidenceRequest.php#L16), [DecideServiceEvidence::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/DecideServiceEvidence.php#L37), [MaintenanceServiceEvidenceData::decision()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceServiceEvidenceData.php#L37), [DecideServiceEvidence::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/DecideServiceEvidence.php#L31), [DecideServiceEvidence::assertEvidence()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/DecideServiceEvidence.php#L171), [DecideServiceEvidence::rule()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/DecideServiceEvidence.php#L234), [DecideServiceEvidence::baseline()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/DecideServiceEvidence.php#L239), [DecideServiceEvidence::meterValues()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/DecideServiceEvidence.php#L244).

#### 73. `POST /api/v1/maintenance/service-submissions/{submission}/reject`

- Route: `v1.maintenance.service-submissions.reject`. Handler: [MaintenanceServiceEvidenceController::reject()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L96).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [DecideServiceEvidenceRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DecideServiceEvidenceRequest.php#L16): `Gate::allows('viewServiceHistory', MaintenanceVehicleProfile::class)`; `Gate::allows('decideServiceEvidence', $submission->plan->vehicleProfile)`.
- [DecideServiceEvidence::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/DecideServiceEvidence.php#L37): `->authorize('decideServiceEvidence', $initial->plan->vehicleProfile)`; `->authorize('decideServiceEvidence', $profile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[DecideServiceEvidenceRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DecideServiceEvidenceRequest.php#L26)

```php
{
        return DecideServiceEvidence::rules();
    }
```

**Response yang terdeteksi:**
- [MaintenanceServiceEvidenceController::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L101): `ApiResponse::success( MaintenanceServiceEvidenceData::decision($result['row']), 'Keputusan bukti servis tersedia.', $result['replayed'] ? 200 : 201, ['replayed' => $result['replayed']], )`; `ApiResponse::error($exception->getMessage(), 409)`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceServiceEvidenceData::decision()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceServiceEvidenceData.php#L37): `id, plan_id, submission_id, decision, decided_by, decided_at, reason, service_record_id, successor_cycle_id, previous_due`.

**Source terkait:** [MaintenanceServiceEvidenceController::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceEvidenceController.php#L101), [DecideServiceEvidenceRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DecideServiceEvidenceRequest.php#L26), [DecideServiceEvidenceRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DecideServiceEvidenceRequest.php#L16), [DecideServiceEvidence::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/DecideServiceEvidence.php#L37), [MaintenanceServiceEvidenceData::decision()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Resources/Api/V1/MaintenanceServiceEvidenceData.php#L37), [DecideServiceEvidence::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/DecideServiceEvidence.php#L31), [DecideServiceEvidence::assertEvidence()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/DecideServiceEvidence.php#L171), [DecideServiceEvidence::rule()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/DecideServiceEvidence.php#L234), [DecideServiceEvidence::baseline()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/DecideServiceEvidence.php#L239), [DecideServiceEvidence::meterValues()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/DecideServiceEvidence.php#L244).

### MaintenancePlanController (4 route)

#### 74. `GET|HEAD /api/v1/maintenance/maintenance-plans/{plan}/versions`

- Route: `v1.maintenance.plans.versions`. Handler: [MaintenancePlanController::versions()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePlanController.php#L53).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenancePlanController::versions()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePlanController.php#L53): `Gate::authorize('viewMaintenancePlans', $plan->vehicleProfile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenancePlanController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePlanController.php#L86)

```php
[
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
        ]
```

**Response yang terdeteksi:**
- [MaintenancePlanController::versions()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePlanController.php#L53): `ApiResponse::success($page->getCollection()->map( static fn ($version): array => (new MaintenancePlanVersionResource($version))->toArray($request) )->values()->all(), meta: $this->meta($page))`.

**Source terkait:** [MaintenancePlanController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePlanController.php#L86), [MaintenancePlanController::meta()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePlanController.php#L94).

#### 75. `POST /api/v1/maintenance/maintenance-plans/{plan}/versions`

- Route: `v1.maintenance.plans.publish`. Handler: [MaintenancePlanController::publish()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePlanController.php#L75).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [SaveMaintenancePlanRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenancePlanRequest.php#L16): `Gate::allows('manageMaintenancePlans', $profile)`.
- [PublishMaintenancePlan::write()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishMaintenancePlan.php#L52): `->authorize('manageMaintenancePlans', $initial)`; `->authorize('manageMaintenancePlans', $profile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[SaveMaintenancePlanRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenancePlanRequest.php#L24)

```php
{
        return PublishMaintenancePlan::rules($this->route('plan') === null);
    }
```

**Response yang terdeteksi:**
- [MaintenancePlanController::publish()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePlanController.php#L75): `ApiResponse::success((new MaintenancePlanVersionResource($version))->toArray($request), 'Versi maintenance plan dipublikasikan.', 201)`; `ApiResponse::error($exception->getMessage(), 409)`.

**Source terkait:** [PublishMaintenancePlan::publish()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishMaintenancePlan.php#L45), [SaveMaintenancePlanRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenancePlanRequest.php#L24), [SaveMaintenancePlanRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenancePlanRequest.php#L16), [PublishMaintenancePlan::write()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishMaintenancePlan.php#L52), [PublishMaintenancePlan::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishMaintenancePlan.php#L24), [PublishMaintenancePlan::normalize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishMaintenancePlan.php#L126), [PublishMaintenancePlan::assertNoTightening()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishMaintenancePlan.php#L181).

#### 76. `GET|HEAD /api/v1/maintenance/vehicle-profiles/{profile}/maintenance-plans`

- Route: `v1.maintenance.plans.index`. Handler: [MaintenancePlanController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePlanController.php#L23).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenancePlanController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePlanController.php#L23): `Gate::authorize('viewMaintenancePlans', $profile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenancePlanController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePlanController.php#L86)

```php
[
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
        ]
```

**Response yang terdeteksi:**
- [MaintenancePlanController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePlanController.php#L23): `ApiResponse::success($rows, meta: $this->meta($page))`.

**Source terkait:** [MaintenancePlanController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePlanController.php#L86), [MaintenancePlanController::meta()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePlanController.php#L94).

#### 77. `POST /api/v1/maintenance/vehicle-profiles/{profile}/maintenance-plans`

- Route: `v1.maintenance.plans.store`. Handler: [MaintenancePlanController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePlanController.php#L64).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [SaveMaintenancePlanRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenancePlanRequest.php#L16): `Gate::allows('manageMaintenancePlans', $profile)`.
- [PublishMaintenancePlan::write()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishMaintenancePlan.php#L52): `->authorize('manageMaintenancePlans', $initial)`; `->authorize('manageMaintenancePlans', $profile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[SaveMaintenancePlanRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenancePlanRequest.php#L24)

```php
{
        return PublishMaintenancePlan::rules($this->route('plan') === null);
    }
```

**Response yang terdeteksi:**
- [MaintenancePlanController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenancePlanController.php#L64): `ApiResponse::success((new MaintenancePlanVersionResource($version))->toArray($request), 'Maintenance plan dibuat.', 201)`; `ApiResponse::error($exception->getMessage(), 409)`.

**Source terkait:** [PublishMaintenancePlan::create()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishMaintenancePlan.php#L40), [SaveMaintenancePlanRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenancePlanRequest.php#L24), [SaveMaintenancePlanRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenancePlanRequest.php#L16), [PublishMaintenancePlan::write()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishMaintenancePlan.php#L52), [PublishMaintenancePlan::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishMaintenancePlan.php#L24), [PublishMaintenancePlan::normalize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishMaintenancePlan.php#L126), [PublishMaintenancePlan::assertNoTightening()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishMaintenancePlan.php#L181).

### MaintenanceVehicleLoanController (5 route)

#### 78. `GET|HEAD /api/v1/maintenance/my-vehicle-loans`

- Route: `v1.maintenance.vehicle-loans.mine`. Handler: [MaintenanceVehicleLoanController::mine()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L59).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceVehicleLoanController::listing()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L69): `->can('maintenance.vehicle-loans.view-own')`; `->can('maintenance.vehicle-loans.view')`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceVehicleLoanController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L108)

```php
[
            ...($company ? ['company_id' => ['required', 'integer', 'min:1']] : []),
            'page' => ['sometimes', 'integer', 'between:1,100000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceVehicleLoanController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L120): `ApiResponse::success($data, meta: ['pagination' => [ 'current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'per_page' => $rows->perPage(), 'total' => $rows->total(), ]])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceVehicleLoanController::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L128): `id, loan_no, asset_id, company_id, borrower_id, purpose, planned_start_at, planned_end_at, created_at`.

**Source terkait:** [MaintenanceVehicleLoanController::listing()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L69), [MaintenanceVehicleLoanController::read()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L99), [MaintenanceVehicleLoanController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L108), [MaintenanceVehicleLoanController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L120), [MaintenanceVehicleLoanController::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L128), [ResolveMaintenanceCompanyScope::allows()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceCompanyScope.php#L12), [ResolveMaintenanceVehicleLoanState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceVehicleLoanState.php#L19), [ResolveMaintenanceCompanyScope::history()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceCompanyScope.php#L19).

#### 79. `POST /api/v1/maintenance/vehicle-loans`

- Route: `v1.maintenance.vehicle-loans.store`. Handler: [MaintenanceVehicleLoanController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L24).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceVehicleLoanController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L24): `->can('maintenance.vehicle-loans.create')`.
- [MaintenanceVehicleLoanPolicy::create()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleLoanPolicy.php#L20): `->can('maintenance.vehicle-loans.create')`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceVehicleLoanController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L24)

```php
[
            'asset_id' => ['required', 'integer', 'min:1'],
            'planned_start_at' => ['required', 'string', 'max:25'],
            'planned_end_at' => ['required', 'string', 'max:25'],
            'purpose' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceVehicleLoanController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L24): `ApiResponse::success($this->receipt($result['loan']), status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceVehicleLoanController::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L128): `id, loan_no, asset_id, company_id, borrower_id, purpose, planned_start_at, planned_end_at, created_at`.

**Source terkait:** [MaintenanceVehicleLoanController::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L128), [CreateMaintenanceVehicleLoan::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/CreateMaintenanceVehicleLoan.php#L19), [ResolveMaintenanceVehicleLoanState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceVehicleLoanState.php#L19), [CreateMaintenanceVehicleLoan::date()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/CreateMaintenanceVehicleLoan.php#L64), [MaintenanceVehicleLoanPolicy::create()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleLoanPolicy.php#L20), [ResolveMaintenanceVehicleLoanState::invalid()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceVehicleLoanState.php#L148), [MaintenanceVehicleLoanPolicy::employee()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleLoanPolicy.php#L12), [MaintenanceVehicleLoanPolicy::scoped()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleLoanPolicy.php#L16).

#### 80. `GET|HEAD /api/v1/maintenance/vehicle-loans`

- Route: `v1.maintenance.vehicle-loans.index`. Handler: [MaintenanceVehicleLoanController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L64).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceVehicleLoanController::listing()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L69): `->can('maintenance.vehicle-loans.view-own')`; `->can('maintenance.vehicle-loans.view')`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceVehicleLoanController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L108)

```php
[
            ...($company ? ['company_id' => ['required', 'integer', 'min:1']] : []),
            'page' => ['sometimes', 'integer', 'between:1,100000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceVehicleLoanController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L120): `ApiResponse::success($data, meta: ['pagination' => [ 'current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'per_page' => $rows->perPage(), 'total' => $rows->total(), ]])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceVehicleLoanController::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L128): `id, loan_no, asset_id, company_id, borrower_id, purpose, planned_start_at, planned_end_at, created_at`.

**Source terkait:** [MaintenanceVehicleLoanController::listing()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L69), [MaintenanceVehicleLoanController::read()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L99), [MaintenanceVehicleLoanController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L108), [MaintenanceVehicleLoanController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L120), [MaintenanceVehicleLoanController::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L128), [ResolveMaintenanceCompanyScope::allows()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceCompanyScope.php#L12), [ResolveMaintenanceVehicleLoanState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceVehicleLoanState.php#L19), [ResolveMaintenanceCompanyScope::history()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceCompanyScope.php#L19).

#### 81. `GET|HEAD /api/v1/maintenance/vehicle-loans/vehicles`

- Route: `v1.maintenance.vehicle-loans.vehicles`. Handler: [MaintenanceVehicleLoanController::vehicles()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L46).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceVehicleLoanPolicy::create()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleLoanPolicy.php#L20): `->can('maintenance.vehicle-loans.create')`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceVehicleLoanController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L108)

```php
[
            ...($company ? ['company_id' => ['required', 'integer', 'min:1']] : []),
            'page' => ['sometimes', 'integer', 'between:1,100000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceVehicleLoanController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L120): `ApiResponse::success($data, meta: ['pagination' => [ 'current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'per_page' => $rows->perPage(), 'total' => $rows->total(), ]])`.

**Source terkait:** [MaintenanceVehicleLoanController::read()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L99), [MaintenanceVehicleLoanController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L108), [MaintenanceVehicleLoanController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L120), [MaintenanceVehicleLoanPolicy::create()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleLoanPolicy.php#L20), [MaintenanceVehicleLoanPolicy::employee()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleLoanPolicy.php#L12), [MaintenanceVehicleLoanPolicy::scoped()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleLoanPolicy.php#L16), [ResolveMaintenanceCompanyScope::allows()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceCompanyScope.php#L12).

#### 82. `GET|HEAD /api/v1/maintenance/vehicle-loans/{loan}`

- Route: `v1.maintenance.vehicle-loans.show`. Handler: [MaintenanceVehicleLoanController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L89).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceVehicleLoanPolicy::viewOwn()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleLoanPolicy.php#L24): `->can('maintenance.vehicle-loans.view-own')`.
- [MaintenanceVehicleLoanPolicy::officer()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleLoanPolicy.php#L37): `->can('maintenance.vehicle-loans.view')`; `->can('maintenance.vehicle-loans.'.$permission)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceVehicleLoanController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L89): `ApiResponse::success($this->receipt($row))`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceVehicleLoanController::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L128): `id, loan_no, asset_id, company_id, borrower_id, purpose, planned_start_at, planned_end_at, created_at`.

**Source terkait:** [MaintenanceVehicleLoanController::read()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L99), [MaintenanceVehicleLoanController::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanController.php#L128), [MaintenanceVehicleLoanPolicy::view()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleLoanPolicy.php#L33), [ResolveMaintenanceVehicleLoanState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceVehicleLoanState.php#L19), [MaintenanceVehicleLoanPolicy::viewOwn()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleLoanPolicy.php#L24), [MaintenanceVehicleLoanPolicy::officer()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleLoanPolicy.php#L37), [ResolveMaintenanceVehicleLoanState::invalid()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceVehicleLoanState.php#L148), [MaintenanceVehicleLoanPolicy::employee()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleLoanPolicy.php#L12), [MaintenanceVehicleLoanPolicy::scoped()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleLoanPolicy.php#L16).

### MaintenanceAssignedWorkOrderController (2 route)

#### 83. `GET|HEAD /api/v1/maintenance/my-work-orders`

- Route: `v1.maintenance.my-work-orders.index`. Handler: [MaintenanceAssignedWorkOrderController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssignedWorkOrderController.php#L21).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [VisibleAssignedMaintenanceWorkOrders::query()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/VisibleAssignedMaintenanceWorkOrders.php#L16): `->authorize('viewAssigned', MaintenanceWorkOrder::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceAssignedWorkOrderController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssignedWorkOrderController.php#L21)

```php
[
                'page' => ['sometimes', 'integer', 'between:1,100000'],
                'per_page' => ['sometimes', 'integer', 'between:1,100'],
            ]
```

**Response yang terdeteksi:**
- [MaintenanceAssignedWorkOrderController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssignedWorkOrderController.php#L21): `ApiResponse::error('Daftar penugasan tidak dapat diverifikasi.', 409)`; `ApiResponse::success( data: array_slice($data, 0, $perPage), message: 'Daftar Work Order penugasan berhasil diambil.', meta: ['pagination' => [ 'current_page' => $page, 'per_page' => $perPage, 'has_more' => count($data) > $perPage, ]], )`.

**Source terkait:** [MaintenanceAssignedWorkOrderController::freshActor()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssignedWorkOrderController.php#L101), [MaintenanceAssignedWorkOrderController::project()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssignedWorkOrderController.php#L86), [VisibleAssignedMaintenanceWorkOrders::query()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/VisibleAssignedMaintenanceWorkOrders.php#L16).

#### 84. `GET|HEAD /api/v1/maintenance/my-work-orders/{maintenanceWorkOrder}`

- Route: `v1.maintenance.my-work-orders.show`. Handler: [MaintenanceAssignedWorkOrderController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssignedWorkOrderController.php#L66).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [VisibleAssignedMaintenanceWorkOrders::query()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/VisibleAssignedMaintenanceWorkOrders.php#L16): `->authorize('viewAssigned', MaintenanceWorkOrder::class)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceAssignedWorkOrderController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssignedWorkOrderController.php#L66): `ApiResponse::success( data: $data, message: 'Detail Work Order penugasan berhasil diambil.', )`.

**Source terkait:** [MaintenanceAssignedWorkOrderController::freshActor()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssignedWorkOrderController.php#L101), [MaintenanceAssignedWorkOrderController::project()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceAssignedWorkOrderController.php#L86), [VisibleAssignedMaintenanceWorkOrders::query()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/VisibleAssignedMaintenanceWorkOrders.php#L16).

### MaintenanceNationalHolidayController (3 route)

#### 85. `GET|HEAD /api/v1/maintenance/national-holiday-sets`

- Route: `v1.maintenance.national-holiday-sets.index`. Handler: [MaintenanceNationalHolidayController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNationalHolidayController.php#L20).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceNationalHolidayController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNationalHolidayController.php#L20): `Gate::authorize('viewAny', MaintenanceNationalHolidaySet::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceNationalHolidayController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNationalHolidayController.php#L20)

```php
[
            'year' => ['sometimes', 'integer', 'between:1000,9999'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceNationalHolidayController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNationalHolidayController.php#L20): `ApiResponse::success($page->getCollection()->map( static fn ($set): array => (new MaintenanceNationalHolidaySetResource($set))->toArray($request) )->values()->all(), meta: ['pagination' => [ 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), ]])`.

#### 86. `POST /api/v1/maintenance/national-holiday-sets`

- Route: `v1.maintenance.national-holiday-sets.store`. Handler: [MaintenanceNationalHolidayController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNationalHolidayController.php#L49).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [PublishNationalHolidaySet::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishNationalHolidaySet.php#L18): `->authorize('create', MaintenanceNationalHolidaySet::class)`.
- [PublishNationalHolidaySetRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/PublishNationalHolidaySetRequest.php#L15): `Gate::allows('create', MaintenanceNationalHolidaySet::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[PublishNationalHolidaySetRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/PublishNationalHolidaySetRequest.php#L20)

```php
{
        return OperationalCalendarInput::holidayRules();
    }
```

**Response yang terdeteksi:**
- [MaintenanceNationalHolidayController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNationalHolidayController.php#L49): `ApiResponse::success((new MaintenanceNationalHolidaySetResource($set))->toArray($request), 'Dataset libur nasional dipublikasikan.', 201)`; `ApiResponse::error($exception->getMessage(), 409)`.

**Source terkait:** [PublishNationalHolidaySet::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishNationalHolidaySet.php#L18), [PublishNationalHolidaySetRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/PublishNationalHolidaySetRequest.php#L20), [PublishNationalHolidaySetRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/PublishNationalHolidaySetRequest.php#L15).

#### 87. `GET|HEAD /api/v1/maintenance/national-holiday-sets/{holidaySet}`

- Route: `v1.maintenance.national-holiday-sets.show`. Handler: [MaintenanceNationalHolidayController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNationalHolidayController.php#L42).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceNationalHolidayController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNationalHolidayController.php#L42): `Gate::authorize('view', $holidaySet)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceNationalHolidayController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNationalHolidayController.php#L42): `ApiResponse::success((new MaintenanceNationalHolidaySetResource($holidaySet->load('holidays')))->toArray($request))`.

### MaintenanceNotificationController (3 route)

#### 88. `GET|HEAD /api/v1/maintenance/notifications`

- Route: `v1.maintenance.notifications.index`. Handler: [MaintenanceNotificationController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNotificationController.php#L24).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceNotificationController::authorizeRecipient()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNotificationController.php#L83): `->authorize('receivePreventiveReminders', MaintenanceVehicleProfile::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceNotificationController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNotificationController.php#L24)

```php
['page' => ['sometimes', 'integer', 'between:1,100000'],
                'per_page' => ['sometimes', 'integer', 'between:1,100'],
                'unread_only' => ['sometimes', 'boolean']]
```

**Response yang terdeteksi:**
- [MaintenanceNotificationController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNotificationController.php#L137): `ApiResponse::success($data, meta: $meta + [ 'scope' => 'own_recipient_history', 'evaluation_basis' => 'recorded_delivery_not_current_eligibility', ])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceNotificationController::serialize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNotificationController.php#L98): `id, delivery_id, signal_id, owner_company_id, vehicle_profile_id, asset_id, kind, stage, repeat_slot, as_of_date, document_type, target_date, read_at, created_at`.

**Source terkait:** [MaintenanceNotificationController::authorizeRecipient()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNotificationController.php#L83), [MaintenanceNotificationController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNotificationController.php#L137), [MaintenanceNotificationController::serialize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNotificationController.php#L98), [PreventiveReminderInbox::rows()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/PreventiveReminderInbox.php#L35), [PreventiveReminderInbox::owned()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/PreventiveReminderInbox.php#L26), [MaintenanceNotificationController::date()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNotificationController.php#L122), [MaintenanceNotificationController::timestamp()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNotificationController.php#L132), [PreventiveReminderInbox::ledger()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/PreventiveReminderInbox.php#L15).

#### 89. `PATCH /api/v1/maintenance/notifications/read-all`

- Route: `v1.maintenance.notifications.read-all`. Handler: [MaintenanceNotificationController::markAllRead()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNotificationController.php#L70).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceNotificationController::authorizeRecipient()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNotificationController.php#L83): `->authorize('receivePreventiveReminders', MaintenanceVehicleProfile::class)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceNotificationController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNotificationController.php#L137): `ApiResponse::success($data, meta: $meta + [ 'scope' => 'own_recipient_history', 'evaluation_basis' => 'recorded_delivery_not_current_eligibility', ])`.

**Source terkait:** [MaintenanceNotificationController::authorizeRecipient()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNotificationController.php#L83), [MaintenanceNotificationController::noInput()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNotificationController.php#L91), [MaintenanceNotificationController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNotificationController.php#L137), [PreventiveReminderInbox::owned()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/PreventiveReminderInbox.php#L26), [PreventiveReminderInbox::ledger()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/PreventiveReminderInbox.php#L15).

#### 90. `PATCH /api/v1/maintenance/notifications/{notification}/read`

- Route: `v1.maintenance.notifications.read`. Handler: [MaintenanceNotificationController::markRead()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNotificationController.php#L52).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceNotificationController::authorizeRecipient()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNotificationController.php#L83): `->authorize('receivePreventiveReminders', MaintenanceVehicleProfile::class)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceNotificationController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNotificationController.php#L137): `ApiResponse::success($data, meta: $meta + [ 'scope' => 'own_recipient_history', 'evaluation_basis' => 'recorded_delivery_not_current_eligibility', ])`.

**Source terkait:** [MaintenanceNotificationController::authorizeRecipient()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNotificationController.php#L83), [MaintenanceNotificationController::noInput()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNotificationController.php#L91), [MaintenanceNotificationController::success()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNotificationController.php#L137), [MaintenanceNotificationController::timestamp()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceNotificationController.php#L132), [PreventiveReminderInbox::owned()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/PreventiveReminderInbox.php#L26), [PreventiveReminderInbox::ledger()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/PreventiveReminderInbox.php#L15).

### MaintenanceOperationalCalendarController (4 route)

#### 91. `GET|HEAD /api/v1/maintenance/operational-calendars`

- Route: `v1.maintenance.operational-calendars.index`. Handler: [MaintenanceOperationalCalendarController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalCalendarController.php#L21).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceOperationalCalendarController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalCalendarController.php#L21): `Gate::authorize('viewAny', MaintenanceOperationalCalendar::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceOperationalCalendarController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalCalendarController.php#L21)

```php
[
            'company_id' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceOperationalCalendarController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalCalendarController.php#L21): `ApiResponse::success($page->getCollection()->map(static fn ($calendar): array => [ 'id' => $calendar->id, 'company_id' => $calendar->company_id, 'company_name' => $calendar->company?->name, 'versions_count' => $calendar->versions_count, 'created_by' => $calendar->created_by, 'created_at' => $calendar->created_at->toIso8601String(), ])->values()->all(), meta: $this->meta($page))`.

**Source terkait:** [MaintenanceOperationalCalendarController::meta()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalCalendarController.php#L81).

#### 92. `POST /api/v1/maintenance/operational-calendars`

- Route: `v1.maintenance.operational-calendars.store`. Handler: [MaintenanceOperationalCalendarController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalCalendarController.php#L59).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [PublishOperationalCalendar::create()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishOperationalCalendar.php#L20): `->authorize('create', MaintenanceOperationalCalendar::class)`.
- [SaveOperationalCalendarRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveOperationalCalendarRequest.php#L15): `Gate::allows('publish', $calendar)`; `Gate::allows('create', MaintenanceOperationalCalendar::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[SaveOperationalCalendarRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveOperationalCalendarRequest.php#L24)

```php
{
        return OperationalCalendarInput::calendarRules($this->route('calendar') === null);
    }
```

**Response yang terdeteksi:**
- [MaintenanceOperationalCalendarController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalCalendarController.php#L59): `ApiResponse::success((new MaintenanceOperationalCalendarVersionResource($version))->toArray($request), 'Kalender PT dibuat.', 201)`; `ApiResponse::error($exception->getMessage(), 409)`.

**Source terkait:** [PublishOperationalCalendar::create()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishOperationalCalendar.php#L20), [SaveOperationalCalendarRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveOperationalCalendarRequest.php#L24), [SaveOperationalCalendarRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveOperationalCalendarRequest.php#L15), [PublishOperationalCalendar::append()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishOperationalCalendar.php#L75), [PublishOperationalCalendar::snapshot()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishOperationalCalendar.php#L103).

#### 93. `GET|HEAD /api/v1/maintenance/operational-calendars/{calendar}/versions`

- Route: `v1.maintenance.operational-calendars.versions`. Handler: [MaintenanceOperationalCalendarController::versions()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalCalendarController.php#L45).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceOperationalCalendarController::versions()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalCalendarController.php#L45): `Gate::authorize('view', $calendar)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceOperationalCalendarController::versions()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalCalendarController.php#L45)

```php
[
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceOperationalCalendarController::versions()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalCalendarController.php#L45): `ApiResponse::success($page->getCollection()->map( static fn ($version): array => (new MaintenanceOperationalCalendarVersionResource($version))->toArray($request) )->values()->all(), meta: $this->meta($page))`.

**Source terkait:** [MaintenanceOperationalCalendarController::meta()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalCalendarController.php#L81).

#### 94. `POST /api/v1/maintenance/operational-calendars/{calendar}/versions`

- Route: `v1.maintenance.operational-calendars.publish`. Handler: [MaintenanceOperationalCalendarController::publish()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalCalendarController.php#L70).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [PublishOperationalCalendar::publish()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishOperationalCalendar.php#L47): `->authorize('create', MaintenanceOperationalCalendar::class)`; `->authorize('publish', $calendar)`.
- [SaveOperationalCalendarRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveOperationalCalendarRequest.php#L15): `Gate::allows('publish', $calendar)`; `Gate::allows('create', MaintenanceOperationalCalendar::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[SaveOperationalCalendarRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveOperationalCalendarRequest.php#L24)

```php
{
        return OperationalCalendarInput::calendarRules($this->route('calendar') === null);
    }
```

**Response yang terdeteksi:**
- [MaintenanceOperationalCalendarController::publish()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalCalendarController.php#L70): `ApiResponse::success((new MaintenanceOperationalCalendarVersionResource($version))->toArray($request), 'Versi kalender dipublikasikan.', 201)`; `ApiResponse::error($exception->getMessage(), 409)`.

**Source terkait:** [PublishOperationalCalendar::publish()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishOperationalCalendar.php#L47), [SaveOperationalCalendarRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveOperationalCalendarRequest.php#L24), [SaveOperationalCalendarRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveOperationalCalendarRequest.php#L15), [PublishOperationalCalendar::append()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishOperationalCalendar.php#L75), [PublishOperationalCalendar::snapshot()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/PublishOperationalCalendar.php#L103).

### MaintenanceOperationalControlController (1 route)

#### 95. `GET|HEAD /api/v1/maintenance/operational-control`

- Route: `v1.maintenance.operational-control.index`. Handler: [MaintenanceOperationalControlController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalControlController.php#L20).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceOperationalControlController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalControlController.php#L20): `Gate::authorize('viewMeterCoverage', MaintenanceVehicleProfile::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceOperationalControlController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalControlController.php#L20)

```php
[
            'date' => ['required', 'string', 'date_format:Y-m-d'],
            'timezone' => ['required', 'string', 'timezone'],
            'company_id' => ['sometimes', 'integer', Rule::exists('companies', 'id')->whereNull('deleted_at')],
            'coverage_status' => ['sometimes', Rule::in(['recorded', 'not_recorded'])],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceOperationalControlController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalControlController.php#L20): `ApiResponse::success( data: $page->getCollection()->values()->all(), message: 'Preview cakupan pencatatan KM berhasil diambil.', meta: [ 'date' => $filters['date'], 'timezone' => $filters['timezone'], 'window_start_utc' => $start->utc()->toIso8601String(), 'window_end_exclusive_utc' => $end->utc()->toIso8601String(), 'as_of_utc' => $asOf->toIso8601String(), 'roster_basis' => 'current_active_odometer_vehicles', 'evidence_basis' => 'measurement_time', 'overdue_policy' => 'not_approved', 'pagination' => [ 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), ], ] )`.

**Source terkait:** [ListOperationalControl::paginate()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ListOperationalControl.php#L19).

### MaintenanceComplianceController (1 route)

#### 96. `GET|HEAD /api/v1/maintenance/operational-control/compliance`

- Route: `v1.maintenance.operational-control.compliance`. Handler: [MaintenanceComplianceController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceComplianceController.php#L20).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceComplianceController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceComplianceController.php#L20): `Gate::authorize('viewCompliance', MaintenanceVehicleProfile::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceComplianceController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceComplianceController.php#L20)

```php
[
            'date' => ['required', 'string', 'date_format:Y-m-d'],
            'timezone' => ['sometimes', Rule::in(['Asia/Jakarta'])],
            'company_id' => ['sometimes', 'integer', Rule::exists('companies', 'id')],
            'obligation_status' => ['sometimes', Rule::in(['unknown', 'not_required', 'pending', 'on_time', 'overdue', 'late', 'exempt'])],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceComplianceController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceComplianceController.php#L20): `ApiResponse::success( data: $page->items(), message: 'Laporan kepatuhan pencatatan KM berhasil diambil.', meta: [ 'date' => $filters['date'], 'timezone' => 'Asia/Jakarta', 'as_of_utc' => $asOf->toIso8601String(), 'window_start_utc' => $start->utc()->toIso8601String(), 'window_end_exclusive_utc' => $start->addDay()->utc()->toIso8601String(), 'cutoff_at' => $start->setTime(16, 0, 0)->utc()->toIso8601String(), 'roster_basis' => 'historical_enrollment_with_unverified_legacy_candidates', 'evidence_basis' => 'measurement_and_original_entry_time', 'scope' => 'global_read_provisional', 'pagination' => [ 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), ], ], )`.

**Source terkait:** [ListVehicleCompliance::paginate()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ListVehicleCompliance.php#L16).

### MaintenanceRequestController (3 route)

#### 97. `GET|HEAD /api/v1/maintenance/requests`

- Route: `v1.maintenance.requests.index`. Handler: [MaintenanceRequestController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestController.php#L25).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [VisibleMaintenanceRequests::query()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/VisibleMaintenanceRequests.php#L14): `->authorize( 'viewAny', MaintenanceRequest::class )`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceRequestController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestController.php#L25)

```php
[
                'request_no' => [
                    'sometimes',
                    'string',
                    'max:100',
                ],
                'page' => [
                    'sometimes',
                    'integer',
                    'between:1,100000',
                ],
                'per_page' => [
                    'sometimes',
                    'integer',
                    'between:1,100',
                ],
            ]
```

**Response yang terdeteksi:**
- [MaintenanceRequestController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestController.php#L25): `ApiResponse::success( data: $data, message: 'Daftar pengajuan berhasil diambil.', meta: [ 'pagination' => [ 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), ], ], )`.

**Source terkait:** [MaintenanceRequestController::freshActor()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestController.php#L199), [VisibleMaintenanceRequests::query()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/VisibleMaintenanceRequests.php#L14).

#### 98. `POST /api/v1/maintenance/requests`

- Route: `v1.maintenance.requests.store`. Handler: [MaintenanceRequestController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestController.php#L165).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [CreateLocalMaintenanceRequest::create()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/CreateLocalMaintenanceRequest.php#L35): `->authorize('create', MaintenanceRequest::class)`; `->authorize($ability, MaintenanceRequest::class)`.
- [StoreMaintenanceRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/StoreMaintenanceRequest.php#L14): `->can( 'create', MaintenanceRequest::class )`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[StoreMaintenanceRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/StoreMaintenanceRequest.php#L22)

```php
{
        return CreateLocalMaintenanceRequest::rules();
    }
```

**Response yang terdeteksi:**
- [MaintenanceRequestController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestController.php#L165): `ApiResponse::error( $exception->getMessage(), 409, )`; `ApiResponse::success( data: ( new MaintenanceRequestReceiptResource( $result['row'] ) )->toArray($request), message: $replayed ? 'Pengajuan sebelumnya berhasil ditemukan.' : 'Pengajuan maintenance berhasil dibuat.', status: $replayed ? 200 : 201, meta: [ 'replayed' => $replayed, ], )`.

**Source terkait:** [CreateLocalMaintenanceRequest::create()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/CreateLocalMaintenanceRequest.php#L35), [StoreMaintenanceRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/StoreMaintenanceRequest.php#L22), [StoreMaintenanceRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/StoreMaintenanceRequest.php#L14), [CreateLocalMaintenanceRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/CreateLocalMaintenanceRequest.php#L24).

#### 99. `GET|HEAD /api/v1/maintenance/requests/{maintenanceRequest}`

- Route: `v1.maintenance.requests.show`. Handler: [MaintenanceRequestController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestController.php#L123).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceRequestController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestController.php#L123): `->authorize( 'view', $row )`.
- [VisibleMaintenanceRequests::query()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/VisibleMaintenanceRequests.php#L14): `->authorize( 'viewAny', MaintenanceRequest::class )`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceRequestController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestController.php#L123): `ApiResponse::success( data: (new MaintenanceRequestResource($row)) ->toArray($request), message: 'Detail pengajuan berhasil diambil.', )`.

**Source terkait:** [MaintenanceRequestController::freshActor()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestController.php#L199), [VisibleMaintenanceRequests::query()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/VisibleMaintenanceRequests.php#L14).

### MaintenanceRequestDecisionController (2 route)

#### 100. `POST /api/v1/maintenance/requests/{maintenanceRequest}/approve`

- Route: `v1.maintenance.requests.approve`. Handler: [MaintenanceRequestDecisionController::approve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestDecisionController.php#L16).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [DecideMaintenanceRequest::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/DecideMaintenanceRequest.php#L25): `->authorize($ability, MaintenanceRequest::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[DecideMaintenanceRequest::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/DecideMaintenanceRequest.php#L25)

```php
[
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceRequestDecisionController::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestDecisionController.php#L26): `ApiResponse::error($exception->getMessage(), 409)`; `ApiResponse::success([ 'request_id' => (int) $event->request_id, 'sequence_no' => $event->sequence_no, 'from_status' => $event->from_status, 'to_status' => $event->to_status, 'created_at' => $event->created_at->toISOString(), ], message: 'Keputusan pengajuan tercatat.', meta: ['replayed' => $result['replayed']])`.

**Source terkait:** [MaintenanceRequestDecisionController::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestDecisionController.php#L26), [DecideMaintenanceRequest::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/DecideMaintenanceRequest.php#L25), [ResolveMaintenanceRequestState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L16).

#### 101. `POST /api/v1/maintenance/requests/{maintenanceRequest}/reject`

- Route: `v1.maintenance.requests.reject`. Handler: [MaintenanceRequestDecisionController::reject()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestDecisionController.php#L21).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [DecideMaintenanceRequest::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/DecideMaintenanceRequest.php#L25): `->authorize($ability, MaintenanceRequest::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[DecideMaintenanceRequest::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/DecideMaintenanceRequest.php#L25)

```php
[
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceRequestDecisionController::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestDecisionController.php#L26): `ApiResponse::error($exception->getMessage(), 409)`; `ApiResponse::success([ 'request_id' => (int) $event->request_id, 'sequence_no' => $event->sequence_no, 'from_status' => $event->from_status, 'to_status' => $event->to_status, 'created_at' => $event->created_at->toISOString(), ], message: 'Keputusan pengajuan tercatat.', meta: ['replayed' => $result['replayed']])`.

**Source terkait:** [MaintenanceRequestDecisionController::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestDecisionController.php#L26), [DecideMaintenanceRequest::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/DecideMaintenanceRequest.php#L25), [ResolveMaintenanceRequestState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L16).

### MaintenanceRequestCancellationController (1 route)

#### 102. `POST /api/v1/maintenance/requests/{maintenanceRequest}/cancel`

- Route: `v1.maintenance.requests.cancel`. Handler: [MaintenanceRequestCancellationController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestCancellationController.php#L16).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[CancelMaintenanceRequest::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/CancelMaintenanceRequest.php#L21)

```php
[
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceRequestCancellationController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestCancellationController.php#L16): `ApiResponse::error($exception->getMessage(), 409)`; `ApiResponse::success([ 'request_id' => (int) $event->request_id, 'sequence_no' => $event->sequence_no, 'from_status' => $event->from_status, 'to_status' => $event->to_status, 'created_at' => $event->created_at->toISOString(), ], message: 'Pembatalan pengajuan tercatat.', meta: ['replayed' => $result['replayed']])`.

**Source terkait:** [CancelMaintenanceRequest::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/CancelMaintenanceRequest.php#L21), [CancelMaintenanceRequest::authorizeAny()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/CancelMaintenanceRequest.php#L120), [ResolveMaintenanceRequestState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L16), [ResolveMaintenanceRequestState::invalid()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L152).

### MaintenanceRequestResolutionController (1 route)

#### 103. `POST /api/v1/maintenance/requests/{maintenanceRequest}/close-without-wo`

- Route: `v1.maintenance.requests.close-without-wo`. Handler: [MaintenanceRequestResolutionController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestResolutionController.php#L16).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ResolveMaintenanceRequestWithoutWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ResolveMaintenanceRequestWithoutWorkOrder.php#L24): `->authorize($ability, MaintenanceRequest::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[ResolveMaintenanceRequestWithoutWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ResolveMaintenanceRequestWithoutWorkOrder.php#L24)

```php
[
            'reason' => ['required', 'string', 'max:2000'],
            'resolution_note' => ['required', 'string', 'max:5000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceRequestResolutionController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestResolutionController.php#L16): `ApiResponse::error($exception->getMessage(), 409)`; `ApiResponse::success([ 'request_id' => (int) $event->request_id, 'sequence_no' => $event->sequence_no, 'from_status' => $event->from_status, 'to_status' => $event->to_status, 'created_at' => $event->created_at->toISOString(), ], message: 'Penyelesaian tanpa WO tercatat.', meta: ['replayed' => $result['replayed']])`.

**Source terkait:** [ResolveMaintenanceRequestWithoutWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ResolveMaintenanceRequestWithoutWorkOrder.php#L24), [ResolveMaintenanceRequestState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L16), [ResolveMaintenanceRequestState::invalid()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L152).

### MaintenanceRequestConversionController (1 route)

#### 104. `POST /api/v1/maintenance/requests/{maintenanceRequest}/convert-to-work-order`

- Route: `v1.maintenance.requests.convert-to-work-order`. Handler: [MaintenanceRequestConversionController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestConversionController.php#L16).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ConvertMaintenanceRequestToWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ConvertMaintenanceRequestToWorkOrder.php#L25): `->authorize('convertToWorkOrder', MaintenanceRequest::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[ConvertMaintenanceRequestToWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ConvertMaintenanceRequestToWorkOrder.php#L25)

```php
[
            'reason' => ['required', 'string', 'max:2000'],
            'scope_description' => ['required', 'string', 'max:5000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceRequestConversionController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestConversionController.php#L16): `ApiResponse::error($exception->getMessage(), 409)`; `ApiResponse::success([ 'request_id' => (int) $event->request_id, 'sequence_no' => $event->sequence_no, 'from_status' => $event->from_status, 'to_status' => $event->to_status, 'work_order_id' => (int) $wo->id, 'work_order_no' => $wo->work_order_no, 'work_order_status' => 'draft', 'created_at' => $event->created_at->toISOString(), ], message: 'Konversi Work Order tercatat.', status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']])`.

**Source terkait:** [ConvertMaintenanceRequestToWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ConvertMaintenanceRequestToWorkOrder.php#L25), [ResolveMaintenanceRequestState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L16), [ResolveMaintenanceRequestState::invalid()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L152).

### MaintenanceActivityHistoryController (2 route)

#### 105. `GET|HEAD /api/v1/maintenance/requests/{maintenanceRequest}/history`

- Route: `v1.maintenance.requests.history`. Handler: [MaintenanceActivityHistoryController::requestHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceActivityHistoryController.php#L27).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceActivityHistoryController::requestHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceActivityHistoryController.php#L27): `->authorize('viewHistory', MaintenanceRequest::class)`; `->authorize('view', $row)`.
- [VisibleMaintenanceRequests::query()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/VisibleMaintenanceRequests.php#L14): `->authorize( 'viewAny', MaintenanceRequest::class )`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceActivityHistoryController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceActivityHistoryController.php#L122)

```php
[
            'page' => ['sometimes', 'integer', 'between:1,100000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceActivityHistoryController::inconsistent()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceActivityHistoryController.php#L157): `ApiResponse::error('Histori maintenance tidak konsisten.', 409)`.
- [MaintenanceActivityHistoryController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceActivityHistoryController.php#L141): `ApiResponse::success( data: $page->getCollection()->map($map)->values()->all(), message: 'Histori maintenance berhasil diambil.', meta: ['subject' => $subject, 'pagination' => [ 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), ]], )`.

**Source terkait:** [MaintenanceActivityHistoryController::freshActor()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceActivityHistoryController.php#L114), [MaintenanceActivityHistoryController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceActivityHistoryController.php#L122), [MaintenanceActivityHistoryController::inconsistent()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceActivityHistoryController.php#L157), [MaintenanceActivityHistoryController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceActivityHistoryController.php#L141), [VisibleMaintenanceRequests::query()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/VisibleMaintenanceRequests.php#L14), [ResolveMaintenanceRequestState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L16), [ResolveMaintenanceRequestState::invalid()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L152).

#### 106. `GET|HEAD /api/v1/maintenance/work-orders/{maintenanceWorkOrder}/history`

- Route: `v1.maintenance.work-orders.history`. Handler: [MaintenanceActivityHistoryController::workOrderHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceActivityHistoryController.php#L67).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceActivityHistoryController::workOrderHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceActivityHistoryController.php#L67): `->authorize('viewHistory', MaintenanceWorkOrder::class)`; `->authorize('view', $wo)`.
- [VisibleMaintenanceWorkOrders::query()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/VisibleMaintenanceWorkOrders.php#L14): `->authorize('viewAny', MaintenanceWorkOrder::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceActivityHistoryController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceActivityHistoryController.php#L122)

```php
[
            'page' => ['sometimes', 'integer', 'between:1,100000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceActivityHistoryController::inconsistent()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceActivityHistoryController.php#L157): `ApiResponse::error('Histori maintenance tidak konsisten.', 409)`.
- [MaintenanceActivityHistoryController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceActivityHistoryController.php#L141): `ApiResponse::success( data: $page->getCollection()->map($map)->values()->all(), message: 'Histori maintenance berhasil diambil.', meta: ['subject' => $subject, 'pagination' => [ 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), ]], )`.

**Source terkait:** [MaintenanceActivityHistoryController::freshActor()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceActivityHistoryController.php#L114), [MaintenanceActivityHistoryController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceActivityHistoryController.php#L122), [MaintenanceActivityHistoryController::inconsistent()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceActivityHistoryController.php#L157), [MaintenanceActivityHistoryController::page()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceActivityHistoryController.php#L141), [VisibleMaintenanceWorkOrders::query()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/VisibleMaintenanceWorkOrders.php#L14), [ResolveMaintenanceRequestState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L16), [ResolveMaintenanceWorkOrderState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceWorkOrderState.php#L17), [ResolveMaintenanceRequestState::invalid()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L152), [ResolveMaintenanceWorkOrderState::invalid()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceWorkOrderState.php#L164), [ResolveMaintenanceWorkOrderState::emptyState()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceWorkOrderState.php#L149).

### MaintenanceRequestReviewController (1 route)

#### 107. `POST /api/v1/maintenance/requests/{maintenanceRequest}/review`

- Route: `v1.maintenance.requests.review`. Handler: [MaintenanceRequestReviewController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestReviewController.php#L16).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ReviewMaintenanceRequest::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ReviewMaintenanceRequest.php#L24): `->authorize('review', MaintenanceRequest::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[ReviewMaintenanceRequest::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ReviewMaintenanceRequest.php#L24)

```php
[
            'asset_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceRequestReviewController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceRequestReviewController.php#L16): `ApiResponse::error($exception->getMessage(), 409)`; `ApiResponse::success([ 'request_id' => (int) $event->request_id, 'sequence_no' => $event->sequence_no, 'from_status' => $event->from_status, 'to_status' => $event->to_status, 'created_at' => $event->created_at->toISOString(), ], message: 'Review pengajuan tercatat.', meta: ['replayed' => $result['replayed']])`.

**Source terkait:** [ReviewMaintenanceRequest::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ReviewMaintenanceRequest.php#L24), [ResolveMaintenanceRequestState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L16), [ResolveMaintenanceRequestState::invalid()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L152).

### MaintenanceServiceScheduleController (1 route)

#### 108. `GET|HEAD /api/v1/maintenance/service-schedules`

- Route: `v1.maintenance.service-schedules.index`. Handler: [MaintenanceServiceScheduleController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceScheduleController.php#L20).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceServiceScheduleController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceScheduleController.php#L20): `Gate::authorize('viewServiceSchedules', MaintenanceVehicleProfile::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceServiceScheduleController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceScheduleController.php#L20)

```php
[
            'company_id' => ['sometimes', 'integer', 'min:1'],
            'vehicle_profile_id' => ['sometimes', 'integer', 'min:1'],
            'plan_id' => ['sometimes', 'integer', 'min:1'],
            'asset_type' => ['sometimes', Rule::in(['vehicle', 'heavy_equipment'])],
            'status' => ['sometimes', Rule::in(['normal', 'due_soon', 'due', 'overdue', 'unknown'])],
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceServiceScheduleController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceServiceScheduleController.php#L20): `ApiResponse::success($page->items(), 'Jadwal servis berhasil diambil.', meta: [ 'timezone' => 'Asia/Jakarta', 'as_of_utc' => $asOf->toIso8601String(), 'evaluation_basis' => 'current_snapshot_not_historical_reconstruction', 'scope' => 'global_read_provisional', 'roster_basis' => 'existing_plans_including_inactive_assets', 'pagination' => [ 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), ], ])`.

**Source terkait:** [ListServiceSchedules::paginate()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ListServiceSchedules.php#L18).

### MaintenanceVehicleExemptionController (5 route)

#### 109. `GET|HEAD /api/v1/maintenance/vehicle-exemptions`

- Route: `v1.maintenance.vehicle-exemptions.index`. Handler: [MaintenanceVehicleExemptionController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleExemptionController.php#L22).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceVehicleExemptionController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleExemptionController.php#L22): `Gate::authorize('viewAny', MaintenanceVehicleExemption::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceVehicleExemptionController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleExemptionController.php#L22)

```php
[
            'vehicle_profile_id' => ['sometimes', 'integer', 'min:1'],
            'company_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', Rule::in(MaintenanceVehicleExemption::STATUSES)],
            'date' => ['sometimes', 'string', 'date_format:Y-m-d'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceVehicleExemptionController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleExemptionController.php#L22): `ApiResponse::success($page->getCollection()->map( static fn ($row) => (new MaintenanceVehicleExemptionResource($row))->toArray($request) )->values()->all(), meta: ['pagination' => [ 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), ]])`.

#### 110. `POST /api/v1/maintenance/vehicle-exemptions`

- Route: `v1.maintenance.vehicle-exemptions.store`. Handler: [MaintenanceVehicleExemptionController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleExemptionController.php#L62).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [SaveVehicleExemption::request()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L38): `->authorize('create', MaintenanceVehicleExemption::class)`.
- [StoreVehicleExemptionRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/StoreVehicleExemptionRequest.php#L15): `Gate::allows('create', MaintenanceVehicleExemption::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[StoreVehicleExemptionRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/StoreVehicleExemptionRequest.php#L20)

```php
{
        return SaveVehicleExemption::requestRules();
    }
```

**Response yang terdeteksi:**
- [MaintenanceVehicleExemptionController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleExemptionController.php#L62): `ApiResponse::success((new MaintenanceVehicleExemptionResource($row))->toArray($request), 'Pengajuan pengecualian dibuat.', 201)`; `ApiResponse::error($exception->getMessage(), 409)`.

**Source terkait:** [SaveVehicleExemption::request()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L38), [StoreVehicleExemptionRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/StoreVehicleExemptionRequest.php#L20), [StoreVehicleExemptionRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/StoreVehicleExemptionRequest.php#L15), [SaveVehicleExemption::lockProfile()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L111), [SaveVehicleExemption::assertEligible()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L124), [SaveVehicleExemption::assertNoApprovedOverlap()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L148), [SaveVehicleExemption::assertCutoff()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L157), [SaveVehicleExemption::audit()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L181), [SaveVehicleExemption::requestRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L23), [SaveVehicleExemption::snapshot()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L165).

#### 111. `GET|HEAD /api/v1/maintenance/vehicle-exemptions/{exemption}`

- Route: `v1.maintenance.vehicle-exemptions.show`. Handler: [MaintenanceVehicleExemptionController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleExemptionController.php#L55).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceVehicleExemptionController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleExemptionController.php#L55): `Gate::authorize('view', $exemption)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceVehicleExemptionController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleExemptionController.php#L55): `ApiResponse::success((new MaintenanceVehicleExemptionResource($exemption->load('events')))->toArray($request))`.

#### 112. `POST /api/v1/maintenance/vehicle-exemptions/{exemption}/approve`

- Route: `v1.maintenance.vehicle-exemptions.approve`. Handler: [MaintenanceVehicleExemptionController::approve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleExemptionController.php#L73).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [DecideVehicleExemptionRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DecideVehicleExemptionRequest.php#L15): `Gate::allows('decide', $this->route('exemption'))`.
- [SaveVehicleExemption::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L73): `->authorize('decide', $initial)`; `->authorize('decide', $row)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[DecideVehicleExemptionRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DecideVehicleExemptionRequest.php#L20)

```php
{
        return SaveVehicleExemption::decisionRules();
    }
```

**Response yang terdeteksi:**
- [MaintenanceVehicleExemptionController::decision()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleExemptionController.php#L83): `ApiResponse::success((new MaintenanceVehicleExemptionResource($row))->toArray($request), 'Keputusan pengecualian disimpan.')`; `ApiResponse::error($exception->getMessage(), 409)`.

**Source terkait:** [MaintenanceVehicleExemptionController::decision()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleExemptionController.php#L83), [DecideVehicleExemptionRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DecideVehicleExemptionRequest.php#L20), [DecideVehicleExemptionRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DecideVehicleExemptionRequest.php#L15), [SaveVehicleExemption::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L73), [SaveVehicleExemption::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L33), [SaveVehicleExemption::lockProfile()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L111), [SaveVehicleExemption::assertEligible()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L124), [SaveVehicleExemption::assertNoApprovedOverlap()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L148), [SaveVehicleExemption::assertCutoff()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L157), [SaveVehicleExemption::snapshot()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L165), [SaveVehicleExemption::audit()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L181).

#### 113. `POST /api/v1/maintenance/vehicle-exemptions/{exemption}/reject`

- Route: `v1.maintenance.vehicle-exemptions.reject`. Handler: [MaintenanceVehicleExemptionController::reject()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleExemptionController.php#L78).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [DecideVehicleExemptionRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DecideVehicleExemptionRequest.php#L15): `Gate::allows('decide', $this->route('exemption'))`.
- [SaveVehicleExemption::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L73): `->authorize('decide', $initial)`; `->authorize('decide', $row)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[DecideVehicleExemptionRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DecideVehicleExemptionRequest.php#L20)

```php
{
        return SaveVehicleExemption::decisionRules();
    }
```

**Response yang terdeteksi:**
- [MaintenanceVehicleExemptionController::decision()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleExemptionController.php#L83): `ApiResponse::success((new MaintenanceVehicleExemptionResource($row))->toArray($request), 'Keputusan pengecualian disimpan.')`; `ApiResponse::error($exception->getMessage(), 409)`.

**Source terkait:** [MaintenanceVehicleExemptionController::decision()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleExemptionController.php#L83), [DecideVehicleExemptionRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DecideVehicleExemptionRequest.php#L20), [DecideVehicleExemptionRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/DecideVehicleExemptionRequest.php#L15), [SaveVehicleExemption::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L73), [SaveVehicleExemption::decisionRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L33), [SaveVehicleExemption::lockProfile()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L111), [SaveVehicleExemption::assertEligible()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L124), [SaveVehicleExemption::assertNoApprovedOverlap()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L148), [SaveVehicleExemption::assertCutoff()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L157), [SaveVehicleExemption::snapshot()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L165), [SaveVehicleExemption::audit()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleExemption.php#L181).

### MaintenanceVehicleLoanDecisionController (3 route)

#### 114. `POST /api/v1/maintenance/vehicle-loans/{loan}/approve`

- Route: `v1.maintenance.vehicle-loans.approve`. Handler: [MaintenanceVehicleLoanDecisionController::approve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanDecisionController.php#L16).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceVehicleLoanDecisionController::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanDecisionController.php#L23)

```php
[
            'expected_sequence_no' => ['required', 'integer', 'between:0,1'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceVehicleLoanDecisionController::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanDecisionController.php#L23): `ApiResponse::success(['id' => (int) $event->id, 'loan_id' => (int) $event->vehicle_loan_id, 'sequence_no' => $event->sequence_no, 'event_type' => $event->event_type, 'status' => $event->to_status, 'actor_id' => (int) $event->actor_id, 'reason' => $event->reason, 'created_at' => $event->created_at->toISOString()], status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']])`.

**Source terkait:** [MaintenanceVehicleLoanDecisionController::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanDecisionController.php#L23), [DecideMaintenanceVehicleLoan::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/DecideMaintenanceVehicleLoan.php#L21).

#### 115. `POST /api/v1/maintenance/vehicle-loans/{loan}/cancel`

- Route: `v1.maintenance.vehicle-loans.cancel`. Handler: [MaintenanceVehicleLoanDecisionController::cancel()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanDecisionController.php#L20).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceVehicleLoanDecisionController::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanDecisionController.php#L23)

```php
[
            'expected_sequence_no' => ['required', 'integer', 'between:0,1'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceVehicleLoanDecisionController::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanDecisionController.php#L23): `ApiResponse::success(['id' => (int) $event->id, 'loan_id' => (int) $event->vehicle_loan_id, 'sequence_no' => $event->sequence_no, 'event_type' => $event->event_type, 'status' => $event->to_status, 'actor_id' => (int) $event->actor_id, 'reason' => $event->reason, 'created_at' => $event->created_at->toISOString()], status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']])`.

**Source terkait:** [MaintenanceVehicleLoanDecisionController::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanDecisionController.php#L23), [DecideMaintenanceVehicleLoan::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/DecideMaintenanceVehicleLoan.php#L21).

#### 116. `POST /api/v1/maintenance/vehicle-loans/{loan}/reject`

- Route: `v1.maintenance.vehicle-loans.reject`. Handler: [MaintenanceVehicleLoanDecisionController::reject()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanDecisionController.php#L18).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceVehicleLoanDecisionController::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanDecisionController.php#L23)

```php
[
            'expected_sequence_no' => ['required', 'integer', 'between:0,1'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceVehicleLoanDecisionController::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanDecisionController.php#L23): `ApiResponse::success(['id' => (int) $event->id, 'loan_id' => (int) $event->vehicle_loan_id, 'sequence_no' => $event->sequence_no, 'event_type' => $event->event_type, 'status' => $event->to_status, 'actor_id' => (int) $event->actor_id, 'reason' => $event->reason, 'created_at' => $event->created_at->toISOString()], status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']])`.

**Source terkait:** [MaintenanceVehicleLoanDecisionController::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanDecisionController.php#L23), [DecideMaintenanceVehicleLoan::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/DecideMaintenanceVehicleLoan.php#L21).

### MaintenanceVehicleLoanCustodyController (2 route)

#### 117. `POST /api/v1/maintenance/vehicle-loans/{loan}/handover`

- Route: `v1.maintenance.vehicle-loans.handover`. Handler: [MaintenanceVehicleLoanCustodyController::handover()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanCustodyController.php#L16).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceVehicleLoanCustodyController::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanCustodyController.php#L21)

```php
[
            'expected_sequence_no' => ['required', 'integer', 'between:1,2'],
            'odometer_km' => ['required', 'string', 'max:19'],
            'condition_note' => ['required', 'string', 'max:2000'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceVehicleLoanCustodyController::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanCustodyController.php#L21): `ApiResponse::success(['id' => (int) $event->id, 'loan_id' => (int) $event->vehicle_loan_id, 'sequence_no' => $event->sequence_no, 'event_type' => $event->event_type, 'status' => $event->to_status, 'actor_id' => (int) $event->actor_id, 'reason' => $event->reason, 'odometer_km' => $event->odometer_km, 'condition_note' => $event->condition_note, 'created_at' => $event->created_at->toISOString()], status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']])`.

**Source terkait:** [MaintenanceVehicleLoanCustodyController::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanCustodyController.php#L21), [ExecuteMaintenanceVehicleLoanCustody::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ExecuteMaintenanceVehicleLoanCustody.php#L21).

#### 118. `POST /api/v1/maintenance/vehicle-loans/{loan}/return`

- Route: `v1.maintenance.vehicle-loans.return`. Handler: [MaintenanceVehicleLoanCustodyController::receiveReturn()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanCustodyController.php#L18).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceVehicleLoanCustodyController::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanCustodyController.php#L21)

```php
[
            'expected_sequence_no' => ['required', 'integer', 'between:1,2'],
            'odometer_km' => ['required', 'string', 'max:19'],
            'condition_note' => ['required', 'string', 'max:2000'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceVehicleLoanCustodyController::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanCustodyController.php#L21): `ApiResponse::success(['id' => (int) $event->id, 'loan_id' => (int) $event->vehicle_loan_id, 'sequence_no' => $event->sequence_no, 'event_type' => $event->event_type, 'status' => $event->to_status, 'actor_id' => (int) $event->actor_id, 'reason' => $event->reason, 'odometer_km' => $event->odometer_km, 'condition_note' => $event->condition_note, 'created_at' => $event->created_at->toISOString()], status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']])`.

**Source terkait:** [MaintenanceVehicleLoanCustodyController::decide()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleLoanCustodyController.php#L21), [ExecuteMaintenanceVehicleLoanCustody::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ExecuteMaintenanceVehicleLoanCustody.php#L21).

### MaintenanceVehicleProfileController (4 route)

#### 119. `GET|HEAD /api/v1/maintenance/vehicle-profiles`

- Route: `v1.maintenance.vehicle-profiles.index`. Handler: [MaintenanceVehicleProfileController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleProfileController.php#L22).
- Middleware tambahan: `Illuminate\Auth\Middleware\Authorize:maintenance.vehicles.view`

**Otorisasi yang terdeteksi:**
- [MaintenanceVehicleProfileController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleProfileController.php#L22): `Gate::authorize( 'viewAny', MaintenanceVehicleProfile::class )`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceVehicleProfileController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleProfileController.php#L22)

```php
[
            'search' => ['sometimes', 'string', 'max:100'],

            'company_id' => [
                'sometimes',
                'integer',
                Rule::exists('companies', 'id'),
            ],

            'asset_type' => [
                'sometimes',
                Rule::in(['vehicle', 'heavy_equipment']),
            ],

            'meter_mode' => [
                'sometimes',
                Rule::in(
                    MaintenanceVehicleProfile::METER_MODES
                ),
            ],

            'per_page' => [
                'sometimes',
                'integer',
                'between:1,100',
            ],

            'page' => [
                'sometimes',
                'integer',
                'min:1',
            ],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceVehicleProfileController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleProfileController.php#L22): `ApiResponse::success( data: $page->getCollection() ->map( static fn( MaintenanceVehicleProfile $profile ): array => (new MaintenanceVehicleProfileResource($profile)) ->toArray($request) ) ->values() ->all(), message: 'Daftar kendaraan berhasil diambil.', meta: [ 'pagination' => [ 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), ], ] )`.

#### 120. `POST /api/v1/maintenance/vehicle-profiles`

- Route: `v1.maintenance.vehicle-profiles.store`. Handler: [MaintenanceVehicleProfileController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleProfileController.php#L185).
- Middleware tambahan: `Illuminate\Auth\Middleware\Authorize:maintenance.vehicles.manage`

**Otorisasi yang terdeteksi:**
- [SaveMaintenanceVehicleProfile::create()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceVehicleProfile.php#L31): `->authorize( 'create', MaintenanceVehicleProfile::class )`.
- [SaveMaintenanceVehicleProfileRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenanceVehicleProfileRequest.php#L27): `Gate::allows( 'create', MaintenanceVehicleProfile::class )`; `Gate::allows('update', $profile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[SaveMaintenanceVehicleProfileRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenanceVehicleProfileRequest.php#L75)

```php
{
        $creating = $this->isMethod('post');

        return [
            'asset_id' => $creating
                ? ['required', 'integer', Rule::exists(
                    'maintenance_assets',
                    'id'
                )]
                : ['prohibited'],

            'fleet_number' => [
                'sometimes',
                'nullable',
                'string',
                'max:60',
            ],

            'registration_number' => [
                'sometimes',
                'nullable',
                'string',
                'max:30',
            ],

            'brand' => [
                'sometimes',
                'nullable',
                'string',
                'max:100',
            ],

            'model' => [
                'sometimes',
                'nullable',
                'string',
                'max:120',
            ],

            'manufacture_year' => [
                'sometimes',
                'nullable',
                'integer',
                'between:1900,2100',
            ],

            'chassis_number' => [
                'sometimes',
                'nullable',
                'string',
                'max:120',
            ],

            'engine_number' => [
                'sometimes',
                'nullable',
                'string',
                'max:120',
            ],

            'meter_mode' => [
                $creating ? 'required' : 'sometimes',
                'string',
                Rule::in(
                    MaintenanceVehicleProfile::METER_MODES
                ),
            ],

            'notes' => [
                'sometimes',
                'nullable',
                'string',
                'max:5000',
            ],

            'reason' => [
                'required',
                'string',
                'min:10',
                'max:1000',
            ],

            'id' => ['prohibited'],
            'company_id' => ['prohibited'],
            'asset_code' => ['prohibited'],
            'asset_type' => ['prohibited'],
            'created_by' => ['prohibited'],
            'updated_by' => ['prohibited'],
            'created_at' => ['prohibited'],
            'updated_at' => ['prohibited'],
        ];
    }
```

**Response yang terdeteksi:**
- [MaintenanceVehicleProfileController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleProfileController.php#L185): `ApiResponse::success( data: (new MaintenanceVehicleProfileResource($profile)) ->toArray($request), message: 'Profil kendaraan berhasil dibuat.', status: 201 )`; `ApiResponse::error( $exception->getMessage(), 409 )`.

**Source terkait:** [SaveMaintenanceVehicleProfile::create()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceVehicleProfile.php#L31), [SaveMaintenanceVehicleProfileRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenanceVehicleProfileRequest.php#L75), [SaveMaintenanceVehicleProfileRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenanceVehicleProfileRequest.php#L27), [SaveMaintenanceVehicleProfileRequest::prepareForValidation()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenanceVehicleProfileRequest.php#L42), [SaveMaintenanceVehicleProfile::assertEligibleAsset()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceVehicleProfile.php#L227), [SaveMaintenanceVehicleProfile::assertValidMeterMode()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceVehicleProfile.php#L257), [SaveMaintenanceVehicleProfile::writeAudit()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceVehicleProfile.php#L271), [SaveMaintenanceVehicleProfile::loaded()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceVehicleProfile.php#L300), [SaveMaintenanceVehicleProfile::rejectDuplicate()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceVehicleProfile.php#L310).

#### 121. `GET|HEAD /api/v1/maintenance/vehicle-profiles/{profile}`

- Route: `v1.maintenance.vehicle-profiles.show`. Handler: [MaintenanceVehicleProfileController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleProfileController.php#L166).
- Middleware tambahan: `Illuminate\Auth\Middleware\Authorize:maintenance.vehicles.view`

**Otorisasi yang terdeteksi:**
- [MaintenanceVehicleProfileController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleProfileController.php#L166): `Gate::authorize('view', $profile)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceVehicleProfileController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleProfileController.php#L166): `ApiResponse::success( data: (new MaintenanceVehicleProfileResource($profile)) ->toArray($request), message: 'Detail kendaraan berhasil diambil.' )`.

#### 122. `PATCH /api/v1/maintenance/vehicle-profiles/{profile}`

- Route: `v1.maintenance.vehicle-profiles.update`. Handler: [MaintenanceVehicleProfileController::update()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleProfileController.php#L209).
- Middleware tambahan: `Illuminate\Auth\Middleware\Authorize:maintenance.vehicles.manage`

**Otorisasi yang terdeteksi:**
- [SaveMaintenanceVehicleProfile::update()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceVehicleProfile.php#L103): `->authorize( 'update', $profile )`.
- [SaveMaintenanceVehicleProfileRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenanceVehicleProfileRequest.php#L27): `Gate::allows( 'create', MaintenanceVehicleProfile::class )`; `Gate::allows('update', $profile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[SaveMaintenanceVehicleProfileRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenanceVehicleProfileRequest.php#L75)

```php
{
        $creating = $this->isMethod('post');

        return [
            'asset_id' => $creating
                ? ['required', 'integer', Rule::exists(
                    'maintenance_assets',
                    'id'
                )]
                : ['prohibited'],

            'fleet_number' => [
                'sometimes',
                'nullable',
                'string',
                'max:60',
            ],

            'registration_number' => [
                'sometimes',
                'nullable',
                'string',
                'max:30',
            ],

            'brand' => [
                'sometimes',
                'nullable',
                'string',
                'max:100',
            ],

            'model' => [
                'sometimes',
                'nullable',
                'string',
                'max:120',
            ],

            'manufacture_year' => [
                'sometimes',
                'nullable',
                'integer',
                'between:1900,2100',
            ],

            'chassis_number' => [
                'sometimes',
                'nullable',
                'string',
                'max:120',
            ],

            'engine_number' => [
                'sometimes',
                'nullable',
                'string',
                'max:120',
            ],

            'meter_mode' => [
                $creating ? 'required' : 'sometimes',
                'string',
                Rule::in(
                    MaintenanceVehicleProfile::METER_MODES
                ),
            ],

            'notes' => [
                'sometimes',
                'nullable',
                'string',
                'max:5000',
            ],

            'reason' => [
                'required',
                'string',
                'min:10',
                'max:1000',
            ],

            'id' => ['prohibited'],
            'company_id' => ['prohibited'],
            'asset_code' => ['prohibited'],
            'asset_type' => ['prohibited'],
            'created_by' => ['prohibited'],
            'updated_by' => ['prohibited'],
            'created_at' => ['prohibited'],
            'updated_at' => ['prohibited'],
        ];
    }
```

**Response yang terdeteksi:**
- [MaintenanceVehicleProfileController::update()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleProfileController.php#L209): `ApiResponse::success( data: (new MaintenanceVehicleProfileResource($updated))->toArray($request), message: 'Profil kendaraan berhasil diperbarui.' )`; `ApiResponse::error( $exception->getMessage(), 409 )`.

**Source terkait:** [SaveMaintenanceVehicleProfile::update()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceVehicleProfile.php#L103), [SaveMaintenanceVehicleProfileRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenanceVehicleProfileRequest.php#L75), [SaveMaintenanceVehicleProfileRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenanceVehicleProfileRequest.php#L27), [SaveMaintenanceVehicleProfileRequest::prepareForValidation()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenanceVehicleProfileRequest.php#L42), [SaveMaintenanceVehicleProfile::assertEligibleAsset()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceVehicleProfile.php#L227), [SaveMaintenanceVehicleProfile::assertValidMeterMode()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceVehicleProfile.php#L257), [SaveMaintenanceVehicleProfile::loaded()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceVehicleProfile.php#L300), [SaveMaintenanceVehicleProfile::writeAudit()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceVehicleProfile.php#L271), [SaveMaintenanceVehicleProfile::rejectDuplicate()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceVehicleProfile.php#L310).

### MaintenanceMeterReadingController (5 route)

#### 123. `GET|HEAD /api/v1/maintenance/vehicle-profiles/{profile}/meter-readings`

- Route: `v1.maintenance.meter-readings.index`. Handler: [MaintenanceMeterReadingController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceMeterReadingController.php#L22).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceMeterReadingController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceMeterReadingController.php#L22): `Gate::authorize('viewMeters', $profile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceMeterReadingController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceMeterReadingController.php#L22)

```php
[
            'meter_type' => ['sometimes', Rule::in(MaintenanceMeterReading::METER_TYPES)],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceMeterReadingController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceMeterReadingController.php#L22): `ApiResponse::success( $page->getCollection()->map(static fn ($reading): array => (new MaintenanceMeterReadingResource($reading))->toArray($request))->values()->all(), 'Riwayat meter berhasil diambil.', meta: ['pagination' => [ 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), ]] )`.

#### 124. `POST /api/v1/maintenance/vehicle-profiles/{profile}/meter-readings`

- Route: `v1.maintenance.meter-readings.store`. Handler: [MaintenanceMeterReadingController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceMeterReadingController.php#L70).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [SaveMaintenanceMeterReadingRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenanceMeterReadingRequest.php#L21): `Gate::allows($this->correcting() ? 'correctMeter' : 'recordMeter', $profile)`.
- [SaveMaintenanceMeterReading::lockProfile()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceMeterReading.php#L108): `->authorize($ability, $profile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[SaveMaintenanceMeterReadingRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenanceMeterReadingRequest.php#L40)

```php
{
        $decimal = ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,14})(?:\.[0-9]{1,3})?$/D'];

        if ($this->correcting()) {
            return [
                'reading_value' => $decimal,
                'expected_reading_value' => $decimal,
                'reason' => ['required', 'string', 'min:10', 'max:1000'],
            ];
        }

        return [
            'meter_type' => ['required', 'string', Rule::in(MaintenanceMeterReading::METER_TYPES)],
            'reading_value' => $decimal,
            'measured_at' => ['required', 'string', 'date_format:Y-m-d\TH:i:sP'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }
```

**Response yang terdeteksi:**
- [MaintenanceMeterReadingController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceMeterReadingController.php#L70): `ApiResponse::success((new MaintenanceMeterReadingResource($reading))->toArray($request), 'Pembacaan meter tersimpan.', 201)`; `ApiResponse::error($exception->getMessage(), 409)`.

**Source terkait:** [SaveMaintenanceMeterReading::record()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceMeterReading.php#L25), [SaveMaintenanceMeterReadingRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenanceMeterReadingRequest.php#L40), [SaveMaintenanceMeterReadingRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenanceMeterReadingRequest.php#L21), [SaveMaintenanceMeterReadingRequest::prepareForValidation()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenanceMeterReadingRequest.php#L29), [SaveMaintenanceMeterReading::normalizeValue()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceMeterReading.php#L160), [SaveMaintenanceMeterReading::measurementTime()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceMeterReading.php#L173), [SaveMaintenanceMeterReading::lockProfile()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceMeterReading.php#L108), [SaveMaintenanceMeterReading::assertMode()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceMeterReading.php#L131), [SaveMaintenanceMeterReading::assertChronology()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceMeterReading.php#L143), [SaveMaintenanceMeterReading::audit()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceMeterReading.php#L195), [SaveMaintenanceMeterReadingRequest::correcting()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenanceMeterReadingRequest.php#L16).

#### 125. `GET|HEAD /api/v1/maintenance/vehicle-profiles/{profile}/meter-readings/latest`

- Route: `v1.maintenance.meter-readings.latest`. Handler: [MaintenanceMeterReadingController::latest()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceMeterReadingController.php#L47).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceMeterReadingController::latest()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceMeterReadingController.php#L47): `Gate::authorize('viewMeters', $profile)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceMeterReadingController::latest()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceMeterReadingController.php#L47): `ApiResponse::success($data, 'Pembacaan terakhir berhasil diambil.')`.

#### 126. `GET|HEAD /api/v1/maintenance/vehicle-profiles/{profile}/meter-readings/{reading}`

- Route: `v1.maintenance.meter-readings.show`. Handler: [MaintenanceMeterReadingController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceMeterReadingController.php#L59).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceMeterReadingController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceMeterReadingController.php#L59): `Gate::authorize('viewMeters', $profile)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceMeterReadingController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceMeterReadingController.php#L59): `ApiResponse::success( (new MaintenanceMeterReadingResource($reading->load('events')))->toArray($request), 'Detail dan audit meter berhasil diambil.' )`.

#### 127. `POST /api/v1/maintenance/vehicle-profiles/{profile}/meter-readings/{reading}/corrections`

- Route: `v1.maintenance.meter-readings.correct`. Handler: [MaintenanceMeterReadingController::correct()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceMeterReadingController.php#L81).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [SaveMaintenanceMeterReadingRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenanceMeterReadingRequest.php#L21): `Gate::allows($this->correcting() ? 'correctMeter' : 'recordMeter', $profile)`.
- [SaveMaintenanceMeterReading::lockProfile()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceMeterReading.php#L108): `->authorize($ability, $profile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[SaveMaintenanceMeterReadingRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenanceMeterReadingRequest.php#L40)

```php
{
        $decimal = ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,14})(?:\.[0-9]{1,3})?$/D'];

        if ($this->correcting()) {
            return [
                'reading_value' => $decimal,
                'expected_reading_value' => $decimal,
                'reason' => ['required', 'string', 'min:10', 'max:1000'],
            ];
        }

        return [
            'meter_type' => ['required', 'string', Rule::in(MaintenanceMeterReading::METER_TYPES)],
            'reading_value' => $decimal,
            'measured_at' => ['required', 'string', 'date_format:Y-m-d\TH:i:sP'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }
```

**Response yang terdeteksi:**
- [MaintenanceMeterReadingController::correct()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceMeterReadingController.php#L81): `ApiResponse::success((new MaintenanceMeterReadingResource($updated))->toArray($request), 'Koreksi meter tersimpan.')`; `ApiResponse::error($exception->getMessage(), 409)`.

**Source terkait:** [SaveMaintenanceMeterReading::correct()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceMeterReading.php#L67), [SaveMaintenanceMeterReadingRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenanceMeterReadingRequest.php#L40), [SaveMaintenanceMeterReadingRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenanceMeterReadingRequest.php#L21), [SaveMaintenanceMeterReadingRequest::prepareForValidation()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenanceMeterReadingRequest.php#L29), [SaveMaintenanceMeterReading::normalizeValue()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceMeterReading.php#L160), [SaveMaintenanceMeterReading::lockProfile()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceMeterReading.php#L108), [SaveMaintenanceMeterReading::assertMode()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceMeterReading.php#L131), [SaveMaintenanceMeterReading::assertChronology()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceMeterReading.php#L143), [SaveMaintenanceMeterReading::audit()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveMaintenanceMeterReading.php#L195), [SaveMaintenanceMeterReadingRequest::correcting()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveMaintenanceMeterReadingRequest.php#L16).

### MaintenanceVehicleOperationalHistoryController (4 route)

#### 128. `GET|HEAD /api/v1/maintenance/vehicle-profiles/{profile}/operational-enrollments`

- Route: `v1.maintenance.operational-enrollments.index`. Handler: [MaintenanceVehicleOperationalHistoryController::enrollments()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleOperationalHistoryController.php#L25).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceVehicleOperationalHistoryController::enrollments()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleOperationalHistoryController.php#L25): `Gate::authorize('viewOperational', $profile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceVehicleOperationalHistoryController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleOperationalHistoryController.php#L69)

```php
[
            'date' => ['sometimes', 'string', 'date_format:Y-m-d'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceVehicleOperationalHistoryController::enrollments()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleOperationalHistoryController.php#L25): `ApiResponse::success($page->getCollection()->map(fn ($row) => $this->enrollmentData($row))->values()->all(), meta: $this->meta($page, $date, $resolve->enrollment($profile, $date)))`.

**Source terkait:** [MaintenanceVehicleOperationalHistoryController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleOperationalHistoryController.php#L69), [MaintenanceVehicleOperationalHistoryController::enrollmentData()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleOperationalHistoryController.php#L85), [MaintenanceVehicleOperationalHistoryController::meta()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleOperationalHistoryController.php#L78), [ResolveVehicleOperationalHistory::enrollment()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveVehicleOperationalHistory.php#L13).

#### 129. `POST /api/v1/maintenance/vehicle-profiles/{profile}/operational-enrollments`

- Route: `v1.maintenance.operational-enrollments.store`. Handler: [MaintenanceVehicleOperationalHistoryController::enroll()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleOperationalHistoryController.php#L47).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [SaveVehicleOperationalHistory::enroll()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleOperationalHistory.php#L62): `->authorize('manageEnrollment', $profile)`.
- [SaveOperationalEnrollmentRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveOperationalEnrollmentRequest.php#L15): `Gate::allows('manageEnrollment', $profile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[SaveOperationalEnrollmentRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveOperationalEnrollmentRequest.php#L22)

```php
{
        return SaveVehicleOperationalHistory::enrollmentRules();
    }
```

**Response yang terdeteksi:**
- [MaintenanceVehicleOperationalHistoryController::enroll()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleOperationalHistoryController.php#L47): `ApiResponse::success($this->enrollmentData($row), 'Histori kewajiban dibuat.', 201)`; `ApiResponse::error($exception->getMessage(), 409)`.

**Source terkait:** [MaintenanceVehicleOperationalHistoryController::enrollmentData()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleOperationalHistoryController.php#L85), [SaveVehicleOperationalHistory::enroll()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleOperationalHistory.php#L62), [SaveOperationalEnrollmentRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveOperationalEnrollmentRequest.php#L22), [SaveOperationalEnrollmentRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveOperationalEnrollmentRequest.php#L15), [SaveVehicleOperationalHistory::lockProfile()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleOperationalHistory.php#L140), [SaveVehicleOperationalHistory::eligible()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleOperationalHistory.php#L135), [SaveVehicleOperationalHistory::appendEnrollment()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleOperationalHistory.php#L153), [SaveVehicleOperationalHistory::enrollmentRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleOperationalHistory.php#L23).

#### 130. `GET|HEAD /api/v1/maintenance/vehicle-profiles/{profile}/pic-assignments`

- Route: `v1.maintenance.pic-assignments.index`. Handler: [MaintenanceVehicleOperationalHistoryController::assignments()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleOperationalHistoryController.php#L36).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceVehicleOperationalHistoryController::assignments()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleOperationalHistoryController.php#L36): `Gate::authorize('viewOperational', $profile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceVehicleOperationalHistoryController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleOperationalHistoryController.php#L69)

```php
[
            'date' => ['sometimes', 'string', 'date_format:Y-m-d'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceVehicleOperationalHistoryController::assignments()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleOperationalHistoryController.php#L36): `ApiResponse::success($page->getCollection()->map(fn ($row) => $this->picData($row))->values()->all(), meta: $this->meta($page, $date, $resolve->pic($profile, $date)))`.

**Source terkait:** [MaintenanceVehicleOperationalHistoryController::filters()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleOperationalHistoryController.php#L69), [MaintenanceVehicleOperationalHistoryController::picData()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleOperationalHistoryController.php#L92), [MaintenanceVehicleOperationalHistoryController::meta()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleOperationalHistoryController.php#L78), [ResolveVehicleOperationalHistory::pic()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveVehicleOperationalHistory.php#L27).

#### 131. `POST /api/v1/maintenance/vehicle-profiles/{profile}/pic-assignments`

- Route: `v1.maintenance.pic-assignments.store`. Handler: [MaintenanceVehicleOperationalHistoryController::assign()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleOperationalHistoryController.php#L58).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [SaveVehicleOperationalHistory::assign()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleOperationalHistory.php#L94): `->authorize('managePic', $profile)`.
- [SaveVehiclePicAssignmentRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveVehiclePicAssignmentRequest.php#L15): `Gate::allows('managePic', $profile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[SaveVehiclePicAssignmentRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveVehiclePicAssignmentRequest.php#L22)

```php
{
        return SaveVehicleOperationalHistory::picRules();
    }
```

**Response yang terdeteksi:**
- [MaintenanceVehicleOperationalHistoryController::assign()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleOperationalHistoryController.php#L58): `ApiResponse::success($this->picData($row), 'Histori penugasan PIC dibuat.', 201)`; `ApiResponse::error($exception->getMessage(), 409)`.

**Source terkait:** [MaintenanceVehicleOperationalHistoryController::picData()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceVehicleOperationalHistoryController.php#L92), [SaveVehicleOperationalHistory::assign()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleOperationalHistory.php#L94), [SaveVehiclePicAssignmentRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveVehiclePicAssignmentRequest.php#L22), [SaveVehiclePicAssignmentRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/SaveVehiclePicAssignmentRequest.php#L15), [SaveVehicleOperationalHistory::lockProfile()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleOperationalHistory.php#L140), [SaveVehicleOperationalHistory::eligible()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleOperationalHistory.php#L135), [SaveVehicleOperationalHistory::picRules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/SaveVehicleOperationalHistory.php#L33).

### MaintenanceOperationalReminderController (2 route)

#### 132. `GET|HEAD /api/v1/maintenance/vehicle-profiles/{profile}/operational-reminders`

- Route: `v1.maintenance.operational-reminders.index`. Handler: [MaintenanceOperationalReminderController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalReminderController.php#L20).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceOperationalReminderController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalReminderController.php#L20): `Gate::authorize('viewReminders', $profile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceOperationalReminderController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalReminderController.php#L20)

```php
[
            'date' => ['sometimes', 'string', 'date_format:Y-m-d'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceOperationalReminderController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalReminderController.php#L20): `ApiResponse::success($page->getCollection()->map(fn ($row) => $this->data($row))->values()->all(), meta: ['timezone' => 'Asia/Jakarta', 'pagination' => [ 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), ]])`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceOperationalReminderController::data()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalReminderController.php#L53): `id, vehicle_profile_id, obligation_date, calendar_version_id, pic_assignment_id, recipient_user_id, actor_id, channel, note, reminded_at, created_at`.

**Source terkait:** [MaintenanceOperationalReminderController::data()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalReminderController.php#L53).

#### 133. `POST /api/v1/maintenance/vehicle-profiles/{profile}/operational-reminders`

- Route: `v1.maintenance.operational-reminders.store`. Handler: [MaintenanceOperationalReminderController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalReminderController.php#L41).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [RecordOperationalReminder::record()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RecordOperationalReminder.php#L36): `->authorize('recordReminder', $initial)`; `->authorize('recordReminder', $profile)`.
- [RecordOperationalReminderRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/RecordOperationalReminderRequest.php#L15): `Gate::allows('recordReminder', $profile)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[RecordOperationalReminderRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/RecordOperationalReminderRequest.php#L22)

```php
{
        return RecordOperationalReminder::rules();
    }
```

**Response yang terdeteksi:**
- [MaintenanceOperationalReminderController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalReminderController.php#L41): `ApiResponse::success($this->data($result['row']), 'Histori reminder manual tersedia.', $result['replayed'] ? 200 : 201, ['replayed' => $result['replayed']])`; `ApiResponse::error($exception->getMessage(), 409)`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceOperationalReminderController::data()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalReminderController.php#L53): `id, vehicle_profile_id, obligation_date, calendar_version_id, pic_assignment_id, recipient_user_id, actor_id, channel, note, reminded_at, created_at`.

**Source terkait:** [MaintenanceOperationalReminderController::data()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceOperationalReminderController.php#L53), [RecordOperationalReminder::record()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RecordOperationalReminder.php#L36), [RecordOperationalReminderRequest::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/RecordOperationalReminderRequest.php#L22), [RecordOperationalReminderRequest::authorize()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Requests/V1/Maintenance/RecordOperationalReminderRequest.php#L15), [RecordOperationalReminder::rules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/RecordOperationalReminder.php#L24).

### MaintenanceWorkOrderController (2 route)

#### 134. `GET|HEAD /api/v1/maintenance/work-orders`

- Route: `v1.maintenance.work-orders.index`. Handler: [MaintenanceWorkOrderController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderController.php#L21).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [VisibleMaintenanceWorkOrders::query()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/VisibleMaintenanceWorkOrders.php#L14): `->authorize('viewAny', MaintenanceWorkOrder::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceWorkOrderController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderController.php#L21)

```php
[
                'work_order_no' => ['sometimes', 'required', 'string', 'max:80'],
                'page' => ['sometimes', 'integer', 'between:1,100000'],
                'per_page' => ['sometimes', 'integer', 'between:1,100'],
            ]
```

**Response yang terdeteksi:**
- [MaintenanceWorkOrderController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderController.php#L21): `ApiResponse::success( data: $data, message: 'Daftar Work Order berhasil diambil.', meta: ['pagination' => [ 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), ]], )`.

**Source terkait:** [MaintenanceWorkOrderController::freshActor()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderController.php#L80), [VisibleMaintenanceWorkOrders::query()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/VisibleMaintenanceWorkOrders.php#L14).

#### 135. `GET|HEAD /api/v1/maintenance/work-orders/{maintenanceWorkOrder}`

- Route: `v1.maintenance.work-orders.show`. Handler: [MaintenanceWorkOrderController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderController.php#L61).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceWorkOrderController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderController.php#L61): `->authorize('view', $row)`.
- [VisibleMaintenanceWorkOrders::query()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/VisibleMaintenanceWorkOrders.php#L14): `->authorize('viewAny', MaintenanceWorkOrder::class)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceWorkOrderController::show()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderController.php#L61): `ApiResponse::success( data: (new MaintenanceWorkOrderResource($row, detail: true))->toArray($request), message: 'Detail Work Order berhasil diambil.', )`.

**Source terkait:** [MaintenanceWorkOrderController::freshActor()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderController.php#L80), [VisibleMaintenanceWorkOrders::query()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/VisibleMaintenanceWorkOrders.php#L14).

### MaintenanceWorkOrderAssignmentController (2 route)

#### 136. `POST /api/v1/maintenance/work-orders/{maintenanceWorkOrder}/assign`

- Route: `v1.maintenance.work-orders.assign`. Handler: [MaintenanceWorkOrderAssignmentController::assign()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderAssignmentController.php#L16).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [AssignMaintenanceWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AssignMaintenanceWorkOrder.php#L27): `->authorize('assign', MaintenanceWorkOrder::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[AssignMaintenanceWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AssignMaintenanceWorkOrder.php#L27)

```php
[
            'assignee_id' => ['required', 'integer', 'min:1'],
            'expected_sequence_no' => ['required', 'integer', 'between:0,4294967294'],
            'planned_at' => ['required', 'string', 'date_format:Y-m-d\\TH:i:sP'],
            'execution_mode' => ['required', 'string', 'in:internal,vendor'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceWorkOrderAssignmentController::record()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderAssignmentController.php#L26): `ApiResponse::error($exception->getMessage(), 409)`; `ApiResponse::success([ 'work_order_id' => (int) $event->work_order_id, 'sequence_no' => $event->sequence_no, 'event_type' => $event->event_type, 'from_status' => $event->from_status, 'to_status' => $event->to_status, 'assignee_id' => (int) $event->assignee_id, 'planned_at' => $event->planned_at->toISOString(), 'execution_mode' => $event->execution_mode, 'created_at' => $event->created_at->toISOString(), ], message: 'Penugasan Work Order tercatat.', meta: ['replayed' => $result['replayed']])`.

**Source terkait:** [MaintenanceWorkOrderAssignmentController::record()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderAssignmentController.php#L26), [AssignMaintenanceWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AssignMaintenanceWorkOrder.php#L27), [ResolveMaintenanceRequestState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L16).

#### 137. `POST /api/v1/maintenance/work-orders/{maintenanceWorkOrder}/reassign`

- Route: `v1.maintenance.work-orders.reassign`. Handler: [MaintenanceWorkOrderAssignmentController::reassign()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderAssignmentController.php#L21).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [AssignMaintenanceWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AssignMaintenanceWorkOrder.php#L27): `->authorize('assign', MaintenanceWorkOrder::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[AssignMaintenanceWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AssignMaintenanceWorkOrder.php#L27)

```php
[
            'assignee_id' => ['required', 'integer', 'min:1'],
            'expected_sequence_no' => ['required', 'integer', 'between:0,4294967294'],
            'planned_at' => ['required', 'string', 'date_format:Y-m-d\\TH:i:sP'],
            'execution_mode' => ['required', 'string', 'in:internal,vendor'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceWorkOrderAssignmentController::record()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderAssignmentController.php#L26): `ApiResponse::error($exception->getMessage(), 409)`; `ApiResponse::success([ 'work_order_id' => (int) $event->work_order_id, 'sequence_no' => $event->sequence_no, 'event_type' => $event->event_type, 'from_status' => $event->from_status, 'to_status' => $event->to_status, 'assignee_id' => (int) $event->assignee_id, 'planned_at' => $event->planned_at->toISOString(), 'execution_mode' => $event->execution_mode, 'created_at' => $event->created_at->toISOString(), ], message: 'Penugasan Work Order tercatat.', meta: ['replayed' => $result['replayed']])`.

**Source terkait:** [MaintenanceWorkOrderAssignmentController::record()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderAssignmentController.php#L26), [AssignMaintenanceWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AssignMaintenanceWorkOrder.php#L27), [ResolveMaintenanceRequestState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L16).

### MaintenanceWorkOrderCancellationController (1 route)

#### 138. `POST /api/v1/maintenance/work-orders/{maintenanceWorkOrder}/cancel`

- Route: `v1.maintenance.work-orders.cancel`. Handler: [MaintenanceWorkOrderCancellationController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderCancellationController.php#L16).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [CancelMaintenanceWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/CancelMaintenanceWorkOrder.php#L26): `->authorize('cancel', MaintenanceWorkOrder::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[CancelMaintenanceWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/CancelMaintenanceWorkOrder.php#L26)

```php
[
            'expected_sequence_no' => ['required', 'integer', 'between:0,4294967294'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceWorkOrderCancellationController::__invoke()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderCancellationController.php#L16): `ApiResponse::error($exception->getMessage(), 409)`; `ApiResponse::success([ 'work_order_id' => (int) $event->work_order_id, 'sequence_no' => $event->sequence_no, 'from_status' => $event->from_status, 'to_status' => $event->to_status, 'request_status' => 'approved', 'request_sequence_no' => $result['request_event']->sequence_no, 'created_at' => $event->created_at->toISOString(), ], message: 'Pembatalan Work Order tercatat.', meta: ['replayed' => $result['replayed']])`.

**Source terkait:** [CancelMaintenanceWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/CancelMaintenanceWorkOrder.php#L26).

### MaintenanceWorkOrderVerificationController (2 route)

#### 139. `POST /api/v1/maintenance/work-orders/{maintenanceWorkOrder}/close`

- Route: `v1.maintenance.work-orders.close`. Handler: [MaintenanceWorkOrderVerificationController::close()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderVerificationController.php#L21).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [VerifyMaintenanceWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/VerifyMaintenanceWorkOrder.php#L28): `->authorize($ability, MaintenanceWorkOrder::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[VerifyMaintenanceWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/VerifyMaintenanceWorkOrder.php#L28)

```php
[
            'expected_sequence_no' => ['required', 'integer', 'between:0,4294967294'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceWorkOrderVerificationController::record()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderVerificationController.php#L26): `ApiResponse::error($exception->getMessage(), 409)`; `ApiResponse::success([ 'work_order_id' => (int) $event->work_order_id, 'sequence_no' => $event->sequence_no, 'event_type' => $event->event_type, 'from_status' => $event->from_status, 'to_status' => $event->to_status, 'created_at' => $event->created_at->toISOString(), 'request_status' => $event->event_type === 'close' ? 'closed' : 'converted_to_work_order', ], message: 'Verifikasi Work Order tercatat.', meta: ['replayed' => $result['replayed']])`.

**Source terkait:** [MaintenanceWorkOrderVerificationController::record()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderVerificationController.php#L26), [VerifyMaintenanceWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/VerifyMaintenanceWorkOrder.php#L28).

#### 140. `POST /api/v1/maintenance/work-orders/{maintenanceWorkOrder}/return-for-rework`

- Route: `v1.maintenance.work-orders.return-for-rework`. Handler: [MaintenanceWorkOrderVerificationController::returnForRework()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderVerificationController.php#L16).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [VerifyMaintenanceWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/VerifyMaintenanceWorkOrder.php#L28): `->authorize($ability, MaintenanceWorkOrder::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[VerifyMaintenanceWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/VerifyMaintenanceWorkOrder.php#L28)

```php
[
            'expected_sequence_no' => ['required', 'integer', 'between:0,4294967294'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceWorkOrderVerificationController::record()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderVerificationController.php#L26): `ApiResponse::error($exception->getMessage(), 409)`; `ApiResponse::success([ 'work_order_id' => (int) $event->work_order_id, 'sequence_no' => $event->sequence_no, 'event_type' => $event->event_type, 'from_status' => $event->from_status, 'to_status' => $event->to_status, 'created_at' => $event->created_at->toISOString(), 'request_status' => $event->event_type === 'close' ? 'closed' : 'converted_to_work_order', ], message: 'Verifikasi Work Order tercatat.', meta: ['replayed' => $result['replayed']])`.

**Source terkait:** [MaintenanceWorkOrderVerificationController::record()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderVerificationController.php#L26), [VerifyMaintenanceWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/VerifyMaintenanceWorkOrder.php#L28).

### MaintenanceWorkOrderExecutionController (2 route)

#### 141. `POST /api/v1/maintenance/work-orders/{maintenanceWorkOrder}/complete`

- Route: `v1.maintenance.work-orders.complete`. Handler: [MaintenanceWorkOrderExecutionController::complete()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderExecutionController.php#L21).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ExecuteMaintenanceWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ExecuteMaintenanceWorkOrder.php#L27): `->authorize($operation, MaintenanceWorkOrder::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[ExecuteMaintenanceWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ExecuteMaintenanceWorkOrder.php#L27)

```php
[
            'expected_sequence_no' => ['required', 'integer', 'between:0,4294967294'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
            ...($operation === 'complete' ? [
                'actual_work' => ['required', 'string', 'max:5000'],
                'work_result' => ['required', 'string', 'max:5000'],
            ] : []),
        ]
```

**Response yang terdeteksi:**
- [MaintenanceWorkOrderExecutionController::record()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderExecutionController.php#L26): `ApiResponse::error($exception->getMessage(), 409)`; `ApiResponse::success([ 'work_order_id' => (int) $event->work_order_id, 'sequence_no' => $event->sequence_no, 'event_type' => $event->event_type, 'from_status' => $event->from_status, 'to_status' => $event->to_status, 'created_at' => $event->created_at->toISOString(), ], message: 'Pelaksanaan Work Order tercatat.', meta: ['replayed' => $result['replayed']])`.

**Source terkait:** [MaintenanceWorkOrderExecutionController::record()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderExecutionController.php#L26), [ExecuteMaintenanceWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ExecuteMaintenanceWorkOrder.php#L27), [ResolveMaintenanceRequestState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L16).

#### 142. `POST /api/v1/maintenance/work-orders/{maintenanceWorkOrder}/start`

- Route: `v1.maintenance.work-orders.start`. Handler: [MaintenanceWorkOrderExecutionController::start()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderExecutionController.php#L16).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [ExecuteMaintenanceWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ExecuteMaintenanceWorkOrder.php#L27): `->authorize($operation, MaintenanceWorkOrder::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[ExecuteMaintenanceWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ExecuteMaintenanceWorkOrder.php#L27)

```php
[
            'expected_sequence_no' => ['required', 'integer', 'between:0,4294967294'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
            ...($operation === 'complete' ? [
                'actual_work' => ['required', 'string', 'max:5000'],
                'work_result' => ['required', 'string', 'max:5000'],
            ] : []),
        ]
```

**Response yang terdeteksi:**
- [MaintenanceWorkOrderExecutionController::record()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderExecutionController.php#L26): `ApiResponse::error($exception->getMessage(), 409)`; `ApiResponse::success([ 'work_order_id' => (int) $event->work_order_id, 'sequence_no' => $event->sequence_no, 'event_type' => $event->event_type, 'from_status' => $event->from_status, 'to_status' => $event->to_status, 'created_at' => $event->created_at->toISOString(), ], message: 'Pelaksanaan Work Order tercatat.', meta: ['replayed' => $result['replayed']])`.

**Source terkait:** [MaintenanceWorkOrderExecutionController::record()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderExecutionController.php#L26), [ExecuteMaintenanceWorkOrder::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/ExecuteMaintenanceWorkOrder.php#L27), [ResolveMaintenanceRequestState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L16).

### MaintenanceWorkOrderEvidenceController (3 route)

#### 143. `POST /api/v1/maintenance/work-orders/{maintenanceWorkOrder}/evidence`

- Route: `v1.maintenance.work-orders.evidence.store`. Handler: [MaintenanceWorkOrderEvidenceController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderEvidenceController.php#L21).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceWorkOrderEvidenceController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderEvidenceController.php#L21): `Gate::authorize('uploadEvidence', MaintenanceWorkOrder::class)`.
- [AccessMaintenanceWorkOrderEvidence::upload()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceWorkOrderEvidence.php#L38): `->authorize('uploadEvidence', MaintenanceWorkOrder::class)`.
- [AccessMaintenanceWorkOrderEvidence::locked()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceWorkOrderEvidence.php#L156): `->authorize($ability, MaintenanceWorkOrder::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceWorkOrderEvidenceController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderEvidenceController.php#L21)

```php
[
            'file' => ['required', 'file', 'max:'.(MaintenanceDocumentFile::MAX_BYTES / 1024)],
            'expected_sequence_no' => ['required', 'integer', 'between:1,4294967295'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceWorkOrderEvidenceController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderEvidenceController.php#L21): `ApiResponse::success($action->metadata($result['row']), status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']])`.
- [MaintenanceWorkOrderEvidenceController::failure()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderEvidenceController.php#L76): `ApiResponse::error($exception->getMessage(), $exception->httpStatus, ['reason_code' => $exception->reasonCode])`.

**Source terkait:** [MaintenanceWorkOrderEvidenceController::failure()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderEvidenceController.php#L76), [AccessMaintenanceWorkOrderEvidence::upload()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceWorkOrderEvidence.php#L38), [AccessMaintenanceWorkOrderEvidence::metadata()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceWorkOrderEvidence.php#L146), [AccessMaintenanceWorkOrderEvidence::requireTopLevel()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceWorkOrderEvidence.php#L186), [AccessMaintenanceWorkOrderEvidence::locked()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceWorkOrderEvidence.php#L156), [AccessMaintenanceWorkOrderEvidence::conflict()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceWorkOrderEvidence.php#L193), [ResolveMaintenanceRequestState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L16), [ResolveMaintenanceWorkOrderState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceWorkOrderState.php#L17).

#### 144. `GET|HEAD /api/v1/maintenance/work-orders/{maintenanceWorkOrder}/evidence`

- Route: `v1.maintenance.work-orders.evidence.index`. Handler: [MaintenanceWorkOrderEvidenceController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderEvidenceController.php#L42).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceWorkOrderEvidenceController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderEvidenceController.php#L42): `Gate::authorize('viewEvidence', MaintenanceWorkOrder::class)`.
- [AccessMaintenanceWorkOrderEvidence::locked()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceWorkOrderEvidence.php#L156): `->authorize($ability, MaintenanceWorkOrder::class)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceWorkOrderEvidenceController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderEvidenceController.php#L42): `ApiResponse::error('Histori bukti pekerjaan tidak konsisten.', 409)`; `ApiResponse::success($data)`.
- [MaintenanceWorkOrderEvidenceController::failure()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderEvidenceController.php#L76): `ApiResponse::error($exception->getMessage(), $exception->httpStatus, ['reason_code' => $exception->reasonCode])`.

**Source terkait:** [MaintenanceWorkOrderEvidenceController::assertEmpty()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderEvidenceController.php#L69), [MaintenanceWorkOrderEvidenceController::failure()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderEvidenceController.php#L76), [AccessMaintenanceWorkOrderEvidence::listing()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceWorkOrderEvidence.php#L112), [AccessMaintenanceWorkOrderEvidence::locked()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceWorkOrderEvidence.php#L156), [AccessMaintenanceWorkOrderEvidence::metadata()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceWorkOrderEvidence.php#L146), [ResolveMaintenanceRequestState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L16), [ResolveMaintenanceWorkOrderState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceWorkOrderState.php#L17).

#### 145. `GET|HEAD /api/v1/maintenance/work-orders/{maintenanceWorkOrder}/evidence/{evidence}/download`

- Route: `v1.maintenance.work-orders.evidence.download`. Handler: [MaintenanceWorkOrderEvidenceController::download()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderEvidenceController.php#L57).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceWorkOrderEvidenceController::download()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderEvidenceController.php#L57): `Gate::authorize('viewEvidence', MaintenanceWorkOrder::class)`.
- [AccessMaintenanceWorkOrderEvidence::locked()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceWorkOrderEvidence.php#L156): `->authorize($ability, MaintenanceWorkOrder::class)`.

**Input:** Tidak ditemukan array validator literal dari jalur statis ini. Gunakan handler dan dependency di bawah untuk memastikan filter/body.

**Response yang terdeteksi:**
- [MaintenanceWorkOrderEvidenceController::failure()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderEvidenceController.php#L76): `ApiResponse::error($exception->getMessage(), $exception->httpStatus, ['reason_code' => $exception->reasonCode])`.
- [AccessMaintenanceWorkOrderEvidence::download()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceWorkOrderEvidence.php#L122): `new Response($result['bytes'], 200, [ 'Content-Type' => $file->mime_type, 'Content-Length' => (string) $file->size_bytes, 'Content-Disposition' => 'attachment; filename="'.$name.'"', 'Cache-Control' => 'private, no-store, max-age=0', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "sandbox; default-src 'none'", ])`.

**Source terkait:** [MaintenanceWorkOrderEvidenceController::assertEmpty()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderEvidenceController.php#L69), [MaintenanceWorkOrderEvidenceController::failure()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderEvidenceController.php#L76), [AccessMaintenanceWorkOrderEvidence::download()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceWorkOrderEvidence.php#L122), [AccessMaintenanceWorkOrderEvidence::locked()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AccessMaintenanceWorkOrderEvidence.php#L156), [ResolveMaintenanceRequestState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L16), [ResolveMaintenanceWorkOrderState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceWorkOrderState.php#L17).

### MaintenanceWorkOrderPartController (5 route)

#### 146. `POST /api/v1/maintenance/work-orders/{maintenanceWorkOrder}/parts`

- Route: `v1.maintenance.work-orders.parts.store`. Handler: [MaintenanceWorkOrderPartController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L31).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceWorkOrderPartController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L31): `Gate::authorize('planPart', MaintenanceWorkOrder::class)`.
- [AuthorizeMaintenanceWorkOrderPart::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AuthorizeMaintenanceWorkOrderPart.php#L27): `->authorize('planPart', MaintenanceWorkOrder::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceWorkOrderPartController::input()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L147)

```php
[
            ...($planning ? ['item_id' => ['required', 'integer', 'min:1']] : []),
            ...($returning ? ['original_issue_id' => ['required', 'integer', 'min:1']] : []),
            'quantity' => ['required', 'string', 'max:19'],
            'expected_sequence_no' => ['required', 'integer', 'between:'.($planning ? '0' : '1').',4294967295'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceWorkOrderPartController::store()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L31): `ApiResponse::success($this->part($result['part']), status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']])`.
- [MaintenanceWorkOrderPartController::conflict()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L196): `ApiResponse::error($e->getMessage(), 409)`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceWorkOrderPartController::part()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L176): `id, work_order_id, item_id, qty_requested, unit, created_at, authorized_by, reason`.

**Source terkait:** [MaintenanceWorkOrderPartController::input()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L147), [MaintenanceWorkOrderPartController::part()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L176), [MaintenanceWorkOrderPartController::conflict()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L196), [AuthorizeMaintenanceWorkOrderPart::execute()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Actions/AuthorizeMaintenanceWorkOrderPart.php#L27), [ResolveMaintenanceRequestState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L16), [ResolveMaintenanceWorkOrderState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceWorkOrderState.php#L17), [ResolveMaintenanceRequestState::invalid()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L152), [ResolveMaintenanceWorkOrderState::invalid()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceWorkOrderState.php#L164), [ResolveMaintenanceWorkOrderState::emptyState()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceWorkOrderState.php#L149).

#### 147. `GET|HEAD /api/v1/maintenance/work-orders/{maintenanceWorkOrder}/parts`

- Route: `v1.maintenance.work-orders.parts.index`. Handler: [MaintenanceWorkOrderPartController::index()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L74).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceWorkOrderPartController::read()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L84): `->authorize('viewParts', MaintenanceWorkOrder::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceWorkOrderPartController::read()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L84)

```php
[
                    'page' => ['sometimes', 'integer', 'between:1,100000'],
                    'per_page' => ['sometimes', 'integer', 'between:1,100'],
                ]
```

**Response yang terdeteksi:**
- [MaintenanceWorkOrderPartController::read()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L84): `ApiResponse::success($data, meta: ['pagination' => ['current_page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $perPage))]])`.
- [MaintenanceWorkOrderPartController::conflict()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L196): `ApiResponse::error($e->getMessage(), 409)`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceWorkOrderPartController::part()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L176): `id, work_order_id, item_id, qty_requested, unit, created_at, authorized_by, reason`.
- [MaintenanceWorkOrderPartController::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L184): `id, part_id, transaction_type, quantity, original_issue_id, created_at, created_by, reason, stock_movement_id, company_id, quantity_change, balance_before, balance_after`.

**Source terkait:** [MaintenanceWorkOrderPartController::read()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L84), [MaintenanceWorkOrderPartController::part()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L176), [MaintenanceWorkOrderPartController::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L184), [MaintenanceWorkOrderPartController::conflict()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L196), [ResolveMaintenancePartHistory::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenancePartHistory.php#L18), [ResolveMaintenanceWorkOrderState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceWorkOrderState.php#L17), [ResolveMaintenanceRequestState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L16), [ResolveMaintenancePartHistory::movement()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenancePartHistory.php#L75), [ResolveMaintenanceWorkOrderState::invalid()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceWorkOrderState.php#L164), [ResolveMaintenanceWorkOrderState::emptyState()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceWorkOrderState.php#L149), [ResolveMaintenanceRequestState::invalid()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L152).

#### 148. `POST /api/v1/maintenance/work-orders/{maintenanceWorkOrder}/parts/{part}/issue`

- Route: `v1.maintenance.work-orders.parts.issue`. Handler: [MaintenanceWorkOrderPartController::issue()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L45).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceWorkOrderPartController::issue()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L45): `Gate::authorize('issuePart', MaintenanceWorkOrder::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceWorkOrderPartController::input()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L147)

```php
[
            ...($planning ? ['item_id' => ['required', 'integer', 'min:1']] : []),
            ...($returning ? ['original_issue_id' => ['required', 'integer', 'min:1']] : []),
            'quantity' => ['required', 'string', 'max:19'],
            'expected_sequence_no' => ['required', 'integer', 'between:'.($planning ? '0' : '1').',4294967295'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceWorkOrderPartController::issue()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L45): `ApiResponse::success($this->receipt($result['issue'], $result['movement']), status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']])`.
- [MaintenanceWorkOrderPartController::conflict()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L196): `ApiResponse::error($e->getMessage(), 409)`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceWorkOrderPartController::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L184): `id, part_id, transaction_type, quantity, original_issue_id, created_at, created_by, reason, stock_movement_id, company_id, quantity_change, balance_before, balance_after`.

**Source terkait:** [MaintenanceWorkOrderPartController::input()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L147), [MaintenanceWorkOrderPartController::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L184), [MaintenanceWorkOrderPartController::conflict()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L196).

#### 149. `POST /api/v1/maintenance/work-orders/{maintenanceWorkOrder}/parts/{part}/return`

- Route: `v1.maintenance.work-orders.parts.return`. Handler: [MaintenanceWorkOrderPartController::returnPart()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L59).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceWorkOrderPartController::returnPart()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L59): `Gate::authorize('returnPart', MaintenanceWorkOrder::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceWorkOrderPartController::input()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L147)

```php
[
            ...($planning ? ['item_id' => ['required', 'integer', 'min:1']] : []),
            ...($returning ? ['original_issue_id' => ['required', 'integer', 'min:1']] : []),
            'quantity' => ['required', 'string', 'max:19'],
            'expected_sequence_no' => ['required', 'integer', 'between:'.($planning ? '0' : '1').',4294967295'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]
```

**Response yang terdeteksi:**
- [MaintenanceWorkOrderPartController::returnPart()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L59): `ApiResponse::success($this->receipt($result['issue'], $result['movement']), status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']])`.
- [MaintenanceWorkOrderPartController::conflict()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L196): `ApiResponse::error($e->getMessage(), 409)`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceWorkOrderPartController::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L184): `id, part_id, transaction_type, quantity, original_issue_id, created_at, created_by, reason, stock_movement_id, company_id, quantity_change, balance_before, balance_after`.

**Source terkait:** [MaintenanceWorkOrderPartController::input()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L147), [MaintenanceWorkOrderPartController::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L184), [MaintenanceWorkOrderPartController::conflict()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L196).

#### 150. `GET|HEAD /api/v1/maintenance/work-orders/{maintenanceWorkOrder}/parts/{part}/transactions`

- Route: `v1.maintenance.work-orders.parts.transactions`. Handler: [MaintenanceWorkOrderPartController::transactions()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L79).
- Middleware tambahan: tidak ada pada route; otorisasi di handler/action tetap wajib.

**Otorisasi yang terdeteksi:**
- [MaintenanceWorkOrderPartController::read()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L84): `->authorize('viewParts', MaintenanceWorkOrder::class)`.

**Cuplikan validasi** (kondisional tetap dievaluasi backend):

[MaintenanceWorkOrderPartController::read()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L84)

```php
[
                    'page' => ['sometimes', 'integer', 'between:1,100000'],
                    'per_page' => ['sometimes', 'integer', 'between:1,100'],
                ]
```

**Response yang terdeteksi:**
- [MaintenanceWorkOrderPartController::read()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L84): `ApiResponse::success($data, meta: ['pagination' => ['current_page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $perPage))]])`.
- [MaintenanceWorkOrderPartController::conflict()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L196): `ApiResponse::error($e->getMessage(), 409)`.

**Field proyeksi yang terdeteksi** (termasuk nested/conditional, bukan schema flat):
- [MaintenanceWorkOrderPartController::part()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L176): `id, work_order_id, item_id, qty_requested, unit, created_at, authorized_by, reason`.
- [MaintenanceWorkOrderPartController::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L184): `id, part_id, transaction_type, quantity, original_issue_id, created_at, created_by, reason, stock_movement_id, company_id, quantity_change, balance_before, balance_after`.

**Source terkait:** [MaintenanceWorkOrderPartController::read()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L84), [MaintenanceWorkOrderPartController::part()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L176), [MaintenanceWorkOrderPartController::receipt()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L184), [MaintenanceWorkOrderPartController::conflict()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Http/Controllers/Api/V1/MaintenanceWorkOrderPartController.php#L196), [ResolveMaintenancePartHistory::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenancePartHistory.php#L18), [ResolveMaintenanceWorkOrderState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceWorkOrderState.php#L17), [ResolveMaintenanceRequestState::resolve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L16), [ResolveMaintenancePartHistory::movement()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenancePartHistory.php#L75), [ResolveMaintenanceWorkOrderState::invalid()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceWorkOrderState.php#L164), [ResolveMaintenanceWorkOrderState::emptyState()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceWorkOrderState.php#L149), [ResolveMaintenanceRequestState::invalid()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Queries/ResolveMaintenanceRequestState.php#L152).

## Sumber otorisasi utama

### MaintenanceVehicleLoanPolicy

- [MaintenanceVehicleLoanPolicy::create()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleLoanPolicy.php#L20): `->can('maintenance.vehicle-loans.create')`.
- [MaintenanceVehicleLoanPolicy::viewOwn()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleLoanPolicy.php#L24): `->can('maintenance.vehicle-loans.view-own')`.
- [MaintenanceVehicleLoanPolicy::cancelOwn()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleLoanPolicy.php#L29): `->can('maintenance.vehicle-loans.cancel-own')`.
- [MaintenanceVehicleLoanPolicy::officer()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleLoanPolicy.php#L37): `->can('maintenance.vehicle-loans.view')`; `->can('maintenance.vehicle-loans.'.$permission)`.
### MaintenanceWorkOrderPolicy

- [MaintenanceWorkOrderPolicy::viewAny()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceWorkOrderPolicy.php#L16): `->can('maintenance.assets.view')`; `->can('maintenance.assets.view-all-companies')`; `->can('maintenance.work-orders.view')`; `->can('maintenance.work-orders.view-all-companies')`.
- [MaintenanceWorkOrderPolicy::assign()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceWorkOrderPolicy.php#L25): `->can('maintenance.work-orders.assign')`; `->can('maintenance.work-orders.assign-all-companies')`.
- [MaintenanceWorkOrderPolicy::receiveAssignment()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceWorkOrderPolicy.php#L32): `->can('maintenance.work-orders.be-assigned')`.
- [MaintenanceWorkOrderPolicy::start()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceWorkOrderPolicy.php#L42): `->can('maintenance.work-orders.execute-all-companies')`; `->can('maintenance.work-orders.start')`.
- [MaintenanceWorkOrderPolicy::complete()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceWorkOrderPolicy.php#L49): `->can('maintenance.work-orders.execute-all-companies')`; `->can('maintenance.work-orders.complete')`.
- [MaintenanceWorkOrderPolicy::returnForRework()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceWorkOrderPolicy.php#L56): `->can('maintenance.work-orders.verify-all-companies')`; `->can('maintenance.work-orders.return-for-rework')`.
- [MaintenanceWorkOrderPolicy::close()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceWorkOrderPolicy.php#L63): `->can('maintenance.work-orders.verify-all-companies')`; `->can('maintenance.work-orders.close')`.
- [MaintenanceWorkOrderPolicy::cancel()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceWorkOrderPolicy.php#L70): `->can('maintenance.work-orders.cancel')`; `->can('maintenance.work-orders.cancel-all-companies')`.
- [MaintenanceWorkOrderPolicy::viewAssigned()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceWorkOrderPolicy.php#L80): `->can('maintenance.work-orders.execute-all-companies')`; `->can('maintenance.work-orders.view-assigned')`.
- [MaintenanceWorkOrderPolicy::uploadEvidence()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceWorkOrderPolicy.php#L87): `->can('maintenance.work-orders.evidence.upload')`.
- [MaintenanceWorkOrderPolicy::viewEvidence()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceWorkOrderPolicy.php#L93): `->can('maintenance.work-orders.evidence.view')`.
- [MaintenanceWorkOrderPolicy::issuePart()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceWorkOrderPolicy.php#L101): `->can('maintenance.work-orders.parts.issue')`; `->can('maintenance.work-orders.parts.issue-all-companies')`.
- [MaintenanceWorkOrderPolicy::returnPart()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceWorkOrderPolicy.php#L108): `->can('maintenance.work-orders.parts.return')`; `->can('maintenance.work-orders.parts.return-all-companies')`.
- [MaintenanceWorkOrderPolicy::planPart()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceWorkOrderPolicy.php#L115): `->can('maintenance.work-orders.parts.plan')`; `->can('maintenance.work-orders.parts.plan-all-companies')`.
- [MaintenanceWorkOrderPolicy::viewParts()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceWorkOrderPolicy.php#L122): `->can('maintenance.work-orders.parts.view')`.
- [MaintenanceWorkOrderPolicy::viewHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceWorkOrderPolicy.php#L128): `->can('maintenance.work-orders.view-history')`.
### MaintenanceAssetPolicy

- [MaintenanceAssetPolicy::viewAny()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceAssetPolicy.php#L12): `->can('maintenance.assets.view')`; `->can( 'maintenance.assets.view-all-companies' )`.
- [MaintenanceAssetPolicy::update()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceAssetPolicy.php#L27): `->can('maintenance.assets.manage')`; `->can( 'maintenance.assets.manage-all-companies' )`.
### MaintenanceRequestPolicy

- [MaintenanceRequestPolicy::create()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceRequestPolicy.php#L25): `->can( 'maintenance.requests.create' )`.
- [MaintenanceRequestPolicy::createLinked()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceRequestPolicy.php#L33): `->can( 'maintenance.requests.create-all-companies' )`; `->can( 'maintenance.assets.view' )`; `->can( 'maintenance.assets.view-all-companies' )`.
- [MaintenanceRequestPolicy::viewAny()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceRequestPolicy.php#L47): `->can( 'maintenance.requests.view' )`.
- [MaintenanceRequestPolicy::viewAllCompanies()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceRequestPolicy.php#L55): `->can( 'maintenance.requests.view-all-companies' )`.
- [MaintenanceRequestPolicy::review()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceRequestPolicy.php#L64): `->can('maintenance.requests.review')`; `->can('maintenance.assets.view')`; `->can('maintenance.assets.view-all-companies')`.
- [MaintenanceRequestPolicy::decisionScope()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceRequestPolicy.php#L72): `->can('maintenance.assets.view')`; `->can('maintenance.assets.view-all-companies')`.
- [MaintenanceRequestPolicy::approve()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceRequestPolicy.php#L79): `->can('maintenance.requests.approve')`.
- [MaintenanceRequestPolicy::reject()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceRequestPolicy.php#L85): `->can('maintenance.requests.reject')`.
- [MaintenanceRequestPolicy::resolveWithoutWorkOrder()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceRequestPolicy.php#L91): `->can('maintenance.requests.resolve-without-wo')`.
- [MaintenanceRequestPolicy::cancelOwn()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceRequestPolicy.php#L97): `->can('maintenance.requests.cancel-own')`.
- [MaintenanceRequestPolicy::cancel()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceRequestPolicy.php#L103): `->can('maintenance.requests.cancel')`.
- [MaintenanceRequestPolicy::convertToWorkOrder()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceRequestPolicy.php#L109): `->can('maintenance.work-orders.create')`; `->can('maintenance.work-orders.create-all-companies')`.
- [MaintenanceRequestPolicy::viewHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceRequestPolicy.php#L116): `->can('maintenance.requests.view-history')`.
### MaintenanceVehicleProfilePolicy

- [MaintenanceVehicleProfilePolicy::viewAny()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L12): `->can('maintenance.vehicles.view')`; `->can( 'maintenance.vehicles.view-all-companies' )`.
- [MaintenanceVehicleProfilePolicy::create()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L27): `->can('maintenance.vehicles.manage')`; `->can( 'maintenance.vehicles.manage-all-companies' )`.
- [MaintenanceVehicleProfilePolicy::viewMeterCoverage()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L42): `->can('maintenance.meters.view')`.
- [MaintenanceVehicleProfilePolicy::viewCompliance()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L48): `->can('maintenance.operational.view')`.
- [MaintenanceVehicleProfilePolicy::viewReminders()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L54): `->can('maintenance.reminders.view')`.
- [MaintenanceVehicleProfilePolicy::recordReminder()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L60): `->can('maintenance.reminders.record')`.
- [MaintenanceVehicleProfilePolicy::recordMeter()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L71): `->can('maintenance.meters.record')`.
- [MaintenanceVehicleProfilePolicy::correctMeter()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L77): `->can('maintenance.meters.correct')`.
- [MaintenanceVehicleProfilePolicy::viewOperational()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L83): `->can('maintenance.operational.view')`.
- [MaintenanceVehicleProfilePolicy::manageEnrollment()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L89): `->can('maintenance.operational.manage-enrollment')`.
- [MaintenanceVehicleProfilePolicy::managePic()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L95): `->can('maintenance.operational.manage-pic')`.
- [MaintenanceVehicleProfilePolicy::viewServiceHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L101): `->can('maintenance.services.view')`.
- [MaintenanceVehicleProfilePolicy::submitServiceEvidence()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L106): `->can('maintenance.services.submit')`.
- [MaintenanceVehicleProfilePolicy::decideServiceEvidence()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L112): `->can('maintenance.services.decide')`.
- [MaintenanceVehicleProfilePolicy::viewServiceSchedules()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L118): `->can('maintenance.plans.view')`.
- [MaintenanceVehicleProfilePolicy::manageMaintenancePlans()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L128): `->can('maintenance.plans.manage')`.
- [MaintenanceVehicleProfilePolicy::viewDocumentMonitoring()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L134): `->can('maintenance.documents.view')`.
- [MaintenanceVehicleProfilePolicy::proposeDocumentRule()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L147): `->can('maintenance.documents.rules.propose')`.
- [MaintenanceVehicleProfilePolicy::decideDocumentRule()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L153): `->can('maintenance.documents.rules.decide')`.
- [MaintenanceVehicleProfilePolicy::submitDocumentEvidence()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L159): `->can('maintenance.documents.evidence.submit')`.
- [MaintenanceVehicleProfilePolicy::decideDocumentEvidence()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L165): `->can('maintenance.documents.evidence.decide')`.
- [MaintenanceVehicleProfilePolicy::submitDocumentCheck()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L171): `->can('maintenance.documents.checks.submit')`.
- [MaintenanceVehicleProfilePolicy::decideDocumentCheck()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L177): `->can('maintenance.documents.checks.decide')`.
- [MaintenanceVehicleProfilePolicy::uploadDocumentFile()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L183): `->can('maintenance.documents.files.upload')`.
- [MaintenanceVehicleProfilePolicy::downloadDocumentFile()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L189): `->can('maintenance.documents.files.download')`.
- [MaintenanceVehicleProfilePolicy::viewPreventiveReminderConfig()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L195): `->can('maintenance.preventive-reminders.config.view')`.
- [MaintenanceVehicleProfilePolicy::managePreventiveReminderConfig()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L201): `->can('maintenance.preventive-reminders.config.manage')`.
- [MaintenanceVehicleProfilePolicy::receivePreventiveReminders()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L207): `->can('maintenance.preventive-reminders.receive')`.
- [MaintenanceVehicleProfilePolicy::viewPreventiveReminderHistory()](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/app/Domain/Maintenance/Policies/MaintenanceVehicleProfilePolicy.php#L216): `->can('maintenance.preventive-reminders.history.view')`.

## Batas verifikasi

- Handler berhasil ditemukan: 150/150. Array validasi atau rules ditemukan di 122 endpoint; endpoint lain memerlukan inspeksi handler/query dinamis. Otorisasi eksplisit atau middleware tambahan terdeteksi pada 144 endpoint. Response/proyeksi literal terdeteksi pada 150 endpoint. Angka ini mengukur hasil ekstraksi statis, bukan cakupan pengujian keamanan atau kesesuaian schema.
- Source tidak diubah. Dokumentasi tidak menjalankan API maupun pengujian, sehingga status response aktual harus diverifikasi dari Feature Tests/HTTP environment sebelum kontrak ditetapkan sebagai schema final.
- Baca `maintenance-routes.json` untuk endpoint inventaris yang otoritatif; file ini hanya companion reference.

