# ERP Workspace · FE-00
**Tinjauan desain dan arsitektur** · 21 Desember 2026 · main @ 9e0e447 · Menunggu persetujuan

**Rekomendasi** — Pertahankan halaman operasional dan satu sesi Laravel. Tambahkan pemilih aplikasi di /workspace. Terapkan tujuh aplikasi yang tersedia secara bertahap. Aktifkan Maintenance & GA hanya saat katalog, izin, tujuan halaman dan cakupan perusahaan siap. Pisahkan gangguan sistem di /system-maintenance.

## 1. Audit proyek

| Area | Temuan dari sumber | Konsekuensi desain |
|---|---|---|
| Struktur | Next 16.4.6 App Router, React 19.3, TypeScript, Tailwind 4, CSS global dan fitur, Flaticon. 166 berkas frontend terlacak. app berisi root, login, grup (cms) dengan 24 halaman dan satu proxy. | Pertahankan URL. Hindari mengubah CSS tabel dan cetak secara global. Baca panduan lokal Next sesuai frontend/AGENTS.md sebelum menulis kode. |
| Masuk | app/page.tsx menuju /login. LoginView memakai purchaseOrderHref lalu workspaceHome. Layout (cms) memeriksa auth/me dan mengarahkan 401 maupun 403 ke login. | Login biasa menuju workspace. Pertahankan tautan PO tervalidasi. Pisahkan penolakan akses dari sesi kedaluwarsa. |
| Sesi | lib/backend.ts memanggil Laravel tanpa cache. app/api/[...path]/route.ts meneruskan Bearer dari cookie HttpOnly ris_session, memeriksa Origin dan Idempotency-Key. lib/api.ts membaca JSON dan menangani 401. | Pertahankan nama cookie meski identitas berubah. Jangan kirim token ke komponen klien. Gunakan satu klasifikasi error untuk SSR dan browser. |
| Navigasi | DashboardShell memasang Session, CompaniesProvider, TopNav, Sidebar. navigation.ts menggabungkan izin, nama role dan employee_id. NotificationMenu melakukan polling PO setiap 20 detik. | Pisahkan navigasi per aplikasi. Jangan hilangkan pembatasan legacy sebelum ada pengganti setara dari backend. Hentikan polling saat downtime. |
| Fitur | features memuat auth, dashboard, modules, companies, users, categories, suppliers, items, inventory, stock-movements, purchase-orders, orders, goods-receipts, distributions, payments dan receipts. Belum ada area GA. | Gunakan data, validasi dan form lama. Pisahkan aset kantor /assets dari aset Maintenance. |
| UI | components/ui memuat Button, Icon, Badge, SearchableSelect, Modal, Pagination, usePagination, ExportButton, PrintPreview dan DecimalInput. lib memuat utilitas kuantitas, pajak, periode, draft, unit dan paginasi. | Gunakan kembali komponen ini. Konsolidasikan input, tabel, upload, dialog konfirmasi, dropdown, drawer, tabs, breadcrumb, timeline, skeleton dan keadaan kosong/error dari fitur saat dibutuhkan. |
| Identitas | app/layout.tsx, LoginView, Sidebar dan DashboardShell masih memakai RIS Purchasing. theme.css memakai Segoe UI. | Satu konfigurasi publik untuk nama, logo, favicon, metadata, warna, footer dan kontak opsional. Audit juga error, halaman 404 dan judul tab. |
| Kontrak | Laravel route:list menemukan 310 rute api/v1, termasuk 150 Maintenance. Tidak ada selisih metode, URI dan action dengan [inventaris](../backend/docs/maintenance-routes.json). [Kontrak](../backend/docs/MAINTENANCE_API_CONTRACT.md) memuat aturan tambahan. | Inventaris tidak membuktikan hak akses per record. Verifikasi controller, policy, validator dan tes per aksi. |

## 2. Arsitektur usulan

```text
Browser → Next /api/* → lib/backend.ts → Laravel /api/v1/*
SSR     ──────────────→ lib/backend.ts ↗
Root · identitas, status layanan, aksesibilitas
 ├─ /login                            publik
 ├─ /system-maintenance                mandiri, aset lokal
 └─ sesi tervalidasi · auth/me + erp/apps
     ├─ /workspace                     header tanpa sidebar
     └─ DashboardShell                 header + switcher + sidebar
         ├─ halaman lama               URL dan state fitur tetap
         └─ /maintenance/*             scope GA per pengguna dan PT
```

Pindahkan validasi sesi ke fungsi server bersama. Letakkan workspace di luar shell bersidebar. Periksa izin halaman juga saat membuka URL langsung dan berpindah aplikasi, karena layout dapat dipakai ulang. Laravel tetap memutuskan setiap operasi. Pisahkan state sesi, pilihan PT dan data fitur. Simpan hanya preferensi sidebar per pengguna dan aplikasi. Kosongkan state privat saat berganti akun.

**Katalog** — GET /api/erp/apps di Next meneruskan GET /api/v1/erp/apps. [ApplicationCatalog](../backend/app/Domain/Authorization/Services/ApplicationCatalog.php) mengembalikan data berupa array key, name, description, icon yang sudah terurut. Pertahankan urutan API. Cocokkan key ke peta rute dan ikon lokal, lalu saring tujuan yang belum tersedia. Gunakan hasil yang sama untuk launcher dan switcher. Bedakan memuat, gagal dengan tombol ulang, tanpa izin, dan pencarian tanpa hasil. Jangan menambah aplikasi dari daftar statis saat API gagal.

## 3. Wireframe untuk persetujuan

Teks dalam kurung siku menunjukkan kontrol atau nilai dari API. Contoh kartu menggambarkan pengguna dengan seluruh akses pada katalog saat ini.

### A · ERP Workspace

```text
[Logo] ERP Workspace  [⠿ Aplikasi]                  [Notifikasi] [Avatar ▾]
─────────────────────────────────────────────────────────────────────────
[Tanggal lokal]                                      Ruang kerja Anda
Selamat datang, [nama pengguna].
Pilih aplikasi untuk memulai pekerjaan Anda.

[Cari aplikasi berdasarkan nama atau fungsi …                       ×]

[Keranjang       ↗] [Paket          ↗] [Truk           ↗] [Dompet      ↗]
[Purchasing       ] [Inventory       ] [Distribution    ] [Finance      ]
[Pengadaan dan PO ] [Stok, penerimaan] [Permintaan barang] [Tagihan, bayar]

[Berkas          ↗] [Grafik         ↗] [Perisai        ↗]
[Documents        ] [Reporting       ] [Administration  ]
[Kelola dokumen   ] [Laporan operasi ] [Pengguna & izin ]

                     Integrated Management System
```

Kartu berupa satu tautan utuh, fokus terlihat dan deskripsi dapat membungkus. Cari tanpa membedakan kapital. Avatar membuka profil dan keluar. Ikon peluncur berupa kisi 3×3. Notifikasi mengikuti sumber yang diizinkan. Kartu GA berikon kunci pas muncul mengikuti posisi dari API setelah disetujui.

### B · App Switcher

```text
[⠿] ERP Workspace     Inventory      [Perusahaan ▾]         [Lonceng] [Profil ▾]
┌──────────────────────────────┐
│ Semua aplikasi           [×] │     Inventory / Stok Barang
│ [Cari aplikasi …           ] │     Stok Barang
│ ✓ Inventory                  │     [Filter]             [Aksi berizin]
│   Purchasing                 │     ──────────────────────────────────
│   Distribution               │     [Konten halaman aktif]
│   …                          │
│ Kembali ke ERP Workspace  →  │
└──────────────────────────────┘
```

Fokus masuk ke pencarian, Tab menjangkau tautan, Esc menutup dan mengembalikan fokus. Tandai aplikasi aktif secara tekstual. Minta konfirmasi bila perpindahan akan menghilangkan perubahan pengguna. Pada ponsel gunakan dialog layar penuh.

### C · Maintenance & GA

```text
[⠿] ERP Workspace    Maintenance & GA       [PT berizin ▾] [Notifikasi] [Profil]
─────────────────────────────────────────────────────────────────────────────
[«] Ringkasan    │ Maintenance & GA / Ringkasan       [Periode] [Tanggal KM]
    Pekerjaan    │ Operasional hari ini               [Waktu data dari API]
    Maintenance  │ [WO terbuka] [Aset aktif] [KM tepat waktu] [Stok ATK rendah]
    Aset         │
    Kendaraan    │ Perlu perhatian                 Jadwal mendatang
    Fasilitas    │ [Servis jatuh tempo →]          [Jadwal servis →]
    ATK          │ [Dokumen kedaluwarsa →]         [Inspeksi fasilitas →]
    Laporan      │ [Inspeksi terlambat →]          [Termin sewa →]
    Pengaturan   │
                 │ Tugas saya                     Persetujuan tertunda
                 │ [WO yang ditugaskan →]         [Hanya antrean terverifikasi]
                 │ Permintaan per status          Aktivitas terbaru
                 │ [Status dari API]              [Riwayat berizin]
                 │ [Buat permintaan] [Input meter] [Buka pemeriksaan]
─────────────────────────────────────────────────────────────────────────────
                        Integrated Management System
```

Setiap panel berdiri sendiri. Jangan merender tautan atau tindakan sebelum halaman tujuan siap. Jika akun hanya punya tugas, arahkan ke pekerjaan yang diizinkan tanpa mengambil ringkasan. Sidebar bertingkat dapat diciutkan, dengan tooltip pada fokus dan hover, indikator aktif dan grup kosong disembunyikan.

### D · System Maintenance

```text
                            ERP Workspace

                       [Ilustrasi server dan roda gigi]
                          SYSTEM MAINTENANCE
                   Sistem Sedang Dalam Pemeliharaan

           Kami sedang melakukan pemeliharaan dan peningkatan sistem
         untuk memastikan layanan ERP tetap optimal, aman, dan andal.

       Mohon tunggu beberapa saat. Sistem akan tersedia kembali setelah
                      proses pemeliharaan selesai.

                     ● Maintenance in Progress
                             [Coba Lagi]
         Pemeriksaan terakhir [waktu] · [status pemeriksaan]
               [Estimasi dari API]     [Kontak IT bila tersedia]

                    Integrated Management System
```

Latar terang, teks navy, ilustrasi lokal beraksen oranye. Gerak halus berhenti saat prefers-reduced-motion aktif. Tanpa sidebar, persentase atau hitung mundur. Gunakan footer netral sesuai aturan global yang menggantikan contoh footer perusahaan di bagian 8.

## 4. Responsif dan identitas

- Mulai 1200 px gunakan grid empat kolom, sidebar 248 px atau 72 px, filter dan tabel penuh. Pada 768–1199 px gunakan dua atau tiga kolom dan navigasi ringkas. Di bawah 768 px gunakan drawer dan panel bertumpuk, dua kartu bila cukup, satu pada lebar sempit. Pertahankan teks lengkap.
- Di ponsel dahulukan tugas dan tindakan. Target sentuh minimal 44 px, input meter dengan keyboard numerik sesuai validator, unggah foto dengan pratinjau dan pesan gagal, checklist dan form pinjaman satu kolom. Tabel lebar bergulir dalam wadah berlabel. Uji 320, 390, 768, 1024 dan 1440 px, zoom 200%, keyboard dan pembaca layar.
- Gunakan Inter lokal bila tersedia dengan fallback Segoe UI, Arial. Skala jarak 4/8/12/16/24/32 px. Navy #14243B, aksi #2563EB, latar #F5F7FB, panel #FFFFFF, teks #0F172A dan #64748B, garis #E2E8F0. Status #16A34A, #D97706, #DC2626, #0284C7 dilengkapi ikon dan label. Uji kontras sebelum memakai aksen sebagai teks.
- Identitas perusahaan dari API hanya di pemilih PT, profil perusahaan dan dokumen transaksi terkait. Nama global ERP Workspace dan footer Integrated Management System berlaku juga di login, dashboard, launcher, error dan downtime.

## 5. Peta rute dan matriks izin aplikasi

Pertahankan / dan /login. Gunakan /workspace setelah login normal, /profile dan /help sebagai halaman bersama. Untuk aplikasi lama usulkan /apps/[key] sebagai halaman awal berisi pintasan modul berizin, tanpa statistik buatan. Reporting memakai /dashboard yang sudah ada. Jangan membuat halaman kosong untuk key tak dikenal. Rute lama tetap dapat dibuka langsung dengan pemeriksaan aksesnya sendiri. Parameter tautan PO dan notifikasi wajib tetap berfungsi.

Sumber [config/erp.php](../backend/config/erp.php) dan [navigation.ts](../frontend/features/dashboard/constants/navigation.ts). Katalog memakai salah satu izin dalam baris, sedangkan halaman dan tindakan memiliki pemeriksaan tambahan. Bentuk a.{b,c} berarti a.b atau a.c pada kolom katalog.

| Key · aksen | Syarat katalog Laravel | URL lama yang dipertahankan dan batas tampilan |
|---|---|---|
| purchasing · #2563EB | po.{view,create}, orders.view | /purchase-orders memakai po.view dan po.create di menu sekarang. /approvals mengikuti pemeriksaan persetujuan PO. /orders memakai orders.view. |
| inventory · #0D9488 | items.{view,create}, inventory.{view,adjust,reconcile}, inventory.transfer.{view,create,send,receive}, assets.{view,manage}, grn.{view,create} | /items memerlukan items.view dan inventory.view di menu. /stock-movements → inventory.view, /inventory-transfers → inventory.transfer.view, /assets → assets.view, /goods-receipts → grn.view. |
| distribution · #7C3AED | distribution.{view,create,prepare,send,approve,reject} atau token employee:self dengan karyawan aktif | /distributions menjaga jalur mandiri karyawan dan pembatasan data sendiri. |
| finance · #059669 | invoices.{view,manage}, payments.{view,manage,verify} | /invoices → invoices.view, /payments → payments.view. |
| documents · #0284C7 | documents.{view,manage,send,receive,verify} | /receipts → documents.view. Unduh memerlukan akses berkas terkait. |
| reporting · #4F46E5 | reports.view | /dashboard → reports.view. |
| administration · #475569 | users.{view,manage}, roles.manage | /users → users.view, /access → roles.manage. |
| maintenance · #EA580C | **Usulan key, belum tersedia**. Laravel perlu mengembalikan entri bagi pengguna yang berhak atas minimal satu tujuan GA. | /maintenance menuju /maintenance/dashboard atau tujuan berizin pertama. Jangan mensyaratkan hak dashboard untuk semua pekerja. |

**Master data bersama** — /companies → companies.view, /suppliers → suppliers.view, /categories → categories.view, /tax-types dan /tax-rates → taxes.view, /departments → departments.view, /employees → employees.view. Pertahankan batas tambahan server. Letakkan tautan kontekstual di modul terkait. Pengguna kategori saja bisa tidak memperoleh kartu dari katalog. Sediakan akses master yang sudah diizinkan lewat navigasi bersama tanpa menciptakan aplikasi baru. Jika izin katalog hanya mengizinkan mutasi dan tidak ada tujuan aman, hilangkan kartu dan catat ketidaksesuaian untuk ditinjau.

## 6. Peta Maintenance & GA

URL UI di bawah merupakan usulan relatif terhadap /maintenance. Kolom API memakai GET relatif terhadap /api/v1/maintenance, kecuali bila disebut lain. Izin singkat di tabel ini memakai awalan maintenance. Tanda + berarti semua syarat harus terpenuhi. Setiap baris tetap tunduk pada policy, assignment, status dan cakupan data. Daftar ini untuk navigasi, bukan pemberian hak.

| UI | API | Syarat dan keputusan |
|---|---|---|
| /dashboard | ga-dashboard | ga-dashboard.view + akun aktif + role web + scope GA valid. Ringkasan operasional berada di halaman yang sama. |
| /my-work-orders | my-work-orders dan detail | work-orders.be-assigned + work-orders.execute-all-companies + work-orders.view-assigned, kelayakan akun dan penugasan valid. Pisahkan dari daftar global. |
| /requests | requests, requests/{id}/history | requests.view. Query membatasi ke pemohon sendiri tanpa tambahan requests.view-all-companies. Riwayat perlu requests.view-history. Jangan memberi label “Saya” untuk daftar global tanpa filter resmi. |
| /requests/[id] | POST requests/{id}/review, approve, reject, convert-to-work-order sesuai path aksi | requests.review, requests.approve atau requests.reject menurut aksi dan policy. Konversi membutuhkan hak pembuatan WO. Jangan menyimpulkan hak setuju dari status saja. |
| /work-orders | work-orders dan detail, history, evidence, parts | Daftar global membutuhkan view dan view-all-companies untuk ketiga kelompok requests, assets dan work-orders. Riwayat, bukti, penugasan, pengerjaan, verifikasi serta spare part punya izin tersendiri. |
| /assets dan /assets/register | assets, asset-candidates | assets.view + assets.view-all-companies untuk daftar. Kandidat perlu assets.candidates.view dan cakupan global. Registrasi membutuhkan assets.register-from-receipt dan assets.manage-all-companies. Tidak ada GET riwayat aset generik yang terverifikasi. |
| /asset-disposals | asset-disposals dan detail | asset-disposals.view, izin aksi dan scope PT pemilik/lokasi. Larang persetujuan sendiri mengikuti API. |
| /vehicles dan /vehicles/[id]/meters | vehicle-profiles, vehicle-profiles/{id}/meter-readings | vehicles.view + vehicles.view-all-companies, tambah meters.view untuk pembacaan. Alat berat sebagai jenis yang didukung data, tanpa modul kosong terpisah. |
| /operations | operational-control, operational-control/compliance | Untuk kepatuhan, operational.view + meters.view + akses baca kendaraan dan akun aktif. Jangan menghitung ulang kepatuhan. |
| /services | service-schedules, service-submissions, maintenance-plans/{id}/service-records dan service-cycles | Periksa plans.view, services.view dan policy kendaraan per operasi. Riwayat mengikuti plan yang dipilih. |
| /documents | document-monitoring, vehicle-profiles/{id}/document-requirements | documents.view dalam namespace Maintenance dan policy terkait. File melalui download berizin. |
| /vehicle-loans dan /my-vehicle-loans | vehicle-loans, my-vehicle-loans | vehicle-loans.view atau vehicle-loans.view-own sesuai jalur. Jalur milik sendiri memerlukan relasi karyawan. |
| /facility-checks | facility-checks | facility-checks.view atau facility-checks.view-assigned dengan penugasan. Inspeksi gedung memakai check_type building_condition. complete, followup dan cancel terpisah. |
| /leases | leases, leases/due, leases/{id}/terms/{term}/history | leases.view dan scope. Riwayat termin dan file privat dibuka dari detail. |
| /atk | atk/summary, atk/movements, atk/low-stock, atk/counts, atk/procurement-proposals | Laporan membutuhkan inventory.view (izin global) + atk.view + atk.view-all-companies. Opname juga memerlukan inventory.adjust, atk.opname dan atk.opname-all-companies. Periksa hak usulan terpisah. |
| /reports | ga-reports/audit, ga-reports/audit/export, ga-dashboard/export | ga-reports.view untuk audit, ga-dashboard.view untuk ringkasan. Tambah ga-reports.export untuk CSV serta scope laporan. |
| /settings/calendar dan /settings/plans | operational-calendars, national-holiday-sets, vehicle-profiles/{id}/maintenance-plans | calendars.view atau plans.view sesuai resource, dengan policy kendaraan. |
| /settings/documents dan /settings/reminders | document-requirements/{id}/rules, companies/{id}/preventive-reminder-configs | Aturan dibuka dalam konteks requirement. Periksa hak dokumen dan preventive-reminders.config.view sesuai resource. |

**Batas desain** — Jangan menawarkan antrean gabungan persetujuan, timeline seluruh aset, daftar personal global atau tombol ekspor umum sebelum ada kontrak yang mendukungnya. Gunakan riwayat per permintaan/WO atau audit yang diizinkan. Setiap fase harus menguji izin aktual termasuk penolakan sebelum menampilkan menu.

## 7. Integrasi dan integritas data

1. **Sesi.** POST auth/login lalu GET auth/me dengan cookie yang ada. Gunakan data.user.permissions, validasi ulang setelah pergantian akun dan pemulihan. POST auth/logout eksplisit. Jangan menyimpan token, sandi atau berkas privat di browser storage.
2. **Perusahaan.** useCompanies memakai companies atau purchase-orders/suggestions/companies. inventory/companies juga mempunyai pemeriksaan sendiri. Tidak ditemukan GET daftar PT berdasarkan ResolveMaintenanceCompanyScope di antara 150 rute. Usulkan GET /api/v1/maintenance/companies yang hanya mengembalikan id dan nama PT berizin untuk konteks terkait, atau perluasan auth/me setara. Jangan mencoba ID satu per satu. default_company_id hanya preferensi jika terdapat pada daftar itu. Tanpa PT valid, tampilkan informasi akses dan jangan memuat data PT.
3. **Isolasi.** Saat berganti PT, hentikan GET lama, kosongkan tabel, modal, pilihan dan ringkasan sebelum memuat ulang. Kunci data pada user, aplikasi, PT, filter dan generasi permintaan. Abaikan respons terlambat dan company_id yang berbeda. Gunakan private, no-store. Bersihkan data saat 403 karena scope dicabut. Jangan menambahkan company_id ke endpoint yang menolak parameter tersebut. Tandai daftar global dengan jelas dan jangan tampilkan sebagai hasil filter PT.
4. **Dashboard.** GET ga-dashboard membutuhkan company_id. date_from dan date_to opsional dalam YYYY-MM-DD, maksimal 366 hari inklusif, default bulan berjalan WIB. km_date tidak boleh di masa depan. Gunakan data.as_of_utc, timezone, period dan basis. [Controller](../backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php) dan [query](../backend/app/Domain/Maintenance/Queries/BuildMaintenanceGaDashboard.php) menentukan makna metrik.
5. **Pemetaan metrik.** Pakai assets.active, work_orders.open, requests.statuses, km_compliance.on_time_percent, service.assets_due_or_overdue, service.plan_statuses, documents.validity_statuses, documents.check_statuses, atk.low_stock_skus, facility.overdue serta leases.due_today dan date_passed. Termin lewat tanggal tidak menunjukkan tunggakan pembayaran. Nilai null berarti belum tersedia. Jangan mengubahnya menjadi nol. Ambil daftar rinci hanya jika izin dan filter sesuai.
6. **Transaksi.** Pertahankan envelope data, errors dan meta.pagination. UUID per tindakan bila idempotency_key diterima, expected_sequence_no sesuai validator. Kunci tombol selama proses. Pada timeout atau gangguan tandai hasil belum diketahui, cek riwayat dan status server sebelum pengguna mencoba ulang dengan key dan payload identik. Jangan kirim ulang otomatis. Pertahankan angka desimal dan ledger persediaan tunggal. Hindari pembaruan optimistis transaksi kritis.
7. **Berkas.** Proxy saat ini membatasi unggah multipart, unduhan dan ukuran body. Tambah daftar eksplisit metode, path, MIME dan batas sesuai validator per modul untuk bukti, file, sewa dan CSV. Pertahankan Origin, no-store dan nosniff. Jangan membuka wildcard atau URL penyimpanan. Pastikan ItemImportDialog yang memakai fetch langsung ikut klasifikasi error.

## 8. Gangguan sistem dan pemulihan

**Masalah terverifikasi.** Middleware PreventRequestsDuringMaintenance Laravel melempar HttpException untuk permintaan JSON pada konfigurasi down biasa. [bootstrap/app.php](../backend/bootstrap/app.php) merender pesan generik tanpa meneruskan header exception pada jalur tersebut. SaveDocument, SaveFinance dan penyimpanan bukti juga dapat memberi 503. Proxy Next menyamakan 5xx JSON dan respons tidak dikenal dengan 502. Pesan generik tidak cukup untuk menyimpulkan sistem sedang down.

**Usulan kontrak minimum.** Hanya saat Laravel menolak karena maintenance aktif, tambahkan code SYSTEM_MAINTENANCE ke envelope error 503 dan pertahankan Retry-After jika tersedia. Konfirmasi dari status maintenance Laravel pada penanganan exception, tanpa mencocokkan teks. Pertahankan penanganan default untuk kegagalan lain. Teruskan status, code dan header aman di Next sebelum parsing umum. Jangan bocorkan HTML atau stack trace. Verifikasi GET /api/v1/health yang sudah publik tetap melalui middleware global dengan Accept JSON, termasuk saat down. Jangan gunakan jalur bypass. Jika respons tidak bertanda, tampilkan gangguan umum sampai ada konfirmasi positif.

| Keadaan | Perilaku |
|---|---|
| 503 bertanda | Satu tampilan mandiri untuk login, SSR, workspace, aplikasi dan permintaan klien. Bekukan aksi, hentikan polling dan GET operasional. Pertahankan sesi. Saat form aktif gunakan lapisan layar penuh dengan konten belakang inert agar draft aman tetap di memori. |
| 503 lain | Jelaskan fitur sementara gagal. Jangan mengunci seluruh ERP, menghapus sesi atau mengulang mutasi. |
| Koneksi putus atau timeout | Tampilkan informasi koneksi dan opsi cek ulang. Bedakan dari respons 500 server dan 502 gateway. |
| 401 | Login gagal tetap di form. Sesi terautentikasi yang berakhir kembali ke login. |
| 403 | Tampilkan akses ditolak dan tautan aman. Jangan menghapus token karena izin modul kurang. |
| 404, 409, 422, 429 | Tampilkan data tidak ditemukan, konflik yang perlu dimuat ulang, validasi per bidang, atau batas laju sesuai status. |

**Pemulihan.** Pada login awal cek health tanpa cache. Saat downtime gunakan satu timer setelah permintaan sebelumnya selesai, mulai 30 detik, lalu 60, 120 hingga 300 detik. Hormati Retry-After berupa detik atau tanggal meski lebih panjang. Tombol manual mengikuti batas server dan dinonaktifkan saat pemeriksaan berlangsung. Batalkan timer dan GET saat unmount. Tampilkan waktu pemeriksaan terakhir dan status melalui aria-live. Jangan menyimpulkan sistem pulih dari HTML, redirect atau respons jaringan gagal.

Setelah health 200 dengan data.status ok, validasi auth/me, katalog dan scope. Tanpa sesi kembali ke login. Untuk sesi valid, buka kembali hanya GET internal yang diizinkan atau /workspace. Tolak URL eksternal, protokol relatif dan loop pemulihan. Jangan pulihkan data form lintas akun/PT. Jangan mengulang POST, PATCH, PUT atau DELETE termasuk login, upload dan logout. Untuk transaksi yang sedang berjalan, cek hasil di backend sebelum membuka kembali aksi.

## 9. Roadmap dan strategi pengujian

| Fase | Hasil yang ditinjau | Uji penerimaan utama |
|---|---|---|
| FE-00 | Audit, arsitektur, empat wireframe dan kontrak | Inventaris rute, lint, tes dasar, persetujuan desain dan branch. |
| FE-01 | Branding, workspace, launcher, shell, pemulihan sistem | Login, PO deep link, pergantian aplikasi tanpa login ulang, keyboard, tanpa izin, SSR dan navigasi klien, semua kasus gangguan di bawah. |
| FE-02 | Katalog GA, sidebar, dashboard dan pemilih PT | Dua akun, dua PT, akses dicabut, respons tertunda, PT kosong, scope salah, pekerja tanpa akses dashboard. |
| FE-03 | Aset, registrasi dan kendaraan | Bedakan aset kantor, kandidat penerimaan dan hak pengelolaan, cegah registrasi ganda. |
| FE-04 | Meter, operasi, servis preventif, dokumen dan pengingat | KM/hourmeter seluler, tanggal WIB, aturan dokumen dan berkas privat. |
| FE-05 | Permintaan, keputusan, WO dan bukti | Pemohon, peninjau, PIC, konflik urutan, verifikasi dan unggah terputus. |
| FE-06 | Pinjaman dan pelepasan aset | Serah terima, pengembalian, lokasi berbeda, persetujuan sendiri ditolak. |
| FE-07 | Pemeriksaan fasilitas dan sewa | Checklist seluler, tindak lanjut, riwayat termin dan akses file. |
| FE-08 | ATK, inventori dan pengadaan | Rekonsiliasi ledger, opname, usulan ganda, regresi PO, penerimaan dan transfer. |
| FE-09 | Pelaporan, audit, ekspor dan UAT | CSV berizin, filter periode, aksesibilitas, layar kecil, regresi seluruh alur. |

**Uji gangguan FE-01** — Gunakan respons simulasi untuk 503 bertanda maupun kegagalan penyimpanan, 500, timeout, HTML, 401 dan 403. Uji sebagai tamu, pengguna aktif, saat mengisi form dan saat menunggu transaksi. Verifikasi tidak ada polling ganda, cookie tetap saat 503, Retry-After dihormati, serta jumlah mutasi tetap satu setelah klik ganda dan pemulihan. Uji sesi tetap aktif dan sesi berakhir. Jalankan artisan down/up hanya di lingkungan lokal atau staging terisolasi dengan pemulihan terjamin.

**Pemeriksaan tiap fase** — Ikuti .github/workflows/frontend-tests.yml dengan Node 24, lint, next typegen, tsc --noEmit, seluruh tes features dan lib, build serta uji browser sesuai fase. Tambahkan tes kontrak Laravel pada lingkungan pengujian terisolasi jika kontrak disetujui. Catat hasil, regresi dan perintah commit untuk pemilik. Jangan menjalankan commit, push, merge atau deployment tanpa instruksi.

**Hasil FE-00** — Node lokal 22.14.0 memerlukan --experimental-strip-types untuk berkas TypeScript. Percobaan awal tanpa flag gagal memuat lima suite lib. Setelah memakai flag, seluruh 130 tes features dan lib lulus. npm run lint menghasilkan 0 error dan 4 peringatan. Tidak ada build, perubahan database, pengujian down/up atau UAT browser pada tahap dokumen. Hasil ini tidak menyatakan login lokal sudah pulih. Pastikan skema autentikasi lokal lengkap sebelum UAT.

## 10. Risiko dan keputusan yang diperlukan

| Risiko | Mitigasi dan keputusan |
|---|---|
| Kartu GA terlihat sebelum layanan siap | Setujui penambahan katalog Laravel terpisah. Pertahankan tujuh key saat ini sampai tujuan siap. Jangan menambah izin atau role. |
| Kebocoran antarperusahaan | Setujui sumber daftar PT terotorisasi untuk GA. Sampai tersedia, tahan dashboard yang membutuhkan PT. |
| Gangguan fitur mematikan ERP | Setujui penanda 503 dan penerusan Retry-After. Uji 503 penyimpanan sebagai kasus negatif. |
| Regresi bookmark dan akses PO | Uji setiap URL lama langsung, dengan dan tanpa izin, termasuk pengguna karyawan. Pertahankan fallback halaman lama saat merilis bertahap. |
| Data transaksi tercatat dua kali | Cegah pengiriman ulang, periksa riwayat, pertahankan idempotensi server dan uji gangguan sesudah server menyimpan. |
| Perubahan pengguna ikut tercatat | Saat audit branch lokal main, frontend/package-lock.json sudah berubah. Jangan sertakan perubahan itu. Konfirmasi nama branch pengembangan sebelum implementasi. |

**Persetujuan yang diminta** — Setujui arsitektur dan wireframe FE-01, tentukan branch pengembangan, dan konfirmasi ruang lingkup perubahan backend di atas. Bila backend belum disetujui, bagian yang bergantung padanya tetap dinonaktifkan.

Perintah opsional untuk pemilik setelah dokumen disetujui dan berada pada branch yang sesuai, belum dijalankan.

```powershell
git add -- outputs/ERP-Workspace-FE-00.md
git commit -m "docs: audit frontend dan rancangan ERP Workspace FE-00" -- outputs/ERP-Workspace-FE-00.md
```
