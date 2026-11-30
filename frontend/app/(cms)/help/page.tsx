const topics = [
  { question: "Bagaimana membuat purchase order?", answer: "Pilih PT penerbit dan karyawan, lalu ketik nama supplier serta barang atau pilih sugesti riwayat PO dan stok. Barang baru memerlukan kategori dan izin pembuatan. Lengkapi diskon, pajak, serta catatan, lalu simpan draft. Buka detail PO untuk mengajukan persetujuan." },
  { question: "Kapan stok barang berubah?", answer: "Menyimpan Penerimaan Barang langsung menambah jumlah barang layak pakai pada PT tujuan. Menyimpan Distribusi Barang langsung mengurangi stok PT asal. Tidak ada langkah persetujuan tambahan pada kedua proses ini. Periksa PT, barang, dan jumlah sebelum menyimpan." },
  { question: "Bagaimana memperbaiki jumlah penerimaan yang salah?", answer: "Buka rincian Penerimaan Barang lalu pilih Koreksi Jumlah Penerimaan. Masukkan total fisik termasuk yang rusak, jumlah rusak, dan alasan. Koreksi langsung menyesuaikan stok serta menyimpan riwayat. Fitur ini memerlukan izin penerimaan dan penyesuaian stok. Jumlah aset layak pakai tidak dapat diubah lewat koreksi ini karena setiap aset sudah memiliki kode dan riwayat." },
  { question: "Bagaimana memindahkan barang ke PT lain?", answer: "Gunakan Transfer Antar-PT. Pilih PT asal, PT tujuan, serta barang, lalu simpan draft. Kirim transfer saat barang berangkat: stok asal berkurang dan barang tercatat dalam perjalanan. Pilih Terima transfer setelah barang tiba agar stok tujuan bertambah. Transfer berbeda dari distribusi kepada karyawan." },
  { question: "Apa perbedaan barang habis pakai dan aset kantor?", answer: "Barang habis pakai, seperti kertas, dicatat pemakaiannya melalui distribusi. Aset kantor, seperti mouse atau laptop, memiliki kode per unit. Pilih kode aset saat diserahkan; jumlah aset harus unit utuh. Buka Aset Kantor untuk melihat pemegang, mencatat pengembalian, mengganti pemegang, atau memeriksa kondisi." },
  { question: "Bagaimana menambah banyak barang dari Excel?", answer: "Buka Stok Barang, pilih Impor Excel, lalu unduh template. Gunakan kategori aktif dan jenis barang yang disediakan. Impor menambah barang baru. Kosongkan SKU agar dibuat otomatis. Stok awal di atas nol memerlukan PT tujuan dan izin penyesuaian stok. Jika ada kesalahan, perbaiki baris yang ditunjukkan sebelum mengimpor ulang." },
  { question: "Mengapa sebuah menu tidak tersedia?", answer: "Menu mengikuti kelompok akses dan izin akun. Persetujuan PO tersedia bagi HR, General Manager, dan Administrator. Master data dikelola Administrator. Jika tugas Anda memerlukan menu yang belum muncul, minta Administrator memeriksa akses akun." },
  { question: "Di mana data disimpan?", answer: "Profil PT, master data, PO, tagihan, pembayaran, dokumen, akun, dan izin tersimpan di server. Pengelola dapat memindahkan profil PT lama melalui tombol Impor PT dari browser." },
  { question: "Kapan tagihan menjadi lunas?", answer: "Tagihan lunas setelah seluruh nominal pembayaran diverifikasi. Pembayaran yang masih menunggu pemeriksaan belum mengurangi sisa tagihan." },
  { question: "Bagaimana mengelola dokumen?", answer: "Unggah PDF, PNG, JPG, atau WebP maksimal 5 MB. Catat pengiriman, penerimaan, lalu verifikasi sesuai hak akses. Unduhan berkas memerlukan akun yang berizin." },
];

export default function HelpPage() {
  return <>
    <div className="page-heading"><div><div className="eyebrow">WORKSPACE / DUKUNGAN</div><h1>Pusat Bantuan</h1><p>Panduan singkat mengelola pengadaan dan persediaan.</p></div></div>
    <section className="panel help-panel"><h2>Pertanyaan umum</h2>
      {topics.map(topic => <details key={topic.question}><summary>{topic.question}</summary><p>{topic.answer}</p></details>)}
    </section>
  </>;
}
