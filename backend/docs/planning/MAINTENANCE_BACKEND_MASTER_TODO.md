# MASTER TODO — Backend ERP Maintenance & General Affairs

> **Dokumen patokan utama (living document)** untuk modul Maintenance & GA, Laravel 13 + MySQL.  
> **Versi:** 1.5 | **Dibuat:** 23 November 2026 | **Diperbarui:** 15 Desember 2026 | **Status:** AKTIF — R3 integrasi Inventory & ATK  
> **Lokasi yang disarankan di repo:** `backend/docs/planning/MAINTENANCE_BACKEND_MASTER_TODO.md`  
> **Sumber kebutuhan:** `RPD_Maintenance_GA_v1.0.md` (draft 23 Nov 2026) dan foto tabel jobdesk GA (23 Nov 2026).  
> **Baseline awal yang dilaporkan pengguna:** 338 tests, 2.669 assertions. **Baseline terbaru terverifikasi GitHub Actions:** 346 tests, 2.722 assertions pada commit `9583abd` (24 November 2026). **Regression lokal terakhir (laporan pengguna):** 1609 tests, 17.192 assertions pada fee282ee (16 Desember 2026).  
> **Status approval kebutuhan:** belum disahkan oleh GA. Seluruh nama tabel, API, permission, status Maintenance di bawah = **usulan teknis**, bukan aturan dari manual Purchasing & Inventory.

## 0. Cara menggunakan checklist ini

- `[ ]` = TODO; `[x]` = DONE; untuk pekerjaan berlangsung/tertahan, tambahkan `**IN PROGRESS**` / `**BLOCKED: alasan**` setelah item, tetapi jangan menghapus ID.
- Kerjakan **satu task kecil atau satu paket dependensi** per iterasi. Simpan hash commit/PR atau hasil tes dalam catatan pengerjaan.
- Tugas dianggap **DONE** hanya bila artefaknya tersedia, acceptance criteria terpenuhi, dan tes yang relevan lulus. Jangan checklist hanya karena kode sudah ditulis.
- ID tugas (`MGA-R1-005`, dst.) **tidak berubah** meskipun deskripsi direvisi. Jangan daur ulang ID; gunakan ID baru untuk pekerjaan tambahan.
- Setiap revisi mencatat entri di **Change Log**, memperbarui **Decision Log**, mengidentifikasi ID terdampak, dan menambah/memperbarui test.
- Prioritas: `P0` = prasyarat/kritis; `P1` = inti MVP rekomendasi RPD; `P2` = lanjutan. Prioritas ini merupakan perencanaan teknis, **bukan** berasal langsung dari gambar.
- Untuk task yang bergantung pada SOP atau keputusan bisnis, status harus **BLOCKED** sampai keputusan disetujui. Jangan menyamakan usulan dengan keputusan final.

### Aturan yang dilindungi dari backend existing

1. Tetap menggunakan Laravel 13, MySQL, `app/Domain`, Sanctum, Spatie Permission dengan guard `web` saat ini, dan API JSON v1.
2. **Jangan mengganti role existing** `super_admin`, `hr`, `staff_hr`, `general_manager` atau flow approval PO tanpa keputusan eksplisit. PIC `GA` pada gambar bukan otomatis role Spatie.
3. PO approval, Order otomatis, GRN Pending tanpa mutasi, GRN confirmed `diterima - rusak`, distribusi mengurangi stok **hanya ketika Sent**, finance/payment, dan dokumen tetap mengikuti aturan existing.
4. Satu-satunya pemilik saldo Item ialah domain Inventory melalui **StockService**; jangan `Item::decrement()` dari Maintenance. Kuantitas `DECIMAL(18,3)` dan StockDecimal existing dipertahankan.
5. Migration existing jangan diedit. Setiap migration baru harus aman untuk data berjalan; sediakan pemeriksaan rollback/backup. Semua endpoint baru wajib auth + permission + ownership/Company scope bila disetujui, termasuk HTTP 401/403.
6. Pembacaan / impor Smart Salary, KM RIS dan “Whatsup” belum boleh diasumsikan mempunyai API. Tidak membuat auto-sync tanpa kontrak yang disetujui.

## 1. Peta fase dan gate

| Fase | Sasaran | Gate untuk selesai |
|---|---|---|
| **R0** | Finalisasi kebutuhan, SOP, ownership, aturan domain & scope MVP | Keputusan relevan tercatat dan disetujui GA / product owner |
| **R1** | ERP Core GA + master aset, kendaraan, log KM | ERD + migration + API + RBAC + tests lulus; batas data per PT jelas |
| **R2** | Jadwal servis, KIR/STNK/asuransi, Maintenance Request, Work Order | Aturan due dan status tervalidasi; audit, privasi dokumen, 403 diuji |
| **R3** | Spare part via Inventory, ATK, pengadaan via Purchasing | Tidak ada stok ganda; lock + idempotensi + rollback + regresi lulus |
| **R4** | Peminjaman, mutasi/disposal aset, fasilitas/gedung, sewa, dashboard GA | SOP & otorisasi disetujui; audit dan anti-overlap booking lulus |
| **R5** | Impor data, integrasi yang layak, laporan, UAT, deployment | Data terverifikasi, seluruh regression tests lulus, sign-off operasional |

**Urutan fleksibel:** task antarfase boleh diparalelkan jika dependensi terpenuhi; keputusan yang belum ada tetap menjadi blocker. Memajukan/menunda scope dicatat lewat CR, bukan menghapus task.

## 2. Keputusan bisnis — BLOCKER TERLACAK (RPD D-01 s.d. D-13)

Semua `PENDING` sampai ada jawaban dari pemilik proses GA. Kelompok di bawah bukan hasil keputusan otomatis.

| ID | Hal yang harus diputuskan | Menghambat | Status |
|---|---|---|---|
| D-01 | Jenis aset: kendaraan, alat berat, kantor, bangunan, ATK masuk satu domain GA atau tidak | R1 master | PENDING |
| D-02 | Definisi `Max 10.000 KM`: interval dari servis terakhir atau parameter lain | R2 service due | PENDING |
| D-03 | Servis alat berat: setiap 2 bulan, jam operasi, atau gabungan | R1 meter / R2 plan | PENDING |
| D-04 | Frekuensi cek KIR 6 bulan, STNK 1 tahun, asuransi 1 tahun vs tanggal kedaluwarsa nyata | R2 dokumen & scheduler | PENDING |
| D-05 | Alur peminjaman kendaraan dan siapa menyetujui/serah-terima | R4 pinjam kendaraan | USER CONFIRMED 2026-12-15 (formal GA pending) |
| D-06 | SOP mutasi, penjualan, dan disposal aset serta otorisasi | R4 asset movements | PENDING |
| D-07 | Identitas sistem tertulis “Whatsup”, akses API Smart Salary & KM RIS | R5 integration | PENDING |
| D-08 | Stock opname ATK: kolom Daily, deskripsi menyebut tiap 1 bulan | R3 scheduler/opname | USER CONFIRMED 2026-12-15 (formal GA pending) |
| D-09 | Pengajuan pengadaan ATK: kolom Daily, deskripsi menyebut 1 bulan sekali | R3 pengadaan | USER CONFIRMED 2026-12-15 (formal GA pending) |
| D-10 | Peran GA Operator/Supervisor/teknisi/pemohon serta matriks approval dan PIC | R1 RBAC / R2 workflow | PENDING |
| D-11 | Batas data per PT, relasi `Company` existing, dan mutasi lintas PT | R1 master aset | PENDING |
| D-12 | Titik stok berkurang saat spare part dipakai & aturan retur | R3 Inventory | USER CONFIRMED 2026-12-15 (formal GA pending) |
| D-13 | Request Smart Salary: wajib menjadi WO atau boleh ditutup tanpa WO | R2 request & import | PENDING |

**Keputusan pengguna 2026-12-15:** D-08/D-09/D-12 disetujui sesuai agenda R3-001 (no scheduler/auto adjustment/PO; issue fisik dan retur terpisah). D-04 tetap terpisah. Persetujuan formal GA dan final scope PT belum selesai.

## 3. R0 — Validasi bisnis dan baseline

- [x] **MGA-R0-001** `[P0]` Kumpulkan sumber kebutuhan: foto jobdesk GA dan RPD Maintenance GA v1.0 (draft). **Bukti:** dokumen dan foto tersedia.
- [x] **MGA-R0-002** `[P0]` Catat baseline tes Purchasing & Inventory. **Bukti:** laporan pengguna `338 passed (2669 assertions)`.
- [x] **MGA-R0-003** `[P0]` Audit source code terakhir sebelum implementasi: User/RBAC, Company, Item, StockService, StockMovement, routes, migration & tests. **Bukti:** `MAINTENANCE_R0_003_BASELINE_AUDIT.md`, commit acuan `9583abd`, GitHub Actions run `45316651290` sukses: 346 tests / 2.722 assertions. Audit statis + baseline existing; belum ada implementasi Maintenance.
- [ ] **MGA-R0-004** `[P0]` Review cakupan 23 kebutuhan sumber (`VEH-01..11`, `AST-01..06`, `FAC-01..03`, `ATK-01..03`) dengan GA. **IN PROGRESS — persiapan 23/23 baris siap, belum divalidasi GA.** **Artefak:** `MAINTENANCE_R0_004_GA_VALIDATION_MATRIX.md`. **DoD:** GA meninjau semua baris, bukti dan hasilnya dicatat.
- [ ] **MGA-R0-005** `[P0]` Finalisasi D-01, D-10, D-11: kelompok aset, PIC/approval, data per PT. **BLOCKED — seluruhnya PENDING, belum sign-off GA.** **Artefak:** `MAINTENANCE_R0_005_DECISION_REGISTER.md`. **DoD:** keputusan bertanggal, nama penyetuju dan bukti disimpan.
- [ ] **MGA-R0-006** `[P0]` Finalisasi D-02, D-03, D-04 dan D-13 sebelum jadwal servis/request. **DoD:** rumus due dan flow request ditulis dengan contoh kasus.
- [x] **MGA-R0-007** `[P0]` Finalisasi D-08, D-09, D-12 sebelum implementasi stok/ATK. **Status:** user confirmed D-08/D-09/D-12 2026-12-15; formal GA sign-off pending. **DoD:** titik pengeluaran, retur, jadwal ATK disepakati untuk development.
- [ ] **MGA-R0-008** `[P1]` Kumpulkan SOP D-05, D-06 dan informasi sistem D-07; tandai blocked bila belum ada. **DoD:** kebutuhan R4/R5 bisa diprioritaskan tanpa mengarang SOP.
- [ ] **MGA-R0-009** `[P0]` Definisikan scope MVP final serta acceptance criteria per FR; buat matriks akses per aksi. **IN PROGRESS — proposal scope dan matriks API/permission disiapkan, belum final/sign-off.** **Artefak:** `MAINTENANCE_R0_009_MVP_RBAC_PROPOSAL.md`. **DoD:** keputusan D-01/D-10/D-11 + GA/technical lead sign-off dan tes disetujui.
- [ ] **MGA-R0-010** `[P0]` Buat ERD per irisan kecil (R1 dulu), bukan seluruh modul sekaligus. **IN PROGRESS (DRAFT v0.8) — ERD sementara dan skenario registrasi bertahap tersedia; finalisasi tetap BLOCKED D-01/D-11 dan sign-off GA.** **Artefak:** `MAINTENANCE_R0_010_ERD_R1_REVISI_DRAFT_v0.8.md`; `MAINTENANCE_R0_R1_REKAP_DISKUSI_KEPUTUSAN_SEMENTARA_2026-11-24.md`. **DoD:** FK, indeks, unique constraints, soft-delete, dan retensi dokumen jelas.

## 4. R1 — Master GA, aset dan kendaraan

- [ ] **MGA-R1-001** `[P0]` Tentukan batas domain `app/Domain/Maintenance` dan pola Actions/Models/Services mengikuti existing. **IN PROGRESS (proposal dokumentasi, bukan implementasi)**. **Artefak:** `MAINTENANCE_R1_001_DOMAIN_STRUCTURE_PROPOSAL_v0.1.md`. **Deps:** R0-003, R0-009. **DoD:** struktur kecil, tidak memindahkan domain lama.
- [ ] **MGA-R1-002** `[P0]` Tentukan permission usulan per action dan metode pemberian akses menggunakan `ModulePermissionRegistrar`; **jangan otomatis memberikan role GA**. **IN PROGRESS (draft matriks); BLOCKED untuk persetujuan D-10**. **Artefak:** `MAINTENANCE_R1_002_RBAC_MATRIX_DRAFT_v0.1.md`; klasifikasi Item hanya `super_admin`/`hr` DAN permission khusus. **Deps:** D-10. **DoD:** matrix API→permission→owner.
- [ ] **MGA-R1-003** `[P0]` ERD dan migration `maintenance_assets` terhubung ke `companies` sesuai D-11. **Deps:** D-01, D-11. **DoD:** constraint, uniqueness kode aset, dan rules integritas tercakup.
- [ ] **MGA-R1-004** `[P1]` Asset Model + Form Requests + API Resource + Actions + CRUD master aset (FR-01). **Deps:** R1-003. **DoD:** validasi, filter, pagination, aktif/nonaktif, akses 401/403/422.
- [ ] **MGA-R1-005** `[P1]` Asset numbering/registrasi setelah pembelian Purchasing (AST-01, AST-02). **IN PROGRESS (kontrak API draft saja), implementasi BLOCKED oleh R1-004 dan keputusan GA.** **Artefak:** `MAINTENANCE_R1_ASSET_REGISTRATION_API_CONTRACT_DRAFT_v0.4.md`; GRN confirmed, registrasi manual bertahap dan idempotensi. **Deps:** R1-004. **DoD:** tidak menduplikasi aset; referensi PO/GRN bersifat opsional jika disahkan.
- [ ] **MGA-R1-006** `[P1]` ERD dan migration profil kendaraan/alat berat (FR-02; VEH-01/05/06). **Deps:** D-03. **DoD:** mendukung pembacaan KM atau jam operasi bila relevan; bukan asumsi semua KM.
- [ ] **MGA-R1-007** `[P1]` API master kendaraan/alber: metadata, identitas, status, relasi aset. **Deps:** R1-006. **DoD:** validasi dan ownership diuji.
- [ ] **MGA-R1-008** `[P1]` ERD/migration histori odometer/hourmeter, input manual harian (FR-03; VEH-01). **Deps:** R1-006. **DoD:** nilai tidak menurun tanpa koreksi beralasan dan audit.
- [ ] **MGA-R1-009** `[P1]` API log KM/meter, riwayat, last-reading, pencegahan duplikasi, koreksi beralasan. **Deps:** R1-008. **DoD:** test chronological, duplicate, forbidden.
- [ ] **MGA-R1-010** `[P1]` Deteksi log operational control terlambat (VEH-02), manual reminder dulu. **Status:** regression lokal A1–F3 lulus (792/7349 pada 89e0230); sign-off GA dan data operasional nyata masih pending. **Deps:** R1-009. **DoD:** definisi overdue disetujui; belum mengirim pengingat otomatis tanpa jadwal.
- [ ] **MGA-R1-011** `[P0]` Feature test R1: role/record ownership, data per PT, validasi kendaraan, audit KM, dan rollback. **Status:** regression lokal 792/7349 (125.16s), scope global sementara; final per-PT/ownership, capacity review dan sign-off belum ditutup. **DoD:** seluruh tes baru + regresi existing lulus.

## 5. R2 — Preventive maintenance, dokumen, requests, Work Order

- [ ] **MGA-R2-001** `[P0]` Finalisasi state machine Request & Work Order beserta role, creator, approver, teknisi. **Deps:** D-10, D-13. **Status:** BLOCKED — enam preferensi rancangan A–F dikonfirmasi pengguna 10 Desember 2026 (`MAINTENANCE_R2_001_STATE_MACHINE_DRAFT_v0.1.md`); D-10/D-13 formal dan scope D-11 belum final. **DoD:** state diagram disahkan; status masih proposal sampai tahap ini.
- [ ] **MGA-R2-002** `[P1]` ERD/migration maintenance plan untuk kendaraan dan alat berat (FR-04; VEH-03..06). **Deps:** D-02, D-03. **Status:** tujuh preferensi D-02/D-03 dikonfirmasi pengguna; A schema master/version lulus 799/7424; B schema service evidence/cycle lulus 807/7508; formal gates remain open. **DoD:** interval KM/jam/hari dapat dibedakan.
- [ ] **MGA-R2-003** `[P1]` Service penghitung jatuh tempo, toleransi, dan histori servis. **Deps:** R2-002. **Status:** A pure due evaluator lulus 854/7714; B1 submission lulus 864/7806; B2 independent decision/atomic reset lulus 876/7927. **DoD:** tes batas KM yang disahkan, kalender, repeat dan reset pascaservis.
- [ ] **MGA-R2-004** `[P1]` API jadwal servis + daftar due/overdue + rekaman servis selesai. **Deps:** R2-003. **Status:** A management API lulus 886/8042; B1 schedule resolver/list lulus 898/8177; B2 evidence/decision/history API lulus 910/8347; C independent races/rollback/query budget lulus 919/8550 (195.34s) after test harness hotfix; technical pass, formal gates remain open. **DoD:** data terurut, filter, status & audit.
- [ ] **MGA-R2-005** `[P1]` ERD/migration dokumen kendaraan KIR/STNK/asuransi (FR-05; VEH-07..09). **Deps:** D-04. **Status:** A–G user design preferences confirmed; A schema lulus 931/8694; B1 inspection schema + pure evaluator lulus 978/8871; B2 effective snapshot resolver lulus 995/8975; formal GA sign-off pending. See MAINTENANCE_R2_005_DOCUMENT_DECISION_AGENDA.md. **DoD:** tanggal cek berbeda dengan expiry aktual.
- [ ] **MGA-R2-006** `[P0]` API upload/download dokumen private, validasi MIME/ukuran, izin dan audit. **Deps:** R2-005. **Status:** A1 private disk/schema/inspection + SQLite hotfix lulus 1011/9149; A2 file Actions lulus 1026/9379; B1 rules lulus 1041/9498; B2 evidence lulus 1056/9712; B3 checks lulus 1072/9900; B4A workflow JSON API lulus 1084/10151; B4B file HTTP and monitoring lulus 1096/10418; B5A concurrency lulus 1104/10579; B5B full technical regression lulus 1107/10737 (263.07s), benchmark budget assertions passed; individual measured query/time lines not supplied. Formal GA/production gates remain open. **DoD:** unauthorized/forbidden download ditolak; path tidak terekspos.
- [x] **MGA-R2-007** `[P1]` Notifikasi due dokumen dan jadwal servis dengan riwayat dan penanganan duplikasi. **Deps:** R2-003, R2-005. **Status:** A pure signal projection and semantic dedupe identity lulus 1132/10802 (224.22s, 245a213); A–F approved by user 11 Dec 2026; B schema lulus 1144/10947 (225.94s); C1 lulus 1156/11073 (172.85s); C2 lulus 1169/11202 (209.20s); C3 lulus 1181/11397 (212.34s); D1A lulus 1197/11587 (178.39s); D1B lulus 1209/11747 (231.34s); D2A lulus 1222/11856 (238.80s); D2B lulus 1235/11982 (212.70s); D3A lulus 1246/12106 (215.38s); D3B lulus 1257/12255 (220.32s); E1 hotfix lulus 1265/12450 (205.79s, 64731b2); E2 lulus 1267/12720 (371.98s, 4335a4c); backend development DONE, deployment gates remain open; automation disabled by default. **DoD:** cadence dan ambang reminder disetujui; queue after commit.
- [ ] **MGA-R2-008** `[P1]` ERD/migration request perbaikan aset/kendaraan; dukung sumber Smart Salary + external reference unik bila tersedia (FR-06; VEH-10, AST-03). **Deps:** D-13 (formal pending). **Status:** R2-008A provisional development-only immutable intake schema implemented; A hotfix lulus 1280/12837 (403.16s, 141e6dd); B1 lulus 1290/12922 (315.98s, 9bf1406); B2A hotfix lulus 1302/13029 (243.26s, 1569883); B2B Smart Salary manual/import/API DEFERRED from current MVP per user 15 Dec 2026; local on-behalf decision still pending; external identity, trusted namespace, scope and replay retained as backlog (see MAINTENANCE_R2_008B2B_DECISION_AGENDA.md). No production approval. **DoD:** impor ulang tidak membuat tiket ganda.
- [ ] **MGA-R2-009** `[P1]` API request create/list/detail/transition sesuai status disahkan. **Deps:** R2-001, R2-008. **Status:** provisional local intake/read API passed per user 1328/13239 (237.77s); review API implemented on de96d28, focused fixture failed 1 passed/5 failed; fixture hotfix full regression passed per user 1334/13287 (290.97s) on 6a46caf. Provisional independent approve/reject Actions and APIs implemented; Full regression passed per user: 1345 tests / 13380 assertions (279.45s) on 0ee9f42. Provisional approved -> closed_without_wo Action/API implemented; Full regression passed per user: 1356 tests / 13481 assertions (227.21s) on a6e59dc. Provisional pre-conversion cancellation Action/API and additive ledger migration implemented; focused API 10 passed/1 failed (106 assertions, 26.90s) on be3da8c; database-hydrated snapshot fixture hotfix verified by user-reported full regression. Full regression passed per user: 1368 tests / 13583 assertions (272.50s) on 8f9dc25. Formal decision gates, external/delegated intake, final tenant authorization, first WO conversion passed per user 1406/14225, linked cancellation/closure and concurrency remain open. **DoD:** maker/owner constraints dan forbidden role diuji.
- [ ] **MGA-R2-010** `[P1]` ERD/migration Work Order, penugasan, tanggal, biaya bila diperlukan, dokumen bukti dan activity log (FR-07; AST-06, VEH-03, FAC-02). **Deps:** R2-001. **Status:** R2-010A provisional header and event schema foundation implemented; generated unique non-cancelled request key, restrictive FKs, append-only event model, 10 MySQL + 2 SQLite schema tests passed in reported full regression; legacy intake test failed (1379 passed/1 failed, 13700 assertions, 242.48s on 06510d4); Full regression passed per user: 1380 tests / 13710 assertions (251.82s) on 4ef1a90. R2-010B provisional current-history resolver implemented; Full regression passed per user: 1393 tests / 14086 assertions (286.81s) on cd0f619. R2-010C provisional first approved-request conversion implemented with linked ledger migration; Full regression passed per user: 1406 tests / 14225 assertions (225.74s) on 73783ff. Replacement and linked workflow Actions technically passed under R2-011E; evidence/cost details, final scope and formal approval remain open. **DoD:** relasi dengan request/aset jelas.
- [ ] **MGA-R2-011** `[P1]` API Work Order create/assign/start/complete/close (hanya state disahkan). **Deps:** R2-010. **Status:** R2-011A provisional global WO list/detail API implemented; Full regression passed per user: 1417 tests / 14363 assertions (412.36s) on c0b95e5. R2-011B provisional linked assignment/reassignment implemented; Full regression passed per user: 1429 tests / 14509 assertions (382.28s) on 7e24bd7. R2-011C provisional linked start/complete with audited actual work and result implemented; Full regression passed per user: 1442 tests / 14712 assertions (263.59s) on ba685dd. R2-011D provisional verification/rework/atomic linked closure implemented; Full regression passed per user: 1453 tests / 14840 assertions (353.86s) on a695d82. R2-011E provisional cancellation/replacement implemented; Full regression passed per user: 1465 tests / 14995 assertions (426.59s) on 3d1533b. R2-011F provisional assigned-only read API implemented; Full regression passed per user: 1487 tests / 15274 assertions (312.76s) on d136568. Minimum optional evidence technically passed under R2-012B; standalone create, final per-PT scope remain open; targeted R2-013 concurrency passed. **DoD:** transisi invalid 409, role salah 403, idempotensi penyelesaian.
- [ ] **MGA-R2-012** `[P1]` Event/audit append-only untuk request, perubahan jadwal, WO, pekerjaan dan dokumen (FR-17). **Deps:** R2-008..11. **Status:** R2-012A provisional request/WO activity history API implemented; Full regression passed per user: 1476 tests / 15148 assertions (313.69s) on 2691326. R2-012B minimum private WO evidence implemented; Full regression passed per user: 1497 tests / 15410 assertions (308.16s) on d7216ee. Standalone authorization still unconfirmed, formal evidence requirements remain open; targeted R2-013 audit passed. **DoD:** siapa/kapan/sebelum/sesudah terlacak.
- [x] **MGA-R2-013** `[P0]` Feature test R2: due boundary, expired doc, forbidden file, external dedupe, invalid status, approval, rollback dan regression. **Status:** existing local coverage reviewed; external dedupe deferred with Smart Salary. Targeted WO multiprocess and small-page query budget tests added; Full regression passed per user: 1503 tests / 15533 assertions (304.35s) on 87948e0. Technical DoD passed in current scoped MVP; external dedupe excluded by deferral. Formal business/release gates remain open. **DoD:** test pass within agreed technical scope.

## 6. R3 — Integrasi stok, spare part dan ATK

- [x] **MGA-R3-001** `[P0]` Putuskan apakah Work Order membutuhkan spare part, jenis transaksi issue, retur, dan aktor penerbit. **Deps:** D-12. **Status:** user confirmed proposed rules 2026-12-15; final permission/PT scope and formal GA sign-off pending. **DoD:** aturan mutasi disepakati untuk development.
- [x] **MGA-R3-002** `[P0]` ERD/migration `maintenance_work_order_parts`, `maintenance_part_issues`, dan FK unik pada `stock_movements` **melalui migration baru**, bukan edit migration lama. **Deps:** R3-001. **Status:** additive schema/models implemented, Full regression passed per user: 1510 tests / 15623 assertions (309.99s) on ad107af.; no stock mutation. **DoD:** relasi dan constraint tidak merusak mutasi existing.
- [x] **MGA-R3-003** `[P0]` Tambah operasi khusus **di Inventory StockService** untuk maintenance issue dengan lock konsisten, audit, idempotency key dan saldo nonnegatif. **Deps:** R3-002. **Status:** internal authorized issue service implemented; Full regression passed per user: 1521 tests / 15744 assertions (461.54s) on c052a23. No endpoint/returns yet. **DoD:** replay tidak menggandakan stock movement.
- [x] **MGA-R3-004** `[P1]` Service & API pengeluaran spare part dari WO, parsial dan batas kuantitas (FR-07). **Deps:** R3-003. **Status:** planning, issue and scoped read API implemented; Full regression passed per user: 1530 tests / 15869 assertions (446.51s) on 563a6e8 (fixture hotfix). **DoD:** tidak boleh issue pada status yang tidak mengizinkan.
- [x] **MGA-R3-005** `[P1]` Rancang retur/reversal fisik spare part jika disetujui; jangan memakai stock adjustment tanpa alasan dan sumber bisnis. **Deps:** D-12. **Status:** physical return service/API, original issue cap and net history implemented; Full regression passed per user: 1539 tests / 16002 assertions (340.85s) on 4830cdb. **DoD:** mutasi dan audit dua arah sesuai SOP.
- [x] **MGA-R3-006** `[P1]` Mapping ATK ke SKU/kategori **Item Inventory existing** (FR-13; ATK-01). **Status:** explicit current category mapping, existing CRUD/filter and shared consumable scope implemented; Full regression passed per user: 1545 tests / 16082 assertions (466.88s) on 3ee20fb. **DoD:** tidak ada saldo ATK baru; GRN/Distribution sesuai aturan lama.
- [x] **MGA-R3-007** `[P1]` API ringkasan ATK masuk/keluar dari stock_movements existing; hak akses GA mengikuti keputusan D-10. **Deps:** R3-006. **Status:** read-only per-PT/date/SKU summary and movements, explicit provisional scope, Full regression passed per user: 1552 tests / 16186 assertions (349.06s) on bd292ff. **DoD:** data tidak dimodifikasi oleh endpoint laporan.
- [x] **MGA-R3-008** `[P1]` Stock opname ATK memakai Stock Adjustment existing dan `StockService::adjustTo`, dengan reason, expected balance dan idempotensi (FR-14; ATK-02). **Deps:** D-08. **Status:** physical monthly/ad hoc count with immutable observation, discrepancy via existing adjustment only; Full regression passed per user: 1561 tests / 16298 assertions (407.10s) on 837d04c. **DoD:** saldo berubah hanya melalui jalur existing; jadwal mengikuti keputusan.
- [x] **MGA-R3-009** `[P1]` Low-stock ATK dan usulan pengadaan yang memanfaatkan PO Purchasing existing (FR-15; ATK-03). **Deps:** D-09. **Status:** low-stock report and immutable monthly/urgent procurement proposals with manual PO handoff; Full regression passed per user: 1568 tests / 16400 assertions (350.37s) on 7eee103. **DoD:** tidak membuat approval PO atau Order paralel; tidak men-trigger PO otomatis tanpa keputusan.
- [x] **MGA-R3-010** `[P0]` Feature test simultan & rollback: issue dua request bersamaan, replay, kekurangan saldo, over-issue, ATK opname, PO/GRN/Distribution regression. **Status:** Full regression passed per user: 1576 tests / 16580 assertions (349.60s) on 740bc8a, 15 December 2026. R3 technical closeout; formal GA/PT and UAT remain open. **DoD:** hasil DB konsisten dan semua tes pass.

## 7. R4 — Operasional GA lanjutan

- [x] **MGA-R4-001** `[P0]` Setujui SOP dan matriks izin peminjaman kendaraan (D-05). **Status:** User approved A–F on 2026-12-15; note: sesuaikan sesuai rekomendasi kamu. Development decision only; formal GA/D-10/D-11 still pending. See `MAINTENANCE_R4_001_VEHICLE_LOAN_DECISION_AGENDA.md`. **DoD:** siapa request/approve/hand-over/return, overlap policy jelas.
- [x] **MGA-R4-002** `[P2]` ERD/migration & API vehicle loan, tanggal mulai/akhir, penerima, km out/in, audit (FR-08; VEH-11). **Deps:** R4-001. **Status:** R4-002A schema/models passed: Full regression passed per user: 1585 tests / 16682 assertions (349.76s) on 191e19d. R4-002B current-history resolver implemented; Full regression passed per user: 1597 tests / 17099 assertions (687.44s) on e0fb35e. R4-002C scoped entitlement foundation and policy implemented; Full regression passed per user: 1603 tests / 17149 assertions (582.71s) on de1610b. R4-002D request/read API implemented; Full regression passed per user: 1609 tests / 17192 assertions (552.02s) on fee282ee. R4-002E decision API and overlap locking implemented; Full regression passed per user: 1615 tests / 17246 assertions (478.58s) on 7504703. Full regression passed per user: 1618 tests / 17280 assertions (464.74s) on 30b13d7. R4-002G Full regression passed per user: 1621 tests / 17331 assertions (374.16s) on fe8378a. Full regression passed per user: 1624 tests / 17369 assertions (361.51s) on 26ea00f. Full regression passed per user: 1626 tests / 17406 assertions (454.34s) on 5242943. Technical Vehicle Loan checkpoint closed; formal GA/PT release gates and scope administration interface remain open. **DoD:** dua booking bentrok ditolak dengan lock/constraint yang sesuai.
- [x] **MGA-R4-003** `[P0]` Setujui SOP mutasi dan disposal/penjualan aset (D-06). **Focused audit A–C complete; revised D-06 A–H approved by user 2026-12-16.** **DoD:** approval, catatan PT, kondisi & transaksi ditetapkan.
- [ ] **MGA-R4-004** `[P2]` ERD/migration & API asset movement: dari/ke PT atau lokasi, bukti dan histori (AST-04). **Deps:** D-11, R4-003. **DoD:** audit lengkap; bukan stock movement SKU.
- [ ] **MGA-R4-005** `[P2]` ERD/migration & API disposal/penjualan aset dengan approval (AST-05). **Deps:** R4-003. **DoD:** tidak menyelundupkan jurnal accounting yang belum disepakati.
- [ ] **MGA-R4-006** `[P2]` ERD/migration & API inspeksi kebersihan, jadwal mingguan, checklist office boy (FR-10; FAC-01). **DoD:** hasil dan petugas terlacak.
- [ ] **MGA-R4-007** `[P2]` ERD/migration & API inspeksi kondisi gedung triwulanan, temuan dan tindak lanjut WO (FR-11; FAC-02). **DoD:** temuan terhubung WO bila perlu.
- [ ] **MGA-R4-008** `[P2]` ERD/migration & API daftar sewa gedung, jatuh tempo dan lampiran private (FR-12; FAC-03). **DoD:** tidak mengklaim payment Finance terintegrasi tanpa keputusan.
- [ ] **MGA-R4-009** `[P2]` Service dashboard GA ringkasan log KM terlambat, due servis/dokumen, WO, ATK, inspeksi, sewa (FR-16). **DoD:** query read-only + filter & scope.
- [ ] **MGA-R4-010** `[P0]` Feature test R4: loan overlap, approval asset movement, private file, jadwal inspeksi, sewa due, dashboard 403 dan regression. **DoD:** tests pass.

## 8. R5 — Migrasi, integrasi, laporan & rollout

- [ ] **MGA-R5-001** `[P0]` Petakan kolom Google Sheet ke asset/vehicle/KM/request; buat aturan cleansing dan dedupe. **DoD:** mapping, mandatory/optional & data ownership disetujui.
- [ ] **MGA-R5-002** `[P1]` Command/importer CSV/Excel secara staging/dry-run, validasi dan error report; jangan mengimpor langsung ke production tanpa preview. **Deps:** R5-001. **DoD:** retry aman & jejak sumber tersimpan.
- [ ] **MGA-R5-003** `[P2]` Integrasi Smart Salary untuk request jika D-07 disepakati dan akses resmi tersedia; kalau tidak, dokumentasi input manual/import. **Status:** DEFERRED from current MVP per user 15 Dec 2026; retain backlog. **DoD:** idempotent & no credential leakage.
- [ ] **MGA-R5-004** `[P2]` Integrasi KM RIS jika D-07/API resmi tersedia; kalau tidak, log KM manual tetap berlaku. **DoD:** sumber/validitas data tercatat.
- [ ] **MGA-R5-005** `[P2]` Evaluasi “Whatsup” hanya setelah identitas layanan dan tujuan valid; jangan buat dependency blocker untuk MVP. **Deps:** D-07.
- [ ] **MGA-R5-006** `[P1]` API ekspor laporan GA + audit/filter per PT & periode (FR-17). **DoD:** anti data-leak, pagination/export limit dan tests.
- [ ] **MGA-R5-007** `[P0]` Regression lengkap (mulai baseline 338 test) + concurrency, rollback, policies dan validasi migration up/down di DB terisolasi. **DoD:** seluruh test lulus; perubahan jumlah test dilacak.
- [ ] **MGA-R5-008** `[P0]` UAT dengan GA untuk 23 kebutuhan; bedakan pass/deferred/gap dan bukti. **DoD:** sign-off dan daftar defect.
- [ ] **MGA-R5-009** `[P0]` Backup, restore drill, deployment plan, feature rollout, monitoring reminder/queue, logging serta prosedur rollback. **DoD:** rencana operasional diterima.
- [ ] **MGA-R5-010** `[P1]` Dokumentasi backend untuk repo: README domain, ERD final, endpoint & permission matrix, runbook maintenance, Known Issues. **DoD:** bisa dioperasikan orang lain.

## 9. Matriks keterlacakan RPD — gambar → fitur → task

| Sumber foto / RPD | FR | Task utama |
|---|---|---|
| VEH-01, VEH-02 (KM/operational control) | FR-02, FR-03 | R1-006..010 |
| VEH-03..06 (jadwal servis kendaraan/alber) | FR-04, FR-07 | R2-002..004, R2-010..011 |
| VEH-07..09 (KIR/STNK/asuransi) | FR-05 | R2-005..007 |
| VEH-10 (request kendaraan Smart Salary) | FR-06 | R2-008..009, R5-003 |
| VEH-11 (peminjaman kendaraan) | FR-08 | R4-001..002 |
| AST-01..02 (database/nomor aset) | FR-01 | R1-003..005 |
| AST-03 (log request perbaikan aset) | FR-06 | R2-008..009 |
| AST-04..05 (mutasi/penjualan aset) | FR-09 | R4-003..005 |
| AST-06 (pemeliharaan aset) | FR-07 | R2-010..012 |
| FAC-01 (kebersihan) | FR-10 | R4-006 |
| FAC-02 (maintenance gedung) | FR-11 | R4-007 |
| FAC-03 (jatuh tempo sewa) | FR-12 | R4-008 |
| ATK-01 (barang masuk/keluar) | FR-13 | R3-006..007 |
| ATK-02 (stock opname) | FR-14 | R3-008 |
| ATK-03 (pengadaan stok menipis) | FR-15 | R3-009 |
| Lintas sumber (dashboard/audit) | FR-16, FR-17 | R2-012, R4-009, R5-006 |

> `VEH`, `AST`, `FAC`, `ATK`, `FR` adalah kode pelacakan dari RPD, bukan nama tabel. Tabel RPD versi 1.0 memiliki total 23 kebutuhan sumber (11 kendaraan, 6 aset, 3 fasilitas, 3 ATK) dan 17 FR teknis.

## 10. Template catatan implementasi per task

Salin template berikut ke bawah entri tugas bila mulai mengerjakan:

```text
Task ID       : MGA-Rx-xxx
Status        : TODO | IN PROGRESS | BLOCKED | DONE
Tanggal mulai : YYYY-MM-DD
Owner         : ...
Dependensi    : D-xx / MGA-Rx-xxx
File dibuat   : ...
File diubah   : ...
Migration     : ... (jika ada)
API           : ... (jika ada)
Tests         : php artisan test --filter=... -> ... passed
Regression    : php artisan test -> ... passed (... assertions)
Commit / PR   : ...
Catatan       : ...
```

## 11. Template permintaan revisi (Change Request)

**Jangan edit requirement lama diam-diam.** Untuk tiap perubahan:

```text
CR ID              : CR-YYYY-001
Tanggal            : YYYY-MM-DD
Pengusul           : GA / Product Owner / Technical Lead
Sumber perubahan   : SOP / RPD / hasil UAT / bug / permintaan baru
Ringkasan          : ...
Alasan             : ...
Tugas terdampak    : MGA-R1-xxx, MGA-R2-xxx
Keputusan terkait  : D-xx
Sebelum            : ...
Sesudah            : ...
Dampak DB/API/RBAC : ...
Dampak PO/GRN/Stok : ... (harus eksplisit)
Risiko / rollback  : ...
Test yang ditambah : ...
Disetujui oleh     : ...
Status             : PROPOSED | APPROVED | REJECTED | IMPLEMENTED
```

**Aturan versi:** `v1.0 → v1.1` untuk klarifikasi/perubahan tanpa mengganti struktur besar; `v2.0` untuk perubahan scope/flow besar. Catat tanggal dan perubahan di bawah. Ubah matriks keterlacakan dan DoD jika FR bergeser.

### Change Log

| Versi | Tanggal | CR / Keputusan | Perubahan | Dampak / Tes |
|---|---|---|---|---|
| 1.0 | 2026-11-23 | Baseline awal | Master TODO dari RPD v1.0 + gambar jobdesk GA, baseline 338 test | Belum mengubah code/database |
| 1.1 | 2026-11-24 | MGA-R0-003 | Audit baseline source, identifikasi batas domain/risiko, dokumentasi tersimpan di repo; baseline CI diperbarui menjadi 346 tests / 2.722 assertions | Dokumen saja, tidak ada perubahan schema/API/RBAC/production; D-01..D-13 tetap pending |
| 1.2 | 2026-11-24 | MGA-R0-004 / MGA-R0-005 / MGA-R0-009 | Matriks validasi 23 kebutuhan, register keputusan 13 isu, dan proposal MVP/RBAC dibuat | Dokumentasi saja; tidak ada implementasi; D-01..D-13 seluruhnya PENDING, tidak ada sign-off GA atau perubahan role/skema/API/stock |
| 1.3 | 2026-11-24 | MGA-R0-005 / R0-010 / R1-001 / R1-002 / R1-005 | Arsip preferensi diskusi pengguna; ERD R1 v0.8, kontrak API v0.4, proposal struktur domain dan matriks RBAC tersedia | Hanya dokumen; D-01/D-10/D-11 dan D lain tetap PENDING secara formal; tanpa migration/route/role/stock dan tes Maintenance belum dijalankan |

| 1.4 | 2026-12-15 | CR-2026-SCOPE-01 (arahan pengguna) | Smart Salary ditunda dari MVP, manual/import/API; pertahankan R2-008B2B/R5-003 dan sumber FR-06 sebagai backlog, fokus penutupan R2 | Tidak menghapus requirement atau data; R2-011F assigned read teknis, 11 tests pending; formal GA gates tetap terbuka |

### Decision Log

| Tanggal | ID | Keputusan final | Disetujui oleh | Task terdampak |
|---|---|---|---|---|
| — | — | Belum ada keputusan bisnis final (termasuk D-01/D-10/D-11) | — | — |

## 12. Definition of Done untuk SETIAP fitur backend

- [ ] Kebutuhan RPD dan keputusan bisnis telah dikaitkan dengan ID tugas/FR.
- [ ] ERD dan migration baru aman untuk existing schema, FK/index/unique jelas.
- [ ] API JSON konsisten dengan `ApiResponse`, Form Request, Resource dan versi `/api/v1`.
- [ ] Role salah mendapat 403, guest 401, payload invalid 422, status konflik 409 (jika relevan); ownership/per PT diuji.
- [ ] Status dan perubahan penting diaudit; file private, aman diunduh.
- [ ] Transaksi kritis memakai lock, idempotensi, rollback dan audit mutasi stok bila relevan.
- [ ] Test positif-negatif, replay, race/concurrency bila relevan serta regression existing **semuanya lulus**.
- [ ] Catatan commit/PR, update checklist, serta change log tersedia.

## 13. NEXT TASK yang disarankan

**Historis (rekomendasi R0 awal, bukan next task saat ini) — `MGA-R0-004` dan `MGA-R0-005` bersama GA**: draft matriks 23/23 dan register D-01/D-10/D-11 sudah tersedia, dengan preferensi desain sementara pengguna tercatat di `MAINTENANCE_R0_R1_REKAP_DISKUSI_KEPUTUSAN_SEMENTARA_2026-11-24.md`, tetapi belum disetujui. Proposal `MGA-R0-009` boleh direview; belum boleh mengeksekusi migrasi master aset. Audit `MGA-R0-003` tersedia di `MAINTENANCE_R0_003_BASELINE_AUDIT.md`. Keputusan D-02/D-03/D-04, D-08/D-09, D-12 tidak boleh ditebak ketika mulai servis/ATK/stok. Selama belum disetujui, kita masih bisa menyiapkan proposal ERD, test skenario dan dokumentasi—tanpa migrasi production.

### Scope audit checkpoint — 15 December 2026
See MAINTENANCE_SCOPE_AUDIT_2026-12-15.md. Latest technical regression 1476/15148 on 2691326; formal business and release gates unchanged. Recommended focus: resolve pending B2B and PT/actor decisions, minimum evidence and assigned read, targeted R2-013 validation before R3. Recommendation only; no change of task IDs or approved scope.


### Current execution priority — 15 December 2026
User scope direction CR-2026-SCOPE-01: Smart Salary deferred, not completed. Local on-behalf and standalone require separate confirmation. Current technical sequence R2-011F assigned read -> minimum WO evidence (agreed policy) -> R2-013 targeted technical audit -> R3 after D-12/D-08/D-09 decisions. Formal GA approval/per-PT matrix remain release gates; do not mark R2 business-complete solely because tests pass.


### R2 technical closeout / R3 entry — 15 December 2026
Full regression passed per user: 1503 tests / 15533 assertions (304.35s) on 87948e0. R2-013 technical scope passed; not formal GA/business or release acceptance. R3-001 and R0-007 next: MAINTENANCE_R3_001_DECISION_AGENDA.md (proposal only). D-08/D-09/D-12 pending; no inventory mutation authorized. Smart Salary deferred; no production changes.


### R3 entry decision and technical increment — 15 December 2026
User explicitly approved D-08/D-09/D-12 without changes. R3-001/R0-007 development decision recorded; not formal GA sign-off. R3-002 implemented additive spare-part schema; Full regression passed per user: 1510 tests / 15623 assertions (309.99s) on ad107af.. Next R3-003 Inventory StockService only after regression, then authorized APIs. No automatic PO, adjustment, stock reservation, parallel inventory, or Smart Salary.


R4-002F checkpoint: Full regression passed per user: 1615 tests / 17246 assertions (478.58s) on 7504703. Full regression passed per user: 1618 tests / 17280 assertions (464.74s) on 30b13d7.

## Production compatibility gate — user approved 2026-12-16

Production is the primary ERP reference. Development must extend existing workflows, not duplicate or replace them without explicit approval. Production HEAD inspected: a0e8a9ea2ba431e4c6682dc5721d44be9e034664; development baseline ab20565a9c87f79e21d637ea70b020491575d038; reported regression 1626 tests / 17406 assertions. No production writes.

R4-003 is paused pending compatibility audit:
- R4-003A: inspect existing AssetWorkflow, inventory transfer, distribution, reconciliation, schema and UI/API contracts.
- R4-003B: inspect OfficeAsset/MaintenanceAsset linkage, ownership/location consistency and historical snapshots.
- R4-003C: inspect cross-workflow guards, transaction/lock ordering, existing permissions and regression coverage.
- R4-003D: revise D-06 decision agenda based on evidence; obtain business approval before implementation.

Confirmed from source: OfficeAsset is existing individual asset identity; AssetWorkflow transferUnits changes company on receipt and does not synchronize linked MaintenanceAsset; existing AssetWorkflow is identical across branches. InventoryLedger is unchanged and tracks available office asset units. Assign subtracts one, good return adds one, damaged return adds none. Disposal must not leave a linked OfficeAsset available. No duplicate ledger or independent stock transfer. For linked assets, proposed canonical authority is OfficeAsset and existing inventory workflows; exact synchronization, ownership versus custody, disposal lifecycle and cross-PT authorization require design and approval. Existing paths must not bypass agreed guards. Unlinked legacy assets remain a separate case. Do not silently alter production business rules.

Before each implementation checkpoint verify production HEAD and branch divergence; review affected existing source and migrations; add cross-module tests. Do not merge/deploy without user authorization. Formal GA/PT scope and scope administration release gates remain open. Smart Salary deferred. This is an audit gate, not D-06 approval or a completed compatibility audit.

R4-003A inspected production workflow contracts complete; R4-003B next. See MAINTENANCE_R4_003_PRODUCTION_COMPATIBILITY_AUDIT.md. D-06 remains blocked pending B/C and approval.

R4-003B/C focused static audit complete; earlier auto owner synchronization recommendation withdrawn. R4-003D revised decision agenda prepared, awaiting approval. See MAINTENANCE_R4_003_D06_REVISED_DECISION_AGENDA.md. Implementation remains blocked.

## D-06 approval checkpoint — 2026-12-16

User explicitly approved all revised A–H decisions without additional notes. This supersedes the earlier tentative D-06 agenda and automatic owner synchronization proposal. R4-003 decision checkpoint closed; formal GA/PT release gates remain. R4-004A next: cross-module conflict matrix, lock protocol and exact source review before guard implementation. Ordinary transfer remains existing location movement, ownership transfer deferred; room metadata uses existing audited action; disposal integrated in R4-005. No mandatory GA approval on existing transfer/distribution. No production writes. Baseline 1626/17406 unchanged.

R4-004A design checkpoint recorded: conflict matrix and conservative transaction coordination strategy selected; 004B foundation next, activation only after reciprocal coverage in 004C. Runtime validation pending. See MAINTENANCE_R4_004A_INTEGRATION_DESIGN.md.

R4-004B1: coordination row migration and transaction-only coordinator foundation plus three MySQL tests committed; not wired into workflows. User migration/test checkpoint pending. B2 guard and C reciprocal activation remain open; no partial activation.

R4-004B1 verified by user: 1629 passed / 17419 assertions / 436.01s. R4-004B2 internal guard foundation added; no workflow activation, disposal integration deferred to R4-005. Guard assumes coordinator already held, requires transaction, resolves loan/WO history and linked inventory status. Tests and reciprocal entrypoint coverage pending.

R4-004B2a: four focused guard tests for legacy/requested, approved, cancelled and inconsistent loan history. No workflow activation. Linked OfficeAsset and WO tests, outer transaction coverage and reciprocal integration still pending. User runtime checkpoint required.

R4-004B2A user verified 4 passed / 13 assertions / 2.98s. Added two focused WO guard tests; synthetic standalone inspection fixture, no standalone creation API. Runtime verification pending. Linked asset tests and reciprocal integration remain pending.

R4-004B2B verified: 6 passed / 19 assertions / 2.27s. B2C adds five linked OfficeAsset guard tests, using existing ledger/registerUnits fixture and synthetic status/location projections for isolation. Runtime pending; no activation. Real transfer and concurrency remain C/D.

R4-004B2C verified 11 passed / 35 assertions / 3.19s. R4-004C staged reciprocal hooks in transfer/distribution/asset assignment/loan approval-handover/WO conversion-start and company/item deletion. Config hardcoded false; do not enable yet. Outer caller coverage (registration, stock, nested calls, metadata), API and real MySQL races pending. Batch testing requested by user; no intermediate test request.

R4-004C additional staged coordination: GRN confirmation outer transaction, StockService adjustment/receipt/distribution/parts, ATK count outer transaction, linked registration, metadata and loan creation. Gate remains false. Production head unchanged a0e8a9e. Remaining: verify all callers including classification and other nested actions, linked serial authority, enabled API tests and MySQL races. No runtime validation claimed.


## Business Feature Completion — arahan pengguna 17 Desember 2026

Pengguna menyetujui prioritas penyelesaian fitur bisnis sebelum final stabilization/freeze. Baseline laporan pengguna: 1641 tests / 17455 assertions. Tidak mengubah keputusan bisnis existing atau menganggap formal GA sign-off selesai.

- Paket 1: R4-004C/D reciprocal conflict guard, enabled API dan MySQL race tests; R4-005 disposal/penjualan sesuai D-06 yang disetujui.
- Paket 2: R4-006/R4-007 kebersihan, checklist, inspeksi gedung dan tindak lanjut WO; kumpulkan keputusan SOP yang belum disetujui.
- Paket 3: R4-008 sewa gedung, kontrak private dan monitoring due; tanpa integrasi pembayaran otomatis yang belum disetujui.
- Paket 4: R4-009/R5-006 dashboard GA, laporan dan scope PT.
- Paket 5: tutup keputusan dan acceptance yang tersisa, migrasi data, UAT, security/integrity/integration audit, production readiness, regression, API docs, freeze.

Kerjakan dalam paket dependensi, bukan meminta pengujian setiap perubahan kecil. Pertahankan task ID existing; Smart Salary tetap deferred. Jangan aktifkan guard sebelum coverage reciprocal dan race tervalidasi; jangan merge/deploy production tanpa izin. Draft PR #2 adalah audit release, bukan bukti kelengkapan fitur. Catatan ini bukan implementasi fitur.
