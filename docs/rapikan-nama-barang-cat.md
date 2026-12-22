# Merapikan nama barang cat

Status: **draf**. Belum ada data toko yang diubah. Draf dibuat dari database dev `store_mitra_utama` (374 barang: kategori CAT, ditambah nama berawalan `CAT NO DROP` dan `BAK CAT` yang salah kategori). Alur dan alatnya sama dengan [rapikan-nama-barang-pipa.md](rapikan-nama-barang-pipa.md).

## Tujuan

Nama barang cat tidak seragam: letak ukuran berpindah-pindah (`ARIES EMULSION 20KG 665` lawan `624 20KG`), satuan ada yang rapat (`20KG`) dan ada yang berspasi (`5 KG`), liter ditulis lima cara, merek di kolom sering salah, dan ada barang kembar. Akibatnya kasir sulit menemukan barang. Dokumen ini memuat aturan, hasil draf, keputusan yang masih terbuka, dan langkah menjalankannya.

Perbaikan pencarian di kode (kategori ikut dicari, ejaan ukuran, urutan hasil) adalah pekerjaan terpisah. Dokumen ini hanya soal **data**.

## Aturan yang dipakai

| Aturan | Contoh |
|---|---|
| Huruf kapital semua, spasi tunggal | `Bodelac 2-in-1 Anti-Karat BD9102 1KG` menjadi `BODELAC 2-IN-1 ANTI-KARAT BD9102 1KG` |
| Satuan menempel pada angkanya | `5 KG` menjadi `5KG`, `200 CC` menjadi `200CC` |
| Liter selalu `L` (`LTR`, `LT`, `LITER` disatukan) | `1 LTR` menjadi `1L`, `0.45 LT` menjadi `0.45L` |
| Desimal memakai titik, nol di belakang dibuang | `3.50 LT` menjadi `3.5L` |
| Nama **selalu diawali `CAT`** (jenis barang di depan, sama seperti pipa) | `ARIES EMULSION 665 20KG` menjadi `CAT ARIES EMULSION 665 20KG`, `BEE BRAND 200 CC 605` menjadi `CAT NIPPON BEE BRAND 605 200CC` |
| **Merek tepat setelah `CAT`**; merek yang belum ada di nama ditambahkan, yang ada di tempat lain dipindah ke depan | `CAT NIPPON BEE BRAND 605 200CC`, `CAT NIPPON ELASTEX YO 1185P 4KG`, `CAT AVIAN YOKO 82 TOBA BLUE`, `CAT ACLOSE X1106 SUPER MAX WHITE`, `CAT NIPPON DASAR 5400 20KG` (dari `… NIPPON 20 KG`) |
| Ukuran dipindah ke **belakang** nama (bila hanya ada satu ukuran) | `ARIES GOLD 18KG 801` menjadi `ARIES GOLD 801 18KG`, `CAT AVIAN 200CC 192` menjadi `CAT AVIAN 192 200CC` |
| Merek di kolom mengikuti merek di nama | `ARIES GOLD 104 20KG` bermerek Avian menjadi merek ARIES GOLD |
| `CAT NO DROP …` yang berada di kategori lain dipindah ke CAT | `CAT NO DROP 002` dari PAKING |
| `BAK CAT …` dipindah ke kategori BAK | `BAK CAT HITAM` dari MATA SERKEL |
| Ejaan `AVIETX` dibetulkan jadi `AVITEX` (keputusan pemilik) | `AVIETX WIZZ 5KG SW` menjadi `CAT AVITEX WIZZ SW 5KG` |
| Ejaan `DITON` dibetulkan jadi `DITTON`, sesuai merek (keputusan pemilik) | `DITON 9102 WHITE 400ML` menjadi `CAT DITTON 9102 WHITE 400ML` |
| `2 IN 1` ditulis `2-IN-1` (keputusan pemilik) | `BODELAC 2 IN 1 9108 SILVER 1 KG` menjadi `CAT NIPPON BODELAC 2-IN-1 9108 SILVER 1KG` |
| Stok kosong **tidak** membuat barang dinonaktifkan; hanya **kembar yang stoknya 0** yang dinonaktifkan (satu dari tiap set kembar dipertahankan) | 8 barang (lihat bawah) |

Batas aturan:
- Nama yang memuat lebih dari satu ukuran tidak dipindah (hanya satuannya dirapikan) dan diberi catatan.
- Awalan `CAT` ditambahkan ke nama cat yang belum memakainya (keputusan: nama baru harus berawalan CAT). `BAK CAT …` dibiarkan karena itu bak, bukan cat.
- Thinner, politur, dan soda api **bukan cat**: kategorinya dipindah (lihat tabel kategori) dan namanya tidak diberi awalan `CAT`. Cat semprot DITON tetap di CAT.
- Ejaan lain yang salah **hanya dicatat**, tidak diubah (keputusan sebelumnya): `PLITUR`, `WALLNUT`, `NP` untuk NIPPE.
- Barang yang dinonaktifkan (kembar stok 0) **tidak diubah** nama, merek, dan kategorinya.

Penulisan merek di nama: **NIPPON PAINT** ditulis `NIPPON` (juga untuk `BEE BRAND`, `NIPPE`, `ELASTEX`, `BODELAC`, `MATEX`, dan lini Nippon lainnya, jadi mis. `CAT NIPPON NIPPE 2000 …`); merek lain ditulis sama dengan nama mereknya (`AVIAN`, `ARIES`, `ARIES GOLD`, `AVITEX`, `NO DROP`, `SUZUKA`, `ACLOSE`, `VITEX`). Barang `BODELAC` yang mereknya kosong (MU3880) diisi NIPPON PAINT mengikuti saudara-saudaranya.

Merek yang dibaca dari awal nama: ARIES GOLD, ARIES, AVITEX, AVIAN, SUZUKA, NO DROP, BEE BRAND dan NIPPE (keduanya NIPPON PAINT).

## Hasil draf

Berkas: [storage/app/private/cat-rename-draft.csv](../storage/app/private/cat-rename-draft.csv) (pemisah `;`, terbuka benar di Excel Indonesia; folder ini diabaikan git). Kolomnya sama dengan draf pipa. Semua 374 barang ada di CSV.

| | Jumlah |
|---|---|
| Barang dicek | 374 |
| Diubah (nama, merek, atau kategori) | 358 |
| Dinonaktifkan | 8 |
| Tertunda (`CEK`) | 1 |
| Nama berubah | 347 |
| Merek berubah | 17 |
| Kategori pindah | 14 |

SQL memuat 358 `UPDATE` dan 8 penonaktifan.

### Kolom `tindakan`

| Tindakan | Arti | Jumlah |
|---|---|---|
| `UBAH` | Nama, merek, atau kategori diubah sesuai draf (125 di antaranya stok 0) | 358 |
| `CEK` | Bermasalah **dan masih ada stok**; tidak diterapkan sebelum diputuskan | 1 |
| `NONAKTIFKAN` | Kembar yang stoknya 0. Tidak diubah, hanya dinonaktifkan | 8 |

### Barang kembar yang dinonaktifkan

Stok kosong **tidak** membuat barang dinonaktifkan; satu-satunya alasan adalah **kembar yang stoknya 0**. Dari satu set kembar (nama baru sama) hanya satu yang dipertahankan: yang ada stoknya, atau SKU terkecil bila semuanya kosong. Salinan kosong lainnya tidak diubah, hanya dinonaktifkan. Bila lebih dari satu kembar ada stok, `CEK`.

| Dinonaktifkan | Barang | Dipertahankan |
|---|---|---|
| MU2027 | `ARIES 686 5KG` | MU0271 |
| MU2082 | `ARIES EMULSION 660 20KG` | MU0256 |
| MU2085 | `ARIES EMULSION 681 20KG` | MU0257 |
| MU2086 | `ARIES EMULSION 686 20KG` | MU0258 |
| MU2081 | `ARIES EMULSION 690 20KG` | MU0260 |
| MU2084 | `ARIES EMULSION 694 20KG` | MU0262 |
| MU1890 | `ELASTEX BGG 1681D` | MU1897 (stok 3) |
| MU1889 | `ELASTEX YO 1211A` | MU1896 (stok 3) |

Enam pasang ARIES semuanya stok 0, jadi yang dipertahankan SKU terkecilnya (MU02xx); salinan `MU20xx` hasil migrasi kedua yang dinonaktifkan. Yang dipertahankan tetap diubah namanya (`CAT ARIES EMULSION 660 20KG` dan seterusnya).

Yang dimaksud "dinonaktifkan" adalah `is_active = 0` (hilang dari kasir dan daftar aktif, bisa diaktifkan lagi). Penghapusan permanen tidak dilakukan lewat SQL karena harus ikut membersihkan stok, satuan, riwayat harga, dan audit barang itu.

Barang yang tidak ikut opname stok awal (opname `posted` beralasan `opening_balance`), stok 0, dan belum pernah bergerak berjumlah 138. Itu **tidak** dijadikan alasan menonaktifkan; daftarnya dapat dilihat dengan query di bagian pemeriksa.

### Barang `CEK`

| SKU | Barang | Stok | Masalah |
|---|---|---|---|
| MU1797 | `DOBEL` | 5 | Nama tidak jelas, dan kembar dengan MU4052 (kategori lain) |

Tiga nama tidak jelas lain (`SAN POLY`, `NIPPON PAINT YELLOW`, `NIPPON WARNA CAMPUR`) stok 0, jadi tetap `UBAH` (diberi awalan `CAT NIPPON` bila bermerek Nippon) dan hanya bercatatan.

### Merek yang diganti

| Dari → ke | SKU |
|---|---|
| Avian → ARIES GOLD | MU3523, MU3356, MU3757, MU3651, MU3355, MU3652 |
| ARIES → ARIES GOLD | MU2090 (`ARIES GOLD 502 20KG`) |
| ACCURA → ARIES GOLD | MU1577 (`ARIES GOLD 506 20KG`) |
| Avian → AVITEX | MU3646, MU3650 |
| Avian → NO DROP | MU3648 (`CAT NO DROP 020`), MU3647 (`NO DROP 019 20KG`) |
| kosong → NO DROP | MU3649 (`CAT NO DROP 025`) |
| Avian → SUZUKA | MU3189 (`CAT SUZUKA SS2053 200CC`) |
| kosong → NIPPON PAINT | MU3880 (`BODELAC 2-IN-1 … BD9117`) |
| JUNIOR → NIPPON PAINT | MU3499, MU3498 (`BEE BRAND JUNIOR 614/634 0.8L`) |

Semua merek tujuan sudah ada di daftar merek dev. Bila belum ada di hosting, SQL membuatnya lebih dulu.

### Kategori yang dipindah

`CAT NO DROP 002`, `009`, `010`, `022` (MU2002, MU2000, MU2001, MU2003): PAKING → CAT. `BAK CAT HIJAU` dan `BAK CAT HITAM` (MU1660, MU2106): MATA SERKEL → BAK.

Bukan cat, dipindah ke kategori yang sudah ada untuk barang sejenis (tanpa awalan `CAT`):

| SKU | Barang | CAT → |
|---|---|---|
| MU3761, MU3760, MU3899 | `BOYO POLITUR 603 0.5L`, `603 1L`, `611 0.5L` | VERNIS |
| MU3719, MU3720 | `POLIBEST PLITUR WS02`, `WS04` | VERNIS |
| MU2215, MU2073 | `SODA API VTECH 1L`, `250ML` | PEMBERSIH |
| MU3721 | `TINNER UNI HJ 3.5L` | TINNER |

Barang bernama politur lain sudah ada di VERNIS, soda api lain di PEMBERSIH, dan tinner di TINNER (dan THINNER, dua kategori yang terpisah; tidak disentuh di sini).

## Keputusan yang masih terbuka

1. **Merek `BEE BRAND JUNIOR`** (MU3498): draf mengganti JUNIOR menjadi NIPPON PAINT karena namanya diawali BEE BRAND. Bila JUNIOR memang lini produk yang sengaja dipakai sebagai merek, hapus baris itu dari CSV.
2. **Satuan rapat** (`5KG`) dipilih karena 223 dari 244 nama sudah begitu. Konfirmasi.
3. **`DOBEL` (MU1797, stok 5)**: barang apa sebenarnya? Setelah diketahui, ubah nama dan `tindakan` jadi `UBAH`.
4. **Barang kembar** (enam pasang ARIES dan dua pasang ELASTEX): satu dipertahankan dan sisanya (stok 0) dinonaktifkan. Konfirmasi salinan `MU20xx` memang boleh dinonaktifkan.
5. **Barang yang tidak ikut opname stok awal** (138, stok 0, belum bergerak) dibiarkan aktif. Bila nanti diputuskan dinonaktifkan, daftarnya ada di query pemeriksa.
6. **Ejaan dan singkatan dibiarkan**: `PLITUR`, `WALLNUT`, dan `NP 2000` (NIPPE?).
7. **`CAT NIPPON NIPPE 2000 …`** memuat Nippon dua kali; dibiarkan supaya semua produk Nippon seragam.

## Query pemeriksa

Semuanya hanya membaca; angka di kanan adalah hasil **sebelum** perubahan di `store_mitra_utama` (barang aktif saja). Setelah diterapkan harus 0, kecuali kembar yang menunggu keputusan.

```sql
WITH cat AS (
  SELECT p.sku, p.name, p.brand_id
  FROM products p LEFT JOIN categories c ON c.id = p.category_id
  WHERE p.is_active = 1 AND (c.name = 'CAT' OR p.name LIKE 'CAT NO DROP%' OR p.name LIKE 'BAK CAT%')
)
SELECT sku, name FROM cat WHERE CAST(name AS BINARY) <> CAST(UPPER(name) AS BINARY);    -- huruf kecil            (4)
SELECT sku, name FROM cat WHERE name REGEXP '[0-9] (KG|GR|CC|ML|L|LT|LTR|LITER)($| )'; -- satuan berspasi       (21)
SELECT sku, name FROM cat WHERE name REGEXP '[0-9] ?(LT|LTR|LITER)($| )';               -- liter LT/LTR          (11)
SELECT sku, name FROM cat WHERE name LIKE '%  %';                                       -- spasi ganda            (2)
SELECT sku, name FROM cat WHERE name REGEXP '[0-9] ?(KG|GR|CC|ML|L|LT|LTR|LITER) .';    -- ukuran bukan di akhir (28)
SELECT sku, name FROM cat WHERE brand_id IS NULL;                                       -- merek kosong           (5)
SELECT p.sku, p.name FROM products p JOIN categories c ON c.id = p.category_id
 WHERE p.is_active = 1 AND c.name = 'CAT' AND p.name NOT LIKE 'CAT %';                 -- tanpa awalan CAT     (340)
SELECT name, COUNT(*) FROM products GROUP BY name HAVING COUNT(*) > 1;                  -- nama kembar
```

Barang yang tidak ikut opname stok awal (hanya informasi, tidak dinonaktifkan):

```sql
SELECT p.sku, p.name FROM products p LEFT JOIN categories c ON c.id = p.category_id
WHERE p.is_active = 1 AND (c.name = 'CAT' OR p.name LIKE 'CAT NO DROP%' OR p.name LIKE 'BAK CAT%')
  AND NOT EXISTS (SELECT 1 FROM stock_opname_items i JOIN stock_opnames o ON o.id = i.stock_opname_id
                  WHERE i.product_id = p.id AND o.status = 'posted' AND o.reason_code = 'opening_balance')
  AND NOT EXISTS (SELECT 1 FROM stock_movements m WHERE m.product_id = p.id)
  AND NOT EXISTS (SELECT 1 FROM stocks s WHERE s.product_id = p.id AND s.quantity <> 0);   -- (138 sebelum perubahan)
```

Query pemeriksa 4c di dalam berkas SQL (bagian 4) memuat pemeriksaan awalan CAT, huruf kecil, satuan berspasi, liter `LT`/`LTR`, desimal koma, dan spasi ganda sekaligus (ukuran yang bukan di akhir tidak ikut diperiksa di sana).

## Langkah menjalankan

1. **Cadangkan** database toko dan kerjakan di luar jam jualan.
2. **Jawab keputusan terbuka** di atas.
3. **Bangun ulang draf** bila ada yang berubah (hanya membaca database):
   ```powershell
   php storage/app/private/cat-draft.php store_mitra_utama storage/app/private/cat-rename-draft.csv
   ```
   Aturan, daftar merek, dan nama yang tidak jelas ada di bagian atas skrip; daftar nama tidak jelas khusus toko Mitra Utama.
4. **Periksa CSV** di Excel (hapus baris yang tidak diinginkan; ubah `CEK` jadi `UBAH` bila sudah diputuskan).
5. **Bangun SQL**:
   ```powershell
   php storage/app/private/pipa-sql.php storage/app/private/cat-rename-draft.csv storage/app/private/cat-rename.sql cat
   ```
6. **Jalankan SQL** di phpMyAdmin (lihat bawah), lalu uji pencarian di layar kasir: `cat avian 200cc`, `aries gold 5kg`, `no drop`, `politur 1l`.

## Menerapkan lewat SQL (phpMyAdmin di hosting)

Berkas: [storage/app/private/cat-rename.sql](../storage/app/private/cat-rename.sql). Pilih **database toko**, lalu tempel per bagian di tab SQL:

| Bagian | Isi | Catatan |
|---|---|---|
| 1 | Pratinjau (membaca saja) | Hasil yang diharapkan: 358 `SIAP DIUBAH`. `NAMA BEDA - DILEWATI` berarti data hosting berbeda dari dev; barisnya tidak disentuh |
| 2 | Cadangan ke tabel `bak_cat_rename_20261222` | Jalankan sekali. Diulang akan galat, itu disengaja agar cadangan tidak tertimpa |
| 3 | Terapkan | **Satu kali eksekusi penuh** dari `START TRANSACTION` sampai `COMMIT` (phpMyAdmin memakai koneksi baru tiap eksekusi, transaksi yang dipotong dibatalkan) |
| 4 | Pemeriksaan | 4a harus kosong, 4b semua `is_active = 0` (8 baris), 4c harus kosong, kecuali `DOBEL` selama masih `CEK` |
| 5 | Pembatalan (dalam komentar) | Hapus tanda komentar bila perlu mengembalikan nama, merek, kategori, dan status dari cadangan |

Pengaman di tiap `UPDATE`: hanya kena bila `sku` dan nama lama cocok; merek dan kategori dicari lewat **nama** (id di hosting bisa beda) dan nilai lama dipertahankan bila tidak ditemukan; penonaktifan hanya bila stok semua gudang 0; kolom `version` ditambah satu supaya formulir ubah barang yang sedang terbuka tertolak.

Perubahan lewat SQL **tidak tercatat di audit aplikasi**. Catatannya adalah tabel cadangan; simpan sampai yakin semuanya benar.

Uji di salinan database lokal: 358 barang diubah (347 nama, 17 merek, 14 kategori), 8 dinonaktifkan, pemeriksaan 4a kosong dan 4b sesuai, 4c hanya memuat `DOBEL` (MU1797, tertunda `CEK`), dan pembatalan mengembalikan 4.068 dari 4.068 barang seperti semula. Merek baru di hosting (bila ada) belum teruji di salinan karena semua merek tujuan sudah ada di dev; logika pembuatannya sama dengan yang dipakai SPINDO pada draf pipa.
