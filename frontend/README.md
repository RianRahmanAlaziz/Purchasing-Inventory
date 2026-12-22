# RIS Purchasing

Antarmuka Next.js untuk API Laravel Purchasing & Inventory. Semua halaman operasional menggunakan data server dan izin dari akun yang masuk.

## Menjalankan aplikasi

Jalankan Laravel dan MySQL terlebih dahulu, lalu dari direktori frontend:

~~~powershell
npm ci
npm run dev
~~~

Buka [halaman masuk](http://localhost:3000/login). Gateway menggunakan Laravel di http://127.0.0.1:8000. Untuk alamat lain, isi LARAVEL_API_URL pada .env.local dengan origin Laravel tanpa /api/v1. Untuk reverse proxy, APP_ORIGIN harus sesuai origin publik Next.js.

Sesi memakai cookie HttpOnly. Permintaan JSON dan unggah dokumen melewati gateway Next.js; browser tidak menerima bearer token Laravel.

## Modul terhubung

- Profil Perusahaan: tambah, edit, hapus, logo, dan pilihan PT aktif per akun.
- Master supplier, kategori, barang, departemen, dan karyawan.
- Jenis dan tarif pajak, termasuk masa berlaku serta pajak tambahan/potongan.
- Purchase Order: tambah, baca, edit Draft, hapus sesuai status, persetujuan, pengiriman, konfirmasi supplier, dan cetak.
- Order, penerimaan barang, stok, mutasi stok, dan distribusi.
- Tagihan Supplier, pembayaran bertahap, dan verifikasi pembayaran.
- Kuitansi & Dokumen: CRUD, unggah privat, unduh sesuai izin, kirim, terima, dan verifikasi.
- Dashboard, pengguna, role, permission, dan audit RBAC.

Isi master PT, kategori, serta karyawan/departemen sebelum membuat PO. Supplier dan barang dapat diketik bebas atau dipilih dari sugesti riwayat PO/stok. Nama baru disimpan bersama PO sesuai hak akses; barang baru memerlukan kategori. Pemilihan sugesti menautkan ID dan satuan stok yang sesuai. Angka desimal dikirim sebagai string; nilai akhir dihitung ulang oleh Laravel.

Form PO mempertahankan tampilan dokumen, dropdown pajak/satuan, serta textarea alamat dan catatan. Kop surat memakai snapshot perusahaan pada PO sehingga perubahan atau penghapusan profil PT tidak mengubah surat lama.

## Data browser dari versi sebelumnya

Pengelola dapat memakai tombol Impor PT dari browser pada Profil Perusahaan. Impor menambahkan profil yang belum ada dan mempertahankan salinan lama. Draft PO lama dimuat saat membuka form baru; lengkapi pilihan master sebelum menyimpannya. Salinan draft dihapus hanya setelah penyimpanan server berhasil.

Data demo pembayaran/dokumen lama tidak otomatis menjadi transaksi server. Key penyimpanan lama tetap dipertahankan. Tidak ada data contoh yang ditambahkan otomatis ke database operasional.

## Pemeriksaan

~~~powershell
npm run lint
npx tsc --noEmit
node --test (rg --files -g '*.test.mjs' -g '!node_modules')
npm run build
~~~

Lihat [panduan proyek](../README.md) dan [kontrak modul terhubung](../docs/api/CONNECTED_MODULES.md).

## Workspace dan Overview modul

Workspace tetap menjadi peluncur aplikasi berbasis katalog server dan permission. CSS netral Workspace dibatasi pada `.erp-workspace`; halaman operasional memakai shell, gradasi, glass effect, typography, dan komponen production. Purchasing mempertahankan RIS Purchasing. Application Switcher, sidebar collapse per pengguna/aplikasi, validasi sesi, dan Availability Guard dipertahankan.

Purchasing, Inventory, Distribution, dan Finance memakai `/apps/{key}` sebagai Overview jika izin baca ringkasan tersedia. Akses yang hanya mempunyai submenu lain diarahkan ke halaman pertama yang diizinkan. Documents dan Administration langsung ke halaman operasional; alias `/apps/{key}` lama tetap dikenali dan diarahkan tanpa halaman kartu submenu. Reporting tetap `/dashboard`. Backend tetap memutuskan otorisasi dan cakupan data.

Sumber ringkasan (periode semua waktu kecuali saldo yang merupakan kondisi saat ini):

| Modul | Sumber API existing | Penggunaan |
|---|---|---|
| Purchasing | `purchase-orders?per_page=5`, filter `status` dengan `per_page=1`; `orders/summary`; `orders?per_page=5` | Jumlah dokumen melalui `meta.pagination.total`, PO menunggu persetujuan/konfirmasi supplier, order belum selesai dari status pending/confirmed/partially_received, distribusi status order dan dokumen terbaru |
| Inventory | `items?is_active=1&per_page=1&company_id=...`; `stock-movements?per_page=5&company_id=...`; `inventory/overview?summary_only=1&company_id=...`; GRN hanya untuk seluruh PT | SKU aktif, jumlah mutasi/penerimaan, stok minimum sesuai backend, aset tersedia/digunakan. Tidak menjumlahkan kuantitas berbeda satuan |
| Distribution | `distributions?per_page=5` dan filter status dengan `per_page=1` | Jumlah distribusi, persiapan, dikirim, selesai dan dokumen terbaru sesuai cakupan pengguna |
| Finance | `invoices?per_page=5`; `payments?per_page=5` | Jumlah dokumen dan lima dokumen terbaru; tidak menghitung nominal dari satu halaman |

`dashboard/overview` hanya dipakai untuk chart jumlah mutasi atau status distribusi oleh super_admin dengan reports.view dan tanpa filter PT. Agregat report tersebut tidak dipakai untuk menggantikan cakupan operasional GM atau ringkasan PT tertentu. Filter PT mengubah sumber ringkasan Inventory; GRN yang API-nya belum mendukung filter PT tidak ditampilkan sebagai jumlah PT tersebut.

Nilai nol, loading, error/403, metadata total tidak tersedia, dan daftar kosong dibedakan. Request ringkasan dibatasi 1–5 baris; tidak memakai apiList untuk mengumpulkan seluruh dataset. Tidak ada cache bersama antar akun/perusahaan, polling, endpoint, status bisnis, permission, atau database baru.

Belum ditampilkan: tren per periode karena tidak ada API time-bucket; KPI PO aktif lintas status; agregat nominal Finance, outstanding, overdue, pembayaran selesai, dan chart finansial karena API daftar belum menyediakan agregat/status filter serta kontrak mata uang yang diperlukan. Tautan tindakan Finance memakai filter halaman existing, tanpa mengklaim jumlah yang belum didukung API. Purchase Request tidak tersedia. Maintenance & GA memiliki backend, tetapi belum didaftarkan dalam katalog `backend/config/erp.php` dan mapping frontend; tidak ditambahkan dalam revisi ini.

Verifikasi frontend mengikuti `.github/workflows/frontend-tests.yml` dan dependency-audit. Uji visual menggunakan salinan production dan main dengan API fixture lokal terisolasi, tanpa transaksi production. Tidak ada ROADMAP.md dalam repository saat audit.
