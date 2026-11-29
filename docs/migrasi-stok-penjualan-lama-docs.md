# Panduan: Menyesuaikan Stok dengan Penjualan Sistem Lama

Panduan ini untuk menyiapkan stok akhir sebelum go-live. Opname sudah dilakukan di sistem baru, tetapi sistem lama masih berjualan sampai hari pembekuan. Penjualan itu belum ada di hitungan opname, jadi harus dikurangkan dari stok.

## 1. Prinsip

Untuk tiap barang yang sudah di-opname:

```
stok akhir = stok sekarang − penjualan sistem lama (dalam satuan dasar)
             sejak opname dibuat s/d akhir hari --until
```

- **Titik awal** adalah waktu opname dibuat (`snapshot_at`). Jika satu barang punya beberapa opname, dipakai opname terakhir yang sudah diposting dan menghitung seluruh rak. Opname penambahan stok, pemeriksaan retur, dan opname yang dibatalkan tidak dipakai.
- **Batas akhir** adalah `--until`, termasuk seluruh hari itu (`2026-11-29` berarti sampai 29 Nov 23:59).
- **Nota yang dihitung:** `lunas` dan `hutang`. Nota `pending` (keranjang tak selesai) tidak dihitung dan masuk daftar tinjauan.
- **Konversi satuan** memakai faktor di sistem baru (`product_units`), bukan kolom `konversi` lama, karena nilainya 1 hampir di semua baris.
- **Stok dikurangi dari stok saat ini**, bukan ditimpa. Pergerakan stok lain yang terjadi sejak opname tetap ada. Tiap barang mendapat satu pergerakan bertipe `legacy_sale` ("Penjualan sistem lama") di riwayat stok.
- **Hanya sekali per barang.** Barang yang sudah punya pergerakan `legacy_sale` dilewati, sehingga menjalankan ulang `--apply` tidak mengurangi dua kali.

Server sistem lama dan server baru tidak bisa diakses bersamaan, jadi penjualan lama dipindahkan lewat satu file CSV.

## 2. Prasyarat

- Akses SSH ke Hostinger, dan perintah dijalankan dari folder proyek.
- Migrasi toko sudah dijalankan agar tipe `legacy_sale` ada:
  ```bash
  php artisan tenants:migrate
  ```
- Opname semua barang yang akan disesuaikan sudah **diposting** di sistem baru.
- Kode toko (contoh di panduan ini: `mitra_utama`).
- Akses untuk menjalankan query `SELECT` di server lama (phpMyAdmin atau terminal MySQL).

## 3. Langkah

### 3.1 Cetak query ekspor (di Hostinger)

```bash
php artisan stock:legacy-sales-export-sql --store=mitra_utama
```

Hasilnya satu query SQL. Tanggal mulainya otomatis sehari sebelum opname paling awal, jadi tidak ada penjualan sesudah opname yang terlewat. Query ini hanya membaca data: baris ganda di `detail_transaksi` dibuang, hanya barang Mitra Utama (owner 1) yang diambil, dan koma desimal pada jumlah diubah menjadi titik.

### 3.2 Jalankan query di server lama dan ekspor ke CSV

1. Buka phpMyAdmin server lama, pilih database `mitra_utama_existing`, tab **SQL**, tempel query, lalu **Kirim**.
2. Di bawah hasil, klik **Ekspor** (Export) dan pilih format **CSV**.
3. **Wajib** aktifkan opsi "Put columns names in the first row" (nama kolom di baris pertama). Pemisah koma atau titik koma sama-sama dikenali.
4. Pastikan kolomnya: `tanggal`, `transaksi_id`, `status_pembayaran`, `barang_id`, `nama_satuan`, `jumlah`.

Jika memakai terminal MySQL, hasilnya boleh diekspor dengan cara lain asalkan kolom dan baris judulnya sama.

### 3.3 Unggah CSV ke Hostinger

Unggah lewat File Manager atau SFTP ke `storage/app/legacy-sales.csv`. File ini berisi data penjualan, jadi **jangan di-commit** ke git.

### 3.4 Dry-run (hanya laporan)

```bash
php artisan stock:apply-legacy-sales storage/app/legacy-sales.csv --store=mitra_utama --until=2026-11-29
```

Tanpa `--apply`, tidak ada stok yang berubah. Perintah ini boleh dijalankan berulang kali. Hasilnya tabel ringkasan di layar dan dua file:

| File | Isi |
|---|---|
| `storage/app/legacy-sales-report.csv` | Per barang: SKU, nama, nomor opname, mulai hitung, qty opname, terjual (sistem lama), stok sekarang, stok akhir, catatan |
| `storage/app/legacy-sales-review.csv` | Baris yang tidak dikurangkan beserta alasannya, dan barang terjual yang belum di-opname |

### 3.5 Periksa laporan

Lihat bagian 4 sebelum lanjut. Perbaiki yang perlu, ekspor ulang CSV bila datanya berubah, lalu ulangi dry-run.

### 3.6 Eksekusi final (setelah sistem lama dibekukan)

1. Pastikan sistem lama sudah tidak dipakai berjualan.
2. Ekspor ulang CSV (langkah 3.2) dan timpa file di Hostinger (langkah 3.3), supaya penjualan sampai hari terakhir ikut.
3. Dry-run sekali lagi dan cek laporannya.
4. Jalankan dengan `--apply`:
   ```bash
   php artisan stock:apply-legacy-sales storage/app/legacy-sales.csv --store=mitra_utama --until=2026-11-29 --apply
   ```
5. Jawab `yes` pada konfirmasi "Kurangi stok N barang di toko …". Jawaban `no` membatalkan tanpa mengubah apa pun.

Jalankan `--apply` **sekali saja**, dengan CSV yang sudah final. Jika dijalankan lagi dengan CSV yang lebih lengkap, barang yang sudah dikurangi dilewati, sehingga penjualan tambahan untuk barang itu tidak ikut terhitung.

## 4. Membaca laporan

Kolom **Catatan** di `legacy-sales-report.csv`:

| Catatan | Artinya | Tindakan |
|---|---|---|
| (kosong) | Siap dikurangi | — |
| Stok akhir negatif | Penjualan lama lebih banyak dari stok sekarang | Cek hasil opname barang itu, atau satuan yang salah konversi |
| Sudah dikurangi sebelumnya | Barang sudah punya pergerakan `legacy_sale` | Dilewati, tidak ada tindakan |

Alasan di `legacy-sales-review.csv`:

| Alasan | Penyebab | Tindakan |
|---|---|---|
| Barang tidak ditemukan di toko | Kode barang lama tidak punya SKU yang cocok | Cek apakah barang itu sudah diimpor |
| Satuan tidak dikenal pada barang ini | Satuan di nota lama tidak ada di barang itu (mis. satuan yang dibuang importer karena faktornya tidak jelas) | Tambahkan satuan dan faktornya di master barang, atau koreksi manual |
| Konversi satuan belum dikonfirmasi | Satuan hasil impor yang konversinya belum dicek | Konfirmasi konversi di master barang, lalu ulangi dry-run |
| Nota belum lunas atau belum selesai, tidak dikurangkan | Status `pending` | Putuskan manual, biasanya diabaikan |
| Tanggal atau jumlah tidak terbaca | Baris CSV rusak | Cek nota itu di sistem lama |
| Terjual tapi belum di-opname, stok tidak diubah | Barang laku tetapi belum pernah di-opname | Opname barang itu, atau abaikan |

Baris yang masuk tinjauan **tidak dikurangkan**. Stok barang itu bisa terlalu tinggi sampai ditangani.

## 5. Kasus khusus

- **Kode barang berspasi** (mis. `MU 2409`): dicocokkan dengan aturan SKU importer, yaitu spasi dihapus, atau diganti tanda hubung bila bentrok dengan barang lain.
- **Barang dengan kemasan utuh** (mis. gulungan kabel): penjualan satuan kemasan mengurangi jumlah pak utuh. Penjualan satuan lebih kecil mengambil eceran dulu dan baru membuka pak bila eceran habis. Jika pak di rak lebih sedikit dari yang dijual sistem lama, semua pak yang tersisa dianggap terbuka.
- **Penjualan di luar rentang** (sebelum opname barang itu, atau setelah `--until`) diabaikan dan dihitung di ringkasan.

## 6. Batasan

- **Retur sistem lama belum dihitung.** Retur seharusnya menambah stok, tetapi makna `jumlah_return` dan `jumlah_rusak` di DB lama belum dipastikan.
- **Barang yang masuk sesudah opname tidak tercatat**, karena sistem baru belum punya pembelian (R2). Stok barang yang datang antara opname dan go-live akan terlalu rendah.
- **Titik awal memakai waktu opname dibuat.** Barang yang baru dihitung beberapa jam kemudian sudah tidak memuat penjualan di antara kedua waktu itu, padahal penjualan itu tetap dikurangkan. Hasilnya cenderung sedikit rendah.
- **Zona waktu** kolom `tanggal` DB lama dianggap sama dengan waktu sistem baru. Pastikan sekali dengan membandingkan satu nota di kedua sistem.
- **Tidak ada perintah pembatalan.** Setelah `--apply`, kesalahan dikoreksi lewat opname ulang barang yang bersangkutan.

## 7. Pemecahan masalah

| Pesan | Penyebab |
|---|---|
| `Toko tidak ditemukan: isi --store dengan kode toko.` | Nilai `--store` salah. Pakai kode toko (kolom `code`), bukan nama |
| `--until harus berupa tanggal Y-m-d` | Format tanggal salah, pakai `2026-11-29` |
| `File tidak bisa dibaca: …` | Path CSV salah atau file belum diunggah |
| `Kolom tidak ada di file: …` | CSV tanpa baris judul atau kolomnya kurang. Ekspor ulang dengan nama kolom di baris pertama |
| `Belum ada opname yang diposting di toko ini` | Belum ada opname berstatus diposting, sehingga tidak ada titik awal |

## 8. Referensi kode

- Query ekspor: `app/Services/LegacySalesExport.php`, perintah `stock:legacy-sales-export-sql`
- Titik awal per barang: `app/Services/LegacyOpnameBaselines.php`
- Perhitungan dan penulisan stok: `app/Services/LegacySalesStockService.php`
- Perintah: `app/Console/Commands/ApplyLegacySalesToStock.php`
- Tes: `tests/Feature/Tenancy/LegacySalesStockTest.php`, `tests/Feature/Tenancy/LegacySalesExportTest.php`
