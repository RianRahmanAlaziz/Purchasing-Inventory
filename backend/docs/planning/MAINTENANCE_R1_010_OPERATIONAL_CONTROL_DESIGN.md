# MGA-R1-010 — Operational Control: ERD & API design v0.1

Tanggal 10 Desember 2026 | DRAFT TEKNIS | feat/maintenance-backend
Baseline 650 passed / 6044 assertions (f6410d3), laporan pengguna.
Sumber keputusan: MAINTENANCE_R1_010_OPERATIONAL_CONTROL.md, RPD VEH-01/02, FR-03.
Rancangan inti dikonfirmasi pengguna; bukan SOP final atau persetujuan formal GA. Tidak ada migration, route, grant, job atau deployment pada commit ini.

## 1. Kontrak kebutuhan

- Hari kerja configurable per PT; konfigurasi awal ISO [1,2,3,4,5,6] (Senin–Sabtu), libur nasional tidak wajib. WIB, cutoff inklusif 16:00:00; created_at asli untuk ketepatan dan measured_at untuk tanggal pengukuran. Backfill diperbolehkan, koreksi tidak menghilangkan keterlambatan.
- Kendaraan aktif idle tetap input; servis/rusak/transfer dengan meter tidak dapat diperiksa dapat diajukan pengecualian. GA mengajukan, petugas berizin lain menyetujui; tidak self-approval, tidak retroaktif. Kendaraan baru mulai hari kerja berikutnya, nonaktif tidak wajib sejak tanggal efektif.
- PIC per kendaraan; GA reminder manual wajib mencatat histori. Tidak ada pengiriman otomatis. Kalender dikelola permission khusus, berversi, bertanggal efektif, diaudit, tidak berlaku surut.
- Tidak mengubah mutasi Inventory, identitas OfficeAsset, PO, GRN, atau profil meter existing. PIC pencatatan bukan holder Inventory dan bukan grant akses.

## 2. ERD logis usulan

Re-use companies, users, maintenance_assets, maintenance_vehicle_profiles, maintenance_meter_readings dan audit meter. Nama fisik/tipe di bawah kandidat, belum migration. PK bigint unsigned kecuali disebut lain; FK restrictOnDelete untuk histori, cek kebijakan delete existing sebelum migration. Semua timestamp audit UTC; tanggal kewajiban DATE lokal Asia/Jakarta.

| Tabel kandidat | Kolom inti | Constraint/index penting |
|---|---|---|
| maintenance_operational_calendars | id, company_id, created_by, created_at | unique company_id; 1 kalender/PT |
| maintenance_operational_calendar_versions | id, calendar_id, effective_from DATE, working_days JSON (ISO 1..7), published_by, published_at, reason | unique calendar_id/effective_from; 1..7 unik, minimal satu hari; versi published immutable |
| maintenance_operational_calendar_events | id, calendar_id, version_id, action, actor_id, before_payload JSON, after_payload JSON, reason, created_at | index calendar_id/id; append-only |
| maintenance_national_holiday_sets | id, year, effective_from DATE, source_reference, verified_by, published_by, published_at, reason | unique year/effective_from; versi lengkap satu tahun yang telah diverifikasi, tanggal efektif prospektif |
| maintenance_national_holidays | id, holiday_set_id, holiday_date DATE, name | unique set/date; tanggal dalam year, hanya libur nasional, bukan cuti bersama otomatis |
| maintenance_operational_enrollments | id, vehicle_profile_id, calendar_id, effective_from DATE, eligible BOOL, reason, changed_by, created_at | unique profile/effective_from; versi immutable; histori cakupan tidak ditebak |
| maintenance_vehicle_pic_assignments | id, vehicle_profile_id, user_id nullable (unassigned), effective_from DATE, changed_by, reason, created_at | unique profile/effective_from; satu PIC efektif per tanggal; versi immutable |
| maintenance_vehicle_exemptions | id, vehicle_profile_id, from_date, to_date, status, reason, requested_by, requested_at, decided_by nullable, decided_at nullable, decision_reason nullable | index profile/status/from_date/to_date; check from<=to; actor berbeda; overlap approved dicek di transaction |
| maintenance_vehicle_exemption_events | id, exemption_id, action, actor_id, before_payload JSON, after_payload JSON, reason, created_at | index exemption_id/id; append-only |
| maintenance_operational_reminders | id, vehicle_profile_id, obligation_date, calendar_version_id, pic_assignment_id, recipient_user_id, actor_id, channel, note, reminded_at, created_at, idempotency_key, fingerprint | unique idempotency_key; index profile/date/created_at; snapshot PIC/kalender, append-only |

Catatan: versi enrollment dan assignment sekaligus menjadi histori perubahan (actor/reason). Holiday set immutable berisi sumber/verifikator; publikasi dan event audit kalender/holiday harus atomic. Untuk holiday set, verifikasi completeness bukan sekadar count; tahun kosong perlu deklarasi eksplisit terverifikasi, bukan inferensi. Detail audit holiday bisa memerlukan tabel event terpisah; jangan memakai FK polymorphic tanpa review. Tidak perlu menyimpan daily status sebagai mutable column. Bila kelak diperlukan snapshot untuk SLA, buat read model terpisah setelah review.

```mermaid
erDiagram
    companies ||--o| maintenance_operational_calendars : owns
    maintenance_operational_calendars ||--o{ maintenance_operational_calendar_versions : versions
    maintenance_operational_calendars ||--o{ maintenance_operational_calendar_events : audits
    maintenance_operational_calendar_versions ||--o{ maintenance_operational_calendar_events : reference
    maintenance_national_holiday_sets ||--o{ maintenance_national_holidays : contains
    maintenance_assets ||--o| maintenance_vehicle_profiles : profile
    maintenance_vehicle_profiles ||--o{ maintenance_operational_enrollments : eligibility
    maintenance_operational_calendars ||--o{ maintenance_operational_enrollments : schedule
    maintenance_vehicle_profiles ||--o{ maintenance_vehicle_pic_assignments : assignment
    users o|--o{ maintenance_vehicle_pic_assignments : pic
    maintenance_vehicle_profiles ||--o{ maintenance_vehicle_exemptions : requests
    maintenance_vehicle_exemptions ||--o{ maintenance_vehicle_exemption_events : audit
    maintenance_vehicle_profiles ||--o{ maintenance_meter_readings : readings
    maintenance_vehicle_profiles ||--o{ maintenance_operational_reminders : followup
    maintenance_vehicle_pic_assignments ||--o{ maintenance_operational_reminders : recipient_snapshot
    maintenance_operational_calendar_versions ||--o{ maintenance_operational_reminders : schedule_snapshot
```

## 3. Invariant dan algoritma

### Kalender, enrollment, PIC
- Usulan setiap PT mempunyai kalender sendiri; tidak fallback ke PT lain. Pilih versi max(effective_from) <= obligation_date. Perubahan kalender hanya tanggal mendatang, tidak boleh mengubah versi published. V0.1 usulan append-only: tanggal baru harus lebih besar dari versi terakhir; mekanisme membatalkan jadwal mendatang memerlukan desain terpisah.
- Pilih holiday set berdasarkan year dan tanggal efektif kewajiban; set yang tidak tersedia/terverifikasi menghasilkan unknown, bukan otomatis hari kerja. Publikasi awal/migrasi tidak menyatakan histori lampau lengkap. Pembaruan resmi setelah tanggal lewat dicatat sebagai isu rekonsiliasi, jangan rewrite histori tanpa CR.
- Usulan owner_company_id sebagai dasar kalender (sesuai kepemilikan R1 sementara); transfer lokasi tidak mengganti kalender secara otomatis. Perlu konfirmasi bisnis, D-11. Enrollment mengikat kalender yang berlaku, bukan membaca lokasi saat query. Satu versi per tanggal; perubahan masa aktif/jenis/mode relevan harus dicatat melalui Action yang sama sebelum aktivasi fitur. Jangan rekonstruksi histori hanya dari is_active saat ini.
- Kendaraan baru eligible mulai tanggal lokal setelah tanggal registrasi profil; hari wajib pertama adalah tanggal eligible berikut yang merupakan hari kerja efektif dan bukan libur nasional. Existing unit hanya mulai dari tanggal enrollment yang diverifikasi GA; histori lebih awal unknown, bukan overdue. Untuk nonaktif usulan perubahan efektif prospektif agar hari lalu tidak hilang; tanggal efektif nonaktif hari berjalan vs berikutnya perlu review.
- PIC satu akun aktif per kendaraan pada suatu waktu, assignment berversi; user_id null mencatat unassignment. Tidak otomatis grant. Jika tidak ada PIC valid tampilkan configuration_issue dan jangan buat reminder dengan penerima fiktif. Usulan reminder ke PIC efektif pada tanggal tindakan (bukan otomatis PIC lampau), simpan snapshot assignment/recipient; jika perubahan PIC hari ini belum efektif, ikuti versi efektif. Keputusan bisnis final penerima historis masih perlu review.

### Pengecualian
- requested -> approved / rejected. Approval berbeda user, alasan wajib, tanggal mulai/akhir inklusif. Approved tidak overlap pada kendaraan yang sama (termasuk request paralel; lock parent profile). Tidak ada self-approval walau mempunyai dua permission.
- Usulan approval sebelum atau tepat cutoff tanggal mulai; apabila tanggal mulai telah lewat atau cutoff terlewati, reject aksi 409 dan ajukan periode baru, jangan backdate. Existing overdue/late tidak hilang. Request tidak memberi exempt. Tidak mengubah meter. Revocation/extension prospektif harus diaudit; sebelum kebijakan disahkan, jangan expose endpoint revoke/edit approved. Diperlukan review batas rentang dan alasan kategori.

### Penilaian harian
1. Ambil roster/enrollment valid pada tanggal lokal, jangan hanya active saat ini; jika tanggal berada di luar cakupan verifikasi, hasil unknown.
2. Resolve kalender & holiday set; hari yang bukan working day atau libur nasional -> not_required (coverage terpisah).
3. Jika exemption approved yang sah pada tanggal itu -> exempt. Jangan gunakan approval yang baru dibuat setelah cutoff tanggal mulai.
4. Ambil semua log odometer pada window [local midnight, next midnight), measured_at <= as_of dan created_at <= as_of; hitung coverage recorded/not_recorded. Log historis yang tidak memiliki created_at andal -> unknown untuk ketepatan, bukan on_time palsu.
5. Jika ada log dengan created_at <= cutoff -> on_time. Jika ada log tapi semuanya terlambat -> late. Jika tidak ada log dan as_of <= cutoff -> pending; jika as_of > cutoff -> overdue. As_of server UTC; cutoff inklusif 09:00 UTC. Banyak log: jangan hanya memilih latest; bukti tepat waktu pertama tetap ada.
6. Koreksi nilai tidak mengubah created_at. Latest reading tetap untuk informasi, tidak menentukan SLA. Hari libur dapat memiliki coverage recorded tetapi tidak wajib. Jangan menghitung jam operasional alat berat sebagai KM.
7. Usulan field obligation_status (unknown/pending/on_time/overdue/late/exempt/not_required), coverage_status existing, reason_code, calendar_version_id, holiday_set_id, cutoff_at, pic dan reminder_count; filter/pagination berbasis query, bukan filter sesudah paginate. Data unknown harus terlihat, tanpa reminder resmi. Penilaian historis menggunakan aturan tanggal tersebut dengan bukti saat query; bukan snapshot laporan yang pernah diterbitkan.

### Reminder manual
- POST hanya mencatat tindakan manusia yang benar-benar dilakukan, tidak mengirim pesan. Actor dari auth, waktu log dari server, recipient dari assignment valid yang diperiksa, kanal/catatan, tanggal kewajiban dan snapshot. Usulan hanya ketika status overdue saat log dibuat; recheck state dalam transaction dengan lock profile agar log tidak dibuat setelah pembacaan valid. Jika status sudah berubah, 409; kebutuhan mencatat tindakan susulan setelah penyelesaian perlu review, jangan menyatakan reminder palsu.
- Idempotency key UUID, fingerprint actor/profile/date/recipient/channel/note; replay payload sama -> respons tersimpan, beda payload -> 409. Reminder berulang yang benar-benar dilakukan diperbolehkan dengan key baru. Histori append-only; tidak mengubah status kewajiban.
- Scope akses global existing sementara, per-PT authorization masih D-11. Assignment/owner/filter bukan izin. Endpoint mutasi recheck Gate di dalam transaction. Lock order selaras existing Asset -> Profile -> child; kalender publikasi lock calendar/holiday parent, urutan lintas parent harus direview sebelum implementasi. Jangan pegang lock kalender lalu mengambil asset jika aksi lain sebaliknya. Uji race approval, calendar publish, assignment, reminder/reading.

## 4. Endpoint proposal (prefix /api/v1/maintenance)

| Method/path | Fungsi | Permission kandidat |
|---|---|---|
| GET /operational-calendars | daftar PT/versi dan histori | maintenance.calendars.view |
| POST /operational-calendars | buat master kalender PT | maintenance.calendars.manage |
| GET /operational-calendars/{calendar}/versions | versi historis | maintenance.calendars.view |
| POST /operational-calendars/{calendar}/versions | publikasi versi mendatang | maintenance.calendars.manage |
| GET /national-holiday-sets | daftar set & sumber | maintenance.calendars.view |
| POST /national-holiday-sets | publikasi satu set lengkap terverifikasi | maintenance.calendars.manage |
| GET /vehicle-profiles/{profile}/operational-enrollments | histori kewajiban | maintenance.operational.view |
| POST /vehicle-profiles/{profile}/operational-enrollments | enrollment/version yang sah | maintenance.operational.manage-enrollment |
| GET /vehicle-profiles/{profile}/pic-assignments | histori PIC | maintenance.operational.view |
| POST /vehicle-profiles/{profile}/pic-assignments | assign/unassign bertanggal efektif | maintenance.operational.manage-pic |
| GET /vehicle-exemptions | daftar/filter dan detail melalui GET /{exemption} | maintenance.exemptions.view |
| POST /vehicle-exemptions | request pengecualian | maintenance.exemptions.request |
| POST /vehicle-exemptions/{exemption}/approve atau /reject | keputusan | maintenance.exemptions.decide |
| GET /operational-control/compliance | laporan kewajiban (date, company_id, obligation_status, pagination) | maintenance.operational.view |
| GET /vehicle-profiles/{profile}/operational-reminders | histori reminder (date filter) | maintenance.reminders.view |
| POST /vehicle-profiles/{profile}/operational-reminders | catat tindakan manual | maintenance.reminders.record |

Semua kandidat, belum route. Preview GET /operational-control dipertahankan agar kontrak 650-test baseline tidak berubah; endpoint compliance terpisah memakai timezone server kebijakan WIB (bukan zona waktu bebas yang mengubah deadline). GET compliance tetap memerlukan izin baca kendaraan/meter existing dan global read scope. Semua aksi tulis perlu izin aksi + global manage scope yang sesuai, active account, validasi parent/ownership dan deny 403 bila tidak memadai. Rincian mapping read/write calendar dan holiday global harus ditinjau; jangan grant otomatis ke role lama atau menganggap penamaan permission ini final. D-10/D-11 tetap pending.

Contoh publish:
```json
{"effective_from":"2027-01-01","working_days":[1,2,3,4,5],"reason":"Perubahan hari kerja perusahaan."}
```

Contoh data laporan (ilustrasi):
```json
{"vehicle_profile_id":7,"owner_company_id":1,"date":"2027-01-04","coverage_status":"not_recorded","obligation_status":"overdue","cutoff_at":"2027-01-04T09:00:00+00:00","calendar_version_id":3,"pic":{"user_id":24},"manual_follow_up_candidate":true,"reminder_count":0}
```
Jangan anggap tanggal contoh sebagai hari wajib nyata tanpa kalender resmi dan enrollment.

## 5. Paket implementasi (subtask R1-010; bukan ID baru Master TODO)

| Paket | Deliverable | Gate |
|---|---|---|
| A | ERD review, calendar/holiday migrations + model, version publish API, audit | FK/unique, no retroactive, scope, completeness, rollback/race |
| B | Enrollment & PIC history, integrasi perubahan eligibility dengan Action existing | no historical guess, active user, valid owner/scope, new vehicle start |
| C | Exemption schema/actions/API | no self-approval, no retroactive, no overlap, lock, audit |
| D | Compliance query/service/API read-only | exact cutoff, earliest on-time, holiday, history, unknown, pagination |
| E | Manual reminder schema/actions/API | no auto send, valid recipient, overdue recheck, idempotency, audit |
| F | Cross-module integration & release review | full regression, concurrency, no stock mutation, D-10/D-11 and GA sign-off |

Implementasikan satu paket per iterasi pada feature branch. Jangan menaikkan baseline sebelum test nyata. Setiap migration down perlu review destructive rollback dan restore; tidak drop data berisi histori tanpa prosedur. Jangan seed tanggal libur atau grant production. Sebelum A, review schema existing, FK dan aturan penghapusan PT/user. Nama tabel dan bentuk data dapat disederhanakan setelah review.

## 6. Acceptance matrix (belum test runtime)

| Area | Skenario wajib |
|---|---|
| Kalender | PT A Sen–Sab dan PT B Sen–Jum; perubahan future-effective, histori tetap; Sunday configurable; duplicate/retroactive/unauthorized 409/422/403; two publishers serialized |
| Holiday | override hari wajib; set belum lengkap unknown; tahun baru tanpa set; tidak otomatis cuti bersama; historical version stabil |
| Enrollment | profil baru Sabtu, Minggu nonworking, Senin holiday -> Selasa; legacy belum enrollment unknown; nonaktif prospektif, mode tidak kompatibel |
| PIC | satu assignment efektif, no auto-grant, inactive/missing flagged, perubahan tidak rewrite reminder history |
| Exemption | requested tidak exempt, approve beda user, self-approval 403, terlambat/overlap 409, rollback audit, race |
| Timeliness | 15:59:59/16:00:00/16:00:01, before cutoff pending, after overdue, backfill late, correction tetap late, beberapa log, holiday recorded/not_required |
| Reminder | hanya overdue valid, recipient snapshot, repeated real action allowed, key replay/conflict, no notification job, race vs reading, rollback |
| Regression | API existing tidak berubah, 401/403, tenant scope tidak diklaim final, tidak ada perubahan stock movement/balance/OfficeAsset, fixture RBAC bersih |

## 7. Keputusan terbuka / batasan

- Formal GA sign-off belum ada. D-01/D-10/D-11 masih pending; D-13 sebelum R2. Keputusan kalender per PT bukan persetujuan akses per PT.
- Rekomendasi owner PT penentu kalender, satu akun PIC aktif, future-effective append-only, no recipient fallback, reminder current PIC, enrollment legacy prospektif, status unknown, no retroactive holiday revision, dan pemisahan endpoint compliance adalah keputusan desain yang belum dikonfirmasi sebagai SOP.
- Cuti bersama, libur internal, kerja pengganti, perpanjangan/pencabutan exemption, perubahan PIC saat urgent, aturan nonaktif hari berjalan, kebutuhan pencatatan reminder setelah data masuk dan source holiday resmi perlu review.
- Tidak ada bukti kalender tahun tertentu terverifikasi, tidak ada data production diaudit. R1-011 telah lulus pada scope sebelumnya; setelah paket A–F, gate teknis dibuka ulang untuk fitur tambahan. R2 dan deployment belum dimulai.

## Addendum implementasi A1
Paket A dibagi A1 schema/model/guard dan A2 publication API/resolver. A1 menambah parent maintenance_national_holiday_years untuk lock per tahun; FK holiday set ke parent. Set menyimpan verified_complete (default false), source_reference, published_by, published_at, reason sebagai snapshot attestation; tidak ada kolom verified_by terpisah karena belum ada workflow verifikator independen yang disetujui. API A2 harus mewajibkan attestation; A1 belum mengklaim set resmi telah diverifikasi. Enam tabel ditambahkan, bukan sepuluh sekaligus. Lihat MAINTENANCE_R1_010A1_CALENDAR_SCHEMA.md. Target 660 tests pending.

## Addendum A2
A1 full regression 660 passed. A2 implements seven routes, permissions with existing global scope, append-only publication and calendar-day resolver. No schema change. Contract and limitations: MAINTENANCE_R1_010A2_CALENDAR_API.md. Target 676, pending runtime; concurrent publisher test remains F gate.

## Addendum B1
A2 full regression 676 passed / 6315 assertions (107.20s), reported by user on 5156309. B split into B1 schema/model and B2 Action/API/lifecycle integration. B1 adds enrollment and PIC assignment history with restrictive FKs, unique profile/effective_from, nullable PIC for explicit unassignment, immutable-history intent (not yet enforced by Action). No existing data backfill, routes, grants or compliance calculation. See MAINTENANCE_R1_010B1_ENROLLMENT_PIC_SCHEMA.md. Target 684 pending runtime.

## Addendum B2
B1 passed 684/6386. B2 implements four nested history endpoints, existing vehicle permission/scope plus three action permissions, prospective append-only history, internal resolver and automatic new eligible profile initialization when owner calendar exists; no legacy backfill. Mode removal blocked for any true enrollment. Asset lifecycle API remains a future release gate. See MAINTENANCE_R1_010B2_ENROLLMENT_PIC_API.md. Target 698 pending runtime.

## Addendum C1
B2 full regression 698 passed / 6527 assertions (141.70s), reported by user on 2008a7d. C split into C1 schema/model and C2 approval Action/API. C1 adds two tables, restrictive history links, status and date-range CHECK constraints, guarded models and eight schema tests. No routes, workflow, grants or compliance changes. C2 must validate eligibility, cutoff, non-self approval, overlap and atomic audit under parent locks; revocation/extension still open. See MAINTENANCE_R1_010C1_EXEMPTION_SCHEMA.md. Target 706 pending runtime.

## Addendum C2
C1 lulus 706/6593. C2 adds five routes, three action permissions with vehicle global scope, locked request/decision workflow and atomic audit, inclusive start cutoff and overlap guard, internal approved exemption resolver. Pending overlaps allowed; rejection after cutoff allowed, no self-decision. Whole interval enrollment validation, no approved revocation/extension, no migration. See MAINTENANCE_R1_010C2_EXEMPTION_API.md. Target 722 pending runtime. D–F remain open.
