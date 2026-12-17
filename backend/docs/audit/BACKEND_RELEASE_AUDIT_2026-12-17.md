# ERP Backend — Final Audit & Release Gate (17 Desember 2026)

> **Status: NOT READY FOR BACKEND FREEZE / PRODUCTION RELEASE.**
> Audit ini berbasis pembacaan source GitHub pada `feat/maintenance-backend` SHA `faa1417cc17d6b7995aa4fe56b33c7c337c0ce71`. Bukan audit line-by-line atas seluruh 1.320 entri, bukan hasil pengetesan live MySQL, dan bukan validasi data production. Hasil `1641 passed / 17455 assertions` adalah laporan pengujian pengguna, belum direproduksi pada commit audit ini.

## Inventaris terverifikasi

- Laravel 13 / PHP ^8.3, Sanctum, Spatie Permission, Eloquent; source dipisah `backend/app/Domain`, `Http`, `database/migrations`, `tests`.
- Git tree berisi 133 migration, sekitar 184 entri `backend/tests`, route API v1, queue job preventive reminders dan scheduler pada `routes/console.php`. Angka ini menghitung entri direktori juga, bukan jumlah tes atau jaminan coverage.
- Domain yang ada: Authentication/Authorization, Supplier, Purchasing PO/Order/GRN, Inventory/Item, Distribution, Finance, Document, Asset, Maintenance, Company/Employee.
- Route `/api/v1` memakai `auth:sanctum` dan `EnsureActiveAccount`; sebagian route diproteksi permission middleware/can; controller/action Maintenance lainnya perlu pemeriksaan individual.
- `StockService` memegang mutasi GRN, distribusi, adjustment, dan parts; terdapat `DB::transaction`, row locks dan replay-check pada jalur yang diperiksa. Ini bukan bukti universal bahwa seluruh jalur aman saat race.
- Private file maintenance menggunakan disk `maintenance_private` (serve=false). Invoice/dokumen memakai disk `local` yang berakar di `storage/app/private`, dengan download melalui controller dan permission pada route yang diperiksa.
- GH Actions `backend-tests.yml` menguji Laravel pada PHP 8.4 + MySQL 8, migrate database `purchasing_test`, dan `php artisan test`. Sebelum perbaikan di branch audit, trigger push hanya `main`; tidak ada workflow run yang terdaftar untuk branch `feat/maintenance-backend` saat pemeriksaan ini.

## Temuan / risiko dengan prioritas

| ID | Prioritas | Bukti | Dampak dan gate |
|---|---|---|---|
| CI-01 | P1 | `.github/workflows/backend-tests.yml` hanya mendengarkan push `main`; GH Actions API mengembalikan nol run untuk branch fitur | **Diperbaiki di branch audit**: aktifkan push untuk `feat/maintenance-backend` dan `audit/**`. Tetap perlu run berstatus success pada commit kandidat release. |
| ASSET-01 | P0 release | `config/asset_integration.php` menetapkan `conflict_guard_enabled=false`; `AssetConflictGuard` mendokumentasikan belum diaktifkan sampai reciprocal workflow coverage lengkap | Jangan klaim transfer/distribution/loan/WO/disposal lintas modul terproteksi end-to-end. Audit semua outer transaction, lock order, replay dan MySQL parallel races, baru aktifkan guard + tes. |
| ASSET-02 | P0 release | `MAINTENANCE_R4_004A_INTEGRATION_DESIGN.md` menyebut disposal R4-005 sebagai tahap berikutnya; dokumen compatibility audit menyatakan belum ada SOP final untuk cakupan GA/PT | Selesaikan implementasi & acceptance bisnis yang disetujui; jangan menyisipkan aturan ownership/custody baru diam-diam. |
| RBAC-01 | P0 release | `MAINTENANCE_BACKEND_MASTER_TODO.md` masih mencatat D-01, D-10, D-11, D-13 dan formal sign-off sebagai pending | Tidak bisa melakukan freeze sebelum matriks per-PT/GA dan keputusan business gate ditutup. Lakukan negative tests untuk 401, 403, cross-PT, ownership, actor spoofing, dan dokumen. |
| PROD-01 | P0 release | Source GitHub tidak menyediakan observasi DB, scheduler, queue worker, backup, runtime env dan restore production | Diperlukan preflight dan bukti runtime dari lingkungan target, tanpa menyalin rahasia ke dokumen. |
| DOC-01 | P1 | `backend/README.md` masih template bawaan Laravel; dokumentasi GA terdiri dari draft per-iterasi | Buat katalog API dan matriks hak akses dari `route:list`, dokumentasi payload/response dan freeze manifest. |

**Batasan audit security:** pada route yang diperiksa, `documents.view`, `invoices.view`, `payments.view` melindungi read/download; `documents.manage`, `payments.manage`, `payments.verify` melindungi perubahan. Tidak berarti per-PT segregation selesai. Model route API Maintenance yang tanpa permission middleware tetap harus diperiksa otorisasi pada controller/action.

## Release gates yang wajib sukses

1. **Ruang lingkup/keputusan bisnis**: catat keputusan GA tentang kategori aset, skema peran, hak akses per PT, request/WO, mutasi/disposal, fasilitas, rent, dan integrasi eksternal yang menjadi bagian release. Jika diputuskan *ditunda*, catat exclusion yang disetujui, jangan diam-diam menganggap selesai.
2. **Inventory & lintas modul**: jalankan skenario PO approval otomatis membuat Order, GRN pending tidak menambah stok, confirmation menambah net received-minus-damaged, distribusi mengurangi pada send, invoice paid hanya setelah verifikasi penuh; lakukan MySQL race test (transfer vs loan/WO, distribution vs disposal, replay, rollback, company deletion).
3. **Auth & privacy**: matriks 401/403, user inactive, self-approval, actor/cross-company spoofing, akses dokumen private, MIME/ukuran/path disclosure, ownership dan izin granular (termasuk serial/asset custody).
4. **Data integrity**: `php artisan migrate:status`, FK/unique/check constraints, traceable stock ledger and idempotency, `php artisan inventory:audit` setelah snapshot aman. Periksa hasil dibanding saldo dan aset fisik, jangan auto-adjust.
5. **Runtime production**: gunakan `APP_ENV=production`, `APP_DEBUG=false`, kredensial aman, backup DB + lampiran private yang sudah **diuji restore**, logs dan alert, queue worker dikelola process supervisor, cron menjalankan `schedule:run` per menit, `schedule:list` sesuai zona Asia/Jakarta, outbound notification SMTP terverifikasi, direktori private tidak web-exposed.
6. **CI regression**: kandidat commit sama dengan commit yang dites. `composer install --no-dev --prefer-dist --optimize-autoloader` untuk release build; di pipeline isolated dev/test jalankan `composer install`, `php artisan migrate --env=testing --force`, `php artisan test`; baca hasil Actions MySQL 8, audit dependencies, static checks dan manual concurrency/load tests. Jangan test memakai database production.
7. **Frontend handoff**: hasil `php artisan route:list --path=api/v1 --json`, OpenAPI untuk endpoint public frontend, request/response examples dan error contract, permission/role company scope matrix, workflow statuses; tandai endpoint draft atau disabled.
8. **Freeze**: hanya sesudah semua gate diterima, catat exact SHA + hash lock file, tanggal, migration head, testing evidence, approval bisnis, backup/restore, rollback plan dan deployment checklist. Tag release tidak boleh dibuat sebelumnya.

## Preflight read-only di server target

```bash
cd backend
php -v
composer validate --strict
php artisan about
php artisan migrate:status
php artisan route:list --path=api/v1
php artisan schedule:list
php artisan queue:failed
php artisan inventory:audit
```

Perintah ini untuk observasi, **bukan** mutasi production. Pastikan direktori kerja dan `.env` benar. Jangan jalankan `migrate:fresh`, `db:wipe`, `queue:flush`, atau `key:generate` di production.

## Status 9 deliverables

| Deliverable | Status pada review ini |
|---|---|
| 1. Audit backend menyeluruh | **Partial static review**, perlu source-to-endpoint/line-by-line verification |
| 2. Final security audit | **Partial**, matrix permission dan per-PT gate masih terbuka |
| 3. Data integrity audit | **Partial**, perlu concurrency/runtime MySQL |
| 4. Integration audit | **Partial**, conflict guard disabled |
| 5. Penyelesaian seluruh temuan | **Belum**, hanya CI-01 diperbaiki di branch audit |
| 6. Production readiness | **Blocked** pada environment/restore/worker/approvals |
| 7. Final regression test | **Belum dieksekusi ulang** pada branch audit; jalankan Actions |
| 8. Dokumentasi API | **Partial**, sumber kontrak route + matrix dalam dokumen terpisah |
| 9. Backend freeze | **DILARANG/blocked** sampai semua gate terverifikasi |

Dokumen ini membedakan **terobservasi**, **diperbaiki**, dan **belum diverifikasi** agar tidak menyatakan deploy aman hanya berdasarkan hitungan tes.
