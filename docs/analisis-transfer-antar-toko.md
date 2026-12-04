# Analisis — Transfer Antar Toko

> Rancangan 4 Des 2026, **dibangun 4 Des 2026**. Dokumen ini ringkasan yang bisa dibaca sendiri. Spesifikasi rinci dan sumber kebenarannya ada di [analisis-sistem.md](analisis-sistem.md): D37 (log keputusan), 4.3 butir 4, 4.6, BPMN-6b (5.7b), ERD pusat (6.1b), dan 7.4c. Bila ada beda, analisis-sistem.md yang berlaku.

## 1. Latar belakang dan keputusan

**Kondisi sekarang.** Belum ada fitur transfer antar toko. Alasan opname `inter_store_transfer` memang masih ada di kode, tetapi sudah tidak bisa dipilih lagi. Cara yang paling mungkin dipakai sekarang adalah "penambahan stok" di toko penerima dan opname di toko pengirim. Akibatnya:

- barang yang keluar tampil sebagai **selisih kurang** (seolah hilang) di laporan selisih opname;
- tidak ada jejak asal dan tujuan, dan tidak ada konfirmasi bahwa barang sampai;
- dua opname terpisah, jadi mudah salah atau lupa salah satunya.

**Keputusan.**

| Hal | Keputusan |
|---|---|
| Prioritas | Transfer **antar toko** dikerjakan lebih dulu. Transfer antar-gudang ditunda ke backlog: toko hanya punya gudang jual, dead stock, dan retur, dan tidak ada layar untuk membuat gudang lain. |
| Sku dan nama barang | Berbeda antar toko, dan itu **sengaja diterima**. Tidak ada pemetaan atau alias barang. |
| Cara meminta barang | Pemakai toko **saling menghubungi di luar sistem** (telepon atau chat) untuk menanyakan apakah barangnya bisa diambil. Sistem tidak punya alur permintaan atau persetujuan. |
| Cek stok toko lain | **Tidak ada.** Menu *Stok Toko Lain* sempat dirancang lalu dibatalkan; cek stok untuk Super Admin ditunda ke backlog. Akibatnya tidak ada pembacaan DB toko lain sama sekali. |
| Konfirmasi terima | Wajib. Toko tujuan mengonfirmasi jumlah yang benar-benar diterima. |
| Harga di dokumen | Harga jual pengirim saja, sebagai pembanding bagi penerima. Modal tidak tampil ke toko penerima. |
| Siapa yang boleh | Kirim: Admin Toko. Terima: Admin Toko dan Petugas Gudang. Boleh kirim ke toko aktif mana saja. |
| Menu | Satu menu **Transfer Stok** dengan tab *Keluar* dan *Masuk*, terpisah dari Penerimaan Gudang pembelian. |

## 2. Alur

```mermaid
flowchart TD
    subgraph TJ["Toko Tujuan (Admin Toko / Petugas Gudang)"]
        T0(["Butuh barang dari toko lain"]) --> T1["Hubungi toko pemilik barang (telepon atau chat, di luar sistem)"]
        T3["Barang tiba: pilih barang di toko ini untuk tiap baris, isi jumlah diterima"]
        T4{"Jumlah berbeda dari kiriman?"}
        T5["Isi catatan selisih"]
        T6["Terima"]
        T9(["Selesai"])
    end
    subgraph AS["Toko Asal (Admin Toko)"]
        A1{"Barang bisa diambil?"}
        A2["Buat transfer: toko tujuan, barang sendiri, satuan, qty"]
        A3["Kirim"]
        A9(["Selesai"])
    end
    subgraph SYS["Sistem"]
        S1{"Toko tujuan berstatus aktif, stok jual cukup? (kemasan utuh yang dipesan tidak ikut)"}
        S2["Pusat: buat dokumen draft, tandai langkah kirim"]
        S3["Toko asal: satu transaksi, transfer_out per barang"]
        S4["Pusat: status Dikirim"]
        S5{"Barang yang dipilih aktif dan satuan dasarnya sama?"}
        S6["Toko tujuan: satu transaksi, transfer_in sebesar jumlah diterima"]
        S7["Pusat: status Diterima, tandai selisih bila ada"]
        S8["Toko asal: transfer_cancel mengembalikan stok"]
        S9["Pusat: status Dibatalkan"]
    end
    T1 --> A1
    A1 -->|"Tidak"| A9
    A1 -->|"Ya"| A2 --> S1
    S1 -->|"Tidak"| A2
    S1 -->|"Ya"| A3 --> S2 --> S3 --> S4 --> T3
    T3 --> T4
    T4 -->|"Ya"| T5 --> T6
    T4 -->|"Tidak"| T6
    T6 --> S5
    S5 -->|"Tidak"| T3
    S5 -->|"Ya"| S6 --> S7 --> T9
    S4 -->|"Pengirim membatalkan sebelum diterima"| S8 --> S9 --> A9
```

## 3. Menu dan layar

Satu menu **Transfer Stok** di grup *Stok*, dengan dua tab:

| Tab | Isi | Izin |
|---|---|---|
| **Keluar** | transfer yang dikirim toko ini; filter status, tanggal, dan cari nomor; tombol *Kirim Transfer* | `stock_transfers.manage` |
| **Masuk** | transfer yang tujuannya toko ini, yang menunggu diterima di atas; di sinilah barang diterima | `stock_transfers.receive` |

Lencana pada menu menunjukkan jumlah transfer masuk yang menunggu diterima. Halaman detail dokumen memuat tombol *Lanjutkan* (bila terhenti), *Terima*, dan *Batalkan* sesuai status dan izin.

**Terpisah dari Penerimaan Gudang pembelian.** Keduanya sama-sama "barang datang, cek fisik, stok masuk", tetapi isinya berbeda:

| | Penerimaan pembelian (branch `feature/purchasing-flow`) | Terima transfer |
|---|---|---|
| Sumber | container dari packing list, di DB toko | dokumen di DB pusat |
| Barang | sudah terhubung ke nota pembelian | penerima memilih sendiri barang di tokonya |
| Kolom cek | diterima, rusak, kurang | diterima, selisih dengan catatan |
| Persetujuan | diajukan, lalu disetujui orang berizin; stok baru masuk saat disetujui | langsung masuk saat penerima konfirmasi |
| Modal | satu layer FIFO per baris dari harga beli dan ongkir | tidak dibawa; dokumen hanya mencatat harga jual pengirim sebagai info |

Menggabungkannya berarti satu layar penuh percabangan, dan menu yang dihemat nol karena jumlah menunya sama. Setelah branch pembelian digabung, kartu *menunggu diterima* di Penerimaan Gudang cukup menampilkan juga jumlah transfer masuk, dengan tautan ke tab *Masuk*.

## 4. Transfer: aturan inti

1. **Status:** `draft` → `sent` (Dikirim) → `received` (Diterima), atau `cancelled`. `draft` hanya terlihat bila pengiriman terhenti di tengah, dengan tombol *Lanjutkan*.
2. **Dua DB tidak bisa satu transaksi**, jadi urutannya: pusat mengklaim dokumen → toko menulis mutasi stok dalam transaksinya sendiri (idempoten) → pusat menutup langkah. Tiap sisi hanya menulis ke DB tokonya sendiri, dan langkah yang terhenti aman diulang.
3. **Pengirim** membuat dokumen saat barang keluar. Toko peminta tidak membuat dokumen permintaan.
4. **Validasi kirim:** toko tujuan berstatus aktif (dibaca dari DB pusat), asal ≠ tujuan, jumlah > 0, stok jual cukup. Kemasan utuh yang disisihkan pesanan Inden tidak ikut. Stok minus tidak dibuat.
5. **Terima:** penerima memilih sendiri **barang di tokonya** untuk tiap baris (sku dan nama kiriman jadi petunjuk) dan mengisi jumlah diterima. Syaratnya barang itu aktif dan **satuan dasarnya sama**. Barang yang belum ada di toko penerima ditambahkan dulu lewat Daftar Barang. Pilihan tidak diingat untuk transfer berikutnya.
6. **Selisih:** jumlah diterima yang berbeda wajib diberi catatan dan menandai dokumen "diterima dengan selisih". Stok pengirim tidak dikoreksi otomatis; Admin yang memutuskan (mis. lewat opname).
7. **Batal:** hanya selama `sent`, oleh pengirim atau Super Admin, dengan alasan wajib. Stok pengirim dikembalikan. Kesalahan setelah `received` diselesaikan lewat transfer balik.
8. **Harga dan modal:** baris dokumen mencatat harga jual satuan default barang pengirim sebagai pembanding bagi penerima. Modal pengirim tidak dicatat dan tidak ditampilkan. Modal toko penerima tidak diubah otomatis; bila barang yang dipilih belum punya harga beli, dokumen memberi peringatan.

## 5. Data

Dokumen ada di **DB pusat** (model memakai `CentralConnection`, tanpa `Auditable`: audit akan jatuh di toko yang sedang terbuka, bukan di dokumennya). Mutasi stok tetap ditulis di DB tiap toko.

| Tabel | Isi utama |
|---|---|
| `stock_transfers` | nomor `TRF/{prefiks toko asal}/{yymm}/{urut}`, `client_uuid`, toko asal dan tujuan, `status`, `pending_action`, `has_variance`, waktu dan pelaku kirim, terima, dan batal |
| `stock_transfer_items` | barang pengirim (id, sku, nama, satuan dasar), satuan dan jumlah yang diketik, jumlah kirim dan kemasan utuh, harga jual pengirim (satuan default), lalu barang penerima (id, sku, nama; kosong sampai diterima), jumlah diterima, catatan selisih |

Di tiap DB toko, `stock_movements` mendapat tipe baru `transfer_out`, `transfer_in`, dan `transfer_cancel` (kolom `type` adalah ENUM MySQL, jadi perlu migrasi), dan `StockReferenceType` mendapat satu case untuk dokumen transfer. Skema lengkapnya di 6.1b analisis-sistem.md.

## 6. Hak akses

| Izin | Untuk | Bawaan |
|---|---|---|
| `stock_transfers.manage` | tab *Keluar*: daftar, buat dan kirim, batal | Admin Toko |
| `stock_transfers.receive` | tab *Masuk*: terima | Admin Toko, Petugas Gudang |

Menu *Transfer Stok* tampil bila punya salah satu dari dua izin. Daftar dan detail dokumen dibatasi ke toko asal dan toko tujuan; toko lain mendapat 404. Peran lain (mis. Kasir) diatur Super Admin lewat Peran & Izin. Sesuai aturan proyek, tiap izin baru butuh case di enum `Permission`, migrasi yang menambahkan barisnya dan memberikannya ke peran bawaan, middleware di route, dan entri di `StoreLayout.vue`.

## 7. Dampak ke yang sudah ada

- **Laporan Stok → Pergerakan:** rumus awal + terjual + void + retur + opname = akhir tidak lagi menutup bila ada transfer, jadi perlu kolom baru **Transfer**.
- **Histori Stok:** tampil "Transfer ke {toko}" atau "Transfer dari {toko}", dengan nomor dokumen sebagai tautan.
- **Laporan selisih opname:** tidak lagi tercemar barang yang dikirim ke toko lain.
- **Omzet dan laba:** tidak terpengaruh, karena transfer bukan penjualan.
- **Opname:** alasan `inter_store_transfer` tetap ada untuk riwayat lama, tidak dipakai lagi.

## 8. Ketergantungan dan risiko

| Hal | Catatan |
|---|---|
| FIFO | Tabel `stock_layers` hanya ada di branch `feature/purchasing-flow` yang belum di-merge ke `main`. Transfer dibangun dari `main` tanpa layer; saat FIFO digabung, layer perlu ikut pindah dengan modal dan tanggal masuk tetap. Karena modal pengirim belum disimpan di dokumen, kolomnya ditambahkan lewat migrasi saat itu (tetap tidak ditampilkan ke penerima). |
| Pengiriman terhenti | Akibat dua DB tidak bisa satu transaksi. Dokumen tertahan di `draft` dan bisa dilanjutkan dengan aman. |
| Salah pilih barang saat terima | Risiko yang sengaja diterima. Dikurangi oleh syarat satuan dasar yang sama dan petunjuk sku dan nama kiriman. Bila sering terjadi, baru tabel alias dipertimbangkan. |
| Satu gudang | Transfer hanya dari dan ke Main Warehouse. |

## 9. Urutan pengerjaan

1. **Transfer antar toko:** migrasi tabel pusat dan tipe mutasi, model, layanan kirim, terima, dan batal, dua izin, halaman *Transfer Stok* (tab Keluar dan Masuk), kolom Transfer di laporan Pergerakan, label Histori Stok, dan test.
2. **Audit Trail** dikerjakan terpisah, kapan saja.

## 10. Belum dirancang

- Cetak surat serah barang dan ekspor Excel.
- Transfer ke gudang selain Main Warehouse.
- Layer FIFO (menunggu branch pembelian digabung).
- **Sengaja tidak dibuat:** alur permintaan atau persetujuan di sistem, pemetaan atau alias barang antar toko, dan layar cek stok toko lain.

**Sudah diputuskan (4 Des 2026):** dokumen transfer hanya menampilkan harga jual pengirim, bukan modal.
