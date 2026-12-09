# Penyimpanan langsung dan impor Stok Barang

Revisi 28 November 2026, branch pengembangan `main`.

## Alur tanpa konfirmasi

- POST penerimaan menyimpan dokumen, stok layak pakai per PT, unit aset,
  dan progres Order dalam satu transaksi. Simpan adalah tindakan final;
  tidak ada approval atau konfirmasi lanjutan di UI.
- PATCH penerimaan lama yang masih Pending juga langsung membukukan stok.
  Dokumen selesai tetap tidak dapat diubah untuk menggandakan saldo.
- POST distribusi langsung selesai, mengurangi stok PT asal, serta mencatat
  pemegang aset. Tidak memerlukan acc HR atau konfirmasi akun karyawan.
- Dokumen historis tidak diproses massal. Aksi pengiriman lama tersedia
  tanpa dialog konfirmasi. Lokasi yang belum diketahui harus dipilih dahulu.
- `grn.create` dan `distribution.create` mengizinkan Simpan langsung.
  Izin membuat distribusi tidak memberi akses mengirim dokumen lama melalui
  endpoint `/send`. Assignment role dan permission lama tidak diubah.
- Editor mengirim header `Idempotency-Key` UUID. Retry tidak menggandakan
  dokumen/stok; key yang dipakai untuk payload atau aktor berbeda ditolak.
  Kegagalan membatalkan dokumen, stok, audit, aset, dan key sekaligus.

Orkestrator `RecordGoodsReceipt`/`RecordDistribution` membukukan stok pada
jalur HTTP. Primitive domain lama dipertahankan untuk kompatibilitas data.
Approval PO, pembayaran, dan transfer antar-PT tetap seperti sebelumnya.

## Impor Excel

Tombol **Impor Excel** berada pada halaman dan modal tambah Stok Barang.
Template aplikasi: `/templates/template-import-stok-barang.xlsx`.

1. Isi sheet **Data Barang**, mulai baris 2. **Contoh** dan **Panduan** tidak
   dibaca sebagai data impor.
2. Gunakan kode kategori aktif sesuai daftar pada dialog.
3. Pilih PT jika ada stok awal positif, unggah `.xlsx`, lalu simpan impor.
4. Jika ada kesalahan, perbaiki baris yang disebutkan. Tidak ada penyimpanan
   sebagian; seluruh batch dibatalkan jika satu baris gagal.

| Kolom | Isi |
|---|---|
| sku | Opsional; kosong menghasilkan SKU otomatis |
| nama_barang | Wajib, maksimal 200 karakter |
| kode_kategori | Wajib, kode kategori aktif yang sudah ada |
| satuan | pcs, unit, set, pack, box, dus, rim, roll, kg, gram, liter, meter |
| jenis_barang | consumable atau office_asset; default consumable |
| stok_awal | Default 0; aset wajib unit utuh |
| harga | Harga acuan rupiah; angka tanpa Rp/pemisah ribuan, default 0 |
| stok_minimum | Default 0 |
| stok_maksimum | Opsional; tidak boleh di bawah stok minimum |

Impor hanya menambah **barang baru**. SKU yang sudah terdaftar/berulang
ditolak. PT berlaku untuk saldo awal seluruh file. Tidak membuat master PT
atau kategori secara otomatis. Izin membuat barang mengikuti ItemPolicy;
stok awal positif juga memerlukan `inventory.adjust`. Pembuat barang tanpa
izin penyesuaian tetap boleh mengimpor master dengan stok 0.

Saldo awal melalui StockService, disertai audit dan unit aset. Batas 5 MB,
500 baris, dan total 1.000 unit aset awal per file. Formula, DTD/entity,
relasi eksternal, arsip berbahaya, dan kuantitas tidak valid ditolak.
Parser membaca nilai tanpa ekstraksi/eksekusi file; memakai ZipArchive atau
PharData, tanpa tambahan paket Composer.

## API dan migrasi

`POST /api/v1/items/import`, multipart: `file`, `company_id` opsional,
`idempotency_key` UUID. Header `Idempotency-Key` juga didukung.
Respons 201 pertama/200 replay: `data {import_id,created_count,item_ids,replayed}`.
Validasi 422: `errors.rows.{nomor_baris_Excel}.{kolom}` atau `errors.file`.
Izin salah 403; penggunaan key untuk isi berbeda 409.

Proxy mempertahankan pemeriksaan origin/sesi dan batas ukuran; multipart
diizinkan khusus endpoint upload terdaftar. Timeout impor 60 detik.

- `2026_11_28_120001_add_immediate_document_creation_keys`: metadata retry
  nullable; tidak memproses dokumen lama.
- `2026_11_28_120002_create_item_imports`: audit batch/proteksi retry.
- Migrasi harus dijalankan sebelum frontend baru dipakai. Jangan memakai
  migrate:fresh, db:wipe, atau DemoDataSeeder untuk revisi ini.
- Rollback ditolak setelah key/batch terpakai agar audit tidak hilang.
  Setelah penggunaan, pilih forward fix atau recovery backup konsisten.

## Verifikasi

| Gate | Hasil aktual |
|---|---|
| PHPUnit seluruh 40 file, serial per file | 405 tes, 3.325 assertion, lulus |
| Tes frontend Node | 74 tes lulus |
| TypeScript | lulus |
| ESLint | exit 0; empat warning gambar existing |
| Production build | exit 0; 29 route |
| Pint dan git diff --check | lulus |
| Migrasi purchasing_test | lulus, tanpa reset database |
| Migrasi purchasing lokal | lulus; stok, dokumen, aset, audit, role tetap utuh |

Pemeriksaan template meliputi render ketiga sheet, header, 500 baris input
kosong, validasi dropdown, serta pembacaan oleh parser native tanpa ekstensi
ZIP. Salinan template terisi diuji mengimpor satu baris Data Barang tanpa
membaca Contoh. Salinan public dan unduhan identik (SHA-256).

Build sempat menampilkan peringatan keamanan versi Next.js existing dan
berhasil setelah retry. Tidak ada perubahan dependency dalam revisi ini.
Bootstrap Boost tetap terhalang DNS Packagist pada dry-run; seluruh gate
berjalan memakai dependency terpasang.

Snapshot lokal sebelum migrasi tersimpan di storage/app/private/
stock-save-import-before-01M8GJ9QBYZD2BB32H6JNNCD0V.json. Verifikasi saldo
per PT terhadap proyeksi total menemukan nol selisih. Tidak ada dokumen lama
yang dibukukan ulang oleh migrasi dan tidak ada assignment role yang berubah.

Template unduhan: outputs/item-import-20261128-23b7/.
Tidak ada push, merge, atau deployment production dalam pengerjaan ini.
