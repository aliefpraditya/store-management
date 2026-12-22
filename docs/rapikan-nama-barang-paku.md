# Merapikan nama barang paku

Status: **draf**. Belum ada data toko yang diubah. Draf dibuat dari database dev `store_mitra_utama` (44 barang: semua di kategori Paku, ditambah satu palu yang salah kategori). Alur dan alatnya sama dengan [pipa](rapikan-nama-barang-pipa.md), [cat](rapikan-nama-barang-cat.md), dan [amplas](rapikan-nama-barang-amplas.md).

## Tujuan

Paku adalah kategori dengan **baris penjualan terbanyak** (155 baris dalam sebulan), jadi pencarian di kasir paling sering lewat sini. Namanya sudah hampir seragam; yang tersisa hanya tanda inci yang acak (`3''`, `1'`, `1 INCI`), satuan yang tidak rapat (`10 cm`), huruf kecil, merek yang tidak di tempat yang sama, dan dua barang yang bukan paku. Perbaikan pencarian di kode adalah pekerjaan terpisah; dokumen ini hanya soal **data**.

## Aturan yang dipakai

| Aturan | Contoh |
|---|---|
| Nama diawali `PAKU` (kata jenis di depan) | `PAKU BETON …`, `PAKU RIVET …` |
| **Merek tepat setelah jenis paku** bila kolom merek terisi; merek di akhir nama dipindah ke sana | `PAKU BETON 3''` bermerek MATRIX menjadi `PAKU BETON MATRIX 3"`; `PAKU BETON HITAM 50MM MILLION` menjadi `PAKU BETON MILLION HITAM 50MM` |
| Tanda inci `"` | `2''` → `2"`, `1'` → `1"`, `1 INCI` → `1"`, `1 1/2 "X8` → `1 1/2"X8` |
| Pecahan campuran dengan spasi | `21/2INCI` menjadi `2 1/2"` |
| Satuan rapat dan huruf kapital | `10 cm` → `10CM`, `400gr` → `400GR`, `Paku Pines` → `PAKU PINES` |
| Desimal dengan titik | `0,5OZ` → `0.5OZ` |
| Angka polos di `PAKU` dan `PAKU KAPAL` adalah **cm** (sama seperti ukuran paku lain) | `PAKU 8` → `PAKU 8CM`, `PAKU KAPAL 5` → `PAKU KAPAL 5CM` |
| Rentang ukuran paku beton tanpa satuan adalah **inci** | `PAKU BETON VRP 1-1 1/2` → `PAKU BETON VRP 1-1 1/2"` |
| Barang yang bukan paku dipindah kategori | roofing screw ke BAUT, palu ke PALU |

Batas aturan:
- Ejaan yang mungkin salah hanya **dicatat**, tidak diubah: `RVET` (mungkin `RIVET`), `KALSIBOT` (mungkin `KALSIBOARD`).
- Ukuran tanpa satuan yang belum tercakup aturan hanya **ditandai**, tidak ditebak. Angka pada `PAKU RIVET 423/429/…` adalah nomor model, bukan ukuran, jadi tidak ditandai.
- Stok kosong **tidak** membuat barang dinonaktifkan, dan tidak ada nama kembar di kategori ini, jadi tidak ada barang yang dinonaktifkan.
- Merek yang sudah di tempat yang benar tidak disentuh, dan kolom merek tidak diganti.
- Barang berisi kata paku di kategori lain (`KLEM PIPA … + PAKU`, `VITAL NAILS LEM PAKU`, `ISIAN STAPLES TEMBAK`, `WIPRO STAPLES GUN`) bukan paku dan tidak termasuk draf.

## Hasil draf

Berkas: [storage/app/private/paku-rename-draft.csv](../storage/app/private/paku-rename-draft.csv) (pemisah `;`; kolom sama dengan draf pipa dan cat; folder ini diabaikan git).

| | Jumlah |
|---|---|
| Barang dicek | 44 |
| Baris di CSV | 35 |
| Nama berubah | 34 |
| Kategori pindah | 2 |
| Merek berubah | 0 |
| Dinonaktifkan | 0 |

Rincian 34 nama: 20 nama dengan merek disisipkan atau dipindah (7 di antaranya sekaligus tanda inci atau satuan), 7 nama yang diberi satuan (`PAKU 8CM`, empat `PAKU KAPAL …CM`, dan dua rentang `PAKU BETON VRP …"`), dan 7 nama lain hanya tanda inci, satuan rapat, huruf kapital, atau spasi ganda. Satu baris lain di CSV hanya berisi catatan ejaan (`PAKU RVET 540`) tanpa perubahan nama.

### Kategori yang dipindah

| SKU | Barang | Dari → ke | Nama baru |
|---|---|---|---|
| MU2399 | `BAUT SENG 12X50` (merek FIX) | Paku → BAUT | `BAUT SENG FIX 12X50` |
| MU0900 | `PALU CAP MATA 0,5OZ` (merek EYE) | Paku → PALU | `PALU EYE CAP MATA 0.5OZ` |

## Keputusan yang masih terbuka

1. **Merek di nama** (`PAKU RIVET RIVOTI 429`), mengikuti aturan cat dan amplas. Bila tidak ingin merek di nama, minta draf tanpa merek.
2. **`PAKU RIVET AP 550 NICHIE`**: `NICHIE` tertinggal di belakang nomor model padahal merek di kolom adalah AP. Dibiarkan.
3. **Ejaan `PAKU RVET 540` dan `PAKU KALSIBOT …`**: dicatat saja, ubah bila memang salah ketik.
4. **Barang nyasar** `BAUT SENG FIX 12X50` dan `PALU EYE CAP MATA 0.5OZ` ikut aturan penamaan baut dan palu yang belum dirapikan. Bila kategori BAUT dan PALU dirapikan nanti, dua nama ini ikut disesuaikan.

## Query pemeriksa

Hanya membaca; angka di kanan adalah hasil **sebelum** perubahan (barang aktif di kategori Paku). Setelah diterapkan harus 0.

```sql
SELECT p.sku, p.name FROM products p JOIN categories c ON c.id = p.category_id
 WHERE p.is_active = 1 AND c.name = 'Paku' AND p.name NOT LIKE 'PAKU %';   -- bukan awalan PAKU  (2)
SELECT p.sku, p.name FROM products p JOIN categories c ON c.id = p.category_id
 WHERE p.is_active = 1 AND c.name = 'Paku' AND CAST(p.name AS BINARY) <> CAST(UPPER(p.name) AS BINARY);  -- huruf kecil (3)
SELECT p.sku, p.name FROM products p JOIN categories c ON c.id = p.category_id
 WHERE p.is_active = 1 AND c.name = 'Paku' AND (p.name REGEXP "[0-9] ?'" OR p.name REGEXP '[0-9] ?(INCI|INCH)' OR p.name LIKE '% "%');  -- tanda inci salah (9)
```

Query 4c di dalam berkas SQL memeriksa awalan `PAKU`, huruf kecil, spasi ganda, tanda inci, dan satuan yang tidak rapat untuk kategori Paku.

## Langkah menjalankan

1. **Cadangkan** database toko dan kerjakan di luar jam jualan.
2. **Jawab keputusan terbuka** di atas.
3. **Bangun ulang draf** bila ada yang berubah (hanya membaca database):
   ```powershell
   php storage/app/private/paku-draft.php store_mitra_utama storage/app/private/paku-rename-draft.csv
   ```
4. **Periksa CSV** di Excel (hapus baris yang tidak diinginkan).
5. **Bangun SQL**:
   ```powershell
   php storage/app/private/pipa-sql.php storage/app/private/paku-rename-draft.csv storage/app/private/paku-rename.sql paku
   ```
6. **Jalankan SQL** di phpMyAdmin, lalu uji pencarian di layar kasir: `paku 5cm`, `paku beton`, `paku rivet`, `paku kapal`.

## Menerapkan lewat SQL (phpMyAdmin di hosting)

Berkas: [storage/app/private/paku-rename.sql](../storage/app/private/paku-rename.sql). Pilih **database toko**, lalu tempel per bagian di tab SQL:

| Bagian | Isi | Catatan |
|---|---|---|
| 1 | Pratinjau (membaca saja) | Hasil yang diharapkan: 34 `SIAP DIUBAH`. `NAMA BEDA - DILEWATI` berarti data hosting berbeda dari dev; barisnya tidak disentuh |
| 2 | Cadangan ke tabel `bak_paku_rename_20261222` | Jalankan sekali. Diulang akan galat, itu disengaja |
| 3 | Terapkan | **Satu kali eksekusi penuh** dari `START TRANSACTION` sampai `COMMIT` |
| 4 | Pemeriksaan | 4a harus kosong, 4b kosong (tidak ada penonaktifan), 4c harus kosong |
| 5 | Pembatalan (dalam komentar) | Hapus tanda komentar bila perlu mengembalikan nama, merek, kategori, dan status dari cadangan |

Pengaman di tiap `UPDATE`: hanya kena bila `sku` dan nama lama cocok; kategori dicari lewat **nama** (id di hosting bisa beda); kolom `version` ditambah satu supaya formulir ubah barang yang sedang terbuka tertolak. Perubahan lewat SQL **tidak tercatat di audit aplikasi**; catatannya adalah tabel cadangan.

Uji di salinan database lokal: 34 barang diubah (34 nama, 2 di antaranya juga pindah kategori), tidak ada galat, 4a dan 4c kosong, dan pembatalan mengembalikan 4.068 dari 4.068 barang seperti semula.
