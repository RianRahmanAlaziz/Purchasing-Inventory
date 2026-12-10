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

### Usulan pengecualian kendaraan (riwayat pembahasan; konfirmasi pada addendum berikut)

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

## Addendum keputusan pengecualian dan kalender dinamis — 10 Desember 2026

Pengguna mengonfirmasi kondisi pengecualian kendaraan yang diusulkan, GA mengajukan dan petugas berizin lain menyetujui tanpa self-approval, kendaraan baru wajib input pada hari kerja berikutnya, serta pengecualian berlaku surut tidak diperbolehkan. Pengguna kemudian menambahkan persyaratan eksplisit: hari kerja harus dapat diubah apabila jadwal kerja berubah. Ini konfirmasi rancangan pengembangan; sign-off formal GA belum tersedia.

### Ketentuan yang dikonfirmasi pengguna
- Kendaraan aktif dan digunakan atau tidak digunakan tetap wajib mencatat KM pada hari wajib; hasil pemeriksaan boleh sama, bukan log otomatis.
- Servis, kerusakan yang membuat meter tidak dapat dibaca, dan transfer ketika meter tidak dapat diperiksa dapat menjadi alasan pengecualian melalui persetujuan. Transfer sendiri bukan pengecualian otomatis.
- Kendaraan baru wajib mulai hari kerja berikutnya; kendaraan nonaktif tidak wajib sejak efektif nonaktif. Histori kewajiban lama harus dipertahankan.
- Pengecualian melalui pengajuan GA dan keputusan petugas berizin lain. Dilarang self-approval. Periode dan alasan wajib; pengajuan tanpa persetujuan tidak menghapus kewajiban.
- Pengecualian tidak boleh berlaku surut setelah cutoff; tidak boleh menghapus histori overdue/late sebelumnya.
- Senin–Sabtu adalah konfigurasi awal, bukan konstanta kode. Hari wajib harus dapat diubah. Libur nasional tetap tidak wajib sesuai konfirmasi terdahulu. Cutoff inklusif 16:00:00 WIB dan created_at tetap berlaku.

### Usulan desain kalender dinamis (belum diimplementasikan)
- Simpan versi jadwal mingguan dengan effective_from lokal, himpunan hari ISO (1=Senin sampai 7=Minggu), actor, alasan dan audit. Contoh konfigurasi awal [1,2,3,4,5,6]. Jangan mengubah versi historis yang sudah berlaku; versi baru berlaku mulai tanggal efektif yang belum dimulai, tanpa overlap atau celah selama cakupan yang ditetapkan. Pilih versi berdasarkan tanggal kewajiban, bukan tanggal query.
- Jika jadwal berubah menjadi Senin–Jumat, Sabtu sebelum tanggal efektif tetap hari wajib jika bukan libur nasional; Sabtu setelah tanggal efektif tidak wajib. Jadwal lama tidak ditimpa.
- Libur nasional terverifikasi menjadi override terhadap jadwal mingguan. Jangan menyimpulkan kalender lengkap hanya dari daftar libur kosong; jika versi jadwal/kelengkapan libur/roster tidak diketahui, tandai kewajiban belum dapat ditentukan, bukan overdue. Cuti bersama, libur internal dan hari pengganti masih pending.
- Hari Minggu tidak wajib dalam konfigurasi awal, bukan aturan permanen terpisah; keputusan kalender sebelumnya harus dibaca bersama addendum ini. Jika kelak Minggu dipilih sebagai hari kerja, aturan hari wajib mengikuti versi jadwal tersebut, kecuali libur nasional.
- Usulan scope awal satu kalender bersama; dukungan per-PT, hak perubahan/publikasi kalender, workflow approval kalender dan batas tanggal efektif masih perlu konfirmasi. Tidak otomatis memakai default_company_id sebagai hak akses.
- Usulan pengecualian memakai tanggal lokal mulai/akhir inklusif, status requested/approved/rejected (nama kandidat). Approval harus terjadi sebelum atau tepat cutoff tanggal mulai untuk berlaku pada tanggal tersebut; jika sudah terlambat, tolak pengajuan/rentang yang akan berlaku surut dan minta rentang baru untuk hari mendatang. Aturan final pencabutan/perpanjangan, rentang maksimal dan audit keputusan perlu dirinci. Jangan menimpa data meter atau histori kewajiban.
- Awal kewajiban kendaraan baru mengikuti hari wajib berikutnya menurut versi kalender efektif dan libur nasional; jangan mengasumsikan besok selalu hari kerja.

### Acceptance cases tambahan (usulan desain, bukan hasil test)

| Kasus | Hasil rancangan |
|---|---|
| Jadwal awal Senin–Sabtu | Sabtu biasa wajib, Minggu tidak wajib |
| Jadwal baru Senin–Jumat berlaku tanggal efektif mendatang | Sabtu setelah efektif tidak wajib; histori Sabtu sebelum efektif tetap |
| Minggu dijadikan hari wajib dalam versi baru | Minggu setelah efektif wajib kecuali libur nasional |
| Libur nasional jatuh pada hari yang dikonfigurasi wajib | not_required |
| Petugas mengubah jadwal untuk menghapus overdue kemarin | Ditolak |
| GA mengajukan pengecualian dan menyetujui sendiri | Ditolak |
| Pengecualian belum approved | Kewajiban tetap berlaku |
| Approval setelah cutoff tanggal mulai | Tidak boleh menghapus overdue tanggal itu |
| Kendaraan baru pada Sabtu dalam konfigurasi awal, Senin libur nasional | Mulai wajib Selasa jika Selasa merupakan hari wajib |

### Usulan PIC dan manual reminder (riwayat; keputusan pada addendum berikut)
Usulan: daftar overdue menjadi antrean tindak lanjut GA; petugas berizin memilih admin penanggung jawab yang valid dan mencatat pengingat manual (waktu, aktor, penerima, kendaraan/tanggal, kanal, catatan). Tidak mengirim pesan otomatis. Reminder bukan penyelesaian kewajiban; status berubah sesuai pembacaan valid, bukan karena pengingat dikirim. Perlu keputusan apakah PIC ditetapkan per PT atau per kendaraan, bagaimana fallback jika belum ada PIC, apakah pencatatan pengingat wajib, dan siapa yang dapat mengelola kalender. Role/grant konkret menunggu D-10/D-11.

Baseline 650 passed / 6044 assertions. Hanya dokumentasi. Belum ada ERD final, migration, endpoint, permission, scheduler, atau perubahan preview. Gate bisnis R1-010 tetap terbuka.

## Addendum keputusan PIC, reminder dan kalender per PT — 10 Desember 2026

Pengguna mengonfirmasi PIC per kendaraan; GA memberi reminder manual dan wajib mencatat histori; kalender dikelola user dengan permission khusus; kalender dapat berbeda per PT; kalender berversi dengan tanggal efektif dan audit, tanpa perubahan berlaku surut. Ini keputusan rancangan pengembangan yang dikonfirmasi pengguna, bukan sign-off formal GA.

- Keputusan ini menggantikan usulan satu kalender bersama. Senin–Sabtu hanya konfigurasi awal per PT; perubahan tidak menimpa periode historis. Libur nasional tetap dikecualikan.
- PIC per kendaraan tidak otomatis berarti hak akses, bukan holder Inventory, dan bukan PIC per PT. Usulan teknis: satu akun aktif sebagai PIC pada suatu waktu; perubahan assignment diaudit dan berlaku prospektif. Jika belum ada PIC atau akun tidak aktif, tampilkan masalah konfigurasi; jangan menebak penerima.
- GA berizin melakukan reminder di luar sistem secara manual dan wajib mencatat histori tindakan. Tidak ada pengiriman otomatis; audit merekam klaim tindakan manual, bukan bukti pesan diterima. Reminder tidak menyelesaikan overdue.
- Pengelolaan kalender menggunakan permission khusus dan scope yang diotorisasi; tidak mewajibkan nama role tertentu atau mengasumsikan akses hanya karena default_company_id.
- ERD, kontrak endpoint, matriks permission kandidat, test dan pembagian implementasi tersedia pada MAINTENANCE_R1_010_OPERATIONAL_CONTROL_DESIGN.md. Seluruh nama tabel/endpoint/permission tambahan merupakan proposal teknis, belum kode.
- Masih perlu sign-off dan validasi rincian seperti dasar PT penentu kalender saat transfer (usulan owner PT), kelengkapan libur nasional, cuti bersama/libur internal, histori enrollment, penanganan PIC tidak aktif dan otorisasi konkret D-10/D-11. Tidak ada penerapan aturan baru pada production. Baseline 650 passed / 6044 assertions.

## Test
```bash
php artisan test --filter=MaintenanceOperationalControlTest
php artisan test
```
10 test baru; full regression 644 passed dilaporkan pengguna. Menguji auth, scope, filter, timezone, boundary, future, historical, jenis meter, roster, pagination dan read-only. Jalankan serial pada purchasing_test.
