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

## Addendum rancangan kerja — 9 Desember 2026

Pengguna merespons "oke lanjutkan" terhadap usulan Operational Control pada percakapan setelah baseline 650 passed. Dicatat sebagai persetujuan untuk melanjutkan rancangan kerja, **bukan sign-off formal GA**, bukan persetujuan semua rincian tambahan.

| Aspek | Rancangan kerja yang disampaikan kepada pengguna |
|---|---|
| Deadline | 16.00 WIB (Asia/Jakarta) |
| Frekuensi | Setiap hari kerja |
| Kendaraan tidak digunakan | Tetap mencatat KM terakhir |
| Kendaraan sedang servis | Pengecualian dengan alasan |
| Input terlambat | Tetap boleh, diberi tanda terlambat |
| Reminder | Manual oleh GA |
| Notifikasi otomatis | Ditunda |

### Definisi operasional usulan lanjutan (belum dikonfirmasi)

- Pisahkan coverage (ada pembacaan untuk tanggal lokal yang diminta) dari ketepatan (waktu input asli). Pembacaan memenuhi coverage berdasarkan measured_at. Gunakan created_at pertama untuk menilai ketepatan; koreksi reading_value/updated_at tidak menghapus fakta input terlambat. Jika beberapa pembacaan pada hari yang sama, cukup satu pembacaan yang memenuhi batas waktu untuk memenuhi kewajiban.
- Usulan batas inklusif: tepat pukul 16:00:00 WIB masih tepat waktu; setelah itu terlambat. Hari kerja dan pengecualian harus dapat ditentukan lebih dahulu; status tidak boleh dianggap overdue jika jadwal atau roster historis tidak diketahui.
- Status ketepatan yang diusulkan, terpisah dari coverage_status existing: pending (belum ada log dan belum melewati batas), on_time (ada log tepat waktu), overdue (melewati batas tanpa log), late (ada log, tetapi semua input untuk hari itu terlambat), exempt (pengecualian sah), not_required (bukan hari wajib). Ini nama kandidat, belum kontrak API.
- Reminder manual hanya untuk kewajiban yang overdue dan belum dikecualikan; siapa penerima, hak mengelola pengecualian dan kebutuhan audit reminder belum ditentukan. Tidak ada pengiriman otomatis.

### Acceptance cases untuk pembahasan (bukan hasil test)

Semua contoh di bawah mengasumsikan hari kerja wajib, kendaraan eligible, WIB dan cutoff inklusif seperti usulan di atas.

| Pengukuran | Input pertama | Waktu evaluasi | Status usulan |
|---|---|---|---|
| Belum ada | Belum ada | 15:59 | pending |
| 08:00 | 16:00:00 | 16:00:00 | on_time |
| Belum ada | Belum ada | 16:00:01 | overdue |
| 08:00 | 16:15 | 17:00 | late |
| 08:00 | Hari berikutnya 09:00 | Setelah input | late (backfill memenuhi coverage, tidak menghapus keterlambatan) |
| 08:00 KM sama dengan kemarin | 08:15 | 16:30 | on_time jika unit tidak digunakan |
| Tidak ada log, pengecualian servis sah | - | 17:00 | exempt |
| Hari bukan hari wajib | - | 17:00 | not_required |

### Keputusan yang masih diperlukan

Kalender dasar telah dikonfirmasi pengguna pada addendum berikut. Lanjutkan konfirmasi batas inklusif, created_at sebagai ukuran ketepatan, kendaraan baru/rusak/in transit, PIC/otorisasi pengecualian serta mekanisme reminder. Roster dan kalender historis belum tersedia pada schema/API existing; tentukan kebutuhan histori sebelum memilih migration. Jangan menggunakan lokasi aset sebagai pengganti PT yang menetapkan jadwal tanpa keputusan.

Baseline full regression terakhir 650 passed / 6044 assertions pada f6410d3. Commit addendum hanya dokumentasi; endpoint preview tetap recorded/not_recorded dan overdue_policy=not_approved. Belum ada kode SLA, pengecualian, calendar, reminder, permission atau perubahan schema. R1-010 tetap BLOCKED secara bisnis; tidak melanjutkan R2.

## Addendum keputusan kalender — 9 Desember 2026

Pengguna mengonfirmasi secara eksplisit: "Aturan Operational Control: Senin–Sabtu. Hari libur nasional: tidak wajib input KM." Ini keputusan rancangan pengembangan yang terkonfirmasi pengguna; sign-off formal GA (nama/jabatan, tanggal dan bukti SOP) tetap belum tersedia.

| Hari | Kewajiban pencatatan KM |
|---|---|
| Senin–Sabtu, bukan libur nasional | Wajib untuk kendaraan eligible, kecuali pengecualian yang sah |
| Minggu | Tidak wajib |
| Libur nasional, termasuk jika jatuh pada Senin–Sabtu | Tidak wajib |

Cutoff rancangan sebelumnya tetap 16.00 WIB; tidak ada pengecualian jam khusus Sabtu yang dinyatakan. Cuti bersama, libur internal, hari kerja pengganti, dan perbedaan kalender antar-PT belum dikonfirmasi; jangan otomatis samakan dengan libur nasional atau buat aturan baru.

### Usulan teknis kalender (belum diimplementasikan)
- Gunakan kalender libur nasional Indonesia yang diverifikasi dari sumber resmi untuk tahun yang bersangkutan, dengan tanggal lokal, sumber, versi dan histori perubahan. Jangan hardcode daftar tanggal atau memanggil layanan eksternal setiap query.
- Usulan kalender tersimpan di DB, dimuat/ditinjau petugas berizin; struktur, sumber resmi dan permission belum diputuskan. Cuti bersama dan libur internal disimpan terpisah jika kelak disetujui.
- Jangan menganggap daftar libur kosong sebagai kalender lengkap. Jika cakupan kalender belum terverifikasi, jangan menghasilkan overdue resmi pada Senin–Sabtu; tampilkan bahwa kalender belum siap. Minggu tetap tidak wajib.
- Tidak ada larangan mencatat meter pada hari libur: validasi R1-009 tetap berlaku. Coverage tetap dapat recorded, namun status kewajiban hari libur tetap not_required. Tidak menimbulkan reminder.
- Tidak menebak roster historis atau tanggal awal kewajiban kendaraan baru.

### Acceptance cases kalender (contoh kategori hari, bukan tanggal resmi atau hasil test)

| Jenis hari | Pembacaan | Setelah cutoff | Hasil rancangan |
|---|---|---|---|
| Sabtu biasa | Tidak ada | Ya | overdue jika roster dan kalender valid |
| Minggu | Tidak ada | Ya | not_required |
| Senin libur nasional | Tidak ada | Ya | not_required |
| Sabtu libur nasional | Ada | Ya | not_required; coverage recorded |
| Hari Senin–Sabtu dengan kalender belum terverifikasi | Tidak ada | Ya | Belum dapat menentukan overdue resmi |

### Ukuran ketepatan
Konfirmasi pengguna telah diterima pada 10 Desember 2026; lihat addendum berikut. Aturan beberapa log pada satu hari tetap usulan teknis untuk memenuhi kewajiban harian.

Tidak ada perubahan kode, schema, permission, scheduler, atau deployment. Preview existing tetap berlaku, baseline 650 passed / 6044 assertions. R1-010 business gate masih terbuka.

## Addendum keputusan ketepatan — 10 Desember 2026

Pengguna secara eksplisit menyetujui: "Setuju, gunakan created_at sebagai dasar ketepatan input, batas inklusif 16:00:00 WIB, input terlambat tetap diperbolehkan dan koreksi tidak menghapus status keterlambatan. Lanjutkan sesuai rundown." Dicatat sebagai keputusan rancangan pengembangan, bukan sign-off formal GA.

- measured_at tetap menentukan tanggal pengukuran dalam Asia/Jakarta; created_at asli yang ditetapkan server menentukan ketepatan input pada tanggal tersebut.
- Tepat pukul 16:00:00 WIB (09:00:00 UTC) masih tepat waktu; setelah batas tersebut terlambat. Sebelum atau tepat pada batas, tanpa log berstatus pending; setelah batas tanpa log berstatus overdue apabila kalender dan kewajiban diketahui.
- Input terlambat dan backfill tetap diperbolehkan melalui validasi R1-009; late tidak diubah menjadi on_time hanya karena measured_at lebih awal atau koreksi nilai. Jangan memperbarui created_at saat koreksi.
- Usulan teknis: jika ada beberapa log pada tanggal wajib yang sama, satu log tepat waktu cukup untuk memenuhi kewajiban harian; penilaian ketepatan masing-masing log tetap terpisah. Jangan menilai hanya log terakhir. Log dengan created_at tidak dapat dipercaya (misalnya data migrasi) memerlukan review, bukan asumsi tepat waktu.
- Kalender Senin–Sabtu, pengecualian Minggu dan libur nasional tetap berlaku. Cuti bersama, libur internal, sumber dan kelengkapan kalender belum ditetapkan.

### Next decision — pengecualian kendaraan (usulan, belum disetujui)

| Kondisi | Rekomendasi untuk pembahasan |
|---|---|
| Aktif dan digunakan | Wajib input KM |
| Aktif tetapi tidak digunakan | Tetap wajib mencatat hasil pengecekan KM, nilai dapat sama dengan sebelumnya; jangan membuat log otomatis |
| Sedang servis atau rusak sehingga meter tidak dapat dibaca | Dapat dikecualikan hanya dengan alasan dan persetujuan petugas berizin |
| In transit / dipindah PT | Tetap wajib jika KM dapat diperiksa; jika tidak, pengecualian beralasan melalui proses yang sama |
| Baru terdaftar | Usulan kewajiban mulai hari wajib berikutnya setelah registrasi profil eligible |
| Nonaktif | Tidak wajib sejak tanggal efektif nonaktif; histori sebelum nonaktif tetap dipertahankan |

Usulan pengecualian: per unit kendaraan dan rentang tanggal lokal terbatas (mulai dan akhir inklusif), alasan wajib, actor dan waktu dicatat; pengajuan tidak otomatis exempt. GA berizin mengajukan, petugas lain berizin menyetujui/menolak, tidak self-approval; nama role dan permission konkret menunggu D-10. Usulan perubahan/pencabutan berjejak audit, tanpa hard delete, tanpa menghapus histori keterlambatan yang telah terjadi. Perlu keputusan apakah persetujuan setelah cutoff boleh mengubah status kewajiban historis, dan bagaimana audit perubahan itu terlihat; jangan mengimplementasikan retroaktivitas sebelum disepakati.

Pengecualian dan reminder belum diimplementasikan; status schema/API kandidat tetap usulan. Perlu konfirmasi kondisi, tanggal awal wajib, otorisasi, retroaktivitas, penerima reminder dan audit. Tidak ada perubahan kode, migration, permission, scheduler, main/production atau deployment. Baseline tetap 650 passed / 6044 assertions; gate bisnis R1-010 dan release masih terbuka.

## Test
```bash
php artisan test --filter=MaintenanceOperationalControlTest
php artisan test
```
10 test baru; full regression 644 passed dilaporkan pengguna. Menguji auth, scope, filter, timezone, boundary, future, historical, jenis meter, roster, pagination dan read-only. Jalankan serial pada purchasing_test.
