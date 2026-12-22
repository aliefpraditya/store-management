# Merapikan nama barang amplas

Status: **draf**. Belum ada data toko yang diubah. Draf dibuat dari database dev `store_mitra_utama` (45 barang: semua di kategori AMPLAS, ditambah dua amplas yang salah kategori). Alur dan alatnya sama dengan [pipa](rapikan-nama-barang-pipa.md) dan [cat](rapikan-nama-barang-cat.md).

## Tujuan

Kategori AMPLAS (43 barang) sudah cukup seragam, tapi dua belas namanya tidak berawalan `AMPLAS` (`FLAP DISC …`, `VELCRO AMPLAS …`), merek hanya ada di kolom merek, dan dua amplas berada di kategori lain. Perbaikan pencarian di kode adalah pekerjaan terpisah; dokumen ini hanya soal **data**.

## Aturan yang dipakai

| Aturan | Contoh |
|---|---|
| Nama **selalu diawali `AMPLAS`** (kata jenis di depan) | `FLAP DISC A100` menjadi `AMPLAS WIPRO FLAP DISC A100` |
| Kata `AMPLAS` yang ada di tengah dipindah ke depan | `VELCRO AMPLAS ALDO P80` menjadi `AMPLAS VELCRO ALDO P80` |
| **Merek tepat setelah `AMPLAS`** bila kolom merek terisi dan belum ada di nama | `AMPLAS DUCO 100` bermerek FUJI STAR menjadi `AMPLAS FUJI STAR DUCO 100` |
| Huruf kapital semua, spasi tunggal | |
| Amplas di kategori lain dipindah ke AMPLAS | `AMPLAS ROLL AA150` dari ACCU |

Batas aturan:
- Ukuran butir (grit) tidak diubah: `P100`, `AA100`, `A100`, dan angka polos (`150`, `100`) dibiarkan karena bisa berbeda artinya (jenis abrasif dan standar butir).
- Barang tanpa merek di kolom merek tidak diberi merek; `ALDO` di `VELCRO ALDO P80` tidak dianggap merek karena kolom merek kosong.
- Stok kosong **tidak** membuat barang dinonaktifkan, dan tidak ada nama kembar di kategori ini, jadi tidak ada barang yang dinonaktifkan.
- Mesin amplas (`MAKITA MT M.AMPLAS M9200B`, `MAKTEC M.AMPLAS MT924`, kategori MESIN) dan `TATAKAN AMPLAS` (kategori ALAT) sudah benar dan tidak termasuk draf.

## Hasil draf

Berkas: [storage/app/private/amplas-rename-draft.csv](../storage/app/private/amplas-rename-draft.csv) (pemisah `;`; kolom sama dengan draf pipa dan cat; folder ini diabaikan git).

| | Jumlah |
|---|---|
| Barang dicek | 45 |
| Baris di CSV | 29 |
| Nama berubah | 27 |
| Kategori pindah | 2 |
| Merek berubah | 0 (merek di kolom tidak diganti) |
| Dinonaktifkan | 0 |

Rincian 27 nama: 12 diberi awalan `AMPLAS` (11 `FLAP DISC` dan 1 `VELCRO`), dan merek disisipkan ke 15 nama (WIPRO, MOLLAR, VPR, FUJI STAR, TAIYO, HOMESTAR). Dua baris lain hanya memindahkan kategori.

### Kategori yang dipindah

| SKU | Barang | Dari → ke | Catatan |
|---|---|---|---|
| MU3520 | `AMPLAS ROLL AA150` | ACCU → AMPLAS | Jelas salah tempat |
| MU0581 | `ALAT AMPLAS BULAT VELCRO` | MATA SERKEL → ALAT | Dudukan amplas (sudah dikonfirmasi, stok 40), jadi ke ALAT bersama `TATAKAN AMPLAS`. Namanya tidak diubah |

## Keputusan yang masih terbuka

1. **Merek disisipkan ke nama** (`AMPLAS WIPRO FLAP DISC A100`), mengikuti aturan cat. Bila tidak ingin merek di nama, hapus baris yang hanya menambah merek dari CSV, atau minta draf tanpa merek.
2. **Penulisan grit tidak seragam** (`BULAT 150` lawan `BULAT P100`, `4" 120` lawan `P180`): dibiarkan, perlu keputusan bila ingin diseragamkan.

## Query pemeriksa

Hanya membaca; angka di kanan adalah hasil **sebelum** perubahan (barang aktif saja). Setelah diterapkan harus 0.

```sql
SELECT p.sku, p.name FROM products p JOIN categories c ON c.id = p.category_id
 WHERE p.is_active = 1 AND c.name = 'AMPLAS' AND p.name NOT LIKE 'AMPLAS %';   -- tanpa awalan AMPLAS  (12)
SELECT p.sku, p.name FROM products p
 WHERE p.is_active = 1 AND p.name LIKE '%AMPLAS%' AND p.category_id NOT IN (SELECT id FROM categories WHERE name IN ('AMPLAS','ALAT','MESIN'));  -- salah kategori (2)
```

Query 4c di dalam berkas SQL memeriksa awalan `AMPLAS`, huruf kecil, dan spasi ganda untuk kategori AMPLAS.

## Langkah menjalankan

1. **Cadangkan** database toko dan kerjakan di luar jam jualan.
2. **Jawab keputusan terbuka** di atas.
3. **Bangun ulang draf** bila ada yang berubah (hanya membaca database):
   ```powershell
   php storage/app/private/amplas-draft.php store_mitra_utama storage/app/private/amplas-rename-draft.csv
   ```
4. **Periksa CSV** di Excel (hapus baris yang tidak diinginkan).
5. **Bangun SQL**:
   ```powershell
   php storage/app/private/pipa-sql.php storage/app/private/amplas-rename-draft.csv storage/app/private/amplas-rename.sql amplas
   ```
6. **Jalankan SQL** di phpMyAdmin, lalu uji pencarian di layar kasir: `amplas`, `amplas wipro`, `flap disc a100`, `amplas duco`.

## Menerapkan lewat SQL (phpMyAdmin di hosting)

Berkas: [storage/app/private/amplas-rename.sql](../storage/app/private/amplas-rename.sql). Pilih **database toko**, lalu tempel per bagian di tab SQL:

| Bagian | Isi | Catatan |
|---|---|---|
| 1 | Pratinjau (membaca saja) | Hasil yang diharapkan: 29 `SIAP DIUBAH`. `NAMA BEDA - DILEWATI` berarti data hosting berbeda dari dev; barisnya tidak disentuh |
| 2 | Cadangan ke tabel `bak_amplas_rename_20261222` | Jalankan sekali. Diulang akan galat, itu disengaja |
| 3 | Terapkan | **Satu kali eksekusi penuh** dari `START TRANSACTION` sampai `COMMIT` |
| 4 | Pemeriksaan | 4a harus kosong, 4b kosong (tidak ada penonaktifan), 4c harus kosong |
| 5 | Pembatalan (dalam komentar) | Hapus tanda komentar bila perlu mengembalikan nama, merek, kategori, dan status dari cadangan |

Pengaman di tiap `UPDATE`: hanya kena bila `sku` dan nama lama cocok; kategori dicari lewat **nama** (id di hosting bisa beda); kolom `version` ditambah satu supaya formulir ubah barang yang sedang terbuka tertolak. Perubahan lewat SQL **tidak tercatat di audit aplikasi**; catatannya adalah tabel cadangan.

Uji di salinan database lokal: 29 barang diubah (27 nama, 2 kategori), tidak ada galat, 4a dan 4c kosong, dan pembatalan mengembalikan 4.068 dari 4.068 barang seperti semula.
