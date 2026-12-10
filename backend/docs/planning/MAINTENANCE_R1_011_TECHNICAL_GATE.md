# MGA-R1-011 — Gate teknis R1

Baseline dilaporkan pengguna: 644 passed / 5959 assertions (92.81s) pada 9bd774e.
Hasil full regression dilaporkan pengguna pada 2026-12-09: **650 passed / 6044 assertions / 97.15s** pada f6410d3. Target 650 tercapai; 0 failed dilaporkan. Gate teknis lokal lulus, bukan verifikasi CI independen atau sign-off bisnis.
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
| Meter concurrency | 4 independent MySQL scenarios | Teruji lokal (full regression 650) |
| Meter audit rollback | 2 injected audit failure scenarios | Teruji lokal (full regression 650) |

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
Target suite terfokus 4 dan 16, full suite 650. Full suite lulus sesuai laporan pengguna; tidak ada laporan terpisah untuk durasi suite terfokus. Tidak ada migration, endpoint, role/grant production atau perubahan kode aplikasi.

## Gate bisnis dan release masih terbuka
- R1-010: aturan deadline/kalender/timezone/pengecualian kendaraan, definisi tepat waktu (measured_at vs created_at), PIC dan manual reminder harus disahkan. Preview tidak sama dengan overdue.
- D-01/D-10/D-11: klasifikasi, pemilik, hak akses per PT, role/permission dan sign-off GA. Existing global scope sementara bukan tenancy final.
- Reset/penggantian meter, koreksi historis lebih kompleks dan ABA expected-value (nilai kembali sama setelah perubahan) belum menjadi kontrak resmi. Concurrency yang diuji bukan bukti semua race; cross-GRN/transfer/classification race tetap backlog release risk.
- Audit salinan production, rekonsiliasi legacy, serial, registrasi non-GRN, backup/restore, migration review, UAT dan release gate SYNC-003 masih terbuka. Tidak deploy/main merge.
- R2-001 memerlukan D-10 dan D-13; tidak dimulai sebelum keputusan relevan tersedia. R1-011 gate teknis lokal telah lulus; R1 secara bisnis belum ditutup.

## Kemajuan pembahasan R1-010 — 9 Desember 2026
Rancangan kerja 16.00 WIB pada hari kerja, idle tetap input, pengecualian servis dengan alasan, input terlambat ditandai, reminder manual dan penundaan otomatis dicatat setelah pengguna mengizinkan lanjut. Kalender dasar kemudian dikonfirmasi pengguna: Senin–Sabtu, libur nasional tidak wajib (Minggu juga tidak wajib). Detail ketepatan dan acceptance cases adalah usulan tambahan; sumber/kelengkapan kalender, cuti bersama/libur internal, PIC, pengecualian dan sign-off masih terbuka. Pada 10 Desember 2026 pengguna mengonfirmasi ketepatan berdasarkan created_at asli, batas inklusif 16:00:00 WIB, input terlambat tetap diperbolehkan dan koreksi tidak menghapus status terlambat. Pengguna kemudian mengonfirmasi kondisi pengecualian, GA mengajukan dan petugas lain berizin menyetujui tanpa self-approval, awal wajib hari kerja berikutnya dan larangan retroaktivitas. Pengguna menambahkan bahwa hari kerja dapat diubah; Senin–Sabtu adalah konfigurasi awal. Kalender berversi efektif prospektif, scope, audit dan hak publikasi adalah usulan desain. Pengguna kemudian mengonfirmasi PIC per kendaraan, reminder manual GA wajib dicatat, pengelolaan kalender via permission khusus, kalender berbeda per PT, versi bertanggal efektif dan audit tanpa retroaktivitas. Keputusan inti rancangan tercatat; ERD/API proposal tersedia pada MAINTENANCE_R1_010_OPERATIONAL_CONTROL_DESIGN.md. Detail teknis, implementasi dan sign-off tetap pending. Lihat addendum MAINTENANCE_R1_010_OPERATIONAL_CONTROL.md. Tidak ada perubahan kode atau penutupan gate bisnis.

## Agenda keputusan sebelum implementasi R2

Status seluruh keputusan: PENDING, tidak ada persetujuan GA yang diasumsikan. Gunakan register D-01..D-13 existing dan MAINTENANCE_R1_010_OPERATIONAL_CONTROL.md sebagai sumber. Agenda ini mengurutkan diskusi, bukan menambah ID keputusan resmi.

| Urutan | Task/keputusan | Hal yang harus dipastikan | Bukti penutupan |
|---|---|---|---|
| 1 | MGA-R1-010 | Jam cutoff, zona waktu, hari kerja/libur, kendaraan tidak beroperasi/servis/baru, measured_at vs created_at, PIC dan jalur reminder manual; frekuensi meter alat berat bila relevan | Aturan tertulis dan contoh tepat waktu, belum jatuh tempo, terlambat dan pengecualian |
| 2 | MGA-R0-004 / R0-005: D-01 | Validasi kategori kendaraan, alat berat, kantor, bangunan/fasilitas; ATK di Inventory; perlakuan aset historis/non-GRN | Daftar aset/SKU nyata dan kategori yang disetujui |
| 3 | MGA-R0-005: D-10 | Aktor pemohon, GA, teknisi, approver; permission per aksi dan akses koreksi; hak registrasi | Matriks aktor/action dan batas approval |
| 4 | MGA-R0-005: D-11 | PT pembeli sebagai pemilik vs lokasi transfer; hak baca/tulis lintas PT; default_company_id bukan grant | Matriks aktor-PT, contoh transfer dan akses ditolak |
| 5 | MGA-R0-006 / R2-001: D-13 | Request dari Smart Salary, apakah wajib menjadi WO atau dapat ditutup tanpa WO; alur approval, reject, cancel, completion | SOP request/WO dan state diagram disahkan bersama D-10 |
| 6 | MGA-R0-006: D-02/D-03/D-04 | Makna maksimum 10.000 KM, servis alat berat dua bulan atau meter, jadwal cek dokumen vs expiry | Rumus dan contoh kasus yang disetujui sebelum fitur terkait |

Preferensi D-01/D-10/D-11 tanggal 24 November 2026 tetap rancangan sementara; jangan mengubahnya menjadi APPROVED tanpa nama/jabatan penyetuju, tanggal, bukti dan task terdampak. Jika keputusan berbeda dari implementasi R1, catat CR dan lakukan regression sebelum menutup gate. Release gate SYNC-003, audit data production dan UAT tetap terbuka.

## Reopened R1 technical gate — 10 December 2026
A1–F2 implemented and user-reported full regression 789 passed / 7310 assertions (113.45s) on 53acc05. Operational Control core rules confirmed in project discussion; formal GA sign-off still absent. F3 adds request-local calendar memo, permission registration without grants and performance/security tests. User reports 792 passed / 7349 assertions (125.16s) on 89e0230. Local technical regression gate A1–F3 passed; actual benchmark metrics not supplied, capacity and formal GA/release acceptance remain pending. Prior 650-test gate did not cover these additions. See MAINTENANCE_R1_010F3_RELEASE_REVIEW.md. Master TODO remains unchecked until relevant gates are satisfied.
