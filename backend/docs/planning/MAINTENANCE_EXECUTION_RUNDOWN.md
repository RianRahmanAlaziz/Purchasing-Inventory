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
- MGA-R1-009: API meter, audit dan guard mode diimplementasikan; TEST PENDING. Baseline tetap 620.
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
| MGA-R1-009 | API meter, history/latest, koreksi audit, kronologi, meter mode guard | Implemented, test pending |
| MGA-R1-010 | Operational control, definisi overdue disetujui, manual reminder | TODO |
| MGA-R1-011 | R1 final, tests dan dokumentasi | TODO |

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

## Quality gate
Satu task/paket dependensi per iterasi. Review source, migration baru saja, positive/negative/401/403/409/422, audit/lock/idempotensi bila relevan, regression, update baseline dan commit. Perubahan kebutuhan melalui CR. Frontend dan integrasi eksternal ditunda.

## Next
Jalankan php artisan test --filter=MaintenanceMeterReadingApiTest, php artisan test --filter=MaintenanceVehicleProfileApiTest, lalu php artisan test pada purchasing_test secara serial. Target sementara 634 tests (620 + 14), bukan hasil runtime. Setelah lulus lanjut MGA-R1-010 dengan definisi overdue yang disetujui; release gate SYNC-003 tetap terbuka.
