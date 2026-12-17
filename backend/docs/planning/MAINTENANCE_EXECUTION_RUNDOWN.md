# MAINTENANCE EXECUTION RUNDOWN — Addendum Master TODO v1.3

Tanggal: 2026-12-09 | Branch: feat/maintenance-backend | Laravel 13 / MySQL
Sumber: MAINTENANCE_BACKEND_MASTER_TODO.md dan register D-01..D-13.
Semua keputusan bisnis GA tetap pending sampai ada sign-off.

## Baseline
- SYNC-001: c7f96b0, laporan pengguna 590 passed / 5320 assertions.
- SYNC-002A: development lokal 5 item consumable; OfficeAsset, MaintenanceAsset, profil dan meter kosong. Bukan audit production.
- SYNC-002B/C: 0ad3b1a, nullable unique office_asset_id, relasi model, 598 passed / 5368 assertions dilaporkan pengguna.
- SYNC-002D/E: dc96642 + dc5e582, laporan pengguna 604 passed / 5421 assertions (91.44s). Replay JSON dinormalisasi tanpa mengabaikan nilai/tipe/list order.
- SYNC-002F: fee86a1, laporan pengguna 612 passed / 5504 assertions (101.21s).
- SYNC-002G: 594bfca, laporan pengguna 616 passed / 5577 assertions (105.49s).
- SYNC-003: 6da9511 + 5516daf, role orphan test lokal dipulihkan, concurrency 3 passed / 82 assertions pada pemeriksaan tersendiri; laporan pengguna full suite 620 passed / 5672 assertions (109.93s). Gate teknis teruji; release gate masih terbuka.
- MGA-R1-009: b1222ab, laporan pengguna 634 passed / 5858 assertions (95.83s). Teruji teknis.
- MGA-R1-010: 9bd774e, preview coverage harian teruji; laporan pengguna 644 passed / 5959 assertions (92.81s). Definisi overdue, kalender dan pengingat resmi tetap BLOCKED menunggu persetujuan GA.
- MGA-R1-011: f6410d3, laporan pengguna 650 passed / 6044 assertions (97.15s). Empat concurrency meter dan dua rollback audit lulus dalam full suite; gate teknis lokal teruji. Gate bisnis dan release tetap terbuka.
- R1-001..008 fondasi teknis tersedia, bukan sign-off; R1-005 direvisi dalam SYNC-002.

## Urutan eksekusi
| ID | Scope / acceptance criteria | Status |
|---|---|---|
| SYNC-001 | Merge main, full regression | Teruji lokal |
| SYNC-002A | Audit data lokal | Selesai |
| SYNC-002B/C | ERD link, migration, nullable unique FK restrict | Teruji lokal |
| SYNC-002D | Eligibility office_asset + flag, kandidat per unit, sumber valid, RBAC | Teruji lokal |
| SYNC-002E | ID OfficeAsset eksplisit, kode dan ordinal asli, lock, quota, replay, no stock mutation | Teruji lokal |
| SYNC-002F | Proteksi koreksi GRN, perubahan jenis/flag, data lama, Company | Teruji lokal |
| SYNC-002G | PT pembeli tetap pemilik (usulan D-11); lokasi Inventory, transfer | Teruji lokal |
| SYNC-003 | Concurrency, rollback, RBAC, regression, audit data production | Gate teknis teruji; release gate pending |
| MGA-R1-009 | API meter, history/latest, koreksi audit, kronologi, meter mode guard | Teruji lokal |
| MGA-R1-010 | Operational control, definisi overdue disetujui, manual reminder | A1–F3 teruji lokal (792/7349); query budget lulus; angka benchmark aktual, business sign-off dan release pending |
| MGA-R1-011 | R1 final, tests dan dokumentasi | Gate regression teknis lokal lulus 792/7349; final sign-off BLOCKED |

R2 preventive/request/WO -> R3 spare part/ATK -> R4 operasional GA -> R5 integrasi/UAT/release. Pertahankan ID dan gate Master TODO.

## Kontrak sementara D/E
- GET /api/v1/maintenance/asset-candidates: satu baris per OfficeAsset GRN, bukan grup kuota GRN; filter company_id = PT penerbit PO; location_company_id = lokasi saat ini. Pagination menghitung unit. Tidak memaparkan PIC.
- POST /api/v1/maintenance/asset-registrations/from-grn: units.* wajib office_asset_id unik, asset_name, asset_type; serial_number opsional. Unit harus berasal dari item/baris GRN yang sama. ID + metadata masuk fingerprint. Kode Inventory dipertahankan, sequence GA internal; konfigurasi prefix/sequence existing tetap disyaratkan sementara.
- Kontrak lama tanpa unit ID tidak berlaku; batch lama tidak dapat direplay dengan kontrak baru. GRN dengan profil lama tanpa link diblokir sampai rekonsiliasi. Tidak ada backfill otomatis. Adjustment, hasil konversi, legacy dan fasilitas di luar scope GRN.
- OfficeAsset tetap sumber identitas, lokasi, kondisi dan pemegang. Maintenance tidak mengubah saldo atau event Inventory. Serial/lokasi, ownership dan concurrency masih perlu diselesaikan.
- Tidak ada role baru atau grant otomatis. Jangan deploy atau merge main/production sebelum gate integrasi dan sign-off.

## SYNC-002F — Guard integritas sementara
- Perubahan flag true -> false ditolak jika SKU punya profil Maintenance (termasuk nonaktif). No-op tetap tidak menghasilkan audit baru.
- Perubahan item_type ditolak bila item memiliki referensi Maintenance; ke consumable harus menonaktifkan flag dahulu jika tidak ada profil. Satuan terkunci dan delete ditolak jika ada referensi item pada Maintenance.
- Koreksi GRN office_asset memakai proteksi existing. Profil Maintenance legacy pada GRN juga melarang perubahan unit baik atau kuantitas pecahan meski item masih consumable. Koreksi diterima/rusak bilangan bulat dengan net tetap diizinkan oleh aturan existing.
- PT dengan aset Maintenance (termasuk legacy/nonaktif) tidak bisa di-soft-delete. Tidak mengubah permission, status, mutasi saldo, migration atau SOP resmi.
- Guard item memakai item_id yang tercatat; data lama dengan referensi kosong/tidak konsisten perlu audit/rekonsiliasi tersendiri. Tidak ada auto-link/auto-delete. Uji paralel ditunda SYNC-003.
- Tambah 8 skenario regresi: koreksi linked/legacy, flag, conversion, owner PT, kandidat legacy, flag sebelum conversion, unit/delete legacy. Kebijakan konservatif sementara sampai persetujuan GA.

## SYNC-002G — Owner dan lokasi
- Master Asset GET/list/PATCH response: company_id tetap PT pemilik; owner_company_id alias eksplisit. location_company_id, location_company, inventory_status dan location_source dibaca dari OfficeAsset, bukan kolom baru. Saat in_transit, lokasi tercatat masih PT asal sesuai Inventory, bukan posisi fisik real-time.
- Filter company_id tetap pemilik; location_company_id filter lokasi OfficeAsset; kombinasi menggunakan AND. Legacy tanpa link tidak diasumsikan berada di PT pemilik; lokasi Inventory null. Field location lama tetap deskripsi manual GA, bukan lokasi PT yang berotoritas.
- Owner/lokasi/status Inventory read-only melalui request Maintenance; transfer existing tidak mengubah profil, kode, kepemilikan atau audit GA. Tidak ada role/grant baru, PIC tidak diekspos.
- 4 test tambahan: beda PT PO/GRN, transfer nyata send/receive dan filter, lokasi legacy, spoof owner/lokasi. Kebijakan akses global tetap sementara; D-11 belum disahkan.
- Scope hanya master aset; profil kendaraan tetap menampilkan owner melalui relasi existing. Sinkronisasi serial dan jalur legacy/konversi selain GRN belum diselesaikan; catat di SYNC-003/review backlog, tidak menebak data. Tidak mengubah AssetWorkflow/ledger.

## MGA-R1-009 — Kontrak meter sementara
- Odometer KM dan hourmeter jam per profil; manual, DECIMAL(18,3) string nonnegatif, ISO 8601 offset eksplisit hingga detik (Z atau +07:00), simpan UTC. Waktu masa depan ditolak.
- Input historis boleh jika nilai di antara pembacaan sebelumnya dan sesudahnya pada tipe meter yang sama. Nilai tetap diperbolehkan; duplicate natural key 409, tidak overwrite.
- Koreksi value saja, alasan wajib dan expected_reading_value untuk stale write 409. Nilai masih harus memenuhi urutan; no-op tidak membuat audit. Reset/penggantian meter belum tersedia.
- Lock Asset -> Profile -> Reading; mode meter tidak boleh berubah setelah ada histori. Actor dan source ditetapkan server. History/latest/detail audit tetap dapat dibaca pada aset nonaktif, operasi tulis ditolak.
- Permission tambahan maintenance.meters.view/record/correct + izin kendaraan dan global scope existing. Registrasi permission manual tanpa grant; tidak ada perubahan role/seeder/migration.
- Lihat MAINTENANCE_R1_009_METER_API.md untuk contoh payload, permission dan test. Tidak masuk jadwal servis, overdue atau notifikasi.

## MGA-R1-010 — Preview coverage harian
- Sumber VEH-01/02, FR-03, RPD 8.1: cek KM harian dan ingatkan admin. Tidak menentukan jam batas, hari libur, kendaraan tidak beroperasi, atau siapa admin penerima.
- GET /api/v1/maintenance/operational-control dengan date dan timezone eksplisit; roster kendaraan aktif saat ini, owner belum dihapus, meter_mode odometer_km/both. Bukan rekonstruksi status historis. Alat berat dan hourmeter-only tidak otomatis wajib daily.
- Status recorded/not_recorded menurut measured_at dalam hari lokal terpilih (UTC window, batas awal inklusif/akhir eksklusif, <= waktu server). Menggunakan bukti tercatat saat query, termasuk backfill; bukan ukuran ketepatan input atau SLA. Last reading hingga akhir hari/as_of. Filter PT pemilik dan status, pagination.
- not_recorded hanya daftar untuk pengecekan/pengingat manual oleh GA di luar sistem. Tidak diberi label overdue; tidak mengirim atau mencatat notifikasi otomatis. Permission baca meter/kendaraan + scope global existing; tidak ada grant baru.
- Lihat MAINTENANCE_R1_010_OPERATIONAL_CONTROL.md untuk kontrak, pembatasan, dan usulan keputusan. Definition of Done R1-010 tetap BLOCKED sampai aturan overdue/manual reminder disetujui. Tidak maju ke R2.
 
## R1-010 — Addendum pembahasan 9 Desember 2026
- Pengguna mengizinkan lanjut dari rancangan: cutoff 16.00 WIB, hari kerja, unit idle tetap input KM terakhir, servis dapat dikecualikan dengan alasan, input terlambat tetap boleh dan ditandai, reminder manual GA, otomatis ditunda.
- Kalender dasar dikonfirmasi pengguna: Senin–Sabtu wajib, Minggu dan libur nasional tidak wajib. Cuti bersama, libur internal, cakupan kalender historis dan perbedaan per PT belum diputuskan. Tidak ada daftar tanggal libur yang di-hardcode.
- 10 Desember 2026: pengguna mengonfirmasi created_at sebagai dasar ketepatan, cutoff inklusif 16:00:00 WIB, input terlambat tetap boleh dan koreksi tidak menghapus keterlambatan. measured_at menentukan tanggal pengukuran.
- 10 Desember 2026: pengguna mengonfirmasi kondisi pengecualian, GA mengajukan dan petugas berizin lain menyetujui tanpa self-approval, unit baru mulai hari kerja berikutnya, tidak retroaktif. Tambahan eksplisit: hari kerja dapat diubah; Senin–Sabtu hanya konfigurasi awal.
- 10 Desember 2026: pengguna mengonfirmasi PIC per kendaraan, reminder manual GA wajib dicatat, kalender per PT, hak konfigurasi melalui permission khusus, versi bertanggal efektif dengan audit tanpa retroaktivitas. Kalender Senin–Sabtu hanya konfigurasi awal.
- ERD/API draft MAINTENANCE_R1_010_OPERATIONAL_CONTROL_DESIGN.md disusun; urutan paket R1-010A..F hanya subtask teknis, ID Master TODO tetap. Review owner kalender, enrollment, data holiday, PIC inactive, batas scope D-10/D-11; tidak ada perubahan kode/schema/grant atau sign-off. Baseline 650 tetap.

## MGA-R1-011 — Finalisasi teknis
- Tambah 4 skenario dua proses MySQL (duplicate, conflicting chronology, stale correction, race perubahan mode vs input pertama) dan 2 rollback ketika audit gagal dibuat. Worker menguji Action/Gate, bukan HTTP transport; status dipetakan untuk assertion. Fixture hanya di purchasing_test, cleanup ID-specific termasuk role dan permission baru; jangan --parallel.
- R1-010 preview telah lulus full regression; overdue, kalender, exception, PIC dan jalur reminder masih belum disetujui. Per-PT scoping final, data ownership dan tipe aset menunggu D-01/D-10/D-11. R1 belum final dan release gate tetap terbuka. Tidak memulai R2.
- Lihat MAINTENANCE_R1_011_TECHNICAL_GATE.md untuk matriks cakupan dan blocker.

## R1-010A1 — Schema kalender dan libur nasional
- Paket A dipecah menjadi A1 schema/model/guard dan A2 publication API/resolver agar migration dapat diuji terpisah. Tambah enam tabel: calendar/version/event, holiday year parent/set/detail. Holiday year parent disiapkan sebagai lock untuk publikasi pertama dan berikutnya. FK restrict, unique PT, unique tanggal efektif per kalender/tahun, unique event per versi dan tanggal libur per set.
- Model guarded; belum ada endpoint atau action publikasi. Immutable published version, validasi weekday/year, attestation, audit atomik dan future effective akan ditegakkan A2; constraint DB saja tidak membuktikan aturan bisnis. Tidak ada seed kalender/libur maupun permission/grant.
- DeleteCompany menolak soft-delete bila kalender sudah ada; pemeriksaan menggunakan lock yang sama dengan Company existing. Rollback migration menolak jika ada data di salah satu tabel baru sebelum DDL. 10 schema test lulus; laporan pengguna 660 passed / 6134 assertions (138.48s) pada 3c877f6.
- Lihat MAINTENANCE_R1_010A1_CALENDAR_SCHEMA.md. D-10/D-11, sign-off dan release gate masih terbuka.

## R1-010A2 — Publication API dan resolver
- 7 endpoint kalender/libur nasional, 2 permission tambahan tanpa grant (maintenance.calendars.view/manage) + existing vehicle global read/manage scope; 16 feature tests termasuk rollback audit/dataset. Tidak ada migration baru.
- Kalender per PT, default hari awal Senin–Sabtu hanya saat create, versi berikutnya wajib working_days eksplisit. Tanggal efektif lokal WIB harus lebih dari hari ini dan lebih besar dari versi terakhir. Company -> calendar lock; national holiday year parent lock. Duplicate/retroactive 409, malformed 422. Tidak ada PATCH/DELETE.
- Holiday set lengkap berdasarkan pernyataan eksplisit publisher berizin + referensi sumber + alasan, bukan verifikasi pemerintah otomatis. Resolver memilih versi menurut tanggal kewajiban; hari kerja dengan holiday set belum siap -> unknown. Tidak ada seed tanggal resmi, compliance atau reminder.
- A2 teruji melalui laporan pengguna 676 passed / 6315 assertions (107.20s) pada 5156309. Independent concurrent publisher tests tetap gate F; locking design dan rollback tercakup, bukan bukti concurrency independen. D-10/D-11, sign-off dan release masih pending. Lihat MAINTENANCE_R1_010A2_CALENDAR_API.md.

## R1-010B1 — Schema enrollment dan PIC
- Paket B dibagi B1 schema/model/relasi dan B2 Action/API + integrasi lifecycle. Dua tabel append-history candidate: maintenance_operational_enrollments (profile, calendar, effective_from, eligible, actor, reason, created_at) dan maintenance_vehicle_pic_assignments (profile, nullable user, effective_from, actor, reason, created_at). Unique profile/date masing-masing dan FK restrict. Tidak ada current PIC tunggal pada master atau backfill.
- Relasi profil dan kalender ditambahkan tanpa eager load pada response existing. Rollback ditolak jika salah satu tabel berisi histori. PIC bukan holder Inventory, bukan grant role. Schema saja belum memvalidasi owner PT, eligibility, user aktif, tanggal prospektif atau append-only; B2 harus menegakkan rules melalui transaction/lock.
- Tidak ada endpoint/permission atau aktivasi kewajiban otomatis. Lifecycle aset aktif/nonaktif belum punya Action khusus; mode profile bisa berubah sebelum meter pertama. B2 perlu proteksi konsistensi enrollment vs perubahan mode dan jalur aktivasi, tanpa rekonstruksi historis atau asumsi kalender. D-10/D-11 masih pending.
- 8 schema tests lulus; laporan pengguna 684 passed / 6386 assertions (102.98s) pada 7265f3e. Lihat MAINTENANCE_R1_010B1_ENROLLMENT_PIC_SCHEMA.md.

## R1-010B2 — Enrollment & PIC history API
- 4 endpoint nested history, 3 permission baru tanpa grant, existing scope global vehicle read/manage. Append-only future dates WIB, owner calendar validation, active PIC, explicit unassignment; audit actor/reason/time pada versi. GET meta effective per date, no inference of past history; PIC availability current account status.
- Lifecycle profile create dan transition hourmeter-only ke odometer eligible: auto initialize mulai besok WIB jika owner calendar master ada (system effect within profile transaction, bukan grant enrollment). Tanpa calendar -> unknown sampai enrollment eksplisit; tidak backfill. Calendar resolver menentukan hari wajib pertama, bukan effective_from itu sendiri. Blok perubahan yang menghapus odometer jika ada enrollment true (termasuk historis/future).
- Manual enrollment harus sesuai eligibility aktual; tidak boleh mematikan kewajiban unit aktif untuk menghindari exemption. Penutupan manual prospektif hanya jika unit tidak eligible dan punya histori. Belum ada lifecycle deactivation API; future active/type/owner changes wajib integrasi atomik sebelum release. PIC bukan holder atau permission; unavailable tidak rewrite histori. No auto reminders.
- 14 feature tests lulus; laporan pengguna 698 passed / 6527 assertions (141.70s) pada 2008a7d. Lihat MAINTENANCE_R1_010B2_ENROLLMENT_PIC_API.md. Independent concurrency, formal sign-off, D-10/D-11 dan release tetap gate F.

## R1-010C1 — Vehicle Exemption schema
- Paket C dibagi C1 schema/model/relasi dan C2 Action/API. Tambah maintenance_vehicle_exemptions dan maintenance_vehicle_exemption_events. Status awal requested; kandidat terminal approved/rejected; tanggal lokal WIB inklusif, requester/decider, reason dan timestamp; audit before/after, actor dan action. Restrictive FK, index profile/status/range, DB CHECK rentang tanggal dan status. Rollback menolak jika ada histori sebelum DDL.
- C1 belum menerapkan workflow atau mengubah status compliance. C2 wajib menegakkan izin terpisah, no self-approval, cutoff dan no retroactive, eligibility/enrollment, approved overlap di bawah lock Asset -> Profile -> Exemption, audit atomik. DB constraint saja tidak cukup untuk invariant lintas baris atau actor. Tidak ada route/grant, auto-exemption, stock change atau reminder. Revocation/extension belum disepakati.
- 8 schema tests lulus; laporan pengguna 706 passed / 6593 assertions (129.47s) pada db5d099. Lihat MAINTENANCE_R1_010C1_EXEMPTION_SCHEMA.md. D-10/D-11, formal GA sign-off, lifecycle dan release gate tetap terbuka.

## R1-010C2 — Vehicle Exemption API
- 5 endpoint dan 3 permission tambahan tanpa grant; existing vehicle global scope. Pengajuan/approval/rejection diaudit atomik; requester berbeda dari decider, status terminal, no PATCH/DELETE. Reason wajib; actor/status/time server-owned.
- Asset -> Profile -> Exemption locking, enrollment current reads untuk seluruh rentang inklusif, kalender milik owner PT sementara; active vehicle odometer/both. Request dan approval harus sebelum atau tepat 16:00:00 WIB tanggal mulai. Reject oleh petugas lain boleh setelah cutoff. Approved overlap ditolak saat request dan approval; pending overlap boleh, keputusan pertama yang sah menang.
- Resolver exemption internal memerlukan approved, actor berbeda, keputusan tidak melewati cutoff, tanggal dalam periode dan keputusan sudah terjadi pada as_of; belum menentukan compliance. Tidak mengubah meter/enrollment/PIC/stock/preview.
- 16 feature tests baru lulus; laporan pengguna 722 passed / 6761 assertions (105.83s) pada 0ae6444. Race independen tetap gate F. Tidak ada migration. Batas maksimal periode, revoke/extension, formal sign-off, D-10/D-11 dan lifecycle/release tetap terbuka. Lihat MAINTENANCE_R1_010C2_EXEMPTION_API.md.

## Quality gate
Satu task/paket dependensi per iterasi. Review source, migration baru saja, positive/negative/401/403/409/422, audit/lock/idempotensi bila relevan, regression, update baseline dan commit. Perubahan kebutuhan melalui CR. Frontend dan integrasi eksternal ditunda.

## Next
Checkpoint teknis R1: 650 passed / 6044 assertions, 97.15s, pada f6410d3 (laporan pengguna). R1-010A1 lulus 660/6134; A2 lulus 676/6315. B1 lulus 684/6386. B2 lulus 698/6527. C1 lulus 706/6593. C2 lulus 722/6761. D1 lulus 745/6849 (112.51s); D2 lulus 759/6965 (104.39s); E1 lulus 767/7030 (107.43s) setelah hotfix SQLite; E2 lulus 779/7148 (117.51s); F1 lulus 784/7225 (139.12s); F2 lulus 789/7310 (113.45s); F3 lulus 792/7349 (125.16s) pada 89e0230 berdasarkan laporan pengguna; tiga test F3 termasuk query budget sintetis teruji dalam full suite. Angka query/elapsed/SQL benchmark belum dilaporkan, kapasitas production belum dinilai. F1/F2 independent race tests lulus; seluruh 13 subtask regression lokal A1–F3 lulus. R0-004/R0-005 serta D-01/D-10/D-11 dan sign-off formal masih terbuka; jangan memberikan grant atau menganggap per-PT scoping final. D-10/D-13 diperlukan sebelum R2-001; D-02/D-03/D-04 sebelum fitur terkait R2. Jangan lanjut implementasi R2, merge main atau deploy sebelum gate relevan terpenuhi.

## R1-010D1 — Pure compliance decision
- C2 lulus 722/6761 (105.83s). D dibagi D1 pure evaluator dan D2 integrasi query/API. D1 menetapkan status dari bukti enrollment, kalender, exemption dan log odometer; WIB cutoff inklusif, original created_at, unknown untuk waktu tidak andal, coverage terpisah. Tidak ada migration, grant atau endpoint baru.
- 23 unit cases lulus; laporan pengguna 745 passed / 6849 assertions (112.51s) pada e704b42. D2 wajib integrasi roster historis, kalender enrollment, filter-before-pagination, permission dan PIC; E/F serta sign-off tetap terbuka. Lihat MAINTENANCE_R1_010D1_COMPLIANCE_ENGINE.md.

## R1-010D2 — Compliance query/API
- D1 lulus 745/6849. D2 menghubungkan evaluator dengan enrollment, kalender historis, holiday set, exemption, original timestamp meter, PIC historis/current. Read-only endpoint terpisah, scope global sementara, permission tambahan existing operational.view. Preview tidak diubah.
- Filter sebelum pagination dengan scan kandidat per batch dan exact total; benchmark dan review N+1/consistency di gate F. 14 feature tests lulus; laporan pengguna 759 passed / 6965 assertions (104.39s) pada bba5336. E reminder belum ada; D-10/D-11, lifecycle, GA sign-off dan release tetap terbuka. Lihat MAINTENANCE_R1_010D2_COMPLIANCE_API.md.

## R1-010E1 — Manual reminder schema
- D2 lulus 759/6965. E dibagi E1 schema/model dan E2 Action/API. Tambah maintenance_operational_reminders, restrictive snapshot FK, UUID key unique global, fingerprint, waktu server dan channel/note, index histori. Guard update/delete pada model; raw DB bypass bukan DB immutability. Tidak ada backfill, auto-send, route, permission grant atau perubahan compliance.
- 8 schema tests baru; full suite awal 762 passed / 5 failed / 6997 assertions (110.81s), seluruh kegagalan DatabaseSeederTest pada SQLite karena CHAR_LENGTH. Fix kompatibilitas LENGTH tanpa melepas CHECK; retest pengguna 767 passed / 7030 assertions (107.43s) pada 328b12e. E2 wajib recheck overdue/PIC di bawah lock, authorize, idempotent replay/conflict, snapshot, history/count dan no dispatch. F concurrency/benchmark, D-10/D-11, lifecycle dan sign-off tetap terbuka. Lihat MAINTENANCE_R1_010E1_REMINDER_SCHEMA.md.

- E1 compatibility fix: gunakan LENGTH(TRIM(...)) pada CHECK nonblank untuk MySQL dan SQLite. Migration MySQL yang sudah tercatat tidak perlu rollback karena constraint awal ekuivalen. Tidak mengubah seeder. Uji DatabaseSeederTest, MaintenanceOperationalReminderSchemaTest dan full suite serial sebelum E2.

## R1-010E2 — Manual reminder action/API
- E1 lulus 767/7030. E2 tambah GET/POST histori per profile, permission khusus tanpa grant, server actor/time, required expected recipient, current-read recheck under parent locks, global key replay/conflict, daily reminder_count. Tidak mengirim pesan atau mengubah kewajiban.
- 12 feature tests lulus; laporan pengguna 779 passed / 7148 assertions (117.51s) pada 023bb85. Independent race/rollback, benchmark, lifecycle, D-10/D-11, formal GA sign-off dan release masih gate F. Lihat MAINTENANCE_R1_010E2_REMINDER_API.md.

## R1-010F1 — Independent operational concurrency
- E2 lulus 779/7148. F dibagi F1 calendar/holiday/PIC/exemption races, F2 reminder/meter races and rollback, F3 security/performance/release review. F1 adds five independent two-process MySQL Action/Gate cases and test worker with isolated committed fixtures, barrier, fixed test clock, targeted cleanup, unchanged inventory and RBAC assertions. F1 lulus 784 passed / 7225 assertions (139.12s) pada 9b977eb; no migration, routes, grants or production logic changes. No release until all gates and business sign-off. See MAINTENANCE_R1_010F1_CONCURRENCY.md.

## R1-010F2 — Reminder/meter concurrency and rollback
- F1 lulus 784/7225. F2 adds five test-only cases: same-key replay, global key collision across profiles, concurrent reminder/meter, committed meter after earlier non-locking parent read, failure after insert and retry. Isolated committed fixtures, unused synthetic year within TIMESTAMP range, worker barrier, ID-scoped cleanup and inventory/RBAC count invariants. F2 lulus 789 passed / 7310 assertions (113.45s) pada 53acc05. F3 performance/security/release review still open. See MAINTENANCE_R1_010F2_REMINDER_CONCURRENCY.md.

## R1-010F3 — Security, performance & release review
- F2 lulus 789/7310. Cache kalender/date per report transaction only; write-side locking reads unchanged. Exact totals remain full scan; 120 candidate same-PT benchmark and deterministic query budget, no latency SLA. 17 web permission definitions registered by migration, no grants; preserve existing RBAC. Three tests passed in user full regression 792/7349 (125.16s), 89e0230; actual benchmark line pending. See MAINTENANCE_R1_010F3_RELEASE_REVIEW.md. D-01/D-10/D-11/D-13, R0-004/005, official holiday dataset, lifecycle, production audit/backup/UAT and formal GA sign-off remain blocked; no merge/deploy/R2.

## Checkpoint R1 — 10 Desember 2026
- Full regression pengguna: 792 passed / 7349 assertions (125.16s), 89e0230. Local technical regression A1–F3 passed, no independent CI claim. Actual benchmark query/elapsed/SQL numbers not supplied; synthetic query-budget pass only, not capacity acceptance.
- Next: decision review R0-004/R0-005 and D-10/D-13 before R2-001; review D-01/D-11 and D-02/D-03/D-04 before affected implementation. Agenda in MAINTENANCE_R2_001_DECISION_AGENDA.md. No code, migration, grant, release or formal approval changes in this checkpoint.

## R2-001 — Draft review
- State machine draft v0.1 prepared against RPD section 8.3, FR-06/07/17 and decision agenda. Proposal: mandatory independent approval, optional audited no-WO resolution, one non-cancelled WO per request with pre-start cancelled replacements, standalone WO, independent verification/rework, no auto grants/stock mutation. Review A–F in MAINTENANCE_R2_001_STATE_MACHINE_DRAFT_v0.1.md; D-10/D-11/D-13 remain PENDING, no migration/code/approval. Baseline 792 unchanged.

## R2-001 — User design confirmation, 10 December 2026
- User confirms mandatory independent request approval, audited closure without WO, one non-cancelled WO with replacement allowed, independent WO verifier, internal/vendor work with internal PIC, ordinary cancellation only before in_progress. No additional notes. Recorded in state machine draft and decision register. Formal D-10/D-11/D-13 and other unconfirmed details remain pending. Proceed to D-02/D-03 rule review for R2-002; no schema/API changes. Baseline 792 unchanged.

## R2-002A — Maintenance plan foundation
- User confirms A–G preventive design preferences on 10 December 2026. Schema-only development implementation: plans keyed by vehicle profile and service code, immutable effective-dated versions with KM/month/hour triggers, warning fields, actor/reason; no default auto activation. Seven schema tests passed in user-reported full regression 799/7424 (158.29s) on b499af3. No API, permissions, stock, scheduler, baseline or cycle writes. B must review pinning active cycle version, shorter interval safety, historical evidence and service reset. Formal D-02/D-03/D-10/D-11, lifecycle and release remain pending. See MAINTENANCE_R2_002A_PLAN_SCHEMA.md.

## R2-002B — Service evidence and cycle schema
- A lulus 799/7424. B adds immutable verified service evidence, pinned version/baseline, nullable unique open-slot per plan, evidence-linked irreversible close, same-plan composite FKs and restricted history. Eight schema tests passed; user reports 807/7508 (132.93s) on a94b3a1. No automatic cycle creation, due calculation, service write Action, WO linkage, scheduler or grants. Next R2-003A pure due engine; R2-003B must address evidence provenance, cross-row validation, current cycle tightening, publication applicability, close/reset atomicity, verification/permissions, correction and concurrency. See MAINTENANCE_R2_002B_SERVICE_CYCLE_SCHEMA.md. Formal and release gates remain open.

## R2-003A — Pure preventive due evaluator
- B lulus 807/7508. New EvaluateServiceDue evaluates supplied pinned rule + verified baseline + trusted current meter values and WIB as-of; no DB IO. Exact decimal thousandths, month clamp, due boundary, OR severity with unknown evidence, explicit reason codes. 47 unit cases passed; user reports 854/7714 (156.82s) on 47dd63c. No migrations, routes, grants or service reset. Resolver as-of evidence provenance, correction/reset, current-cycle tightening, service verification/atomic reset and D-10/D-11 remain gates. See MAINTENANCE_R2_003A_DUE_ENGINE.md.

## R2-003B1 — Candidate service evidence
- A lulus 854/7714. Split B into immutable candidate submission and independent decision/atomic reset (B2). B1 adds submission schema, composite same-plan expected version/cycle references, server maker/time, exact decimal snapshots, current-reading recheck, canonical global idempotency, dedicated submit permission definitions without grants; provisional global R1 scope. 10 tests passed, user reports 864/7806 (129.12s) on 761a2c3. No API, verified record, close/reset, WO or stock/finance changes. B2 must recheck stale cycle/version and meter corrections, enforce independent decision and completeness/chronology, preserve old evidence and atomically close/open plus audit, reject/replay/concurrency. See MAINTENANCE_R2_003B1_SERVICE_SUBMISSION.md.

## R2-003B2 — Independent service decision and atomic reset
- B1 lulus 864/7806. B2 decision schema, natural idempotency per submission, separate verifier permission with no grants, deny self-verification, recheck effective version/cycle, meter evidence and chronology, immutable old-cycle assessment at actual service date, atomic verified record/close/open/decision or rejection only. 12 tests passed: 876/7927 (131.43s) on 35c4845 (includes injected rollback, sequential competition, NOT independent concurrency). Initialization incomplete can remain unknown, active reset requires meter snapshots for prior/new triggers, commissioning approval blocked pending policy. R2-004A publication/API gate still needs active-cycle tightening policy; R2-004B read resolver and API authorization; R2-004C independent concurrency. No WO/stock/finance/notification changes, no deploy. See MAINTENANCE_R2_003B2_SERVICE_DECISION.md.

## R2-004A — Plan management API
- B2 lulus 876/7927. Four authenticated plan/version endpoints; granular view/manage definitions without grants, provisional global scope. Prospective strictly increasing versions, server actor/time/reason, type/mode validation, defaults, exact decimals and full trigger payload on publication. Conservative gate blocks all tightening or additional triggers on existing plans (including before activation); equal/looser next-cycle rule only, pinned cycle unchanged. This is temporary technical policy, not final GA sign-off. 10 feature cases passed after test fixture hotfix 011285a, user reports 886/8042 (143.08s). No evidence/decision HTTP routes, due resolver, changes to existing cycles, stock/finance/WO or auto reminder. See MAINTENANCE_R2_004A_PLAN_API.md.

## R2-004B1 — Current service schedule resolver and list
- A lulus 886/8042. GET service-schedules with existing global plan view and meter permissions, current-only server as-of, pinned/effective IDs, per-trigger evidence, conservative unknown for unreliable data, status filtering before exact pagination in stable plan-ID order. 12 feature cases passed, user reports 898/8177 (126.66s) on 667455b. Includes inactive plan owners as flagged rows, no implied waiver. No write, historical reconstruction, stale SLA, grants or migrations. B2 evidence/decision/history HTTP API and C race/performance tests pending. See MAINTENANCE_R2_004B1_SCHEDULE_API.md.

## R2-004B2 — Service evidence and verification HTTP API
- B1 lulus 898/8177. Eight authenticated endpoints for global pending queue, per-plan submissions, detail, create, approve/reject, verified records and cycles. Existing transactional Actions reused, strict requests and allowlisted JSON, separate services.view definition without grants, global scope remains provisional. Writes require history view and existing submit/decide permissions; no self-verification. New 201/replay 200/conflict 409. Status derived from immutable decision; no upload or raw idempotency key/fingerprint returned. 12 API cases passed, user reports 910/8347 (138.32s) on 3605dd3. C independent races/performance/release gate pending; no production merge/deploy.

## R2-004C — Preventive concurrency and technical regression gate
- B2 lulus 910/8347. Eight committed-fixture independent worker/rollback tests: identical submit, global key collision, identical approve, two verifiers, competing submissions, approve/reject, concurrent version publication, rollback after decision insert/retry. One synthetic schedule budget case 120 plans/one profile, exact overdue pagination and <=400 queries. 9 new cases lulus; after existing meter startup hotfix 3ed625d user reports 919/8550 (195.34s), actual benchmark line not supplied and no actual capacity claim. No production Action/permission/migration changes, no merge/deploy. Formal D-04 prerequisite for R2-005; D-10/D-11, tightening, corrections, representative performance/UAT/release remain open. See MAINTENANCE_R2_004C_REGRESSION_GATE.md.

## R2-005 — Vehicle document decision gate
- Preventive technical regression passed 919/8550; formal release gates open. D-04 agenda prepared for separate internal check and actual validity, document applicability, STNK milestones, renewal lineage, authorization and notifications. No schema/migration/runtime changes pending decisions. See MAINTENANCE_R2_005_DOCUMENT_DECISION_AGENDA.md.

## R2-005A — Document requirement and version schema
- User confirmed A–G, 11 Dec 2026; no formal GA sign-off. Five tables requirement/rule proposal/rule decision/document candidate/document decision. Four primary slots KIR, STNK registration, STNK annual, insurance. Independent decisions and composite same-requirement/maker FK, one accepted rule per date, nullable actual validity and paired exact UTC time/source zone, append-only lineage, no automatic activation or default rows. 12 schema cases passed, user reports 931/8694 (154.80s) on eeffda1. Check history/resolver B, transactional authorization/actions and private storage R2-006, reminders R2-007 still open. See MAINTENANCE_R2_005A_DOCUMENT_SCHEMA.md.

## R2-005B1 — Inspection history and pure document validity evaluator
- A lulus 931/8694. Two inspection tables + immutable models; optional same-requirement document, required same-requirement rule, independent one-final decision. Pure evaluator for trusted approved snapshots, date-only inclusive WIB and exact instant exclusive with source-zone date check, independent calendar check and validity status. Completed satisfactory/issues_found may reset check baseline after verification; unable_to_verify unknown; no validity extension. 7 schema cases + 40 unit cases passed, user reports 978/8871 (155.18s) on 9c8049b. B2 must resolve effective approved rules/lineage/check history with prospective rule handling; no Actions/HTTP/uploads/permissions/notifications. See MAINTENANCE_R2_005B1_CHECK_VALIDITY.md.

## R2-005B2 — Effective document monitoring resolver
- B1 lulus 978/8871. Current read-only resolver by profile/type, as-of approved evidence, prospective rules, strict accepted lineage, future renewal/gap and owner reconciliation, independent checks pinned to actual check-date rule, conflict/unknown reasons. 17 integration cases passed, user reports 995/8975 (207.03s) on 134b414. No permission/API/file write/migration changes. Conservative start-changing corrections and rule extensions pending operational SOP; R2-006 transactional Actions/storage and R2-007 notification remain open. See MAINTENANCE_R2_005B2_MONITORING_RESOLVER.md.

## R2-006A1 — Private document storage foundations
- B2 lulus 995/8975. Dedicated maintenance_private disk separate from local/public roots, no serve; one immutable primary file/version, same-requirement FK, size/MIME/hash metadata, append-only upload/download authorization/failure event. Actual-byte bounded inspection PDF/JPEG/PNG <=10 MiB, fileinfo, extension and basic markers/dimensions, SHA-256; not malware scanning. 6 schema + 9 inspection/config cases and SQLite hotfix passed, user reports 1011/9149 (195.28s) on 3694f17. No actual upload/download Action, route, grants, access audit emission or approval binding yet; A2 then B. See MAINTENANCE_R2_006A1_PRIVATE_STORAGE.md.

- A1 hotfix: user reported five SQLite DatabaseSeederTest failures before seeding on CHAR_LENGTH. SQLite uses length/hex/glob checksum predicate; MySQL unchanged. One additional SQLite constraint regression, full regression passed 1011/9149. No production migration rerun, seeder changes or reset.

## R2-006A2 — Authorized file Actions
- A1 lulus 1011/9149. Dedicated file view/upload/download permissions registered without grants; current global scope and active eligible account rechecked under shared asset/profile/requirement/version lock order. Maker-only pending upload, identical content replay after reauthorization, exclusive server key, verified exact bytes, metadata+audit transaction, known rollback compensation and conservative uncertain-commit retention. Authorized attachment read with bounded verified snapshot and audit before response, committed failure audit for existing metadata. 15 committed fixture integration cases passed per user: 1026/9379 (211.14s) on 47a4365. No HTTP routes or approval workflow, no malware scanner or formal tenant scope. See MAINTENANCE_R2_006A2_FILE_ACTIONS.md.

## R2-006B1 — Document rule workflow
- A2 lulus 1026/9379. Strict full config, atomic requirement creation and immutable proposal, global UUID fingerprint, independent approve/reject and replay, future WIB dates only, append after latest approved date even future, stale/inactive rejection allowed, no automatic grants. 15 domain integration cases passed per user: 1041/9498 (202.84s) on bc6549b. B2 document evidence/approval, B3 check workflow, B4 API, B5 concurrency/regression remain open. See MAINTENANCE_R2_006B1_RULE_WORKFLOW.md.

## R2-006B2 — Document evidence workflow
- B1 lulus 1041/9498. Explicit immutable candidates initial/renewal/correction for existing requirement, canonical UUID replay, owner snapshot, approved linear tail validation, independent approval with download permission, stored file/upload audit/hash verification, no validity extension or check reset. 15 committed fixture integration cases passed per user: 1056/9712 (216.55s) on 3296940. No HTTP routes or automatic grants. See MAINTENANCE_R2_006B2_EVIDENCE_WORKFLOW.md.

## R2-006B3 — Periodic document check workflow
- B2 lulus 1056/9712. Immutable check proposals, global UUID replay, independent decisions, effective rule and document evidence at actual WIB day (capped at recording time), no future proof or same-day/newer approved baseline replacement, continuity guard on exemptions, no expiry mutation. 16 committed fixture tests passed per user: 1072/9900 (161.46s) on a4dffa6. B4 APIs and B5 concurrency remain open. See MAINTENANCE_R2_006B3_CHECK_WORKFLOW.md.

## R2-006B4A — Document workflow REST API
- B3 lulus 1072/9900. Seventeen explicit routes in existing authenticated active-account maintenance group, strict shared FormRequest, existing Actions with locked authorization, 201/200 replay/409 conflict and framework 401/403/404/422. Requirement-scoped histories with exact status filter before pagination, explicit resource allowlists; list omits sensitive free text and document identity, detail includes for authorized document readers; no storage key/checksum/fingerprint. Private no-store on success/domain errors. 12 HTTP tests passed per user: 1084/10151 (180.56s) on 27bd8e6. B4B upload/download HTTP and monitoring, B5 concurrency remain open.

## R2-006B4B — Private file and monitoring REST API
- B4A lulus 1084/10151. Four authenticated routes (multipart upload, checksum verified download, file event history, current roster monitoring). Same Actions and policies; audit list requires download permission; HEAD download refused. All supported types per existing vehicle/heavy-equipment profile, missing requirements unknown, inactive included, independent validity/check filters before exact pagination, no secrets. 12 HTTP tests passed per user: 1096/10418 (186.25s) on 734cb33. B5 cross-process race and query budget gate pending. See MAINTENANCE_R2_006B4B_FILE_MONITORING_API.md.

## R2-006B5A — Document concurrency regression
- Eight independent PHP worker tests (nine paired races), committed MySQL purchasing_test fixtures, isolated shared local disk, start barrier, ID cleanup and RBAC/inventory count checks. Identical/different upload, upload vs approve/reject, competing rule/renewal/check approval, submission/decision replay. User reports 1104/10579 (243.50s) on cfe0bf6; B5B benchmark and final regression remain open. No application code or migration changes.

## R2-006B5B — Monitoring performance and final regression
- B5A lulus 1104/10579. Report-only batch resolver eager loads approved histories at the same as-of, correlated EXISTS for visible/pending documents; single-record resolver/Actions retain existing query path. Chunk 100 profiles, exact filter totals and stable order preserved. Existing resolver integration assertions compare full rows against batch; two additional parity edge cases and one 120-profile/480-slot benchmark (three scenarios, <=24 queries each, actual elapsed reported not asserted). User reports 1107/10737 (263.07s) on fd9b4a9; benchmark assertions passed, actual query/time lines not supplied. No migrations, grants, production or business rule changes. Formal GA/tenant/storage release gates remain open. See MAINTENANCE_R2_006B5B_MONITORING_REGRESSION.md.

## R2-007A — Preventive reminder signal projection
- R2-006 technical regression passed 1107/10737. Pure projection of trusted service and document resolver snapshots, stable semantic identity per owner/profile/subject/lifecycle/stage; no cadence, persistence or dispatch. 25 added unit cases passed per user: 1132/10802 (224.22s) on 245a213. Technical A gate passed; user approved A–F 11 Dec 2026, formal GA sign-off pending. See MAINTENANCE_R2_007A_REMINDER_SIGNAL.md.

## R2-007B — Preventive reminder history/config schema
- User confirmed A–F 11 Dec 2026. Five new append-only models/tables: versioned disabled-by-default company config, explicit GA mapping, scoped lifecycle signals, recipient/channel/repeat-slot delivery intents, signal/delivery events. Existing PIC history reused via composite FK. Natural and hash signal uniqueness; terminal/outcome slots, blocked recipient day dedupe, restrictive FKs. 12 MySQL integration cases passed per user: 1144/10947 (225.94s) on ab47de9. No inbox changes, scheduler, jobs, automatic grants, or dispatch. See MAINTENANCE_R2_007B_REMINDER_SCHEMA.md.

## R2-007C1 — Preventive reminder config publication
- B lulus 1144/10947. Dedicated config view/manage and receive permissions without grants, prospective version publication per company with explicit authorized GA mapping, same-date canonical replay, fresh publisher authorization, atomic rollback and current effective config selection. Enabled config requires at least one eligible GA; no auto assignment. Recipient requires existing global service/document read permissions and receive permission pending D-11. 12 integration tests passed per user: 1156/11073 (172.85s) on 82bb229. No HTTP routes, delivery intent, queue or scheduler. See MAINTENANCE_R2_007C1_CONFIG_WORKFLOW.md.

## R2-007C2 — Transactional reminder intent collection
- C1 lulus 1156/11073. Internal profile-scoped collector (no public trigger) locks Asset/Profile then shared Company, reads current effective config and actual service/document resolvers after 08:00 WIB, rechecks GA and latest effective PIC permissions, dedupes sources, persists semantic signal and recipient-specific immutable pending intent or blocked daily event. Repeat overdue/expired only 7 local calendar days after last sent, no backlog burst, pending/failed/suppressed block repeat. 13 integration tests passed per user: 1169/11202 (209.20s) on 8c88252. No queue/inbox event fabricated; C3 HTTP read/config and D dispatch remain open.

## R2-007C3 — Configuration and preventive reminder history REST API
- C2 lulus 1169/11202. Nine authenticated endpoints, existing config publication Action, separate history.view permission without grants, current effective config, historical signal/delivery/event allowlists, SQL terminal-first status projection and exact filters/pagination. No public collection/dispatch or inbox write. 12 HTTP integration tests passed per user: 1181/11397 (212.34s) on 68c58cd. D queue/scheduler and E regression remain open. See MAINTENANCE_R2_007C3_REMINDER_API.md.

## R2-007D1A — Atomic in-app database delivery
- C3 lulus 1181/11397. Internal delivery Action, global config switch off by default, current source/owner/config/recipient revalidation, deterministic per-intent UUID, database notification and attempt/sent ledger in one transaction, suppression and terminal replay. 16 integration tests passed per user: 1197/11587 (178.39s) on 622ac52; D1B isolated personal inbox API, D2 queue/retry, D3 scheduler/recovery, E concurrency still open. No production activation or Purchasing inbox changes.

## R2-007D1B — Personal Maintenance notification inbox
- D1A lulus 1197/11587. Three own-recipient endpoints, fresh receive authorization, sent ledger binding, exact unread filtering/pagination, idempotent read timestamps, isolated mark-all-read, safe historical serialization. 12 HTTP integration tests passed per user: 1209/11747 (231.34s) on 6fdb2cc. No changes to Purchasing controller, migrations, grants or automated dispatch. See MAINTENANCE_R2_007D1B_PERSONAL_INBOX.md.

## R2-007D2A — Bounded durable database delivery retry
- D1B lulus 1209/11747. Internal deliverWithRetry path validates nonterminal attempt ledger, pins max_attempts to original config, persists known write failures after nested savepoint rollback, backoff 60/300/900 seconds, revalidates before retries, terminal fail/suppression and replay. 13 integration tests passed per user: 1222/11856 (238.80s) on affa424. Unknown errors propagate; no queue adapter or scheduler yet. D2B queue handoff and infrastructure failures, D3 recovery, E concurrency remain open. See MAINTENANCE_R2_007D2A_DURABLE_RETRY.md.

## R2-007D2B — Database queue handoff and job adapter
- D2A lulus 1222/11856. Dedicated maintenance_reminders database connection/maintenance-reminders queue, after-commit initial handoff with atomic job row+queued event, bounded job transport budget, durable retry release, current revalidation, terminal replay, safe transport failure logging without fabricated terminal result. 13 integration tests passed per user: 1235/11982 (212.70s) on 7fcd29b. D3 scheduler/recovery and E true worker/concurrency gates open; no production worker or scheduler activation. See MAINTENANCE_R2_007D2B_QUEUE_HANDOFF.md.

## R2-007D3A — Guarded daily collection and pristine outbox recovery
- D2B lulus 1235/11982. Artisan maintenance:preventive-reminders and --pending-only, separate automation switch plus delivery switch, daily 08:00 WIB and five-minute pristine recovery schedule, common cache lock, per-record transactions and keyset chunks, failure isolation and nonzero exit. 11 integration tests passed per user: 1246/12106 (215.38s) on 396e5b5. D3B queued-orphan recovery, transport budget and operational shutdown, E committed concurrency/worker tests pending. No production activation. See MAINTENANCE_R2_007D3A_AUTOMATION.md.

## R2-007D3B — Bounded orphan queue recovery and operational stop
- D3A lulus 1246/12106. Separate opt-in orphan recovery, 900-second grace from last ledger event, exact database queue routing tag lookup, no redrive when active job or failed transport record exists, one persistent redrive per intent with atomic queue/audit insert, existing attempt validation and limits. 11 integration tests passed per user: 1257/12255 (220.32s) on 513bb59. Operational shutdown and restart SOP, no production activation. E committed worker/concurrency and throughput remain open. See MAINTENANCE_R2_007D3B_ORPHAN_RECOVERY.md.

## R2-007E1 — Committed concurrency and queue interruption regression
- D3B lulus 1257/12255. Eight MySQL tests with independently booted PHP processes, committed scoped fixtures, barrier synchronization, concurrent collection, handoff, duplicate handler, failed write vs success, orphan redrive, reservation exit and commit-before-ack exit, seven-day repeat. Target 1265 pending. No daemon kill/timing or failure-provider race proof; E2 performance and final review pending. No production activation. See MAINTENANCE_R2_007E1_CONCURRENCY.md.

- E1 hotfix: 1261 passed / 4 failed (12416 assertions, 249.12s) per user on 6d3c409. Restored R1 operational reminder worker and separated preventive worker filename; full regression passed per user: 1265/12450 (205.79s) on 64731b2. No production changes.

## R2-007E2 — Performance and final backend regression
- E1 hotfix lulus 1265/12450. Two MySQL benchmark tests with 120 actual collected signals (60 actual sent, 40 pending, 20 queued), exact filtered page/count checks, history/inbox statement budgets, 12 queued recovery candidates and one bounded redrive. Full regression passed per user: 1267/12720 (371.98s) on 4335a4c. Backend development complete; no activation or production capacity claim. See MAINTENANCE_R2_007E2_FINAL_REGRESSION.md. Formal production gates remain open.

## R2-008A — Provisional request intake schema
- R2-007 backend complete, 1267/12720. R2-001 A–F design preferences preserved, D-10/D-11/D-13 formal pending. Immutable original report, optional reported asset/owner, external source identity and scoped unique reference, independent submission idempotency key, guarded relations. 11 schema tests target 1278 pending. No status mutation, workflow API, external integration, grants or WO schema. See MAINTENANCE_R2_008A_REQUEST_INTAKE_SCHEMA.md.

- R2-008A hotfix: DatabaseSeederTest reported 5 failed/0 assertions (6.52s) due to SQLite-incompatible collation. Migration now uses SQLite BINARY/LENGTH while preserving original MySQL constraints. Two additional SQLite schema regression tests; full regression passed per user 1280/12837 (403.16s) on 141e6dd. No database reset or production migration required for successfully applied MySQL migration.

## R2-008B1 — Provisional pre-WO request transition ledger
- A hotfix lulus 1280/12837. Append-only transition rows, ordered review/decision/no-WO closure, recorded review asset/company scope, fail-closed state projection and provisional maker-checker guard. 10 MySQL/SQLite tests passed per user 1290/12922 (315.98s) on 9bf1406. No transition Action, API, grants, cancellation or WO. Formal D-10/D-11/D-13 pending. See MAINTENANCE_R2_008B1_TRANSITION_LEDGER.md.

## R2-008B2A — Provisional authorized local own-intake
- B1 lulus 1290/12922. Internal local own-intake Action, two permission definitions no grants, active eligible account, explicit global linked asset intake plus existing asset view permissions, text-only report otherwise, strict allowlist and server actor/owner/time, canonical fingerprint and authorized replay, rollback and duplicate conflict. 12 integration tests passed in full regression per user on 1569883. No public API, external/on-behalf intake, workflow mutation or production. See MAINTENANCE_R2_008B2A_LOCAL_INTAKE.md.

- R2-008B2A fixture hotfix: user reported 8 passed/4 failed (91 assertions, 3.31s) on 54c16e6 because existing asset view permission definitions were absent in testing. Register existing asset permissions in rollback fixture only; no production behavior or grants changed. Full regression passed per user: 1302/13029 (243.26s) on 1569883.

## R2-008B2B — On-behalf and Smart Salary intake decision review
- B2A hotfix lulus 1302/13029. Decision agenda A–F prepared: explicit delegated intake, preserve original external identity, trusted namespace registry, scoped access, replay/conflict and missing reference handling, original timestamp. Await user design confirmation; formal D-07/D-10/D-11/D-13 remain pending. Documentation only; no API, permission registration, role grants or source integration. See MAINTENANCE_R2_008B2B_DECISION_AGENDA.md.

## R2-009 — Provisional local request HTTP API and review
- Local intake/read HTTP API full regression passed per user: 1328 tests / 13239 assertions (237.77s). Review API implemented on de96d28; no formal GA approval or production activation. See MAINTENANCE_LOCAL_REQUEST_REVIEW.md.
- User reported focused review test 1 passed / 5 failed (21 assertions, 2.69s) on de96d28: maintenance.requests.review was missing in purchasing_test after the registration test rolled back. Apply the real review permission migration once inside each API test fixture before creating test actors; leave the standalone registration/no-role-grants test unchanged. No production Action, Policy, route, migration or grants changed. The actual review migration must still be applied to deployed/local databases. Full regression subsequently passed per user.

- Full regression passed per user: 1334 tests / 13287 assertions (290.97s) on 6a46caf. Local review API fixture hotfix verified by reported full regression. Formal GA decisions D-07/D-10/D-11/D-13, external/delegated intake, final tenant authorization, decision transitions, rollback/revocation and concurrency coverage remain open; no production approval.

## R2-009 — Provisional local request approval/rejection
- Baseline 1334/13287. Separate approve/reject permission definitions with global scope, independent checker, reviewed asset/owner revalidation, current locking ledger projection, append-only decisions, authorized replay and rollback tests. Full regression passed per user: 1345 tests / 13380 assertions (279.45s) on 0ee9f42. No production activation or role grants. No-WO closure, external/delegated intake, formal scope and true concurrency remain open. See MAINTENANCE_R2_009_REQUEST_DECISION.md.

## R2-009 — Provisional closure without Work Order
- Baseline 1345/13380. Explicit resolution permission, approved-only terminal closure, reason and resolution note, immutable original and approval, scope revalidation, locking projection and authorized replay. Full regression passed per user: 1356 tests / 13481 assertions (227.21s) on a6e59dc. No auto grants or production activation; cancellation/WO conversion, formal scope and true concurrency remain open. See MAINTENANCE_R2_009_REQUEST_RESOLUTION.md.

## R2-009 — Provisional pre-conversion request cancellation
- Baseline 1356/13481. Additive path CHECK migration, own requested cancellation and separate global non-owner officer cancellation before conversion, mandatory reason, immutable terminal event and authorized replay. Review uses locking history projection. 11 API + 1 SQLite test target 1368 pending. No role grants or production activation. WO conversion, external/delegated intake, formal scope and true concurrency remain open. See MAINTENANCE_R2_009_REQUEST_CANCELLATION.md.

- User reported focused Cancellation API 10 passed / 1 failed (106 assertions, 26.90s) on be3da8c. The inactive-asset cancellation returned HTTP 200, but the unchanged-master assertion compared an in-memory newly saved model with a database-hydrated row (nullable defaults, attribute order and boolean storage representation differed). Hotfix reads the before snapshot from the database too, preserving strict assertSame across all columns. No production Action, permission, schema or migration changed. Full regression passed per user: 1368 tests / 13583 assertions (272.50s) on 8f9dc25.

- Next: R2-010 provisional Work Order ERD/schema foundation; keep WO conversion/workflow, external/delegated intake, formal company/GA decisions and concurrency gates open.

## R2-010A — Provisional Work Order header and event schema
- Baseline 1368/13583. Header with generated unique non-cancelled request key (closed remains reserved, cancelled replacements retained), asset/company snapshot, guarded model and append-only event foundation with internal PIC, planned time and execution mode. 10 MySQL + 2 SQLite tests target 1380 pending. No conversion, API, status Actions, permission grants, evidence/cost, production or stock/meter effects. See MAINTENANCE_R2_010A_WORK_ORDER_SCHEMA.md.

- User reported full regression 1379 passed / 1 failed (13700 assertions, 242.48s) on 06510d4. Legacy intake schema test still asserted that maintenance_work_orders did not exist, which conflicts with intentional R2-010A schema addition. Hotfix preserves absence of mutable request status/approved_by, asserts absence of mutable work_order_id on request, asserts separate WO request_id, and verifies a new original intake has neither WO nor transition rows. No production code, schema, migration, or permission changed. All 12 added schema tests passed in the reported full run; Full regression passed per user: 1380 tests / 13710 assertions (251.82s) on 4ef1a90.

## R2-010B — Provisional Work Order current-history resolver
- Baseline 1380/13710. Fresh header and events, optional locking read, fail-closed chronology/path/header consistency, PIC execution identity, independent verification, rework history and terminal cancellation. Full regression passed per user: 1393 tests / 14086 assertions (286.81s) on cd0f619. No API, schema, permission grants or production activation. See MAINTENANCE_R2_010B_WORK_ORDER_STATE_RESOLVER.md.

- Next: provisional atomic approved-request conversion to draft WO with extended linked request ledger, shared parent locking, idempotency and explicit permissions. Replacement/cancellation, workflow, evidence, formal scope and multiprocess concurrency remain release gates.

## R2-010C — Provisional approved request conversion
- Baseline 1393/14086. Atomic first conversion to corrective draft WO, explicit global create permission, linked request event, shared parent lock, authorized replay, orphan fail-closed, migration rollback guard. Full regression passed per user: 1406 tests / 14225 assertions (225.74s) on 73783ff. Replacement/cancellation, WO workflow, evidence, formal scope and concurrency remain open. See MAINTENANCE_R2_010C_REQUEST_CONVERSION.md.

## R2-011A — Provisional Work Order read API
- Baseline 1406/14225. Explicit global WO view permissions, list/detail, bounded pagination, safe resource and linked history validation. Full regression passed per user: 1417 tests / 14363 assertions (412.36s) on c0b95e5. No standalone create or workflow mutation, no grants; assigned/per-PT scope, assignment and evidence remain open. See MAINTENANCE_R2_011A_WORK_ORDER_READ_API.md.

- Next: provisional linked WO assignment/reassignment, explicit permission and accountable active internal PIC (including vendor work), atomic event and header update, compatible request/WO projection, authorized replay, no reassignment after start. Final per-PT/assigned access, standalone creation, remaining workflow, evidence and multiprocess concurrency remain open.

## R2-011B — Provisional Work Order assignment/reassignment
- Baseline 1417/14363. Explicit dispatcher and PIC permissions, internal/vendor mode, UTC planned date, sequence precondition, immutable event and atomic cached status, linked request projection compatibility and historical replay. Full regression passed per user: 1429 tests / 14509 assertions (382.28s) on 7e24bd7. No auto-grants, assigned access, start, completion or production. See MAINTENANCE_R2_011B_WORK_ORDER_ASSIGNMENT.md.

- Next: provisional linked WO start and completion by the current authorized accountable PIC, explicit execution permissions, sequence preconditions, server timestamps, atomic status/event and compatible request projection. Completion result and evidence requirements must be separated from future verification and evidence upload; no automatic stock/meter/finance effects. Assigned/per-PT access, independent verification, replacement and multiprocess concurrency remain open.

## R2-011C — Provisional linked Work Order start and completion
- Baseline 1429/14509. Explicit scoped current PIC execution permissions, UTC event times, sequence precondition, immutable actual work/result with additive CHECK migration, atomic cached status, compatible request/WO projection and historical replay. Full regression passed per user: 1442 tests / 14712 assertions (263.59s) on ba685dd. No automatic grants, independent verification/closure, evidence, stock/meter/finance or production. See MAINTENANCE_R2_011C_WORK_ORDER_EXECUTION.md.

- Next: provisional independent verification, audited return for rework, and atomic linked request/WO closure. Inspect the current request-ledger constraints before designing additive closure history; maintain independent verifier, explicit permissions, sequence precondition, immutable completion attempts, current eligibility, idempotency and shared lock ordering. Evidence requirements, final PT scope, cancellation/replacement and multiprocess concurrency remain release gates.

## R2-011D — Provisional independent verification/rework/closure
- Baseline 1442/14712. Independent global verifier, sequence precondition, audited rework, atomic WO/request closure with paired ledger checks, preserved historical replay. Full regression passed per user: 1453 tests / 14840 assertions (353.86s) on a695d82. No automatic grants, replacement, standalone, mandatory evidence, production or stock/meter/finance effects. See MAINTENANCE_R2_011D_WORK_ORDER_VERIFICATION.md.

- Next: R2-011E provisional cancellation and replacement. Ordinary WO cancellation only before start (draft/assigned), reason and explicit permission; atomically return the linked request to approved while retaining cancelled WO and events. Extend request ledger and projection for multiple cancelled predecessors and at most one non-cancelled WO, preserving historical receipts. New replacement requires authorized conversion, active asset and unchanged reviewed owner. Standalone creation, evidence, final PT scope, formal approval and multiprocess concurrency remain release gates.

## R2-011E — Provisional Work Order cancellation/replacement
- Baseline 1453/14840. Pre-start cancellation, paired request return, repeated replacement ledger, history-preserving replay, unique live WO, dynamic closure and prior terminal actions. Full regression passed per user: 1465 tests / 14995 assertions (426.59s) on 3d1533b. No auto grants, stock issues, production, standalone or final scope. See MAINTENANCE_R2_011E_WORK_ORDER_CANCELLATION_REPLACEMENT.md.

## R2-012A — Provisional request/WO activity history API
- Baseline 1465/14995. Explicit audit permissions, safe paginated history, complete linked validation and immutable prior attempts. Full regression passed per user: 1476 tests / 15148 assertions (313.69s) on 2691326. Standalone creation deliberately deferred because R2-001 confirmed preferences exclude standalone authorization. Evidence and final scope still open. See MAINTENANCE_R2_012A_ACTIVITY_HISTORY_API.md.

## Scope audit — 15 December 2026
- See MAINTENANCE_SCOPE_AUDIT_2026-12-15.md. RPD alignment retained; execution depth/order and unresolved prerequisites require scope control. No new feature implementation in audit checkpoint. Proposed next priorities remain subject to business decisions; formal gates unchanged.

## Scope decision — CR-2026-SCOPE-01, 15 December 2026
- User directed Smart Salary aside while finishing R2. Manual Smart Salary entry, import and integration deferred from current MVP; R2-008B2B/R5-003 retained, FR-06 source gap explicit. Local on-behalf/standalone and formal GA/PT decisions still pending.

## R2-011F — Assigned Work Order read
- Baseline 1476/15148. Explicit assigned-only permission, existing provisional execution scope, active latest PIC only, no global read grant, validated linked resource, no original request ID, bounded page and no unverified total. Full regression passed per user: 1487 tests / 15274 assertions (312.76s) on d136568. See MAINTENANCE_R2_011F_ASSIGNED_WORK_ORDER_READ.md. Next minimal WO evidence then targeted R2-013. No production changes.

## R2-012B — Minimum private WO evidence
- Baseline 1487/15274. Optional append-only evidence, current active PIC upload, scoped read, reuse private storage/inspection, sequence FK, replay and compensation. Full regression passed per user: 1497 tests / 15410 assertions (308.16s) on d7216ee. No mandatory evidence gate or new workflow, Smart Salary remains deferred. See MAINTENANCE_R2_012B_WORK_ORDER_EVIDENCE.md. Next targeted R2-013.

## R2-013 — Targeted final technical regression
- Baseline 1497/15410. Review existing due/document/reminder/request/WO/evidence coverage. Full regression passed per user: 1503 tests / 15533 assertions (304.35s) on 87948e0. Six new tests covered: start vs cancel, replacement race, completion replay, close vs rework, evidence vs close, small assigned-page query budget. No feature/schema changes; external dedupe deferred with Smart Salary. See MAINTENANCE_R2_013_FINAL_TECHNICAL_REGRESSION.md. On green, technical checkpoint and R3 D-08/D-09/D-12 review; formal scope/UAT/release gates unchanged.

## R2 technical checkpoint / R3 entry
- Full regression passed per user: 1503 tests / 15533 assertions (304.35s) on 87948e0. R2-013 technical DoD met within current local-intake MVP. Formal GA/PT/standalone/on-behalf/evidence/UAT gates remain. Smart Salary external dedupe deferred. Next R0-007/R3-001 decision review, see MAINTENANCE_R3_001_DECISION_AGENDA.md. No implementation of inventory mutation until D-08/D-09/D-12 confirmed.

## R3-001 / R0-007 — User decision 15 December 2026
- D-08/D-09/D-12 approved without amendments. Formal GA and final PT/actor gates still open. No automated adjustment/PO, stock only via existing Inventory. See MAINTENANCE_R3_001_DECISION_AGENDA.md.

## R3-002 — Spare part schema foundation
- Baseline 1503/15533. Add immutable WO/SKU need, issue/return records, composite origin FK and nullable unique movement link. No API/permissions or stock changes. Full regression passed per user: 1510 tests / 15623 assertions (309.99s) on ad107af. See MAINTENANCE_R3_002_PART_SCHEMA.md. Next R3-003 after green.

## R3-003 — Inventory StockService physical handover
- Baseline 1510/15623. Explicit provisional issue permission, current linked in_progress WO, sequence/SKU/unit/PT/limit validation, exact partial issue, atomic stock movement, receipt-only replay and cancellation guard. Full regression passed per user: 1521 tests / 15744 assertions (461.54s) on c052a23. No endpoint or return implementation. See MAINTENANCE_R3_003_PART_STOCK_SERVICE.md. Next R3-004 after green.

## R3-004 — Part planning, issue and read API
- Baseline 1521/15744. Immutable no-reservation plan, existing StockService issue with nested identity, global/current-PIC scoped read, inventory movement filter and unit lock. Full regression passed per user: 1530 tests / 15869 assertions (446.51s) on 563a6e8 (fixture hotfix). Permission-only migration; no return or production. See MAINTENANCE_R3_004_PART_API.md. Next R3-005 after green.

## R3-005 — Physical spare part return
- Baseline 1530/15869 after fixture hotfix. Return linked to original issue, same PT/SKU, current status and explicit authorization, per-origin cap and net issue, positive InventoryLedger movement, historical replay. Full regression passed per user: 1539 tests / 16002 assertions (340.85s) on 4830cdb. No automatic reversal, no new schema, permission-only migration. See MAINTENANCE_R3_005_PART_RETURN_API.md. Next R3-006 ATK mapping after green.

## R3-006 — ATK mapping to Inventory
- Baseline 1539/16002. Explicit category flag default false, existing consumable SKU only, reuse category management and item read permissions/filters. Current master classification, no historical membership snapshot or stock changes. Full regression passed per user: 1545 tests / 16082 assertions (466.88s) on 3ee20fb. See MAINTENANCE_R3_006_ATK_MAPPING.md. Next R3-007 after green.

## R3-007 — ATK movement report
- Baseline 1545/16082. Read-only daily/date-range summary per SKU and movement details, selected PT, signed decimal, WIB boundaries, current classification, explicit inventory/report/global permissions. Full regression passed per user: 1552 tests / 16186 assertions (349.06s) on bd292ff. No balance writes or scheduler. See MAINTENANCE_R3_007_ATK_REPORT.md. Next R3-008 after green.

## R3-008 — Physical ATK count
- Baseline 1552/16186. Warehouse monthly/ad hoc count per PT/SKU, matching count audit without movement, discrepancy only via existing StockService::adjustTo, stale balance and replay guards, historical monthly read. Full regression passed per user: 1561 tests / 16298 assertions (407.10s) on 837d04c. Two migrations, no scheduler or grants. See MAINTENANCE_R3_008_ATK_COUNT.md. Next R3-009 after green.

## R3-009 — ATK low stock and manual procurement handoff
- Baseline 1561/16298. Explicit PT/SKU low-stock report, monthly/urgent proposal snapshot with stale stock validation and exact replay, manual Purchasing PO hint. No automatic PO, parallel approval, stock mutation or scheduler. Full regression passed per user: 1568 tests / 16400 assertions (350.37s) on 7eee103. See MAINTENANCE_R3_009_ATK_PROCUREMENT.md. Next R3-010 after green.

## R3-010 — Final targeted regression
- Baseline 1568/16400. Eight independent-worker stock races; verify caps, replay, paired movements, physical counts, close race and current balances. Full regression passed per user: 1576 tests / 16580 assertions (349.60s) on 740bc8a, 15 December 2026. Existing rollback tests and full Purchasing/Inventory regression required. No production code or migrations. See MAINTENANCE_R3_010_FINAL_REGRESSION.md. R4-001 loan SOP decision next after green.

## R3 technical closeout / R4-001
- All R3-001..010 technical checkpoints passed per user. 1576/16580 (349.60s), eight real MySQL races included. No production sign-off implied. D-05 vehicle loan A–F agenda prepared; await user design decisions before R4-002. D-10/D-11 formal scope remains unresolved; Smart Salary deferred.

## R4-001 / R4-002A — Vehicle loan foundation
- User approved A–F on 2026-12-15; note: sesuaikan sesuai rekomendasi kamu. Development decision only; formal GA/D-10/D-11 still pending. Baseline 1576/16580. Two additive migrations and immutable models, explicit scheduled windows, unique physical custody key, append-only events and KM/condition snapshots. Full regression passed per user: 1585 tests / 16682 assertions (349.76s) on 191e19d. No endpoint, permission grant or stock/meter changes. Employee PT entitlement unresolved; see MAINTENANCE_R4_002A_VEHICLE_LOAN_SCHEMA.md.

## R4-002B — Vehicle loan state resolver
- Baseline 1585/16682. Fresh header/ledger projection, strict sequence, independent actor, handover window, KM/condition, derived custody/late/expired flags and fail-closed invalid history. 12 tests target 1597 pending. No API or schema changes. Next explicit PT entitlement design before booking. See MAINTENANCE_R4_002B_VEHICLE_LOAN_STATE.md.

## R4-002C — Company scope foundation
Full regression passed per user: 1597 tests / 17099 assertions (687.44s) on e0fb35e. Append-only grant/revoke history, explicit independent scope administrator, loan policy, six tests target 1603. No API or automatic grants. See MAINTENANCE_R4_002C_COMPANY_SCOPE.md.

## R4-002D — Vehicle loan request/read API
Full regression passed per user: 1603 tests / 17149 assertions (582.71s) on de1610b. Five endpoints, six tests target 1609; no reservation or meter mutation. See MAINTENANCE_R4_002D_VEHICLE_LOAN_API.md.

## R4-002E — Vehicle loan decisions
Full regression passed per user: 1609 tests / 17192 assertions (552.02s) on fee282ee. Approval/rejection/cancellation, asset serialized half-open overlap checks, six tests target 1615. See MAINTENANCE_R4_002E_VEHICLE_LOAN_DECISIONS.md.

## R4-002F — Physical custody
Full regression passed per user: 1615 tests / 17246 assertions (478.58s) on 7504703. Handover/return API, immutable KM evidence, three tests target 1618 pending.

## R4-002G — Vehicle loan concurrency regression
Full regression passed per user: 1618 tests / 17280 assertions (464.74s) on 30b13d7. Three real MySQL worker races, target 1621 pending. Additional meter edge cases and release gates remain open.

Full regression passed per user: 1621 tests / 17331 assertions (374.16s) on fe8378a. Added overdue custody, competing returns and revoked borrower scope regression. Target 1624 pending.

Full regression passed per user: 1624 tests / 17369 assertions (361.51s) on 26ea00f. Added master odometer lower-bound and post-insert rollback tests. Target 1626 pending.

Full regression passed per user: 1626 tests / 17406 assertions (454.34s) on 5242943. Technical Vehicle Loan checkpoint closed; formal GA/PT release gates and scope administration interface remain open.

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
