# Maintenance — Release Runbook

Baseline: `feat/maintenance-backend`, commit `6e04fad`, 18 Desember 2026.

## 1. Status dan batas release

- [x] Regresi lokal dilaporkan: 1.686 test lulus (17.870 assertions).
- [x] CI Laravel dan security audit dilaporkan lulus.
- [x] Inventaris 150 route Maintenance tersedia di `docs/maintenance-routes.json`.
- [x] Referensi API berbasis source tersedia di `docs/MAINTENANCE_API_CONTRACT.md`.
- [ ] Uji migrasi terhadap salinan database production pada staging.
- [ ] Verifikasi backup, restore database, file privat, dan konsistensinya.
- [ ] Verifikasi eksekusi scheduler, queue worker, dan pengiriman notifikasi terkontrol.
- [ ] Uji smoke API di staging dengan RBAC dan isolasi PT.
- [ ] Persetujuan release serta aktivasi feature flag bertahap.

CI yang lulus tidak sama dengan production readiness yang telah diverifikasi. Jangan merge ke production atau menjalankan deployment hanya berdasarkan dokumen ini. Prosedur berikut adalah usulan operasional teknis, bukan perubahan aturan bisnis manual.

## 2. Pemeriksaan lokal sebelum release

Dari root repository:

```bash
git fetch origin
git status --short
git log -1 --oneline HEAD
git log -1 --oneline origin/feat/maintenance-backend
git log -1 --oneline origin/production
git rev-list --left-right --count origin/production...origin/feat/maintenance-backend
git diff --check origin/production...origin/feat/maintenance-backend
```

Pastikan working tree bersih, revisi kandidat diketahui dan CI terbaru lulus untuk revisi tersebut. Tinjau perubahan lintas modul dan migration terhadap production, bukan hanya terhadap commit sebelumnya.

Dari `backend/` di mesin pengembangan:

```bash
php -v
composer validate
composer audit --locked
php artisan migrate:status
php artisan migrate --env=testing
php artisan test
php artisan route:list --path=api/v1/maintenance --json
```

Sebelum migrate atau test, pastikan konfigurasi testing benar-benar memakai database terpisah (misalnya `purchasing_test`), bukan database operasional. Jangan gunakan konfigurasi cache production untuk testing. Jumlah test yang diharapkan mengikuti kandidat terbaru; baseline 1.686/17.870 bukan ambang maksimum.

## 3. Persiapan staging yang terisolasi

Gunakan salinan kode kandidat yang persis sama dengan commit release, PHP/MySQL setara production, dan dependency dari lockfile. Jangan mengubah database production.

- Buat database, akun database, penyimpanan file, queue dan cache yang terpisah. Gunakan akses terbatas; batasi akses ke data salinan dan sanitasi sesuai kebijakan.
- Pastikan backup database production dan file terkait berasal dari snapshot yang konsisten (koordinasikan penghentian writer atau snapshot yang konsisten oleh operator).
- Backup file privat `storage/app/private`, `storage/app/maintenance-private`, file publik `storage/app/public`, serta disk/volume tambahan sesuai konfigurasi aktual. Lindungi backup, verifikasi checksum, catat timestamp dan commit.
- Simpan konfigurasi dan APP_KEY secara aman. Pertahankan key yang diperlukan untuk memulihkan data terenkripsi, jangan menampilkan kredensial dalam log atau Git.
- Uji restore database dan file hanya ke staging yang terisolasi. Catat durasi restore dan hasil pemeriksaan. Jangan restore ke production tanpa prosedur pemulihan yang disetujui.
- Nonaktifkan semua akses ke SMTP, webhook, maupun layanan eksternal production dari staging. Gunakan mail sink/alamat uji terkontrol. Jangan jalankan worker atas queue yang ikut ter-restore sebelum queue diperiksa dan diisolasi.

Feature flag awal staging (di konfigurasi staging, bukan production):

```dotenv
APP_ENV=staging
APP_DEBUG=false
ASSET_CONFLICT_GUARD_ENABLED=false
MAINTENANCE_PREVENTIVE_REMINDER_AUTOMATION_ENABLED=false
MAINTENANCE_PREVENTIVE_REMINDER_DELIVERY_ENABLED=false
MAINTENANCE_PREVENTIVE_REMINDER_ORPHAN_RECOVERY_ENABLED=false
```

Queue dan jadwal dari salinan database dapat berisi pekerjaan nyata. Isolasi queue dan data penerima sebelum memulai worker. Pastikan URL, CORS, cookie, database, filesystem dan layanan eksternal tidak mengarah ke production. Jangan pernah mempublikasikan direktori privat Maintenance.

## 4. Migrasi dan audit data staging

Jalankan dari `backend/` staging setelah backup/restore sukses dan konfigurasi database diperiksa:

```bash
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
composer check-platform-reqs --no-dev
php artisan config:clear
php artisan migrate:status
php artisan inventory:audit
php artisan maintenance:audit --verify-files
php artisan migrate --pretend
php artisan migrate --force --no-interaction
php artisan migrate:status
php artisan inventory:audit
php artisan maintenance:audit --verify-files
php artisan queue:failed
php artisan schedule:list
```

Audit Maintenance sebelum migrasi bergantung pada ketersediaan schema saat ini: bila command tidak dapat berjalan karena tabel Maintenance belum ada, dokumentasikan kondisi tersebut; audit Inventory dan audit pascamigrasi tetap wajib. Hentikan bila ada error migrasi, integrity violation, file hilang, atau inkonsistensi lain yang belum dijelaskan. `--pretend` hanya preview SQL yang dapat ditampilkan, bukan jaminan migrasi aman.

Bandingkan hasil inventaris sebelum/sesudah: saldo, stock movement, keterkaitan aset, kepemilikan/lokasi PT, histori approval, ledger event dan referensi dokumen. Catat hasil audit beserta exit code (target 0). Jangan menghapus tabel atau data operasional untuk membuat audit lulus.

## 5. Smoke test API (staging)

Gunakan pengguna uji yang memang diberikan permission relevan. Jalankan kasus melalui route dalam inventaris JSON dan referensi kontrak. Gunakan aset/data uji yang terisolasi; jangan memutasi transaksi asli dalam salinan database untuk simulasi.

| Area | Kriteria lulus |
|---|---|
| Auth dan user aktif | Tanpa token ditolak; akun nonaktif ditolak; role/permission tidak sesuai tidak dapat melakukan operasi. |
| Scope PT | Pengguna PT A tidak dapat membaca, mengubah, mengunduh, atau mengakses laporan PT B tanpa otorisasi yang sah. |
| Idempotensi | Replay payload/key identik tidak menciptakan mutasi ganda; payload berbeda dengan key sama ditolak pada aksi yang mendukung idempotensi. |
| Asset conflict guard | Setelah aktivasi flag di staging, bentrok peminjaman yang disetujui, work order dan perpindahan aset ditolak sesuai aturan; stok dan event tidak berubah pada transaksi gagal. |
| Disposal aset | Approval dan eksekusi sesuai otorisasi dan status; no self-approval bila aksi mensyaratkannya; aset/ledger terjaga, tanpa mutasi ganda. |
| Facility checks | Jadwal dan pencatatan hasil sesuai scope, status dan periode; aksi terlarang ditolak. |
| Building rental | Data sewa, dokumen dan histori hanya tersedia kepada aktor yang berwenang; file tidak dapat diakses lewat URL storage publik. |
| Dashboard GA dan audit | Agregasi dan ekspor mengikuti scope PT, filter dan izin; hasil cocok dengan data sumber. |
| Integrasi ERP | PO, GRN, distribusi, aset, pembayaran dan stok tetap mengikuti flow yang berlaku. Jalankan kembali audit setelah simulasi mutasi. |

Uji kasus positif, negatif dan pengulangan. Gunakan test suite kandidat untuk memverifikasi detail HTTP status, schema dan transaksi. Jangan menganggap status error seragam di semua endpoint.

## 6. Scheduler, queue dan pengingat

Periksa konfigurasi aktual: `config/maintenance.php`, `config/queue.php`, `config/asset_integration.php`, `routes/console.php`.

Default flag automation, delivery, orphan recovery dan asset conflict guard adalah false. Pada baseline, jadwal reminder harian (08.00 WIB) dan proses pending (setiap lima menit) dikondisikan oleh automation dan delivery. Jadwal terdaftar saja tidak membuktikan bahwa cron aktif.

- Verifikasi PHP CLI dengan `command -v php` dan `php -v`.
- Periksa cron/runner yang telah ada. Jangan buat duplikat scheduler atau worker di Hostinger.
- Contoh cron berikut memerlukan penggantian kedua path dan penyesuaian logging berdasarkan host aktual:

```cron
* * * * * cd /ABS/PATH/backend && /ABS/PATH/php artisan schedule:run >> storage/logs/scheduler-cron.log 2>&1
```

- Pastikan log dapat ditulis, dirotasi dan tidak berisi token/kredensial.
- Verifikasi worker database queue dengan job uji yang tidak mengirim ke penerima nyata. Cek nama queue yang digunakan dan parameter pemrosesan. Default `DB_QUEUE_RETRY_AFTER` 90 detik; timeout worker harus lebih kecil daripada `retry_after`, dengan waktu cukup bagi job normal.
- Uji restart worker setelah perubahan kode/config. `queue:restart` meminta worker berhenti secara graceful; mekanisme supervisor/cron yang menjalankannya kembali harus tersedia.
- Aktifkan flag automation dan delivery hanya dalam staging dengan pengiriman yang terisolasi. Uji ketepatan jadwal, replay/duplikasi, histori pengiriman dan kegagalan. Uji orphan recovery terpisah sebelum mengaktifkannya.
- Jangan menjalankan `queue:retry all` tanpa pemeriksaan penyebab kegagalan dan idempotensi masing-masing job.

## 7. Rencana deployment production (belum dijalankan)

Hanya setelah semua gate staging lulus dan release disetujui:

1. Tentukan SHA release, jendela maintenance, PIC deploy, PIC database, dan PIC verifikasi.
2. Siapkan kode/dependency kandidat tanpa mengganti kode aktif sebelum waktunya. Verifikasi PHP CLI, extension dan akses filesystem.
3. Koordinasikan penghentian writer lainnya (API, job, scheduler, integrasi eksternal) secara aman pada jendela maintenance. Mode maintenance Laravel saja tidak menjamin semua writer berhenti.
4. Buat backup terakhir yang konsisten dan verifikasi kesiapan restore. Ingat DDL MySQL dapat melakukan implicit commit; jangan mengasumsikan satu transaction melindungi seluruh migrasi.
5. Terapkan release menggunakan mekanisme deployment server yang disetujui. Periksa `APP_ENV=production`, `APP_DEBUG=false`, HTTPS, CORS, secret dan database tujuan. Pertahankan feature flag yang disetujui; jangan otomatis mengaktifkan fitur baru.
6. Pada kandidat production yang benar, lakukan:

```bash
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
composer check-platform-reqs --no-dev
php artisan config:clear
php artisan migrate:status
php artisan migrate --force --no-interaction
php artisan migrate:status
php artisan inventory:audit
php artisan maintenance:audit --verify-files
php artisan optimize
```

7. Periksa log, failed jobs, storage privat dan endpoint read-only dengan akun berizin. Jika lolos, pulihkan akses dan mulai kembali proses worker/scheduler sesuai prosedur host. Restart worker yang sudah berjalan agar memuat konfigurasi/kode terbaru: `php artisan queue:restart`. Apabila menggunakan `artisan down`, jalankan `artisan up` sesuai keputusan PIC setelah pemeriksaan.
8. Aktifkan `ASSET_CONFLICT_GUARD_ENABLED` secara terpisah setelah audit data dan uji lintas modul berhasil. Mutasi disposal membutuhkan guard aktif pada baseline. Aktifkan reminder/recovery hanya setelah kesiapan scheduler, queue, penerima notifikasi dan persetujuan telah diverifikasi. Rebuild cache konfigurasi dan restart worker setelah perubahan flag; catat perubahan.
9. Pantau error aplikasi, kinerja query, backlog queue, kegagalan notifikasi dan integrity audit. Jangan catat data sensitif di hasil smoke test.

### Jika gagal

Hentikan rollout/aktivasi flag. Pertahankan integritas database, simpan log yang sudah disanitasi, dan eskalasi ke PIC. Tentukan apakah patch lanjutan atau pemulihan backup diperlukan berdasarkan dampak schema/data dan tulisan sejak backup terakhir. Rollback kode belum tentu kompatibel dengan schema baru. Jangan menjalankan `migrate:fresh`, `migrate:refresh`, `db:wipe`, `key:generate`, rollback migrasi atau restore production secara otomatis.

## 8. Checklist persetujuan

- [ ] SHA release dan CI terbaru tercatat.
- [ ] Backup + restore staging berhasil, checksum dan waktu pemulihan tercatat.
- [ ] Migrasi staging selesai tanpa kehilangan data.
- [ ] Audit inventory dan maintenance pascamigrasi bersih.
- [ ] Smoke test RBAC, antar-PT, dokumen privat, idempotensi, serta integrasi lulus.
- [ ] Scheduler dan queue benar-benar dieksekusi di staging; tidak sekadar terdaftar.
- [ ] Prosedur recovery, pemantauan dan feature flag disetujui.
- [ ] PIC berwenang menyetujui release production.

## Referensi implementasi

- [config/asset_integration.php](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/config/asset_integration.php)
- [config/maintenance.php](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/config/maintenance.php)
- [config/filesystems.php](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/config/filesystems.php)
- [config/queue.php](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/config/queue.php)
- [routes/console.php](https://github.com/RianRahmanAlaziz/Purchasing-Inventory/blob/6e04fad5a00ea1a8fafe6bd1b95627db681d1cd7/backend/routes/console.php)
- Dokumentasi Laravel: [Deployment](https://laravel.com/docs/13.x/deployment), [Queues](https://laravel.com/docs/13.x/queues), [Scheduling](https://laravel.com/docs/13.x/scheduling).

Runbook ini belum dieksekusi di staging/production. Path host, metode backup/restore, akun, scope dan target pengiriman uji harus disesuaikan dengan infrastruktur aktual sebelum pelaksanaan.
