# Merapikan nama barang kuas

Status: **draf**. Belum ada data toko yang diubah. Draf dibuat dari database dev `store_mitra_utama` (43 barang di kategori Kuas). Alur dan alatnya sama dengan [pipa](rapikan-nama-barang-pipa.md), [cat](rapikan-nama-barang-cat.md), [amplas](rapikan-nama-barang-amplas.md), dan [paku](rapikan-nama-barang-paku.md).

## Tujuan

Kuas termasuk yang sering terjual (52 baris dalam sebulan). Hampir semua nama sudah berawalan `KUAS`; yang tersisa adalah tanda inci yang acak (`5'`, `2 1/2''`), merek yang tidak di tempat yang sama, tiga nama yang belum berawalan `KUAS`, dan beberapa merek di kolom yang tidak cocok dengan nama. Perbaikan pencarian di kode adalah pekerjaan terpisah; dokumen ini hanya soal **data**.

## Aturan yang dipakai

| Aturan | Contoh |
|---|---|
| Nama **selalu diawali `KUAS`** | `MINI ROLLER Z-PRO` menjadi `KUAS MINI ROLLER Z-PRO` |
| Kata `KUAS` yang ada di tengah dipindah ke depan | `REFIL KUAS ROLL BESAR WIPRO` menjadi `KUAS REFIL ROLL WIPRO BESAR` |
| **Merek tepat setelah jenis kuas** (`KUAS BIASA`, `KUAS LUKIS`, `KUAS ROLL`, `KUAS ROLL KAPAL`, …) bila kolom merek terisi | `KUAS BIASA 2"` bermerek FAWI menjadi `KUAS BIASA FAWI 2"`; `KUAS ROLL TOKIO 8"` bermerek SANSHAN menjadi `KUAS ROLL SANSHAN TOKIO 8"` |
| Merek NIPPON PAINT ditulis `NIPPON` di nama (seperti di cat) | `KUAS ROLL BUDGET 9'` menjadi `KUAS ROLL NIPPON BUDGET 9"` |
| Tanda inci `"` | `5'` → `5"`, `3'` → `3"`, `2 1/2''` → `2 1/2"` |
| `KAPAL` langsung setelah `KUAS ROLL` | `KUAS ROLL WIPRO KAPAL` menjadi `KUAS ROLL KAPAL WIPRO` |
| Huruf kapital semua, spasi tunggal | `Kuas Roll Kapal` menjadi `KUAS ROLL KAPAL VICO` |

Batas aturan:
- Merek yang sudah tepat setelah jenis kuas tidak disentuh (`KUAS ARCEL 1"`, `KUAS IGUANA 3" REFILL`, `KUAS ROLL GLX 9"`).
- **Nama yang jadi patokan**: bila nama menyebut merek yang beda dari kolom merek, kolom merek diganti mengikuti nama (lihat tabel di bawah). Merek yang namanya tidak menyebut merek tidak diubah.
- Nomor pada kuas lukis (`KUAS LUKIS 10`, `12`) adalah nomor ukuran kuas, bukan satuan, jadi dibiarkan.
- `MINI ROLLER YSK HARDWARES` hanya diberi awalan `KUAS`; mereknya (`HARDWARES`) bagian dari nama produk `YSK HARDWARES`, jadi tidak dipindah.
- Stok kosong **tidak** membuat barang dinonaktifkan, dan tidak ada nama kembar di kategori ini, jadi tidak ada barang yang dinonaktifkan.
- `CAVANNI ROLLER LOCKCASE` (kategori MATA SERKEL) adalah komponen kunci, bukan kuas, jadi tidak termasuk draf.

## Hasil draf

Berkas: [storage/app/private/kuas-rename-draft.csv](../storage/app/private/kuas-rename-draft.csv) (pemisah `;`; kolom sama dengan draf pipa dan cat; folder ini diabaikan git).

| | Jumlah |
|---|---|
| Barang dicek | 43 |
| Baris di CSV | 21 |
| Nama berubah | 17 |
| Kategori pindah | 0 |
| Merek berubah | 3 (mengikuti nama) |
| Dinonaktifkan | 0 |

Rincian 17 nama: 9 nama dengan merek disisipkan (dua di antaranya sekaligus tanda inci), 3 nama hanya tanda inci, 3 nama diberi awalan `KUAS`, 1 nama dengan `KAPAL` dipindah, dan 1 nama yang mereknya diganti mengikuti nama dan ikut digeser (`KUAS BIASA MDN 1"`). Empat baris lain di CSV hanya berisi catatan.

### Merek yang diganti mengikuti nama

| SKU | Barang | Merek lama → baru |
|---|---|---|
| MU3182 | `KUAS BIASA 1" MDN` menjadi `KUAS BIASA MDN 1"` | FAWI → MDN |
| MU2621 | `KUAS ROLL NIPPON` (stok 0) | MULLER → NIPPON PAINT |
| MU3053 | `REFIL KUAS ROLL BESAR WIPRO` menjadi `KUAS REFIL ROLL WIPRO BESAR` | NIPPON PAINT → WIPRO |

Ketiga merek (MDN, NIPPON PAINT, WIPRO) sudah ada di tabel merek, jadi tidak ada merek baru yang dibuat.

### Hanya ditandai, tidak diubah

| SKU | Barang | Kolom merek | Masalah |
|---|---|---|---|
| MU2811 | `KUAS ROLL KAPAL HASTON BUSA` | HASSTON | Ejaan `HASTON` lawan `HASSTON`. Merek HASSTON dipakai 3 barang dan `HASTON` belum ada, jadi mengikuti nama akan membuat merek duplikat |
| MU2683 | `KUAS LUKIS 12` | GRESIK | GRESIK adalah merek semen; nama tidak menyebut merek |
| MU2685 | `KUAS LUKIS 8` | TONASA | TONASA adalah merek semen; nama tidak menyebut merek |

## Keputusan yang masih terbuka

1. **Tiga barang di tabel "Hanya ditandai"**: `HASSTON` atau `HASTON`, dan apakah merek GRESIK dan TONASA pada kuas lukis dikosongkan (hampir pasti salah isi data).
2. **Merek di dalam nama** (`KUAS BIASA FAWI 2"`), mengikuti aturan cat, amplas, dan paku. Bila tidak ingin merek di nama, minta draf tanpa merek.
3. **`KUAS SANSHAN 4"` dan `KUAS ARCEL …`** tidak punya kata jenis (`BIASA`) seperti `KUAS BIASA SANSHAN 1 1/2"`. Dibiarkan karena menambah kata berarti menebak jenisnya.
4. **`REFIL`** (`KUAS REFIL ROLL BESAR WIPRO`) lawan `REFILL` di nama lain: dicatat saja, tidak diubah.

## Query pemeriksa

Hanya membaca; angka di kanan adalah hasil **sebelum** perubahan (barang aktif di kategori Kuas). Setelah diterapkan harus 0.

```sql
SELECT p.sku, p.name FROM products p JOIN categories c ON c.id = p.category_id
 WHERE p.is_active = 1 AND c.name = 'Kuas' AND p.name NOT LIKE 'KUAS %';   -- tanpa awalan KUAS  (3)
SELECT p.sku, p.name FROM products p JOIN categories c ON c.id = p.category_id
 WHERE p.is_active = 1 AND c.name = 'Kuas' AND p.name REGEXP "[0-9] ?'";   -- tanda inci salah (5)
```

Query 4c di dalam berkas SQL memeriksa awalan `KUAS`, huruf kecil, spasi ganda, tanda inci, dan desimal koma untuk kategori Kuas.

## Langkah menjalankan

1. **Cadangkan** database toko dan kerjakan di luar jam jualan.
2. **Jawab keputusan terbuka** di atas.
3. **Bangun ulang draf** bila ada yang berubah (hanya membaca database):
   ```powershell
   php storage/app/private/kuas-draft.php store_mitra_utama storage/app/private/kuas-rename-draft.csv
   ```
4. **Periksa CSV** di Excel (hapus baris yang tidak diinginkan).
5. **Bangun SQL**:
   ```powershell
   php storage/app/private/pipa-sql.php storage/app/private/kuas-rename-draft.csv storage/app/private/kuas-rename.sql kuas
   ```
6. **Jalankan SQL** di phpMyAdmin, lalu uji pencarian di layar kasir: `kuas`, `kuas arcel`, `kuas roll`, `kuas biasa 2`.

## Menerapkan lewat SQL (phpMyAdmin di hosting)

Berkas: [storage/app/private/kuas-rename.sql](../storage/app/private/kuas-rename.sql). Pilih **database toko**, lalu tempel per bagian di tab SQL:

| Bagian | Isi | Catatan |
|---|---|---|
| 1 | Pratinjau (membaca saja) | Hasil yang diharapkan: 18 `SIAP DIUBAH` (17 nama dan 1 baris yang hanya mengganti merek). `NAMA BEDA - DILEWATI` berarti data hosting berbeda dari dev; barisnya tidak disentuh |
| 2 | Cadangan ke tabel `bak_kuas_rename_20261222` | Jalankan sekali. Diulang akan galat, itu disengaja |
| 3 | Terapkan | **Satu kali eksekusi penuh** dari `START TRANSACTION` sampai `COMMIT` |
| 4 | Pemeriksaan | 4a harus kosong, 4b kosong (tidak ada penonaktifan), 4c harus kosong |
| 5 | Pembatalan (dalam komentar) | Hapus tanda komentar bila perlu mengembalikan nama, merek, kategori, dan status dari cadangan |

Pengaman di tiap `UPDATE`: hanya kena bila `sku` dan nama lama cocok; kolom `version` ditambah satu supaya formulir ubah barang yang sedang terbuka tertolak. Perubahan lewat SQL **tidak tercatat di audit aplikasi**; catatannya adalah tabel cadangan.

Uji di salinan database lokal: 17 nama dan 3 merek diubah, tidak ada galat, 4a dan 4c kosong, dan pembatalan mengembalikan 4.068 dari 4.068 barang seperti semula.
