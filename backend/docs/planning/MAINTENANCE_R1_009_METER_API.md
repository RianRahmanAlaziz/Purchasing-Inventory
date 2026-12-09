# MGA-R1-009 — API log KM dan hourmeter

Baseline sebelum perubahan: 620 passed / 5672 assertions (5516daf). Implementasi b1222ab teruji melalui laporan pengguna: 634 passed / 5858 assertions (95.83s). Acuan FR-03/VEH-01 dan Master TODO. Tidak menetapkan interval servis, deadline harian atau aturan meter reset.

## Permission (sementara)
- GET: maintenance.vehicles.view + maintenance.vehicles.view-all-companies + maintenance.meters.view.
- POST reading: maintenance.vehicles.manage + maintenance.vehicles.manage-all-companies + maintenance.meters.record.
- POST correction: maintenance.vehicles.manage + maintenance.vehicles.manage-all-companies + maintenance.meters.correct.
- Active account middleware dan Gate policy existing. Tidak ada grant role otomatis. D-10/D-11 masih pending.
- Registrasi definisi permission saja melalui ModulePermissionRegistrar, pada environment yang diotorisasi:
```php
app(\App\Domain\Authorization\Services\ModulePermissionRegistrar::class)->register([
    'maintenance.meters.view',
    'maintenance.meters.record',
    'maintenance.meters.correct',
]);
```
Jangan menjalankan pada production sebelum release gate. Grant via RBAC resmi setelah approval.

## Endpoint
Base /api/v1/maintenance/vehicle-profiles/{profile}/meter-readings
- GET /: history terbaru dahulu, meter_type/per_page/page opsional.
- GET /latest: object odometer_km dan hourmeter_hours; null bila belum tercatat.
- GET /{reading}: detail termasuk audit; ID harus milik profil.
- POST /: 201 record baru, 409 duplikat waktu+tipe+profil. Tidak overwrite/replay otomatis.
- POST /{reading}/corrections: 200 koreksi atau no-op, 409 stale expected value; tidak ada DELETE/PATCH.

Record contoh:
```json
{"meter_type":"odometer_km","reading_value":"12500.125","measured_at":"2026-12-09T08:00:00+07:00","notes":"Input manual"}
```
Correct contoh:
```json
{"expected_reading_value":"12500.125","reading_value":"12500.000","reason":"Koreksi berdasarkan foto panel meter."}
```
Gunakan timestamp nyata yang tidak di masa depan dan ID profil/readings dari API, bukan contoh.

## Aturan sementara
- Satu unit input km atau jam, bukan both. Nilai string DECIMAL(18,3) unsigned, tidak float. Waktu offset wajib, presisi detik, disimpan UTC (app.timezone UTC). Duplikat ekuivalen offset ditolak.
- Nilai boleh sama atau meningkat. Backdate dan koreksi harus memenuhi nilai tetangga pada meter yang sama. Koreksi boleh menurunkan nilai yang salah selama tidak memutus monotonic history; reset/rollover/penggantian meter belum didukung.
- Correction expected value melindungi lost update; no-op dengan expected current tidak membuat audit, retry setelah perubahan dengan expected lama mendapat 409. Original event tetap ada. Aktor, tipe, waktu, source, notes lama tidak dapat disunting via koreksi.
- Lock Asset -> Profile -> Reading, transaction attempts 3. Mode meter immutable setelah ada histori. Aset nonaktif/owner soft-deleted tidak dapat ditulis; histori tetap terbaca sesuai policy.
- Tidak membuat mutasi Inventory, tidak mengubah workflow existing. Scope tidak mencakup jadwal harian, overdue, notifikasi, integrasi RIS, reset meter, jadwal servis, frontend. R1-011 menambahkan 4 concurrency test khusus meter dan 2 rollback audit; full regression 650 passed / 6044 assertions dilaporkan pengguna pada f6410d3. Lihat MAINTENANCE_R1_011_TECHNICAL_GATE.md.

## Test
```bash
php artisan test --filter=MaintenanceMeterReadingApiTest
php artisan test --filter=MaintenanceVehicleProfileApiTest
php artisan test
```
14 feature tests awal (full regression 634 passed); setelah R1-011 total 16 feature tests API meter dan 4 concurrency tests meter, full regression 650 passed dilaporkan pengguna. Database purchasing_test, serial. Tidak ada migration tabel baru.
