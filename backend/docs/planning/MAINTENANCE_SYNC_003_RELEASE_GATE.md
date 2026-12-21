# SYNC-003 — Integration and release gate

Tanggal 2026-12-09. Baseline lokal dilaporkan: 616 passed / 5577 assertions pada 594bfca.
Tidak mengesahkan SOP D-01, D-10, D-11 atau deployment.

## Uji teknis
- Existing D/E: explicit OfficeAsset ID, source GRN, unique link, actor & scope permission, replay dan audit snapshot.
- Existing F/G: correction guard, legacy/type/flag/company guard, beda PT PO/GRN, transfer send/receive, read-only lokasi.
- Baru: late unique collision rollback (batch, profile, counter, balances, movements); retry setelah simulasi rekonsiliasi.
- Baru: tiga test dua proses PHP dengan barrier readiness: same key, competing overlapping batches, disjoint units. Fixture committed, cleanup ID-specific, FK aktif. Worker wajib testing/mysql/purchasing_test.
- Jalankan secara serial (bukan --parallel) pada DB test terisolasi; jangan berbagi DB test dengan suite lain yang sedang berjalan.
- Gate teknis: laporan pengguna 620 passed / 5672 assertions (109.93s) pada 5516daf setelah pemulihan role orphan. Tidak ada perubahan schema/role/stock/API.
- Race lintas GRN/company, perubahan eligibility bersamaan dengan registrasi, transfer bersamaan dengan registrasi, per-PT scope final, dan replay lintas key/actor yang lebih luas belum diuji paralel. Jangan klaim coverage penuh. Lanjutkan bila risk review mensyaratkan sebelum release.

## Isolasi fixture RBAC dan pemulihan DB test
- Run 6da9511 dilaporkan 594 passed / 26 failed, 5466 assertions. Concurrency fixture sebelumnya menyisakan role hr dan permission baru setelah user dihapus; production RolePermissionSeeder memang sengaja melewati RBAC yang telah diinisialisasi. Tidak mengubah seeder atau permission production.
- Pembuatan role/permission fixture dipindah ke transaksi setup, cleanup hanya menghapus ID yang dibuat fixture; grants role existing tidak diubah. Assertions memeriksa role dan permission IDs sebelum/sesudah. Runtime terverifikasi melalui laporan pengguna.
- DB purchasing_test lama mungkin sudah mengandung role hr orphan dari run sebelumnya. Hentikan semua test, verifikasi APP_ENV=testing, DB=mysql/purchasing_test dan daftar role/users/permission. Jika hanya role hr tanpa user/grant yang terbukti dibuat test lama (dengan kemungkinan super_admin kosong dari migration), hapus hanya role orphan itu di DB test. Jangan menghapus role existing yang digunakan atau menjalankan seeder production. Permission standalone tidak memicu guard seeder dan boleh dipertahankan. Jika DB test memang disposable, alternatif rebuild dengan migrate:fresh --env=testing setelah verifikasi dan persetujuan lokal; jangan lakukan pada DB development/production.
- Concurrency tersendiri 3 passed / 82 assertions; role orphan id 10681 teridentifikasi di DB test dan dipulihkan lokal. Full suite 620 passed. Gate release tetap pending.

## Audit data sebelum rollout (belum dilakukan)
Jalankan SELECT read-only pada salinan production yang diotorisasi, setelah schema Maintenance tersedia; bukan langsung migrate production. Jika tabel belum ada, laporkan sebagai belum diterapkan. Simpan hasil agregat, jangan salin data pribadi/serial. 
```sql
SELECT COUNT(*) FROM maintenance_assets WHERE office_asset_id IS NULL;
SELECT COUNT(*) FROM items WHERE is_asset_trackable = 1 AND item_type <> 'office_asset';
SELECT COUNT(*) FROM maintenance_assets ma
JOIN office_assets oa ON oa.id = ma.office_asset_id
WHERE NOT (ma.item_id <=> oa.item_id)
   OR ma.asset_code <> oa.asset_code
   OR (ma.source_goods_receipt_item_id IS NOT NULL
       AND (NOT (oa.source_type <=> 'goods_receipt_item')
         OR NOT (oa.source_id <=> ma.source_goods_receipt_item_id)
         OR NOT (oa.source_unit <=> ma.receipt_unit_ordinal)));
SELECT COUNT(*) FROM maintenance_assets ma
JOIN goods_receipt_items gri ON gri.id = ma.source_goods_receipt_item_id
JOIN goods_receipts gr ON gr.id = gri.goods_receipt_id
JOIN purchase_orders po ON po.id = gr.purchase_order_id
WHERE NOT (ma.company_id <=> po.company_id)
   OR ma.receipt_unit_ordinal IS NULL
   OR ma.receipt_unit_ordinal > (gri.qty_received - gri.qty_damaged);
SELECT COUNT(*) FROM maintenance_assets ma
JOIN companies c ON c.id = ma.company_id WHERE c.deleted_at IS NOT NULL;
SELECT COUNT(*) FROM maintenance_assets ma
JOIN office_assets oa ON oa.id = ma.office_asset_id
WHERE NOT (ma.serial_number <=> oa.serial_number);
```
Null link dapat sah untuk aset legacy non-Inventory; serial berbeda bisa menandakan metadata belum tersinkron. Audit bukan perintah auto-fix. Ketidaksesuaian yang relevan wajib direkonsiliasi secara manual, tidak menebak unit dari ordinal.

## Blocker dan backlog
- D-01, D-10, D-11 pending. Hak global existing tetap; belum ada isolasi per-PT final.
- Serial Inventory vs Maintenance belum memiliki aturan sumber kebenaran yang disahkan. Field lokasi manual bukan PT lokasi. Profile kendaraan menampilkan owner existing.
- Registrasi non-GRN (adjustment, conversion, legacy, gedung/fasilitas) di luar kontrak aktif; jangan buka jalur baru tanpa keputusan.
- Prefix/sequence internal dan replay kontrak lama perlu review.
- Backup, restore drill, migration review, data audit, GA sign-off dan UAT sebelum main/production. R1-009 dapat disiapkan setelah gate teknis lokal lulus; release gate tetap terbuka.
