# MAINTENANCE EXECUTION RUNDOWN — Addendum Master TODO v1.3

Tanggal: 2026-12-09 | Branch: feat/maintenance-backend | Laravel 13 / MySQL
Sumber: MAINTENANCE_BACKEND_MASTER_TODO.md dan register D-01..D-13.
Semua keputusan bisnis GA tetap pending sampai ada sign-off.

## Baseline
- SYNC-001: c7f96b0, laporan pengguna 590 passed / 5320 assertions.
- SYNC-002A: development lokal 5 item consumable; OfficeAsset, MaintenanceAsset, profil dan meter kosong. Bukan audit production.
- SYNC-002B/C: 0ad3b1a, nullable unique office_asset_id, relasi model, 598 passed / 5368 assertions dilaporkan pengguna.
- SYNC-002D/E: dc96642 + dc5e582, laporan pengguna 604 passed / 5421 assertions (91.44s). Replay JSON dinormalisasi tanpa mengabaikan nilai/tipe/list order.
- SYNC-002F: guard integritas ditambahkan; TEST PENDING. Baseline tetap 604 sampai hasil runtime dikonfirmasi.
- R1-001..008 fondasi teknis tersedia, bukan sign-off; R1-005 direvisi dalam SYNC-002.

## Urutan eksekusi
| ID | Scope / acceptance criteria | Status |
|---|---|---|
| SYNC-001 | Merge main, full regression | Teruji lokal |
| SYNC-002A | Audit data lokal | Selesai |
| SYNC-002B/C | ERD link, migration, nullable unique FK restrict | Teruji lokal |
| SYNC-002D | Eligibility office_asset + flag, kandidat per unit, sumber valid, RBAC | Teruji lokal |
| SYNC-002E | ID OfficeAsset eksplisit, kode dan ordinal asli, lock, quota, replay, no stock mutation | Teruji lokal |
| SYNC-002F | Proteksi koreksi GRN, perubahan jenis/flag, data lama, Company | Implemented, test pending |
| SYNC-002G | PT pembeli tetap pemilik (usulan D-11); lokasi Inventory, transfer | TODO |
| SYNC-003 | Concurrency, rollback, RBAC, regression, audit data production | TODO |
| MGA-R1-009 | API meter, history/latest, koreksi audit, kronologi, meter mode guard | TODO |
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

## Quality gate
Satu task/paket dependensi per iterasi. Review source, migration baru saja, positive/negative/401/403/409/422, audit/lock/idempotensi bila relevan, regression, update baseline dan commit. Perubahan kebutuhan melalui CR. Frontend dan integrasi eksternal ditunda.

## Next
Jalankan php artisan test --filter=Maintenance dan php artisan test pada purchasing_test. Target sementara 612 tests (604 + 8), bukan hasil terverifikasi. Jika lulus lanjut SYNC-002G.
