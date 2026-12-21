# MGA-R2-001 — Agenda keputusan sebelum Request & Work Order

Tanggal: 10 Desember 2026. Status: DRAFT REVIEW, bukan SOP/keputusan final.
Baseline: laporan pengguna 792 passed / 7349 assertions / 125.16s pada 89e0230. Local regression R1-010 A1–F3 lulus, angka benchmark aktual belum diterima. Tidak ada implementasi R2, merge atau deployment.

## Prasyarat
- R0-004: validasi 23 kebutuhan dengan GA. R0-005: D-01, D-10, D-11 masih PENDING formal. Preferensi pengguna 24 November tetap berlaku sebagai rancangan, bukan bukti persetujuan GA.
- R2-001 membutuhkan D-10 dan D-13. Jangan membuat enum/migration atau endpoint request/WO sebelum state machine dan batas otorisasi diputuskan. D-02/D-03 untuk R2-002..004; D-04 untuk R2-005..007.
- D-11: owner PT pembeli vs lokasi penggunaan sudah preferensi pengguna; daftar PT yang boleh diakses, aturan lintas PT dan delegasi belum final. Global scope existing bukan tenant isolation.

## Agenda prioritas D-10/D-13 (opsi usulan)
| Topik | Pilihan untuk review |
|---|---|
| Pemohon | Employee dari Smart Salary atau petugas berizin input manual atas nama pemohon; sumber dan identitas asli dicatat |
| Screening | GA triage dan verifikasi aset, keluhan, urgensi; tentukan siapa boleh menerima/menolak/meminta kelengkapan |
| Approval | Tentukan apakah persetujuan request wajib, siapa approver dan kondisi eskalasi; usulan no self-approval jika approval diwajibkan |
| Request ke WO | Tentukan apakah semua request diterima harus punya WO atau boleh selesai tanpa WO (misalnya solusi sederhana); jika boleh, wajib alasan dan audit |
| Kardinalitas | Tentukan satu request ke satu atau beberapa WO, serta apakah WO preventive bisa dibuat tanpa request |
| Penugasan | Tentukan GA/teknisi internal/vendor dan hak melihat/mengubah hanya WO yang ditugaskan atau scope lebih luas |
| Penyelesaian | Tentukan bukti pekerjaan, verifikasi hasil, konfirmasi pemohon, penutupan, reopen, cancel/reject serta siapa berhak melakukannya |
| Biaya & spare part | Tentukan batas approval biaya; jangan mutasi Inventory sampai D-12 disepakati |
| Smart Salary | External reference unik bila tersedia, idempotent import; jangan asumsikan API ada (D-07) |

## Bentuk keputusan yang perlu direkam
Untuk tiap keputusan: ID register existing, opsi final, aktor dan scope PT, kasus valid/invalid, nama/jabatan penyetuju, tanggal, bukti SOP/rapat, dampak DB/API/test. Tidak ada status APPROVED tanpa bukti. RPD draft tidak diubah oleh agenda ini.

## Urutan setelah keputusan
1. State diagram dan matriks transition/permission R2-001 sebagai usulan untuk disahkan.
2. R2-002..004 setelah D-02/D-03 (jadwal servis), R2-005..007 setelah D-04 (dokumen). Ikuti dependensi Master TODO; R2-008..012 setelah D-10/D-13 dan scope terkait jelas.
3. ERD/migrations, Actions, FormRequest, policies, REST API, audit dan tests positif/negatif/concurrency/rollback. Tidak otomatis mengubah flow Purchasing & Inventory.
4. Release tetap menunggu scope PT/lifecycle, real holiday calendar, representative benchmark, legacy/production audit, backup/restore, UAT dan formal sign-off.

Dokumen ini menyiapkan diskusi; bukan implementasi atau persetujuan.

## Draft state machine prepared
See MAINTENANCE_R2_001_STATE_MACHINE_DRAFT_v0.1.md for proposal of transition guards, cardinality, cancellation, rework, functional actor permission matrix, D-11 constraints and test plan. Review A–F before implementation. No formal decision, schema, API, or grant changed.

## User design confirmation — 10 December 2026
The user explicitly confirmed the six choices presented in the interactive R2-001 review (labels below follow the actual user form, not the differently grouped A–F in the earlier draft):

| Choice | Confirmed design preference |
|---|---|
| A | Mandatory approval by another authorized officer. |
| B | Request may be closed without WO, with reason and audit. |
| C | One non-cancelled WO per request; replacement after cancellation allowed. |
| D | A different verifier closes WO. |
| E | Internal or vendor work, with accountable internal PIC for vendor work. |
| F | Ordinary cancellation only before in_progress. |

No additional user notes. These six preferences are accepted design inputs for subsequent work, not formal GA sign-off. Other draft assumptions (including standalone WO authorization, requester feedback, rework, specific actor grants, company scope, import identity, cost thresholds and exceptional cancellation) remain proposals unless already confirmed elsewhere. D-10/D-11/D-13 formal status remains PENDING. No code, enum, migration, role grant or production changes. Proceed with D-02/D-03 preventive rule review before R2-002 schema implementation.
