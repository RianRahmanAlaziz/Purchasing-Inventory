# MGA-R1-010 — Operational Control (preview harian)

Status: preview teruji lokal melalui laporan pengguna 644 passed / 5959 assertions (92.81s) pada 9bd774e. DoD bisnis tetap BLOCKED.
Sumber: RPD Maintenance GA v1.0 VEH-01 (cek KM kendaraan operasional Indorack/SMT/JRP daily), VEH-02 (pastikan operational control terbarui, ingatkan admin jika belum mencatat), FR-03 dan bagian 8.1; Master TODO R1-010.

Tidak ada keputusan jam cutoff, kalender hari kerja, pengecualian, atau admin penerima dalam sumber tersebut. Implementasi tidak menetapkan kewajiban SLA atau mengirim notifikasi.

## API preview
GET /api/v1/maintenance/operational-control?date=2026-12-09&timezone=Asia%2FJakarta
- date dan timezone IANA wajib. Filter opsional company_id (PT pemilik), coverage_status (recorded/not_recorded), per_page 1..100, page.
- Permission: maintenance.vehicles.view + maintenance.vehicles.view-all-companies + maintenance.meters.view; akun aktif. Tidak ada grant/permission baru.
- Roster saat ini: aset aktif, type vehicle, owner tidak soft-deleted, profil menggunakan odometer_km/both. Tidak menganggap alat berat/hourmeter-only punya kewajiban harian. Tidak merekonstruksi roster lampau; kendaraan baru/nonoperasional pada tanggal historis perlu penilaian GA.
- Window tanggal lokal diubah UTC, start inklusif, end eksklusif; reading measured_at juga <= waktu server. Bukti saat query (termasuk backfill atau koreksi), bukan bukti input dilakukan tepat waktu. Latest reading adalah pembacaan odometer terbaru hingga batas hari atau waktu sekarang. Status recorded jika ada pembacaan di window, not_recorded jika tidak ada.
- manual_follow_up_candidate true hanya untuk kandidat pemeriksaan manual, bukan overdue resmi. GA dapat memakai daftar untuk menghubungi admin melalui proses yang ada. Tidak ada endpoint pengiriman, audit reminder, job, cron, perubahan stok, atau schema baru.
- Pagination total adalah jumlah baris sesuai filter, bukan total semua kendaraan ketika filter aktif. Tidak ada PIC otomatis.

Contoh respons data:
```json
{
  "vehicle_profile_id": 7,
  "asset_id": 12,
  "asset_code": "AST-000012",
  "owner_company_id": 1,
  "meter_type": "odometer_km",
  "coverage_status": "not_recorded",
  "manual_follow_up_candidate": true,
  "last_reading": null
}
```
Contoh saja; gunakan ID dan tanggal nyata. Meta menyebut overdue_policy = not_approved, roster_basis, evidence_basis, window UTC dan as_of UTC.

## Keputusan yang diperlukan dari GA (usulan, bukan SOP)
1. Jam deadline: misalnya 16:00 WIB, atau sesuai shift? Berlaku per PT atau per kendaraan?
2. Kalender: setiap hari kalender atau hanya hari kerja? Bagaimana hari libur?
3. Pengecualian: kendaraan tidak beroperasi, servis, rusak, in transit, baru didaftarkan; apakah harus mencatat KM sama, atau exempt?
4. Ketepatan: apakah measured_at saja cukup, atau created_at harus sebelum deadline? Backfill dapat memenuhi coverage, tidak membuktikan entry tepat waktu.
5. PIC admin dan jalur pengingat manual: siapa berhak menghubungi siapa; perlu audit reminder atau tidak? Tidak ada notifikasi otomatis sebelum disetujui.
6. Apakah alat berat/hourmeter mempunyai jadwal pencatatan tersendiri? D-03 tetap pending.

R1-010 belum memenuhi DoD bisnis sampai definisi overdue disahkan dan manual reminder disepakati. R1-011 technical review dapat dipersiapkan, namun fase R1 belum final dan R2 belum dimulai. D-10/D-11 dan release gate SYNC-003 tetap terbuka.

## Test
```bash
php artisan test --filter=MaintenanceOperationalControlTest
php artisan test
```
10 test baru; full regression 644 passed dilaporkan pengguna. Menguji auth, scope, filter, timezone, boundary, future, historical, jenis meter, roster, pagination dan read-only. Jalankan serial pada purchasing_test.
