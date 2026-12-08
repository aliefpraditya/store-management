# Analisis — Transfer Antar Toko

> Rancangan 4 Des 2026, dibangun 4 Des 2026 sebagai "kirim langsung", lalu **diubah menjadi berbasis permintaan 4 Des 2026**. **Diubah lagi 8 Des 2026:** peminta kini memilih barang dari **daftar barang toko yang dimintai**, dan peminta yang mencocokkannya dengan barang sendiri saat menerima (sebelumnya peminta menulis barangnya sendiri dan pemberi yang memasangkan). **Revisi 8 Des 2026 (stok pemberi ikut tampil):** form permintaan juga menampilkan stok mentah gudang jual pemberi di samping tiap barang. Dokumen ini ringkasan yang bisa dibaca sendiri. Spesifikasi rinci dan sumber kebenarannya ada di [analisis-sistem.md](analisis-sistem.md): D37 (log keputusan), 4.3 butir 4, 4.6, BPMN-6b (5.7b), ERD pusat (6.1b), dan 7.4c. Bila ada beda, analisis-sistem.md yang berlaku.

## 1. Latar belakang dan keputusan

**Kondisi sebelumnya.** Belum ada fitur transfer antar toko. Alasan opname `inter_store_transfer` memang masih ada di kode, tetapi sudah tidak bisa dipilih lagi. Cara yang paling mungkin dipakai adalah "penambahan stok" di satu toko dan opname di toko lain. Akibatnya:

- barang yang keluar tampil sebagai **selisih kurang** (seolah hilang) di laporan selisih opname;
- tidak ada jejak asal dan tujuan, dan tidak ada konfirmasi bahwa barang sampai;
- dua opname terpisah, jadi mudah salah atau lupa salah satunya.

**Keputusan.**

| Hal | Keputusan |
|---|---|
| Prioritas | Transfer **antar toko** dikerjakan lebih dulu. Transfer antar-gudang ditunda ke backlog: toko hanya punya gudang jual, dead stock, dan retur, dan tidak ada layar untuk membuat gudang lain. |
| Siapa memulai | **Toko yang butuh barang** (peminta) membuat permintaan. Toko pemilik barang (pemberi) mengonfirmasi, memeriksa, dan mengirim. |
| Sku dan nama barang | Berbeda antar toko, dan itu **sengaja diterima**. Tidak ada tabel pemetaan atau alias barang. Peminta memilih barang dari **daftar barang toko yang dimintai**; peminta sendiri yang mencocokkannya dengan barang tokonya saat menerima. |
| Barang kosong atau diganti | Dibicarakan **di luar sistem** (telepon atau chat). Sistem mencatat hasilnya: jumlah dikurangi, atau barang pengganti ditambahkan. |
| Cek stok toko lain | **Tidak ada layar cek stok toko lain.** Yang dibaca dari DB toko lain hanya di form permintaan: **daftar barang** pemberi (nama, sku, merek, satuan) beserta **stok mentahnya** di gudang jual (Main Warehouse), tampil di hasil pencarian dan di baris terpilih ("Stok di toko tujuan ..."). Stok itu hanya petunjuk memilih toko dan barang: **tidak dikurangi pesanan Inden**, dan pemberi tetap yang menentukan saat Kirim (cek stok di sana tidak berubah). Barang tanpa stok tampil paling akhir. Modal tidak pernah dibaca. |
| Cara membaca daftar barang | Koneksi baca sementara dari `stores.db_*` pemberi, satu koneksi MySQL singkat per pencarian, tanpa menginisialisasi tenancy toko itu. Stok ikut dibaca di query yang sama (satu sub-query tambahan pada `stocks`, maksimal 20 baris), jadi biayanya kecil. Bila DB pemberi tidak terjangkau, permintaan tidak bisa dibuat. |
| Kapan stok berubah | Stok pemberi berkurang saat **Dikirim**, stok peminta bertambah saat **Diterima**. Stok pemberi **tidak dikunci** selama Disiapkan. |
| Konfirmasi terima | Wajib. Peminta mengonfirmasi jumlah yang benar-benar diterima. |
| Harga di dokumen | Harga jual pemberi saja, sebagai pembanding bagi peminta. Modal tidak tampil ke toko peminta. |
| Siapa yang boleh | Minta, siapkan, tolak, dan terima: Admin Toko dan Petugas Gudang. Kirim dan batalkan kiriman: Admin Toko. Boleh meminta ke toko aktif mana saja. |
| Menu | Satu menu **Transfer Antar Toko** dengan tab *Permintaan Saya* dan *Permintaan Masuk*, terpisah dari Penerimaan Gudang pembelian. |
| Kertas | **Surat Permintaan** (sejak Diminta) dan **Surat Jalan** (sejak Dikirim). Keduanya berbentuk seperti surat jalan penjualan: form 9,5 × 5,5 inci, dicetak lewat QZ Tray ke printer *Surat Jalan* toko yang mencetak, tanpa nomor nota dan tanpa alamat pengantaran, dengan keterangan "PERMINTAAN PENGIRIMAN" atau "TRANSFER ANTAR TOKO" di kop. Kedua kertas memuat nama barang pemberi. |

## 2. Alur

```mermaid
flowchart TD
    subgraph PM["Toko Peminta (Admin Toko / Petugas Gudang)"]
        P0(["Butuh barang dari toko lain"])
        P1["Buat permintaan: toko yang dimintai, pilih barang dari daftar barang toko itu, satuan, qty"]
        P2["Cetak Surat Permintaan untuk toko yang dimintai"]
        P3["Barang tiba: cek fisik, cocokkan tiap baris dengan barang sendiri (saran: nama sama, lalu barcode sama; atau Barang baru), isi jumlah diterima"]
        P4{"Jumlah berbeda dari kiriman?"}
        P5["Isi catatan selisih"]
        P6["Terima"]
        P9(["Selesai"])
    end
    subgraph PB["Toko Pemberi"]
        B1["Admin Toko / Petugas Gudang: Konfirmasi (status Disiapkan)"]
        B2["Cek barang dan hubungi peminta di luar sistem bila perlu: isi satuan dan jumlah tiap baris (0 bila tidak ada), tambah barang pengganti"]
        B3{"Bisa dipenuhi?"}
        B4["Admin Toko: Kirim, cetak Surat Jalan"]
        B5["Tolak dengan alasan"]
        B9(["Selesai"])
    end
    subgraph SYS["Sistem"]
        S0["Baca daftar barang pemberi beserta stok mentah gudang jualnya lewat koneksi baca sementara (tanpa modal); gagal bila DB pemberi tidak terjangkau"]
        S1["Pusat: dokumen berstatus Diminta (peminta boleh membatalkan selama ini)"]
        S2{"Stok jual cukup? (kemasan utuh yang dipesan tidak ikut)"}
        S3["Pemberi: satu transaksi, transfer_out per barang"]
        S4["Pusat: status Dikirim"]
        S5{"Barang peminta yang dipilih aktif dan satuan dasarnya sama?"}
        S6["Peminta: satu transaksi, transfer_in sebesar jumlah diterima"]
        S7["Pusat: status Diterima, tandai selisih bila ada"]
        S8["Pemberi: transfer_cancel mengembalikan stok"]
        S9["Pusat: status Dibatalkan"]
        S10["Pusat: status Ditolak"]
    end
    P0 --> S0 --> P1
    P1 --> S1 --> P2 --> B1 --> B2 --> B3
    B3 -->|"Tidak"| B5 --> S10 --> B9
    B3 -->|"Ya"| B4 --> S2
    S2 -->|"Tidak"| B2
    S2 -->|"Ya"| S3 --> S4 --> P3
    P3 --> P4
    P4 -->|"Ya"| P5 --> P6
    P4 -->|"Tidak"| P6
    P6 --> S5
    S5 -->|"Tidak"| P3
    S5 -->|"Ya"| S6 --> S7 --> P9
    S4 -->|"Pemberi membatalkan sebelum diterima"| S8 --> S9 --> B9
```

Ringkas per status (contoh: Tamir butuh cat merek ABC, tetapi Mitra Utama hanya punya DEF):

| Status | Siapa | Aksi | Stok | Cetak |
|---|---|---|---|---|
| **Diminta** | Admin/Gudang Tamir | Pilih barang dari daftar barang Mitra Utama (DEF) dan jumlahnya | tidak berubah | Surat Permintaan |
| **Disiapkan** | Admin/Gudang Mitra Utama | Konfirmasi, isi satuan dan jumlah (0 bila tidak ada), tambah barang pengganti | tidak berubah | – |
| **Dikirim** | Admin Toko Mitra Utama | Kirim | Mitra Utama berkurang | Surat Jalan |
| **Diterima** | Admin/Gudang Tamir | Cek fisik, cocokkan DEF dengan barang Tamir (atau buat barang baru), isi jumlah diterima | Tamir bertambah | – |

Jalur lain: Tamir membatalkan saat **Diminta**; Mitra Utama menolak saat **Diminta** atau **Disiapkan** (**Ditolak**, alasan wajib); Mitra Utama membatalkan kiriman saat **Dikirim** (stok kembali). Langkah yang menyentuh stok dan terhenti di tengah dilanjutkan dengan tombol *Lanjutkan*.

## 3. Menu dan layar

Satu menu **Transfer Antar Toko** di grup *Stok*, dengan dua tab (keduanya tampil untuk siapa pun yang berhak membuka menu):

| Tab | Isi | Lencana |
|---|---|---|
| **Permintaan Saya** | yang diminta toko ini dari toko lain; filter status, tanggal, dan cari nomor; tombol *Buat Permintaan* | kiriman yang menunggu diterima |
| **Permintaan Masuk** | yang diminta toko lain dari toko ini | permintaan yang menunggu disiapkan atau dikirim |

Lencana pada menu = jumlah keduanya. Halaman detail dokumen memuat tombol sesuai status dan izin: *Konfirmasi*, *Tolak*, *Batalkan*, *Lanjutkan*, form *Siapkan barang* (satuan, jumlah, tombol *Tidak ada*, tambah barang pengganti, *Simpan*, *Kirim*), form *Terima barang* (pilih barang sendiri per baris, dengan saran awal, atau *Barang baru*), dan cetak *Surat Permintaan* serta *Surat Jalan*.

**Terpisah dari Penerimaan Gudang pembelian.** Keduanya sama-sama "barang datang, cek fisik, stok masuk", tetapi isinya berbeda:

| | Penerimaan pembelian (branch `feature/purchasing-flow`) | Transfer |
|---|---|---|
| Sumber | container dari packing list, di DB toko | dokumen permintaan di DB pusat |
| Barang | sudah terhubung ke nota pembelian | peminta memilih dari daftar barang pemberi, lalu mencocokkannya dengan barangnya sendiri saat menerima |
| Kolom cek | diterima, rusak, kurang | diterima, selisih dengan catatan |
| Persetujuan | diajukan, lalu disetujui orang berizin; stok baru masuk saat disetujui | pemberi mengonfirmasi dan mengirim; stok masuk saat peminta konfirmasi |
| Modal | satu layer FIFO per baris dari harga beli dan ongkir | tidak dibawa; dokumen hanya mencatat harga jual pemberi sebagai info |

Setelah branch pembelian digabung, kartu *menunggu diterima* di Penerimaan Gudang cukup menampilkan juga jumlah kiriman transfer yang menunggu, dengan tautan ke tab *Permintaan Saya*.

## 4. Aturan inti

1. **Status:** `requested` → `prepared` → `sent` → `received`; akhir lain `cancelled` dan `rejected`. Peminta = `to_store_id` (juga yang menerima), pemberi = `from_store_id`.
2. **Dua DB tidak bisa satu transaksi.** Langkah yang tidak menyentuh stok (minta, konfirmasi, simpan persiapan, tolak, tarik permintaan) cukup satu penulisan ke dokumen pusat. Langkah yang menyentuh stok (kirim, terima, batal kiriman) berurutan: pusat mengklaim dokumen, toko menulis mutasi stok dalam transaksinya sendiri (idempoten), pusat menutup langkah. Tiap sisi hanya menulis ke DB tokonya sendiri, dan langkah yang terhenti aman diulang.
3. **Meminta:** peminta memilih toko yang dimintai dan barang dari **daftar barang toko itu** (cari nama, sku, barcode, atau merek; 20 hasil teratas), dengan satuan dan jumlah. Toko yang dimintai harus aktif dan bukan toko sendiri. Yang dibaca hanya daftar barang aktif beserta stok mentahnya di gudang jual (tanpa modal), lewat koneksi baca sementara. Stok tampil di hasil pencarian dan di baris terpilih, barang tanpa stok paling akhir; angkanya tidak dikurangi pesanan Inden dan hanya petunjuk, karena pemberi tetap yang menentukan saat Kirim. Barang dan satuannya diperiksa ulang saat permintaan disimpan. Baris menyimpan snapshot id, sku, nama, dan barcode barang pemberi. Bila DB pemberi tidak terjangkau, permintaan tidak bisa dibuat.
4. **Menyiapkan:** barang tiap baris sudah barang pemberi, jadi tidak ada langkah memasangkan. Per baris pemberi hanya mengisi satuan dan jumlah. Boleh lebih kecil, atau **0** bila tidak bisa dipenuhi (baris dan barangnya tetap tercatat). Boleh menambah baris pengganti (barang aktif miliknya). Satu barang tidak boleh dipakai dua baris yang dikirim. *Simpan* boleh berulang sampai kirim.
5. **Validasi kirim:** minimal satu baris berjumlah di atas nol; stok jual cukup. Kemasan utuh yang disisihkan pesanan Inden tidak ikut. Stok minus tidak dibuat. Bila stok sudah tidak cukup saat ditulis, kirim dibatalkan dan pemberi bisa mengubah barisnya.
6. **Terima:** peminta mencocokkan **setiap baris yang terkirim** (yang diminta maupun pengganti) dengan barang tokonya sendiri (aktif, satuan dasar sama; satu barang untuk satu baris). Form mulai dari saran: barang dengan **nama yang persis sama** (huruf besar-kecil diabaikan, satuan dasar sama), kalau tidak ada yang **barcodenya sama**, kalau tidak ada kosong. **Sku tidak pernah dibandingkan** karena tiap toko menomori barangnya sendiri. Satu barang hanya disarankan untuk satu baris, dan semua saran bisa diganti. Peminta mengisi jumlah diterima untuk baris yang terkirim; baris bernilai 0 tidak perlu diisi. Barang yang belum ada di toko peminta dibuat dari barisnya lewat tombol *Barang baru* (dialog: nama, SKU, kategori, harga beli dan jual per satuan dasar; hanya untuk yang juga berizin `products.manage`). Barang itu hanya punya satuan dasar; satuan lain, barcode, dan merek dilengkapi di Daftar Barang.
7. **Selisih:** jumlah diterima yang berbeda wajib diberi catatan dan menandai dokumen "ada selisih". Stok pemberi tidak dikoreksi otomatis; Admin yang memutuskan (mis. lewat opname).
8. **Batal kiriman:** hanya selama `sent`, oleh Admin Toko pemberi, dengan alasan wajib. Stok pemberi dikembalikan. Kesalahan setelah `received` diselesaikan lewat transfer balik (permintaan baru dari toko yang tadinya pemberi).
9. **Harga dan modal:** baris dokumen mencatat harga jual satuan default barang pemberi sebagai pembanding bagi peminta. Modal pemberi tidak dicatat dan tidak ditampilkan. Modal toko peminta tidak diubah otomatis.
10. **Nomor dokumen:** `TRF/{prefiks toko peminta}/{yymm}/{urut}`, satu nomor untuk kedua kertas.

## 5. Data

Dokumen ada di **DB pusat** (model memakai `CentralConnection`, tanpa `Auditable`: audit akan jatuh di toko yang sedang terbuka, bukan di dokumennya). Mutasi stok tetap ditulis di DB tiap toko.

| Tabel | Isi utama |
|---|---|
| `stock_transfers` | nomor, `client_uuid`, toko pemberi dan peminta, `status`, `pending_action`, `has_variance`, serta waktu dan pelaku untuk meminta, menyiapkan, mengirim, menerima, membatalkan, dan menolak (dengan alasan) |
| `stock_transfer_items` | per baris dua sisi. Pemberi, terisi sejak diminta: `from_*` (id, sku, nama, **barcode** barang pemberi) dan `requested_*` (satuan dan jumlah diminta, menurut satuan barang pemberi); lalu diisi pemberi: satuan dan jumlah yang diketik, jumlah kirim dan kemasan utuh, harga jual. Peminta: `to_*` (id, sku, nama barang peminta), **kosong untuk semua baris sampai diterima**. Lalu jumlah diterima dan catatan selisih. Penanda `is_added` hanya untuk barang pengganti dari pemberi |
| `stock_transfer_sequences` | urutan nomor per toko peminta dan bulan |

Di tiap DB toko, `stock_movements` mendapat tipe `transfer_out`, `transfer_in`, dan `transfer_cancel`, dan `StockReferenceType` mendapat satu case untuk dokumen transfer. Skema lengkapnya di 6.1b analisis-sistem.md.

## 6. Hak akses

| Izin | Untuk | Bawaan |
|---|---|---|
| `stock_transfers.receive` (*minta, siapkan, dan terima barang*) | membuat dan menarik permintaan, konfirmasi dan simpan persiapan, menolak, menerima | Admin Toko, Petugas Gudang |
| `stock_transfers.manage` (*kirim barang dan batalkan kiriman*) | mengirim, membatalkan kiriman | Admin Toko |

Tidak ada izin baru dari perubahan ini: dua izin yang sudah ada dipakai ulang dan labelnya diperbarui lewat migrasi. Menu *Transfer Antar Toko* tampil bila punya salah satu. Daftar dan detail dokumen dibatasi ke toko peminta dan toko pemberi; toko lain mendapat 404. Peran lain (mis. Kasir) diatur Super Admin lewat Peran & Izin.

## 7. Dampak ke yang sudah ada

- **Laporan Stok → Pergerakan:** kolom **Transfer** (`transfer_out` + `transfer_in` + `transfer_cancel`) agar rumus awal + terjual + void + retur + opname = akhir tetap menutup.
- **Histori Stok:** tampil "Transfer ke {toko}" atau "Transfer dari {toko}", dengan nomor dokumen sebagai tautan.
- **Laporan selisih opname:** tidak lagi tercemar barang yang dikirim ke toko lain.
- **Omzet dan laba:** tidak terpengaruh, karena transfer bukan penjualan.
- **Opname:** alasan `inter_store_transfer` tetap ada untuk riwayat lama, tidak dipakai lagi.

## 8. Ketergantungan dan risiko

| Hal | Catatan |
|---|---|
| FIFO | Tabel `stock_layers` hanya ada di branch `feature/purchasing-flow` yang belum di-merge ke `main`. Transfer dibangun dari `main` tanpa layer; saat FIFO digabung, layer perlu ikut pindah dengan modal dan tanggal masuk tetap. Modal pemberi belum disimpan di dokumen, jadi kolomnya ditambahkan lewat migrasi saat itu (tetap tidak ditampilkan ke peminta). |
| Stok tidak dikunci selama Disiapkan | Barang bisa terjual di kasir sebelum dikirim. Kirim menolak bila stok tidak cukup, lalu pemberi menyesuaikan jumlahnya. |
| Stok pemberi yang tampil ke peminta | Stok mentah gudang jual saat form dibuka, tanpa pengurangan pesanan Inden, jadi bisa lebih besar dari yang benar-benar bisa dikirim, dan bisa basi sampai permintaan dikonfirmasi. Hanya petunjuk memilih toko dan barang; keputusan ada di pemberi saat Kirim. Membuka stok satu toko ke toko lain adalah keputusan pemakai (8 Des 2026). |
| Langkah terhenti | Akibat dua DB tidak bisa satu transaksi. Dokumen tertahan dengan `pending_action` dan bisa dilanjutkan dengan aman. |
| Salah mencocokkan barang | Risiko yang sengaja diterima, kini hanya di sisi peminta saat menerima (pemberi tidak memasangkan lagi). Dikurangi oleh saran nama persis atau barcode sama, syarat satuan dasar yang sama, dan cek fisik saat menerima. Bila sering terjadi, baru tabel alias dipertimbangkan. |
| DB pemberi harus terbaca saat meminta | Daftar barang dibaca dari DB toko pemberi. Bila tidak terjangkau, permintaan tidak bisa dibuat (pesan di form); langkah lain tidak terpengaruh. |
| Kinerja baca lintas DB | Satu koneksi MySQL singkat tambahan per pencarian, di satu layar yang jarang dipakai (bukan jalur kasir). Pencarian ditunda sebentar setelah berhenti mengetik dan dibatasi 20 hasil. Bila terasa lambat, ukur dulu lalu tambah indeks nama dan sku di toko pemberi. |
| Permintaan cara lama | Migrasi 8 Des 2026 membatalkan otomatis permintaan yang belum mengirim apa pun (Diminta atau Disiapkan, tanpa langkah terhenti), dengan alasan yang tercatat; peminta membuat permintaan baru. Transfer yang sudah Dikirim atau terhenti selesai seperti biasa. |
| Satu gudang | Transfer hanya dari dan ke Main Warehouse. |

## 9. Belum dirancang

- Ekspor Excel.
- Transfer ke gudang selain Main Warehouse.
- Layer FIFO (menunggu branch pembelian digabung).
- Penguncian stok selama Disiapkan.
- Mengubah permintaan setelah dikonfirmasi.
- Stok bebas (dikurangi pesanan Inden) di form permintaan; yang tampil sekarang stok mentah.
- **Sengaja tidak dibuat:** pemetaan atau alias barang antar toko, dan layar cek stok per toko (D21, 4.8, 7.4b tetap ditunda).
