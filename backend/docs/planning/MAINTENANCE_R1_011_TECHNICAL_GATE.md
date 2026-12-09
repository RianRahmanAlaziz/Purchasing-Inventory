# MGA-R1-011 — Gate teknis R1

Baseline dilaporkan pengguna: 644 passed / 5959 assertions (92.81s) pada 9bd774e.
Target setelah perubahan: 650 tests (644 + 6). Belum terverifikasi runtime.
Dokumen ini melengkapi Master TODO dan Execution Rundown, bukan persetujuan GA.

## Cakupan verifikasi
| Area | Bukti yang tersedia | Status |
|---|---|---|
| Master asset, klasifikasi, registration, link | Feature test schema/API, SYNC-001..002G | Teruji baseline |
| Role, permission, global scope | API tests 401/403; request field spoof protection | Teruji baseline; D-10/D-11 belum final |
| Data PT | Owner vs location, cross-PT GRN/transfer; filter | Teruji baseline; isolasi akses per PT final belum ada |
| Registrasi asset | 3 independent MySQL concurrency + late unique conflict rollback | Teruji SYNC-003 |
| Profil dan mode | Validation, audit, guard perubahan mode | Teruji baseline |
| Meter API | 14 feature tests, chronology/duplicate/forbidden, audit koreksi, nested profile scope | Teruji baseline |
| Operational control | 10 feature tests coverage read-only, timezone, filter, boundary | Teruji baseline; overdue belum disahkan |
| Meter concurrency | 4 independent MySQL scenarios | Implemented, test pending |
| Meter audit rollback | 2 injected audit failure scenarios | Implemented, test pending |

## R1-011 test baru
- Dua input pada timestamp ekuivalen: 201/409, satu reading dan satu audit.
- Dua nilai pada waktu berbeda namun kronologi saling bertentangan: 201/422, hanya satu tersimpan.
- Dua koreksi dari expected value yang sama ke nilai berbeda: 200/409, satu audit koreksi dan nilai final konsisten.
- Input pertama bersamaan dengan perubahan mode yang tidak kompatibel: hasil akhir harus kompatibel; salah satu aksi ditolak (201/409 atau 422/200).
- Simulasi exception ketika membuat audit: record baru beserta audit rollback, natural key bisa dicoba kembali; koreksi juga rollback value, actor dan metadata. Listener test dipasang pada clone dispatcher dan dipulihkan di finally.

Worker menjalankan Action/Gate langsung dengan status hasil dipetakan untuk assertion, bukan request HTTP. Barrier menyamakan waktu mulai tetapi tidak menjamin urutan interleaving tertentu. Tidak memakai DB transactions trait pada concurrency; fixture di-commit dan dibersihkan berdasarkan ID sendiri. Role baru dan permission yang dibuat fixture dihapus, daftar ID RBAC sebelum/sesudah diperiksa, stock table counts harus tetap sama. Hanya purchasing_test, jalankan serial, jangan berbagi database test dengan suite lain.

## Perintah
```bash
php artisan test --filter=MaintenanceMeterReadingConcurrencyTest
php artisan test --filter=MaintenanceMeterReadingApiTest
php artisan test
```
Target 4, 16 dan 650 passed. Tidak ada migration, endpoint, role/grant production atau perubahan kode aplikasi.

## Gate bisnis dan release masih terbuka
- R1-010: aturan deadline/kalender/timezone/pengecualian kendaraan, definisi tepat waktu (measured_at vs created_at), PIC dan manual reminder harus disahkan. Preview tidak sama dengan overdue.
- D-01/D-10/D-11: klasifikasi, pemilik, hak akses per PT, role/permission dan sign-off GA. Existing global scope sementara bukan tenancy final.
- Reset/penggantian meter, koreksi historis lebih kompleks dan ABA expected-value (nilai kembali sama setelah perubahan) belum menjadi kontrak resmi. Concurrency yang diuji bukan bukti semua race; cross-GRN/transfer/classification race tetap backlog release risk.
- Audit salinan production, rekonsiliasi legacy, serial, registrasi non-GRN, backup/restore, migration review, UAT dan release gate SYNC-003 masih terbuka. Tidak deploy/main merge.
- R2-001 memerlukan D-10 dan D-13; tidak dimulai sebelum keputusan relevan tersedia. R1-011 dapat dicatat sebagai gate teknis lokal setelah 650 lulus; R1 secara bisnis belum ditutup.
