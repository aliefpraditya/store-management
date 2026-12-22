# Merapikan nama barang pipa

Status: **draf**. Belum ada data toko yang diubah. Draf dibuat dari database dev `store_mitra_utama` (168 barang: semua yang namanya memuat "PIPA" atau yang ada di kategori PIPA dan SAMBUNGAN).

## Tujuan

Nama barang pipa tidak seragam (tanda inci, pecahan, desimal, warna, letak merek), kategorinya tersebar, dan sebagian merek hanya ada di nama. Akibatnya kasir sulit menemukan barang. Dokumen ini memuat aturan yang sudah diputuskan, hasil draf, keputusan yang masih terbuka, dan langkah menjalankannya.

Perbaikan pencarian di kode (urutan hasil, kategori ikut dicari, ejaan pecahan dan satuan) adalah pekerjaan terpisah dan sudah ada di working tree. Dokumen ini hanya soal **data**.

## Aturan yang dipakai

| Aturan | Contoh |
|---|---|
| Tanda inci selalu `"` (menggantikan `'`, `''`, `INCI`) | `KUNCI PIPA 12'` menjadi `KUNCI PIPA 12"`, `TEE AW 1/2 INCI` menjadi `TEE AW 1/2"` |
| Ukuran inci yang belum bertanda diberi `"` | `PIPA PVC 3 D ABU` menjadi `PIPA PVC 3" D ABU-ABU` |
| Pecahan campuran berspasi | `11/2"` dan `1-1/2` menjadi `1 1/2"` |
| Desimal memakai titik | `1,5X2X6` menjadi `1.5"X2X6` |
| Warna abu selalu `ABU-ABU` | `C ABU` dan `C ABU ABU` menjadi `C ABU-ABU` |
| Sufiks `K` boleh ada, urutannya sama dengan yang tanpa K | `PIPA PVC 2" C ABU-ABU K` |
| Warna hilang hanya **ditandai** | `PIPA PVC 4 AW` |
| Tanpa kata PVC dibiarkan (bahannya bisa bukan PVC), tapi wajib bertanda inci | `PIPA JAYA 1 D` menjadi `PIPA JAYA 1" D` |
| Pipa besi: diameter" X tebal X panjang, panjang dalam meter | `2X1,5X600` menjadi `2"X1.5X6` (600 dibaca cm) |
| Ejaan sambungan: `SOCK` (ejaan terbanyak), bukan `SOK` | `SOK PIPA 5/8` menjadi `SOCK PIPA 5/8"` |
| Merek yang ada di nama diletakkan **tepat setelah jenis**, dan kolom merek diisi | `LIPPRO KUNCI PIPA 18'` menjadi `KUNCI PIPA LIPPRO 18"`, `PIPA BESI 1" SPINDO` menjadi `PIPA BESI SPINDO 1"` |
| Satuan (`20MM`) tetap di belakang | `KLEM PIPA KABEL 20MM` tidak berubah |
| Fiting yang bernama pipa dipindah ke kategori PIPA | `PIPA INSTALASI ELBOW 20MM` |
| Nama di kategori PIPA **diawali `PIPA`** (kata jenis di depan). Nama di kategori SAMBUNGAN belum diberi awalan | `JAYA 3/4 D` menjadi `PIPA JAYA 3/4" D`, `FOOTKLEP PVC 1 JUMBO PUTIH` menjadi `PIPA FOOTKLEP PVC 1" JUMBO PUTIH`, `SAMBUNGAN INSTALASI 3 CABANG` menjadi `PIPA SAMBUNGAN INSTALASI 3 CABANG` |

Batas aturan:
- Pecahan menempel hanya dipecah bila penyebutnya 2, 4, atau 8 (`11/2` menjadi `1 1/2`; `11/16` tidak disentuh).
- Angka yang diikuti `CABANG`, `MM`, `CM`, `KG`, `LTR`, `CC`, atau `ML` tidak diberi tanda inci.
- Panjang pipa besi 100 atau lebih dianggap sentimeter.
- Perkakas ber-"SOCK" (`KUNCI SOCK`, `WIPRO SOCK 10MM`) tidak termasuk.

## Hasil draf

Berkas: [storage/app/private/pipa-rename-draft.csv](../storage/app/private/pipa-rename-draft.csv) (pemisah `;`, terbuka benar di Excel Indonesia; folder ini diabaikan git).

Kolomnya: `sku`, `tindakan`, `grup`, `stok`, `aktif`, `nama_lama`, `nama_baru`, `merek_lama`, `merek_baru`, `kategori_lama`, `kategori_baru`, `catatan`. Barang yang tidak berubah dan tidak bercatatan tidak ikut. `stok` adalah jumlah di semua gudang.

| | Jumlah |
|---|---|
| Barang dicek | 168 |
| Baris di CSV | 154 (76 sambungan, 78 pipa) |
| Nama berubah | 146 |
| Merek berubah | 2 |
| Kategori pindah | 15 |
| Baris bercatatan | 21 |

### Kolom `tindakan`

Barang **bermasalah** adalah yang punya salah satu dari: nama kembar, perlu dicek manual, warna hilang, merek bentrok atau diganti, atau ukuran yang ambigu. Stok kosong **tidak** membuat barang dinonaktifkan; barang kosong diubah namanya seperti biasa. Satu-satunya yang dinonaktifkan: **kembar yang stoknya 0**. Dari satu set kembar hanya satu yang dipertahankan, yaitu yang ada stoknya (atau SKU terkecil bila semuanya kosong); salinan kosong lainnya tidak diubah, hanya dinonaktifkan.

| Tindakan | Arti | Jumlah |
|---|---|---|
| `UBAH` | Nama, merek, dan kategori diubah sesuai draf (termasuk barang bermasalah yang stoknya 0 atau sudah ditinjau dan disetujui) | 151 |
| `CEK` | Bermasalah **dan masih ada stok** yang belum diputuskan. Jangan diterapkan sebelum diubah jadi `UBAH` atau dihapus dari CSV | 0 |
| `NONAKTIFKAN` | Kembar yang stoknya 0. Tidak diubah, hanya dinonaktifkan | 3 |

Barang `NONAKTIFKAN` (stok 0, belum pernah ada pergerakan stok):

| SKU | Barang | Kembarannya (dipertahankan) |
|---|---|---|
| MU2832, MU2833, MU2834 | `JAYA 1 D`, `3 D`, `4 D` | MU2439, MU2440, MU2441 (`PIPA JAYA 1" D`, `3" D`, `4" D`, juga stok 0 tapi SKU terkecil, jadi dipertahankan) |

Kategori kembar tidak menentukan: yang menentukan hanya nama kembar dan stok. `MU0215` (`SOCK PIPA 3X1 1.5 INCI`) namanya tidak diubah dan tidak dianggap kembar karena berbeda dari `OVER SOCK 3X1 1/2` (MU1434, stok 31); catatannya tetap ada.

Yang dimaksud "dinonaktifkan" di sini adalah `is_active = 0` (hilang dari kasir dan daftar aktif, bisa diaktifkan lagi). Penghapusan permanen tidak dilakukan lewat SQL karena harus ikut membersihkan stok, satuan, riwayat harga, dan audit barang itu.

Barang bermasalah yang masih ada stok sudah ditinjau dan disetujui (jadi `UBAH`):

| SKU | Barang | Stok | Keputusan |
|---|---|---|---|
| MU3073 | `KLEM PIPA PLAT 11/2"` | 31 | Dibaca 1 1/2" |
| MU0346, MU0347, MU0348, MU2850 | `KUNCI PIPA 10'`, `12'`, `14'`, `8'` | 6, 8, 4, 6 | Merek tetap **WIPRO** (tidak diganti); nama hanya diberi tanda inci, mis. `KUNCI PIPA 10"` |
| MU3873 | `PIPA PVC 4 AW` | 90 | Hanya diberi tanda inci; warna hilang tetap ditandai di catatan |

Ada 33 barang `UBAH` yang stoknya 0 (misalnya `ELBOW 1"`, `PIPA PVC 1/2" C PUTIH`, dan `PIPA JAYA 1" D` yang dipertahankan). Barang yang sedang habis tidak dinonaktifkan hanya karena kosong; `PIPA JAYA 3/4" D` (MU2836) dan `PIPA JAYA 5" D` (MU2835) belum pernah ada pergerakan stok sama sekali, jadi bila ingin dinonaktifkan, ubah `tindakan`-nya sendiri di CSV.

Kolom `grup` memisahkan **pipa** dari **sambungan** (ELBOW, TEE, SOCK, OVER SOCK, WATER MUR, dan sebagainya). Sambungan ikut karena pola inci dan pecahannya sama. Kalau tidak ingin diubah, hapus baris `sambungan` dari CSV.

### Kategori yang kemungkinan salah

| SKU | Barang | Sekarang → usulan |
|---|---|---|
| MU3883 | `ELBOW QUAD 3"` | PIPA → SAMBUNGAN |
| MU2768 | `KLEM PIPA 3/4" + PAKU` | S/PART → KLEM |
| MU1167 | `KLEM PIPA PVC` | KERANJANG → KLEM |
| MU1321 | `LEM PIPA ISARPLAS` | PEL LANTAI → LEM |
| MU1790, MU1675 | `KUNCI PIPA LIPPRO 18"`, `24"` | V-BELT → Kunci |
| MU3966, MU3967 | `PIPA BESI SPINDO 1"`, `3"` | BESI → PIPA |
| MU0459, MU0458, MU0472, MU0301 | pipa besi galvanis dan hitam | BESI → PIPA |
| MU0343 | `PIPA BESI HITAM 2"X1.7X6` | BATA → PIPA |
| MU0896 | `PIPA INSTALASI ELBOW 20MM` | SAMBUNGAN → PIPA |
| MU1806 | `SOCK PIPA 5/8"` | MATA SERKEL → SAMBUNGAN |

### Merek yang diset

| SKU | Barang | Merek |
|---|---|---|
| MU3966, MU3967 | `PIPA BESI SPINDO 1"`, `3"` | kosong → SPINDO (**merek baru**, belum ada di daftar merek) |

Merek `KUNCI PIPA` 8", 10", 12", dan 14" tetap WIPRO seperti di database.

## Keputusan yang masih terbuka

Sudah diputuskan: merek kunci pipa tetap WIPRO, MU3073 dibaca 1 1/2", MU3873 hanya diberi tanda inci. Yang di bawah belum.

1. ~~MU0346~~ *(selesai: merek tetap WIPRO)*
2. **Barang kembar**: pasangan `JAYA 1 D`, `3 D`, `4 D` (MU2832-2834) dan `PIPA JAYA 1 D`, `3 D`, `4 D` (MU2439-2441) stoknya 0 semua. Draf mempertahankan SKU terkecil (MU2439-2441) dan menonaktifkan MU2832-2834. Konfirmasi: JAYA 1/3/4 masih dijual?
3. **MU0215 (`SOCK PIPA 3X1 1.5 INCI`)**: stok 0, namanya tidak diubah dan tidak dinonaktifkan. Kemungkinan kembar dengan `OVER SOCK 3X1 1/2` (MU1434, stok 31), tetapi namanya berbeda sehingga tidak terdeteksi otomatis.
4. **MU3873 (`PIPA PVC 4 AW`)**: warna hilang dan stoknya 90. Nama hanya diberi tanda inci; warna aslinya masih perlu dilengkapi.
5. ~~Ejaan `GALVANISH` dan `KENI`~~ *(dibiarkan dulu sesuai keputusan; hanya dicatat)*.
6. **Urutan dimensi pipa besi**: diameter × tebal × panjang. Konfirmasi bahwa ini benar.
7. **`KLEM PIPA KABEL 20MM` (MU2134) dan `3/4` (MU2140)**: 20 mm hampir sama dengan 3/4". Mungkin barang yang sama.
8. **MU3073 (`KLEM PIPA PLAT 11/2"`)**: draf membacanya 1 1/2" karena urutan ukuran keluarga klem plat (`11/2"`, `2`, `2 1/2`, `3"`, `4`) dan harganya (Rp3.000, 3.000, 4.000, 5.000, 6.000) cocok dengan itu. Stoknya 31. **Diterapkan sebagai 1 1/2".** Kalau ternyata memang 11/2 (5,5"), hapus barisnya dari CSV. Ini satu-satunya barang yang terkena aturan pecahan menempel.
9. **Awalan `SAMBUNGAN` di barang yang bukan sambungan pipa**: kategori SAMBUNGAN juga memuat talang (`CORONG TALANG`, `ELBOW TALANG`, `GAET TALANG`, `TUTUP TALANG`), `TERMINAL BLOCK 20A14MM`, `STOP KRAN`, dan `SOCK 1/2 KABEL`. Semuanya ikut diberi awalan. Bila ada yang sebaiknya pindah kategori atau tidak diberi awalan, hapus barisnya dari CSV. Lima barang yang sudah berawalan `SAMBUNGAN` (mis. `SAMBUNGAN KABEL 12 MM`) tidak berubah.

## Query pemeriksa

Semuanya hanya membaca. Angka di kolom kanan adalah hasil **sebelum** perubahan di `store_mitra_utama`. Setelah perubahan diterapkan, semuanya harus 0 (kecuali kembar, yang menunggu keputusan 2).

```sql
WITH pipa AS (
  SELECT p.sku, p.name, p.brand_id, c.name AS category
  FROM products p LEFT JOIN categories c ON c.id = p.category_id
  WHERE p.name LIKE '%PIPA%' OR c.name IN ('PIPA','SAMBUNGAN')
)
SELECT sku, name FROM pipa WHERE name REGEXP "[0-9] ?'";                          -- tanda inci bukan "          (11)
SELECT sku, name FROM pipa WHERE name REGEXP '[0-9],[0-9]';                       -- desimal koma               (4)
SELECT sku, name FROM pipa WHERE name REGEXP '(^| )[1-9][1-9]/[248]($| |")';      -- pecahan menempel           (1)
SELECT sku, name FROM pipa WHERE name LIKE '%ABU%' AND name NOT LIKE '%ABU-ABU%'; -- warna tidak baku           (11)
SELECT sku, name FROM pipa WHERE name LIKE 'PIPA BESI%' AND name REGEXP '[0-9]{3}$'; -- panjang dalam cm        (3)
SELECT sku, name FROM pipa WHERE name REGEXP 'SPINDO|LIPPRO|JAYA|QUAD|AMICO|ISARPLAS' AND brand_id IS NULL; -- merek kosong (2)
SELECT name, COUNT(*) FROM products GROUP BY name HAVING COUNT(*) > 1;            -- nama kembar
```

Query berawalan `WITH ... AS` butuh MySQL 8 (sudah dipakai di lokal).

## Langkah menjalankan

1. **Cadangkan** database toko sebelum mengubah apa pun (`mysqldump`), dan lakukan di luar jam jualan.
2. **Jawab keputusan terbuka** di atas.
3. **Bangun ulang draf** bila ada yang berubah:
   ```powershell
   php storage/app/private/pipa-draft.php store_mitra_utama storage/app/private/pipa-rename-draft.csv
   ```
   Skrip ini hanya membaca database; ia menulis CSV beserta berkas pendamping `.csv.json` (isi yang sama, untuk dibaca program). Aturan dan SKU yang dikecualikan ada di bagian atas skrip; SKU di dalamnya khusus toko Mitra Utama.
4. **Periksa CSV** di Excel (hapus baris yang tidak diinginkan, misalnya grup `sambungan`). Baris `CEK` diubah jadi `UBAH` kalau sudah diputuskan, atau dihapus kalau tidak jadi.
5. **Terapkan** ke database dev dulu: baris `UBAH` diubah, baris `NONAKTIFKAN` dinonaktifkan, baris `CEK` dilewati. Lalu jalankan query pemeriksa sampai 0 (barang yang dinonaktifkan tetap bernama lama, jadi query itu akan menemukannya; kecualikan `is_active = 0`). **Perintah penerapannya belum dibuat** (lihat di bawah).
6. Uji pencarian di layar kasir: `pipa`, `pipa pvc 3`, `kunci pipa lippro`, `klem 1 1/2`.
7. Baru ulangi di database toko sebenarnya.

## Menerapkan lewat SQL (phpMyAdmin di hosting)

Berkas: [storage/app/private/pipa-rename.sql](../storage/app/private/pipa-rename.sql), dibuat dari CSV oleh `storage/app/private/pipa-sql.php`:

```powershell
php storage/app/private/pipa-sql.php storage/app/private/pipa-rename-draft.csv storage/app/private/pipa-rename.sql
```

Hanya baris `UBAH` dan `NONAKTIFKAN` yang masuk (saat ini tidak ada `NONAKTIFKAN`, jadi bagian penonaktifan di SQL tidak berbuat apa-apa); baris `CEK` dicatat sebagai komentar. Ubah `tindakan` di CSV lalu bangun ulang kalau keputusan berubah.

Berkas dibagi lima bagian. Pilih **database toko** di phpMyAdmin, lalu tempel per bagian di tab SQL:

| Bagian | Isi | Catatan |
|---|---|---|
| 1 | Pratinjau (membaca saja) | Hasil yang diharapkan: 149 `SIAP DIUBAH`. `NAMA BEDA - DILEWATI` berarti data di hosting berbeda dari dev; barisnya tidak akan disentuh |
| 2 | Cadangan ke tabel `bak_pipa_rename_20261222` | Jalankan sekali. Kalau diulang akan galat, itu disengaja agar cadangan tidak tertimpa |
| 3 | Terapkan | **Satu kali eksekusi penuh** dari `START TRANSACTION` sampai `COMMIT`. phpMyAdmin memakai koneksi baru tiap eksekusi, jadi transaksi yang dipotong akan dibatalkan |
| 4 | Pemeriksaan | 4a harus kosong, 4b semua `is_active = 0`, 4c juga diharapkan kosong |
| 5 | Pembatalan (dalam komentar) | Hapus tanda komentar bila perlu mengembalikan nama, merek, kategori, dan status dari cadangan |

Pengaman di tiap `UPDATE`: hanya kena bila `sku` dan nama lama cocok. Merek dan kategori dicari berdasarkan **nama** (bukan id, karena id di hosting bisa berbeda), dan bila tidak ditemukan nilai lama dipertahankan. Penonaktifan hanya berlaku bila stok semua gudang masih 0. Kolom `version` ditambah satu supaya formulir ubah barang yang sedang terbuka tertolak, bukan menimpa.

Perubahan lewat SQL **tidak tercatat di audit aplikasi**. Catatannya adalah tabel cadangan; simpan tabel itu sampai yakin semuanya benar. Uji di salinan database lokal: 149 barang diubah (146 nama, 2 merek, 15 kategori), 3 dinonaktifkan, pemeriksaan 4a, 4b, dan 4c sesuai, dan pembatalan mengembalikan 4.068 dari 4.068 barang seperti semula.

## Yang belum ada: perintah penerapan

Perintah artisan (misalnya `products:apply-rename`) yang membaca CSV yang sudah diperiksa. Syarat rancangannya:
- **`--dry-run`** yang hanya menampilkan perubahan.
- Hanya memproses baris `UBAH` dan `NONAKTIFKAN`; baris `CEK` dilewati.
- Sebelum menonaktifkan, **cek ulang stok semua gudang masih 0**. Kalau sudah ada stok, tolak barisnya.
- Mengubah lewat **Eloquent**, bukan `UPDATE` langsung, supaya perubahan nama, merek, dan kategori tercatat di audit. `UPDATE` langsung tidak meninggalkan jejak.
- Satu transaksi per barang.
- **Menolak** baris yang `nama_lama`-nya tidak cocok dengan database (cegah salah toko atau data yang sudah berubah).
- Membuat merek baru (SPINDO) bila belum ada.

Tanpa perintah ini, penerapan tidak bisa dijalankan dengan aman malam ini. Yang bisa dikerjakan sekarang adalah langkah 1 sampai 4.
