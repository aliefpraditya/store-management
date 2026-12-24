# Analisis Sistem — POS Multi-Toko (Laravel + Inertia + Vue/Quasar)

> **PEMBARUAN v0.9 (26 Okt 2026, D34): sistem ONLINE ONLY, 1 hosting.** Arsitektur sekarang **Laravel + Inertia (Vue) + Quasar sebagai pustaka UI dalam satu aplikasi** (aplikasi Laravel di root proyek, tanpa folder `backend/`/`frontend/`; tanpa SPA/API terpisah). Offline/PWA/sinkron/backup lokal/R3 **dibatalkan**. Semua uraian offline di dokumen ini (0, 4.1, 4.2, 4.4, BPMN-8, 7.x, 9, 10) adalah **riwayat dan dianggap tidak berlaku**; pembersihan menyeluruh dijadwalkan bersama revisi mockup.
>
> **Wireframe ditulis ulang (v1.0):** tampilan modern dan ringkas, dipisah per rilis: [`wireframe.html`](wireframe.html) (R1, 24 layar) dan [`wireframe-r2.html`](wireframe-r2.html) (R2, menyusul). Diagram juga dipisah: [`diagram.html`](diagram.html) (R1) dan [`diagram-r2.html`](diagram-r2.html) (R2; ERD R2 hanya penambahan di atas skema R1: 6.2r, 6.3r, 6.3b, 6.4r). Penomoran layar lama ("layar 14", "wireframe 16 & 23", dst.) di dokumen ini **tidak berlaku lagi**.
>
> Status: **Draft v0.9 (online only; R1 Inti = operasional harian toko; tanpa penerimaan, tanpa Form Harga & histori harga)** · Bahasa dokumen: Indonesia · **Nama tabel & kolom DB: Inggris, snake_case, jamak** · Wireframe: [R1](wireframe.html) · [R2](wireframe-r2.html) · Diagram: [R1](diagram.html) · [R2](diagram-r2.html) · Biaya: [`estimasi-biaya.md`](estimasi-biaya.md)
> DB `mitra_utama_existing` hanya referensi kebutuhan & pelajaran, **bukan** dasar desain.

---

## 0. Ringkasan Eksekutif

**Sistem:** POS multi-toko, **1 database per toko**, ditambah aplikasi pusat (login, master toko, **master toko**, user & hak akses; **master barang ada di tiap toko**). Sistem **online saja** (D34): kasir butuh internet; bila internet mati, cadangannya adalah catat manual lalu input nota susulan / tethering ponsel. ~~Offline PWA + backup lokal~~ dibatalkan demi deployment sederhana di 1 hosting.

### 0.1 Perubahan di v0.3 (dari jawaban pertanyaan 10.2)

| # | Jawaban Anda | Dampak desain |
|---|--------------|---------------|
| 1 | Katalog bersama; toko A boleh *beli* satuan PCS, toko B hanya DUS | Kebijakan satuan **per toko** (`product_units.is_purchasable`, `is_sellable`), diatur **Admin Toko** per toko (katalog bersama dihapus di v0.6) |
| 2 | Transfer antar-toko: Fase 2, sementara opname parsial | Tidak berubah |
| 3 | Opname stok awal OK "selama bisa migrasi" | Migrasi menyiapkan template opname + impor saldo awal (7.11) |
| 4 | Konversi 137 barang multi-satuan diisi lewat Claude + impor Excel | Skrip menghasilkan Excel berisi **tebakan** faktor konversi (mis. "50 METER" → 50) untuk Anda tinjau |
| 5 | Retur: tanpa batas hari, approval Admin, kembalian tunai sebagian boleh; penanganan dead stock nanti | Hapus pengaturan batas hari; approval wajib; dead stock hanya "disimpan di gudang Dead Stock" di Fase 1 |
| 6 | Shift: 2 per hari (pagi–siang, siang–sore), modal kas dari **sisa laci** shift sebelumnya, selisih butuh approval | `cash_shifts.drawer_left_cash`, setoran per shift, `difference_status` + approval Admin |
| 7 | Offline: 1 kasir per toko, PC, bisa seharian; worst case butuh backup lokal | Backup file lokal otomatis (4.4); server localhost **tidak** dipilih (alasan di 4.4) |
| 8 | ~~Buat tabel `customers` + hutang~~ → **kredit & hutang dihapus dulu** (revisi 3); **merek** tetap ada | Pelanggan & piutang **ditunda ke Fase 2**; `brands` dipertahankan |
| 9 | Hostinger Cloud, plan disesuaikan nanti → **dipastikan Hostinger hPanel, bukan VPS** | DB toko dibuat manual di hPanel; kredensial per toko di `stores` (A3, D13) |
| 10 | **Tanpa pembulatan harga** (kecuali margin yang diketik di form barang) | Pengaturan pembulatan dihapus; harga persen disimpan apa adanya (2 desimal). Pengecualian sejak 23 Nov 2026: margin yang diketik di form barang menghasilkan harga yang dibulatkan ke atas ke kelipatan yang diatur di Pengaturan Toko (`selling_price_step`; bawaan 0 = tanpa pembulatan, mis. isi 1.000 untuk kelipatan Rp 1.000) dan kolom margin ikut berubah (mis. 37% → Rp 25.320 → Rp 26.000 → margin 37,5%); harga yang diketik sendiri tidak dibulatkan. Berlaku juga di Ubah Harga Massal untuk harga hasil persen, atur margin, dan pertahankan margin (bukan nominal/setarakan): pratinjau memberi keterangan "dibulatkan ke atas" beserta persen dan margin sebenarnya, harga yang tidak berubah menurut aturan tidak dibulatkan, dan pembulatan tidak pernah mengubah penurunan harga menjadi kenaikan |
| 11 | Void: sebelum dibayar langsung (dicatat); setelah dibayar tetap approval | Dua jalur: `sale_cancellations` (log) dan void-dengan-approval |
| 12 | Role Accounting nanti | Tetap Fase 2 |
| 13 | **Master harus bisa cek stok suatu barang ada di mana saja** | **Cek Stok Barang** di Dashboard Pusat (Fase 1): hasil per toko × gudang, query langsung ke DB tiap toko (4.8, 7.4b, BPMN-13); sebelumnya "cek stok toko lain" ada di backlog |
| 14 | **Owner = nama toko; hanya Mitra Utama yang menjadi toko, Cahaya Baru diabaikan** (migrasi dikerjakan nanti; sekarang yang penting skema barang) | Tabel `owners` **dihapus**. Migrasi hanya mengambil barang & transaksi Mitra Utama (7.11). Skema barang ditinjau ulang (6.2a) |
| 15 | **Kebijakan satuan boleh dibeli/dijual juga bisa diubah Admin Toko** | Kolom milik toko sepenuhnya (4.3); tanpa kebijakan awal dari pusat (v0.6) |
| 16 | **Form barang: markup yang diketik, margin hanya tampil** (diubah 30 Nov 2026; sebelumnya margin saja) | `selling_price = modal × (1 + markup%)`; margin = `(harga jual − modal) / harga jual` dihitung otomatis dan read-only. Ubah Harga Massal tetap memakai margin (7.1) |
| 17 | **Pembelian dari supplier dipisah dari penerimaan kontainer**; penerimaan merujuk pembelian (diterima sekali) | `purchases` + `purchase_items`, status `draft/ordered/shipped/completed/cancelled`, `goods_receipt_items.purchase_item_id` (7.1b, BPMN-12, ERD 6.4) |
| 18 | **Kredit & hutang dihapus dulu** (wireframe 16 & 23) | Tidak ada `customers`/piutang; metode bayar hanya tunai/transfer/QRIS/EDC; hutang lama = info saja (7.8) |
| 19 | **Offline dikerjakan di belakang** (Fase 1b) | Roadmap dipecah Fase 1a (go-live online) dan 1b (offline); prinsip offline-ready tetap dari awal (4.4) |
| 20 | **Kerjakan dulu yang penting: input stok barang + penjualan** (R1 Inti) | Roadmap R1/R2/R3 (0.3, 9); R1 memakai harga beli terakhir (tanpa FIFO), 1 gudang, tanpa pembelian/opname/shift/retur |
| 21 | **Harga beli fluktuatif → costing FIFO** (dikonfirmasi: tertua keluar dulu; lihat 4.9) | Layer persediaan (`stock_layers`) per produk × gudang; HPP penjualan, laba, nilai persediaan dari layer. "Harga beli terakhir" tetap dipakai sebagai basis harga jual persen |
| 22 | **Master barang cukup per toko** (tanpa katalog pusat/publish) dan **stok opname masuk R1** (untuk pengaturan stok) | Katalog pusat, `product_store_units`, `product_store_assignments`, replikasi, `uuid` katalog **dihapus**; barang dicocokkan lintas toko lewat `sku`; opname pindah dari R2 ke R1 (D27, D28) |
| 23 | **R1 diubah lagi (peta menu baru):** penerimaan barang **keluar** dari R1 (stok murni dari opname); **masuk R1:** buka/tutup kas, retur, **surat jalan**, **tutup hari**, **pengeluaran**, tambah toko (Master) | Peta menu R1 di 0.3; modul baru 7.7b–7.7d; ERD 6.5b/6.6; penerimaan & pembelian = R2 (D29–D32) |
| 24 | **Form Harga dan histori perubahan harga jual/modal → R2** | R1 memakai form barang sederhana (harga beli + harga jual nominal per satuan); sejak 5 Nov 2026 form itu punya kolom margin yang saling menghitung dengan harga jual (margin tidak disimpan), kalkulator konversi, dan ada layar Ubah Harga Massal; mode margin tersimpan, pratinjau per barang, `price_histories` dan tab histori menyusul di R2 (D33) |
| 25 | **Online only, 1 hosting; Laravel + Inertia (Vue) + Quasar dalam satu aplikasi** (menggantikan keputusan offline/PWA & SPA terpisah) | **D34.** R3 (offline) dihapus; folder `frontend/` dibuang; auth pakai sesi; rute tenant dari `/api/t/{kode}` menjadi `/t/{kode}` (web). Biaya offline ±35–48 hari kerja hilang dari estimasi |

Revisi v0.2 (multi-supplier + biaya kontainer, retur, audit, multi-gudang, shift, migrasi, nama tabel Inggris jamak) tetap berlaku (kecuali katalog pusat yang **dihapus di v0.6**, D27).

### 0.2 Temuan nyata dari DB lama (memengaruhi migrasi)

1. **Stok lama tidak bisa dimigrasi dari datanya.** `barangs.jumlah_rak` total −459 juta, **1.897 dari 3.837 barang minus**; `stock_moves` hampir tidak mencatat barang masuk. Solusi: opname fisik lalu impor saldo awal.
2. **Baris detail transaksi lama ganda** (setiap baris unik muncul ≥ 2×) → wajib de-duplikasi.
3. **Konversi satuan hampir kosong:** ±96 % baris aktif bernilai 1, termasuk **137 barang multi-satuan** (mis. `MU0002`: METER dan "50 METER").
4. **Harga transaksi lama bisa ditelusuri:** setelah de-duplikasi, **89 %** nota Jun–Okt 2026 cocok persis, 8 % selisih < 5 %.
5. **Hutang lama: 281 nota, total sisa ±Rp 389,6 juta, tanpa identitas pelanggan** — 280 nota atas nama "UMUM", sampel yang dicek tidak punya catatan pembayaran. Tabel pelanggan **tidak ada** di DB lama. Karena modul piutang ditunda ke Fase 2, daftar ini **diekspor ke Excel** untuk penagihan manual dan nominalnya disimpan sebagai info di nota (`legacy_unpaid_amount`).
6. **Merek:** 513 merek, semua 3.837 barang punya merek → dimigrasi. **Rak:** 2 rak, **gudang:** 1 (`MU-Besar`).
7. **DB lama memuat dua "owner" (= toko).** Barang: **Mitra Utama 1.759**, **Cahaya Baru 2.078**; pendapatan kas harian terpisah (±Rp 1,81 miliar vs ±Rp 1,23 miliar). Keputusan Anda: **hanya Mitra Utama yang dimigrasi**, Cahaya Baru diabaikan. Konsekuensi: **19.661 nota campuran (±22 %)** hanya diambil bagian barang Mitra Utama-nya (total dihitung ulang, 7.11).

---

### 0.3 Prioritas rilis (v0.7): R1 Inti = operasional harian toko

**Keputusan (D26, D29–D32):** rilis pertama mengikuti peta menu di bawah. Stok **murni dari stok opname** (tanpa Penerimaan). Seluruh desain lain di dokumen ini tetap menjadi target, dikerjakan bertahap.

```
Master (Super Admin)
  • Tambah toko                    (+ user & akses minimal untuk bisa login)
Toko
  Barang
    • Daftar barang per toko
    • Input harga per satuan dan konversi
  Stok
    • Stok opname                  ← satu-satunya jalan mengatur/menambah stok di R1
  Penjualan
    • Kasir
    • Buka / tutup kas (shift)
    • Pembayaran
    • Nota
    • Retur
    • Surat jalan                  (baru)
    • Tutup hari                   (baru)
    • Pengeluaran                  (baru)
```

| Area | **R1 Inti** (dikerjakan dulu) | R2 (menyusul) | R3 |
|---|---|---|---|
| Master | **Tambah toko** (provisioning DB otomatis + progres), user & akses minimal, Dashboard Pusat | Cek stok lintas toko, layar Audit Trail, ~~laporan overall (Fase 2)~~ **laporan gabungan sudah dibangun (15 Des 2026, 7.10)** | — |
| Barang | **Daftar barang per toko** dan **form barang sederhana**: sku, nama, kategori, merek, satuan dasar + satuan lain + **konversi**, **harga beli (modal)** per satuan dasar, **harga jual nominal per satuan** (dengan kolom margin dua arah dan kalkulator konversi), **Ubah Harga Massal**, satuan boleh dijual + default, **Cetak Barcode** dari SKU (label Code 39), stok minimum, import Excel (barang + stok awal) | **Form Harga** (mode margin, pratinjau, persen untung, boleh dibeli), **histori perubahan harga jual/modal**, daftar layer FIFO, salin barang antar toko | — |
| Stok | **Stok opname** (stok awal, penambahan dan koreksi stok; hitung fisik, selisih, alasan, posting Admin), histori stok, 3 gudang tetap (*Main Warehouse*, *Gudang Retur*, *Dead Stock*) | **Pembelian** + **penerimaan kontainer** (multi-supplier, biaya kontainer), **transfer antar-toko** (antar-gudang ditunda, D37), **FIFO** | — |
| Penjualan | **Kasir** online, **pembayaran** campur (tunai/transfer/QRIS/EDC), **nota** cetak, riwayat nota, batal sebelum bayar, void oleh Admin (sederhana), **buka/tutup kas** (modal dari sisa laci, setoran, selisih + approval Admin), **retur** (refund/tukar, dead stock, approval Admin), **surat jalan**, **pengeluaran**, **tutup hari** | — | ~~Offline PWA + sinkron + backup lokal~~ **dibatalkan (D34)** |
| Costing | Modal = **harga beli terakhir** (diisi manual di Form Harga atau opsional saat opname); HPP nota = qty × harga beli terakhir (estimasi) | FIFO per layer | — |
| Laporan | Stok, histori stok, selisih opname, penjualan harian/periode, retur, pengeluaran per kategori, **laporan harian (tutup hari)**, rekap shift, laba sederhana | Laporan lengkap, nilai persediaan FIFO, ~~pembelian per supplier~~ **laporan pembelian, penerimaan, dan pengeluaran sudah dibangun (15 Des 2026, 7.10)** | — |
| Data lama | **Barang + stok awal** (Excel / opname) | Transaksi lama | — |

**Akibat teknis untuk R1**
1. **Tabel R1** — pusat: `users`, `stores`, `store_users`, `store_provisioning_logs`. Toko: `categories`, `brands`, `units`, `products`, `product_units` (R1: `selling_price` nominal, `is_sellable`, `is_default_sale`), `warehouses` (2 baris), `stocks`, `stock_movements`, `stock_opnames`, `stock_opname_items`, `registers`, `cash_shifts`, `sales`, `sale_items`, `sale_payments`, `sale_cancellations`, `sale_returns`, `sale_return_items`, `delivery_notes`, `delivery_note_items`, `expense_categories`, `expenses`, `daily_closings`, `document_sequences`, `settings`, `audits`.
2. **Belum ada di R1:** `price_histories` (dan kolom `product_units.price_mode`, `margin_percent`, `is_purchasable`), `suppliers`, `purchases`/`purchase_items`, `goods_receipts` (+suppliers, items, costs), `stock_transfers`, `stock_layers`/`stock_layer_allocations`. (`sync_issues` dibatalkan bersama offline, D34.) Ditambahkan lewat migrasi baru tanpa mengubah tabel R1.
3. **Stok bertambah** hanya lewat **opname** (selisih positif), **retur**, **void**, dan import saldo awal; **berkurang** lewat penjualan dan opname (selisih negatif). **R1 tidak punya dokumen penerimaan/pembelian**: barang yang datang cukup dihitung lewat opname (parsial atau penuh). Harga beli diisi manual di Form Harga (histori sumber `manual`).
4. **Costing sementara:** `sale_items.cost_total = quantity × product_units.cost_price` (modal satuan yang dijual), `is_cost_estimated = true`; FIFO di R2 membuat layer awal dari nilai persediaan saat itu.
5. **Dead stock** di R1: barang retur tidak langsung dijual atau dibuang, melainkan menunggu di *Gudang Retur* dan masuk dead stock bila hasil pemeriksaan (opname gudang retur) memutuskannya; memindahkannya kembali dilakukan lewat opname (tanpa transfer antar-gudang).
6. **Surat jalan tidak mengubah stok** (7.7b); **pengeluaran** dari laci mengurangi tunai seharusnya shift (7.7c); **tutup hari** mengunci transaksi tanggal bisnis itu (7.7d). Konsep `cash_movements` digantikan `expenses`.
7. **Void** hanya oleh Admin (sederhana, tercatat); batal sebelum bayar langsung oleh kasir. **Pengecualian: nota COD** bisa di-void oleh Kasir maupun Admin dengan alasan, kapan pun nota dibuat, selama barangnya belum diterima pelanggan (lihat 7.5).
8. Prinsip offline-ready tetap dipasang sejak R1 (`client_uuid`, nomor nota per register, snapshot harga).
9. **Harga di R1:** perubahan harga beli/jual menimpa nilai lama (nota lama aman karena menyimpan snapshot harga). Perubahannya tetap tercatat teknis di `audits` (user, waktu, nilai lama → baru); saat R2 membuat `price_histories`, tabel itu diisi dari `audits` sehingga riwayat R1 tidak hilang.

---

## 1. Ruang Lingkup, Keputusan & Asumsi

### 1.1 Lingkup Fase 1 (MVP)

> **Catatan v0.7:** isi **R1** mengikuti peta menu di 0.3. Butir "penerimaan/pembelian" di F2 di bawah adalah **R2**; butir shift, retur, surat jalan, tutup hari, dan pengeluaran adalah **R1**.
- **F0 Fondasi:** login + routing per role, master toko (provisioning DB), user & akses, audit.
- **F1 Barang (per toko):** kategori, merek, satuan, supplier, barang, multi-satuan + konversi, satuan boleh dibeli/dijual, harga nominal/margin (tanpa pembulatan), histori harga, persen untung (margin), import Excel.
- **F2 Stok:** multi-gudang, histori stok, **pembelian dari supplier**, penerimaan kontainer multi-supplier (merujuk pembelian, diterima sekali), stok opname, **transfer antar-toko** (antar-gudang ditunda, D37), **cek stok barang di semua toko (Master/pusat)**.
- **F3 Penjualan:** kasir (**online dulu, offline = Fase 1b**), pembayaran (tunai/transfer/QRIS/EDC), nota (browser print), shift & kas (2 shift/hari), pembatalan & void, retur (refund / tukar).
- **F4 Migrasi data lama:** barang, merek, stok awal, transaksi — hanya Mitra Utama; hutang lama = info saja.

**Di luar Fase 1 (dicatat saja, tidak dirancang detail):** laporan overall akuntansi lintas toko, transfer antar-toko, alokasi biaya kontainer ke modal (arah: ongkir masuk harga jual, cara bagi belum diputuskan), penanganan dead stock lanjutan (jual diskon / musnah / retur ke supplier), diskon, moving average, cetak ESC/POS langsung, PPN, role Accounting.

### 1.2 Log keputusan

| ID | Topik | Keputusan | Status |
|----|-------|-----------|--------|
| D1 | Offline | Wajib untuk kasir; bisa seharian; Quasar PWA + backup file lokal — **dikerjakan di Fase 1b (D25)**. Retur, void sesudah bayar, pembelian, penerimaan, opname **online saja** | ✔ Anda (retur/void offline = asumsi A6) |
| D2 | Gudang | Multi-gudang per toko; otomatis **Main Warehouse** (`sellable`) dan **Dead Stock** (`dead_stock`) | ✔ |
| D3 | Transfer stok | ~~Antar-gudang: MVP. Antar-toko: Fase 2; jembatan = opname parsial berkode alasan~~ **Diubah D37 (3 Des 2026):** antar-toko dikerjakan lebih dulu; antar-gudang ditunda ke backlog | ✔ Anda |
| D4 | Master barang | **Per toko** (kategori, merek, satuan, supplier, barang, harga, kebijakan satuan). Tanpa katalog pusat/publish (D27). Pusat hanya menyimpan toko, user, akses | ✔ Anda |
| D5 | Biaya kontainer | Sementara dicatat saja, tidak masuk modal. **Direvisi (diputuskan):** ongkir masuk ke modal barang dan memengaruhi harga jual. Dasarnya **biaya per baris di packing list ekspedisi ÷ qty barisnya**, ditambahkan ke modal per satuan dasar (7.2 butir 13). Karena modal tiap penerimaan jadi berbeda, ini **mengharuskan FIFO per layer (D22)**, bukan harga beli terakhir | ✔ |
| D6 | Harga beli | **Harga beli terakhir** (`products.cost_price`) dipakai untuk **basis harga jual persen** dan peringatan harga di bawah modal. **HPP & nilai persediaan memakai FIFO per layer** (D22). Tanpa moving average | ✔ (diperjelas v0.3.2) |
| D7 | Pajak | Tanpa PPN di nota dan laporan. Satu-satunya PPN: kotak "Modal + PPN" di form barang menaikkan modal sebesar tarif PPN toko (Pengaturan Toko, bawaan 11%), mis. 10.000 jadi 11.100, dan harga jual naik sebesar itu juga lalu dibulatkan ke atas ke kelipatan pembulatan toko; melepas centang mengurangi keduanya; tanda disimpan di barang | ✔ |
| D8 | Stok minus | Dilarang (online only, D34); bisa diizinkan per toko lewat pengaturan. ~~Offline: peringatan + `sync_issues`~~ dibatalkan | ✔ + usul |
| D9 | Shift | 2 shift/hari, modal kas awal = **sisa laci** shift sebelumnya di register itu (bisa diubah dengan alasan; sebelumnya modal tetap per register, diubah 3 Nov 2026), selisih kas **perlu approval Admin**, tunai di atas sisa laci disetor. **Shift yang hitungannya tidak cocok **tidak ditutup**: statusnya `pending_review`, kasir **tetap di halaman kasir** yang terkunci (tanpa transaksi, pengeluaran, retur, tutup ulang, atau keluar; halaman memeriksa sendiri tiap 15 detik), hitungan terkunci, dan shift baru `closed` setelah Admin lain menyetujui atau menolak selisihnya; register itu tidak bisa dibuka shift baru selama menunggu. Kasir menutup shift secara buta:** layar tutup shift tidak menampilkan nominal apa pun (total penjualan, tunai/transfer/QRIS/EDC, retur, modal, tunai seharusnya, selisih) (agar uang di laci tidak disesuaikan dengan angka sistem); angka dan selisih hanya terlihat Admin di Rekap Shift, dan tidak untuk shift yang masih berjalan (Rekap Shift hanya memuat jumlah nota dan COD sampai kasir menghitung laci). **Review selisih berjenjang (10 Nov 2026):** selisih shift **kasir** diputuskan **Admin Toko** (siapa pun, kecuali yang menutup shift itu), selisih shift **Admin Toko** hanya diputuskan **Super Admin**, dan **Super Admin boleh memutuskan shiftnya sendiri**; peran kasir dibaca saat keputusan, jadi kasir yang kemudian naik menjadi Admin Toko ikut ditinjau Super Admin. Admin yang menutup shift terlupa milik kasir (tombol *Tutup Shift* di detail Rekap Shift, hitungan tetap buta) tidak memutuskan selisihnya (`cash_shifts.closed_by`). **Batas buta:** buta dijaga di layar tutup shift, di Rekap Shift untuk shift berjalan, dan di laporan cetak kasir; kasir yang sengaja menjumlah sendiri dari daftar nota dan pengeluaran shiftnya (yang memang harus bisa dilihat untuk cetak ulang dan koreksi) tetap bisa menebak angkanya, dan itu diterima sebagai dorongan UX, bukan penjagaan di server | ✔ Anda |
| D10 | Toko | Hanya Super Admin membuat toko; hanya dinonaktifkan; tooling migrasi skema ke semua DB | ✔ |
| D11 | Cetak nota | Browser print dulu. **Nota wajib dicetak:** dialog setelah bayar tidak bisa ditutup (tanpa Esc atau klik di luar); satu-satunya jalan keluar adalah tombol **Cetak Nota** (mencetak lalu menutup). Bila nota sudah tercetak (mis. cetak otomatis), tombol yang sama menjadi "Transaksi Baru" (ikon bukan printer). **Tombol X (pojok kanan) dan Esc baru aktif setelah nota tercetak atau setelah cetak gagal** (16 Des 2026), supaya printer atau jaringan yang bermasalah tidak mengunci kasir; tombol **Cetak Ulang** (mencetak salinan) muncul di dialog sejak ada percobaan cetak. Dialog "Shift ditutup" (laporan setoran, sekali tampil) mengikuti aturan yang sama. Cetak berjalan dari iframe tersembunyi di tab yang sama (tanpa tab/pop-up baru), karena berpindah tab lalu kembali membuat input tab kasir tidak bisa diketik di Edge/Chrome Windows. Tombol Surat Jalan di dialog itu mencetak nota dulu bila belum | ✔ |
| D12 | Laporan overall | Fase 2 | ✔ |
| D13 | Hosting | **Hostinger hPanel (Cloud/Business), bukan VPS** (keputusan 26 Okt 2026). **Go-live awal 1 toko (Mitra Utama)**; arsitektur tetap multi-toko. Konsekuensi: DB toko dibuat **manual lewat hPanel**; kredensial per toko disimpan di `stores`; antrean via cron; satu aplikasi Laravel + Inertia (Quasar dibundel Vite) di satu domain (4.2, D34) | ✔ Anda |
| D14 | Audit | `owen-it/laravel-auditing` di semua DB | ✔ |
| D15 | Penamaan DB | Inggris, snake_case, jamak | ✔ |
| D23 | Nama DB toko | `store_{nama_toko}` dalam snake_case, mis. `store_mitra_utama`. Prefiks nomor nota terpisah (`receipt_prefix`, mis. `MU`) | ✔ Anda; prefiks = usul |
| D16 | Pembulatan harga | **Tidak ada secara bawaan**; toko boleh mengisi kelipatan pembulatan ke atas di Pengaturan Toko (`selling_price_step`, bawaan 0) untuk harga hasil margin/persen (keputusan 10), dan untuk subtotal baris nota/pesanan yang jumlahnya desimal (jumlah bulat tidak dibulatkan; nota, laporan, dan retur memakai angka bulatnya). **Total nota** ikut dibulatkan ke atas dengan kelipatan yang sama (satu pengaturan), lihat butir 9 di bawah | ✔ Anda |
| D17 | Void | **Sebelum dibayar:** batal langsung + dicatat (`sale_cancellations`). **Sesudah dibayar:** ajukan, Admin menyetujui, hanya di shift berjalan; sesudahnya lewat Retur. **Pengecualian nota COD yang belum diantar:** Kasir atau Admin langsung mem-void dengan alasan, kapan pun nota dibuat, tanpa persetujuan (7.5); DP tunai ikut mengurangi tunai seharusnya shift pembatal, dan nota menyimpan siapa, kapan, dan alasannya | ✔ Anda + usul |
| D18 | Retur | Tanpa batas hari; approval Admin wajib; selisih boleh dikembalikan tunai; **barang retur masuk Gudang Retur (bukan stok jual), diperiksa lewat opname gudang retur, lalu otomatis dibagi ke stok jual gudang asal / dead stock / barang DG** (7.7); kasir dan admin tidak memilih nasib barang saat retur | ✔ Anda |
| D19 | Pelanggan, kredit & hutang | **Dihapus dari Fase 1** (wireframe 16 & 23): tidak ada `customers`, penjualan hutang, pembayaran hutang. Tukar barang pada retur tetap ada (nilai retur dipotong otomatis di layar Retur, bukan metode bayar yang dipilih kasir) | ✔ Anda |
| D24 | Pembelian dari supplier | **Modul terpisah** dari penerimaan kontainer: `purchases` + `purchase_items`; penerimaan merujuk pembelian dan **menerimanya sekali** (tanpa diterima sebagian); status `draft → ordered → shipped → completed`; **dibayar penuh di muka saat konfirmasi (Konfirmasi & Bayar, izin `purchases.pay`), dicatat di nota saja**; barang kurang atau rusak selalu direfund (tidak ada kirim ulang untuk sekarang; ongkir ikut direfund bila kurang di ekspedisi atau rusak); harga/modal FIFO diambil dari pembelian | ✔ Anda |
| D25 | ~~Offline~~ | ~~Tetap wajib, dikerjakan di Fase 1b~~ — **digantikan D34** | ✔ Anda |
| D34 | **Online only, 1 hosting** | Offline/PWA/sinkron/backup lokal dibatalkan (R3 dihapus). Arsitektur: **Laravel + Inertia (Vue) + Quasar** dalam satu aplikasi, satu domain, auth sesi. Alasan: deployment mudah, 1 hosting. Risiko diterima: internet mati = kasir berhenti (cadangan: catat manual + nota susulan, atau tethering) | ✔ Anda (26 Okt 2026) |
| D26 | Prioritas rilis | **R1 Inti = operasional harian toko** (peta menu 0.3): tambah toko, barang & harga, stok opname, kasir, buka/tutup kas, pembayaran, nota, retur, surat jalan, tutup hari, pengeluaran. **R2:** pembelian, penerimaan kontainer, FIFO, transfer/multi-gudang, cek stok lintas toko, salin barang, migrasi transaksi, layar audit. ~~**R3:** offline~~ **dibatalkan (D34)** | ✔ Anda |
| D27 | Master barang per toko | Input barang **cukup per toko**; katalog pusat, publish, dan replikasi **dihapus** (bukan ditunda). Lintas toko (transfer antar-toko) **tidak dicocokkan otomatis**: sku dan nama tiap toko berbeda dan itu diterima (D37); peminta memilih dari daftar barang toko yang dimintai dan mencocokkannya dengan barangnya sendiri saat menerima | ✔ Anda |
| D28 | Stok opname di R1 | Opname **masuk R1** sebagai alat pengaturan stok (hitung fisik, selisih, alasan, posting Admin); di R1 nilai selisih memakai harga beli terakhir (estimasi) | ✔ Anda |
| D29 | Penerimaan di R1 | **Tidak ada** (dipindah ke R2 bersama pembelian). Stok bertambah murni lewat **stok opname**, plus retur/void/import saldo awal. Harga beli diisi manual di Form Harga | ✔ Anda |
| D30 | Surat jalan | Dokumen pengantaran yang merujuk **nota** (penerima, alamat, item & qty kirim, status; sopir dipilih dari daftar sopir toko saat *Tandai Dikirim*, kendaraan tidak dipakai). Satu surat jalan punya satu nota pemilik, tetapi boleh membawa barang nota lain yang dibuat bersama pesanan yang diambil. **Tidak mengubah stok** (stok sudah berkurang saat nota); barang pulang diselesaikan lewat Retur | ✔ Anda; mekanisme = usul |
| D31 | Tutup hari | Penutupan akhir hari oleh Admin: semua shift tutup + selisih diputuskan → snapshot laporan harian dan **penguncian** transaksi tanggal itu; buka kembali hanya Super Admin | ✔ Anda; mekanisme = usul |
| D32 | Pengeluaran | Catatan pengeluaran operasional per kategori; bersumber **laci kasir** (mengurangi tunai seharusnya, butuh shift terbuka) atau **lainnya** (tidak memengaruhi kas shift). Menggantikan konsep "kas masuk/keluar" | ✔ Anda; mekanisme = usul |
| D35 | **Kemasan utuh (sealed pack)** | Barang yang kemasannya tidak bisa disambung lagi setelah dipotong (rol kawat, kabel, selang, kain) menandai satu satuannya `is_sealed_pack`. Stok tetap **satu angka dalam satuan dasar**, ditambah hitungan **rol utuh** (`stocks.intact_packs`); sisa eceran = stok − rol utuh × konversi (diturunkan, tidak disimpan). Jual satuan kemasan hanya sampai rol utuh yang tersisa, jual satuan lebih kecil mengambil eceran dulu dan baru **membuka rol** (utuh berkurang) bila eceran habis. Tidak berlaku untuk barang lain (dus sabun isi 12 tetap satu angka). Lacak sisa per rol (lot) tidak dibuat di R1 | ✔ Anda (5 Nov 2026); mekanisme = usul |
| D36 | **Pesanan pelanggan (PO) untuk barang yang belum ada** | Pelanggan memesan barang yang stoknya kurang atau kosong, toko menyanggupi dengan membeli dulu (toko lain/supplier). Keranjang **dipecah dua nota**: yang ada di stok jadi **nota penjualan** biasa (dibayar sekarang), kekurangannya jadi **nota pesanan** (`customer_orders`, nomor `PS/…`). Pesanan **bukan penjualan**: tidak memotong stok dan bukan omzet. **DP opsional** (uang nyata masuk laci/rekening, bukan pendapatan); **harga dikunci** saat pesan; hanya **barang katalog**. Barang datang lewat stok opname, lalu pesanan ditandai **siap diambil** dan jumlahnya disisihkan dari stok yang bisa dijual. Saat diambil dibuat nota penjualan biasa dengan DP sebagai metode bayar `order_deposit` (bukan uang masuk lagi); batal mengembalikan DP. Sisa tagihan dibayar saat ambil, jadi **bukan piutang** (D19 tetap berlaku). Dokumen pembelian ke supplier tetap R2 | ✔ Anda (5 Nov 2026); mekanisme = usul |
| D37 | **Transfer antar toko** | Dikerjakan lebih dulu dari transfer antar-gudang (yang ditunda ke backlog: toko hanya punya gudang jual, dead stock, dan retur, tanpa layar membuat gudang). Dokumen di **DB pusat**, **berbasis permintaan** (diubah 4 Des 2026; cara memilih barang diubah lagi 8 Des 2026, lihat di bawah): toko yang butuh barang membuat permintaan (**Diminta**), toko pemilik barang mengonfirmasi dan memeriksa (**Disiapkan**), lalu mengirim (**Dikirim**, stok pemberi berkurang), dan peminta mengecek barang yang datang (**Diterima**, stok bertambah). Dibuat bertahap karena dua DB toko tidak bisa satu transaksi: tiap sisi hanya menulis ke DB tokonya sendiri. Peminta **wajib mengonfirmasi** jumlah yang diterima, selisih dicatat. **Tidak ada tabel pemetaan barang dan tidak ada layar cek stok per toko (D21):** sku dan nama barang berbeda antar toko dan itu **sengaja diterima**; pemakai toko **saling menghubungi di luar sistem** (telepon atau chat) untuk menanyakan barang yang ada atau penggantinya. **Diubah 8 Des 2026:** peminta **memilih barang dari daftar barang toko yang dimintai** (nama, sku, merek, satuan, dan **stok mentah** gudang jual pemberi sebagai petunjuk, tanpa modal), jadi barang yang ditulis di permintaan sudah barang pemberi; pemberi hanya mengisi satuan dan jumlah (jumlah boleh dikurangi, 0 bila tidak ada, barang pengganti boleh ditambah). **Peminta yang mencocokkan** tiap baris dengan barang tokonya sendiri (atau membuat barang baru) saat menerima, dengan saran awal: nama yang persis sama, lalu barcode yang sama, lalu kosong (sku tidak pernah dibandingkan); semuanya bisa diganti. Dokumen menampilkan **harga jual** pemberi sebagai pembanding, bukan modal. Satu menu *Transfer Antar Toko* dengan tab Permintaan Saya dan Permintaan Masuk, **terpisah** dari Penerimaan Gudang pembelian. Boleh meminta ke toko aktif mana saja. Minta, siapkan, tolak, dan terima oleh Admin Toko dan Petugas Gudang; kirim oleh Admin Toko. Ada surat permintaan dan surat jalan cetak. Rincian di 7.4c | ✔ Anda (3 dan 4 Des 2026); mekanisme = usul |
| D33 | Form Harga & histori harga | **R2.** R1: harga diisi di **form barang sederhana** (harga beli per satuan dasar + harga jual **nominal** per satuan, boleh dijual, default). Tanpa mode margin tersimpan, pratinjau per barang, dan `price_histories` (margin di form dihitung dua arah dengan harga jual dan tidak disimpan, ditambah Ubah Harga Massal, sejak 5 Nov 2026); perubahan harga tetap tercatat teknis oleh `laravel-auditing` (`audits`) dan menjadi sumber isi awal histori di R2 | ✔ Anda; mekanisme = usul |
| D20 | Merek / Owner | `brands` tetap. **Owner = nama toko**: tidak ada tabel/atribut owner; migrasi memisahkan data per toko | ✔ Anda |
| D21 | Cek stok lintas toko | **Ditunda ke backlog (D37, 4 Des 2026).** Rancangan awal: Master (Super Admin) bisa mencari barang dan melihat stok **per toko × gudang** lewat query langsung ke DB tiap toko. Pemakai toko lebih memilih saling menghubungi lewat telepon atau chat, dan transfer antar-toko tidak membutuhkannya | ✔ Anda; mekanisme = usul |
| D22 | Costing | **FIFO per layer pembelian**, per produk × gudang: barang masuk lebih dulu keluar lebih dulu, HPP memakai modal layer tertua yang masih tersisa. Berlaku untuk penjualan, void/retur, transfer, opname. LIFO tidak dipakai (tidak diizinkan PSAK 14 / aturan pajak, setahu saya — konfirmasi akuntan) | ✔ **FIFO dikonfirmasi Anda**; basis harga jual persen = harga beli terakhir (dikonfirmasi) |

### 1.3 Asumsi tersisa
| ID | Asumsi | Dampak jika salah |
|----|--------|-------------------|
| A1 | Fase 1: **1 register & 1 kasir aktif per toko** (tabel `registers` sudah mendukung banyak) | Banyak register di satu gudang = risiko stok lokal berbeda saat offline |
| A2 | Void sesudah bayar hanya di shift berjalan; sesudahnya Retur (kecuali nota COD yang belum diantar, 7.5) | Kebijakan lain = aturan berubah |
| A3 | **Hostinger hPanel**: DB tidak bisa dibuat dari kode → dibuat manual di hPanel (1 user per DB, nama berprefiks akun); cron tersedia (unlimited di Premium ke atas), worker antrean berjalan lewat cron `queue:work --stop-when-empty`. **Perlu dites sebelum produksi:** Composer/SSH di plan yang dibeli, jumlah DB plan (Premium 10, Business 150, Cloud 300), interval cron minimum | Bila ternyata `CREATE DATABASE` boleh, provisioning bisa otomatis penuh; bila Composer tidak ada, deploy memakai `vendor/` hasil build lokal |
| A4 | Retur selalu merujuk nota asli | Retur tanpa nota = alur tambahan |
| A5 | Kasir memakai PC dengan Chrome/Edge modern | Browser lain = uji tambahan; fitur backup file butuh Chrome/Edge |
| A6 | Retur dan void-sesudah-bayar menunggu online (offline tidak tersedia) | Perlu antrean permintaan offline (+4–6 hari) |
| A7 | ~~Input persen = margin saja~~ → **Form barang: input = markup** (dari modal), margin hanya tampil (diubah 30 Nov 2026) | — |
| A8 | ~~Pelanggan per toko~~ — tidak berlaku (modul pelanggan ditunda ke Fase 2) | — |

---

## 2. Review Kebutuhan — Sisa Celah

| Area | Yang masih terbuka | Usul sementara |
|---|---|---|
| Piutang lama | Rp 389,6 jt tanpa nama pelanggan; modul piutang ditunda | Diekspor ke Excel untuk penagihan manual; nominal disimpan sebagai info di nota (`legacy_unpaid_amount`) |
| Data Cahaya Baru | 2.078 barang & ±35.223 nota murni Cahaya Baru; 19.661 nota campuran | Diabaikan; nota campuran hanya bagian barang Mitra Utama (total dihitung ulang, ditandai estimasi) |
| Total nota tanpa pembulatan | Harga persen bisa menghasilkan sen (mis. 52.837,5) | Disimpan 2 desimal. Pembulatan di **total nota** kini tersedia lewat `selling_price_step` (butir 9) |
| Selisih kas | Siapa menyetujui saat Admin tidak hadir | Admin/Super Admin menyetujui kemudian; **shift ber-selisih tetap berstatus "Menunggu review" (belum tertutup) dan register-nya tidak bisa dibuka lagi sampai diputuskan**; kasir lain di register lain tidak terhalang |
| Dead stock | Jual diskon / musnah / retur supplier | Fase 2; Fase 1 cukup disimpan + transfer gudang + opname |

---

## 3. Pelajaran dari DB Existing (`mitra_utama_existing`)

| Temuan | Bukti | Cara menghindari |
|---|---|---|
| Histori harga bercampur dengan konversi | `konversi` menyimpan satuan+faktor+harga+margin+`deleted_at`; **5.154 dari 13.289 baris** adalah histori terselubung | `product_units` (harga aktif) terpisah dari `price_histories` (append-only) |
| Harga saat transaksi tidak tersimpan | `detail_transaksi` hanya barang, jumlah, satuan | `sale_items` menyimpan snapshot harga, modal, satuan, konversi |
| Baris detail ganda | Setiap baris unik muncul ≥ 2× | Constraint + idempotency `client_uuid` pada `sales` |
| Stok tak terpercaya | `jumlah_rak` −459 jt; 1.897 barang minus; `jumlah_raks` 4 baris | Satu ledger (`stock_movements`) + cache `stocks`; saldo awal lewat opname |
| Konversi satuan tidak diisi | 96 % baris aktif `konversi = 1`; 137 barang multi-satuan | `conversion_factor` wajib & divalidasi; migrasi diisi lewat Excel |
| Hutang tanpa pelanggan & tanpa pembayaran | 281 nota, Rp 389,6 jt, 280 atas nama "UMUM" | Ditunda: Fase 2 membangun `customers` + pembayaran + alokasi per nota; sementara info saja |
| Kuantitas teks, faktor `float` | `jumlah varchar`, `konversi float` | `decimal(15,3)` untuk kuantitas **dan** faktor konversi (presisi sama, tanpa sisa pembulatan) |
| PK bisnis teks tidak konsisten | `MU 2409` vs `MU0922`; `KSR/000001/MU` | PK numerik, nomor dokumen kolom terpisah, `legacy_*` untuk jejak migrasi |
| Dua "toko" tercampur dalam satu DB dan satu kasir | `barangs.owners_id` (Mitra Utama / Cahaya Baru), `kasirs.pendapatan_mu/cb`, 19.661 nota campuran | Satu DB per toko sejak awal; hanya Mitra Utama yang dimigrasi |

---

## 4. Arsitektur

### 4.1 Gambaran umum

```
┌──────── Browser (PC kasir & admin) ─────────┐
│ Halaman Vue + Quasar, dirender lewat Inertia │   online saja (D34)
└──────────────────────┬──────────────────────┘
                       │ HTTPS · sesi login · /t/{store_code}/...
┌──────────────────────▼───────────────────────────────────────────────────────────────────┐
│ Laravel 13 + Inertia   Middleware InitializeTenant (cek akses → set koneksi DB toko)      │
│ Services: Catalog · Price · Purchase · Stock · Costing · Sale · Return · Shift            │
│ Laravel Auditing (Auditable pada model penting)  ·  Queue (provisioning) │
└──────────┬──────────────────────────────────────────┬────────────────────────────────────┘
   koneksi 'central'                            koneksi 'tenant' (dinamis)
 ┌─────────▼──────────────────┐            ┌──────────▼──────────┐  ┌───────────────────┐
 │ DB pusat                   │  koneksi → │ store_mitra_utama   │  │ store_pasar_baru  │ ... 1 DB / toko
 │ users, stores, audits      │            │ (master barang,     │  │                   │
 │ (tanpa katalog bersama)    │            │  stok & nota)       │  │                   │
 └────────────────────────────┘            └─────────────────────┘  └───────────────────┘
```

### 4.2 Keputusan teknis

| Topik | Rekomendasi | Catatan |
|---|---|---|
| Multi-DB | `stancl/tenancy` (multi-database) | `tenants:migrate`, queue-aware. **Di Hostinger hPanel:** pembuatan DB otomatis dimatikan (DB dibuat manual), kredensial per toko dipakai (`tenancy_db_username/password`) |
| Frontend | **Inertia (Vue 3) + Quasar sebagai pustaka UI**, dibundel Vite di dalam aplikasi Laravel | D34: online only, 1 hosting, 1 deployment. Tanpa PWA/Workbox/Dexie |
| API | Tanpa API/SPA terpisah; rute web + Inertia, sesi login (bukan token). Endpoint kasir tetap idempoten (`client_uuid`) | Mencegah nota ganda saat submit ulang |
| Identitas | Dokumen kasir punya `client_uuid`; barang dicocokkan lintas toko lewat `sku` | Offline + lintas toko |
| Audit | `owen-it/laravel-auditing`, tabel `audits` di pusat & tiap toko | 4.7 |
| Stok | Ledger `stock_movements` + cache `stocks` (produk × gudang), diubah **hanya** via `StockService` dalam transaksi DB + row lock | Satu jalur |
| Costing | `CostingService` (FIFO): layer `stock_layers` + alokasi `stock_layer_allocations`, dipanggil **hanya dari `StockService`** dalam transaksi yang sama | HPP dihitung **di server** saat nota diposting/disinkronkan (bukan di perangkat kasir); urutan konsumsi layer terisolasi di satu kelas |
| Nomor dokumen | `document_sequences` per jenis/register/periode; nomor nota memuat kode register | Unik tanpa server saat offline |
| Uang / kuantitas | `decimal(15,2)` / `decimal(15,3)`; **tanpa pembulatan harga** | Tanpa float |
| User lintas DB | `*_user_id` di DB toko **tanpa FK** + snapshot `*_user_name` | Kendala multi-DB |
| Hosting | **Hostinger hPanel** (Cloud/Business; awal 1 toko) | **Satu aplikasi, satu domain** (D34): aset Vite dibuild lokal/CI (`npm run build`) lalu `public/build` diunggah bersama kode Laravel (folder `public` sebagai root); antrean & scheduler lewat **cron**; DB toko dibuat manual di hPanel dengan kredensial per toko; PHP 8.2+ |
| Backup server | Harian per DB + pusat, uji restore | Keunggulan 1 DB/toko |

### 4.3 Master barang per toko (tanpa katalog pusat)

**Keputusan (D27):** semua master barang berada di **DB tiap toko**: `categories`, `brands`, `units`, `suppliers`, `products`, `product_units`, `price_histories`. DB pusat hanya menyimpan `users`, `stores`, `store_users` (dan `audits`). Tidak ada publish, replikasi, versi katalog, maupun status sinkron per toko.

Akibat dan aturan:
1. **Input barang dilakukan di toko** oleh Admin Toko (atau import Excel). Barang baru dari form Penerimaan juga dibuat langsung di toko itu ("tambah barang cepat").
2. **Satuan boleh dibeli / boleh dijual** (`product_units.is_purchasable/is_sellable`) diatur **Admin Toko** per satuan di Form Harga; setiap perubahan diaudit. Contoh: toko A membeli dalam PCS, toko B hanya DUS. Syarat: minimal 1 satuan jual dan 1 satuan beli; satuan default jual harus boleh dijual; satuan yang dipakai di dokumen draft tidak boleh dimatikan.
3. Opname boleh memakai semua satuan (kemudahan hitung); satuan terkunci setelah ada stok/transaksi di toko itu. Konversi boleh diubah karena tiap baris penjualan dan pesanan menyimpan konversi saat kejadian (`conversion_snapshot`); ditolak selama barang ada di opname yang berjalan atau di pesanan pelanggan yang belum selesai (pengambilan pesanan menghitung ulang konversi), dan untuk satuan kemasan utuh selama masih ada stok.
4. **Lintas toko** (transfer antar-toko 7.4c) **tidak dicocokkan otomatis**: sku dan nama barang yang sama berbeda antar toko, dan itu diterima (D37, 4 Des 2026). Peminta memilih barang dari daftar barang toko yang dimintai (8 Des 2026; sebelumnya peminta menulis barangnya sendiri dan pemberi memasangkannya), lalu mencocokkannya sendiri dengan barang tokonya saat menerima, dengan saran nama persis atau barcode yang sama. Tidak ada tabel pemetaan atau alias, jadi D27 tetap berlaku; tabel alias bisa diangkat bila salah cocok sering terjadi.
5. **Salin barang dari toko lain** (saat toko kedua ada): ekspor Excel dari toko A → import ke toko B (fitur import yang sama, R2 ±2–3 hari kerja). Setelah disalin, kedua toko bebas berbeda (nama, satuan, harga).
6. Master pendukung (kategori, merek, satuan, supplier) juga per toko; duplikasi nama antar toko diterima. Pembelian (`purchases`) memakai supplier toko itu.
7. Keuntungan: tiap DB toko mandiri (backup/restore, kasir offline, laporan lokal) tanpa job replikasi; biaya R2 turun ±12–16 hari kerja. Kekurangan: tidak ada satu tempat untuk menyeragamkan nama/satuan antar-toko, dan perubahan massal harus diulang per toko.

### 4.4 Desain offline — **DIBATALKAN (D34, 26 Okt 2026); bagian ini hanya riwayat**

> Sistem diputuskan **online only** (1 hosting, deployment sederhana). Seluruh uraian di bawah (PWA, IndexedDB, sinkron, backup file, `sync_issues`, `registers.last_synced_at`, `is_offline`) **tidak akan dibangun**. Yang tetap dipakai: `client_uuid` untuk idempotensi submit dan nomor nota per register.

**Keputusan (D25):** offline tetap wajib, tetapi **dikerjakan sesudah go-live online**. Offline adalah modul terbesar (±35–48 hari kerja ≈ 15 % total) dan paling berisiko; mengunci dulu fondasi, katalog, stok, pembelian, kasir online, dan retur membuat toko bisa dipakai lebih cepat, dan prototipe offline nanti diuji di toko yang sudah berjalan.

**Dikerjakan sejak awal supaya offline tidak mahal diretrofit (±3–5 hari kerja, masuk Fase 1a):**
1. Semua dokumen kasir (`sales`, `cash_shifts`, `expenses`, `sale_cancellations`, `delivery_notes`) punya `client_uuid` dan endpoint **idempoten** (kirim dua kali = satu nota).
2. Nomor nota per register (`INV/{prefiks}/{register}/{YYMM}/{seq}`) sejak awal, bukan urutan global server.
3. Nota menyimpan **snapshot** (nama, satuan, konversi, harga) dan `sold_at` dari klien; **HPP FIFO dihitung server** saat posting.
4. API katalog mendukung **delta** (`updated_since` + tombstone) per toko.
5. Aturan stok minus saat posting nota memakai jalur "tetap terima + `sync_issues`" yang sama dengan nanti.
6. Frontend memakai Quasar (mode PWA siap), logika kasir terpisah dari akses jaringan (repository/store pattern) agar bisa disambungkan ke cache lokal.

**Sementara belum ada offline (Fase 1a):** bila internet mati, kasir tidak bisa memproses nota. Cadangan operasional: catat nota di buku/struk manual lalu **input nota susulan** setelah online (Admin mengisi tanggal/jam asli; fitur kecil ±2 hari kerja, opsional) atau tethering ponsel sebagai jalur darurat.

> Semua kolom/fitur bertanda "offline", "sinkron", "backup lokal" di dokumen ini adalah **Fase 1b**.

| Offline **bisa** (1b) | **Hanya online** |
|---|---|
| Login ulang dengan sesi tersimpan di perangkat terdaftar | Pembelian, penerimaan, opname, transfer, katalog, harga |
| Cari/scan barang dari cache katalog (hanya satuan *boleh dijual*) | Retur & void sesudah bayar (butuh approval Admin) |
| Buka/tutup shift, pengeluaran laci | Laporan, approval selisih kas |
| Penjualan, batal sebelum bayar, cetak nota, tahan transaksi | — |

**Mekanisme (1b)**
- **Cache lokal (IndexedDB):** produk, satuan, harga, stok gudang register; sinkron delta (`updated_since` + tombstone) saat online dan setelah kirim antrean.
- **Outbox:** setiap penjualan/shift/kas/pembatalan disimpan lokal dengan `client_uuid`, `register_id`, `client_created_at`, snapshot harga.
- **Penomoran:** `INV/{receipt_prefix}/{register}/{YYMM}/{seq}` (prefiks pendek per toko, mis. `MU`); urutan per register lokal; server memvalidasi dan menolak duplikat; jika data lokal hilang, server memberi `last_sequence`.
- **Sinkronisasi:** batch berurutan ke `POST /sync`; duplikat `client_uuid` diabaikan; stok dikurangi dan **HPP FIFO dihitung di server** (urut `client_created_at`); stok jadi minus → tetap diterima, memakai layer defisit bermodal estimasi (4.9) + `sync_issues` (`negative_stock`).
- **Stok saat offline = peringatan, bukan blokir**, karena stok lokal bisa tertinggal (mis. barang baru tiba tetapi penerimaan belum bisa diinput saat offline).
- **Waktu:** jam perangkat tidak dipercaya; keanggotaan nota ke shift lewat `cash_shift_id`.
- **Backup lokal (jawaban atas "worst case butuh backup di localhost"):**
  1. `navigator.storage.persist()` agar IndexedDB tidak dibersihkan otomatis.
  2. **Backup file otomatis:** setiap kejadian outbox juga ditambahkan ke file JSON Lines di folder lokal yang dipilih kasir sekali (File System Access API, Chrome/Edge di PC; mis. `D:\pos-backup\`). Bertahan walau cache browser terhapus.
  3. Tombol **Ekspor antrean** manual dan **Impor file backup** di sisi Admin (server memproses dengan aturan idempotensi yang sama).
  4. Penghitung "belum tersinkron" selalu tampil; **logout/tutup shift diblokir** bila masih ada antrean dan koneksi tersedia.
  5. Catatan teknis: izin folder mungkin perlu dikonfirmasi ulang saat PWA dibuka kembali (perilaku Chrome); diuji di prototipe.
- **Mengapa bukan server localhost penuh (Laravel + MySQL lokal + sinkron dua arah)?** Dua sumber kebenaran ditambah resolusi konflik dua arah = biaya dan risiko jauh lebih besar (perkiraan +25–40 hari kerja) serta pemeliharaan di PC toko. Dengan **1 kasir per toko**, pendekatan PWA + backup file sudah menutup risiko yang realistis. Dipertimbangkan kembali hanya jika prototipe menunjukkan backup file tidak memadai.
- **Risiko lain:** dua tab kasir → satu tab aktif per register (lock); PC hilang/rusak → sesi bisa dicabut Admin, backup file + server tetap menjadi acuan.

### 4.5 Konvensi penamaan DB & glosarium

**Konvensi:** tabel & kolom **Inggris**, `snake_case`, tabel **jamak** (pivot juga: `store_users`); PK `id`; FK `{singular}_id`; dokumen kasir memakai `client_uuid`; `created_at/updated_at`, `deleted_at`; enum Inggris huruf kecil; uang `decimal(15,2)`, kuantitas `decimal(15,3)`; boolean berawalan `is_`/`has_`. Teks antarmuka Indonesia.

| Istilah Indonesia | Tabel/Kolom Inggris |
|---|---|
| barang / kategori / satuan / merek | `products` / `categories` / `units` / `brands` |
| konversi satuan | `product_units.conversion_factor` |
| satuan boleh dibeli / boleh dijual | `product_units.is_purchasable` / `product_units.is_sellable` |
| harga beli / jual / histori harga | `products.cost_price` / `product_units.selling_price` / `price_histories` |
| gudang / stok / histori stok | `warehouses` / `stocks` / `stock_movements` |
| penerimaan / kontainer / biaya kontainer | `goods_receipts` / `goods_receipts.container_number` / `goods_receipt_costs` |
| stok opname / pemindahan stok | `stock_opnames` / `stock_transfers` |
| penjualan / pembayaran / pembatalan | `sales` / `sale_payments` / `sale_cancellations` |
| retur | `sale_returns` + `sale_return_items` |
| pembelian dari supplier | `purchases` + `purchase_items` (penerimaan merujuk lewat `goods_receipt_items.purchase_item_id`) |
| shift kasir / terminal kasir / pengeluaran / tutup hari / surat jalan | `cash_shifts` / `registers` / `expenses` / `daily_closings` / `delivery_notes` |
| pengaturan / penomoran / audit | `settings` / `document_sequences` / `audits` |

### 4.6 Transfer stok (keputusan)
- **Antar-gudang dalam satu toko:** MVP (satu dokumen, satu transaksi DB, dua baris histori stok).
- **Antar-gudang dalam satu toko:** ditunda ke backlog (D37). Toko hanya punya gudang jual, dead stock, dan retur; perpindahan di antaranya sudah terjadi lewat opname (Pemeriksaan Retur), dan tidak ada layar untuk membuat gudang lain.
- **Antar-toko (D37):** dokumen di DB pusat, dimulai oleh toko yang butuh barang, status diminta → disiapkan → dikirim → diterima, rincian di 7.4c. Peminta memilih barang dari daftar barang toko yang dimintai (8 Des 2026). Opname dengan alasan `inter_store_transfer` tidak lagi dipakai (alasan itu sudah tidak bisa dipilih; barisnya tetap ada untuk riwayat). Pemakaiannya bermasalah karena barang yang keluar tampil sebagai selisih kurang di laporan selisih opname, tanpa jejak asal-tujuan dan tanpa konfirmasi terima.

### 4.7 Laravel Auditing

| Hal | Rancangan |
|---|---|
| Paket | `owen-it/laravel-auditing`; tabel `audits` di **DB pusat dan setiap DB toko** (masuk set migrasi tenant) |
| Model `Auditable` | pusat: `stores`, `users`, `store_users`. toko: `categories`, `brands`, `suppliers`, `products`, `product_units`, `warehouses`, `registers`, `purchases` (+items), `goods_receipts` (+items, costs), `stock_opnames`, `stock_transfers`, `sales` (event `updated`), `sale_cancellations`, `sale_returns`, `cash_shifts` (termasuk approval selisih), `settings` |
| **Tidak** diaudit | `stock_movements`, `price_histories` (append-only & fungsi bisnis), `stocks` (cache), `audits`, `document_sequences` |
| User | `user_id` dari sesi (user ada di DB pusat; di toko disimpan sebagai angka). Data hasil sinkronisasi offline: `user_id` kasir dikirim di payload dan di-set eksplisit |
| Batasan | Update massal (query builder) **tidak** diaudit → perubahan penting wajib lewat Eloquent; ada uji otomatis |
| Tampilan | Layar "Audit Trail" per toko & pusat |
| Retensi | Index `(auditable_type, auditable_id)` & `created_at`; arsip/purge > 2 tahun (disepakati kemudian) |

### 4.8 Cek stok lintas toko — **ditunda ke backlog (D37, 4 Des 2026)**

Karena 1 DB per toko, stok tidak ada di satu tempat. Dua cara menjawab "barang ini ada di mana saja":

| Opsi | Cara | Kelebihan | Kekurangan |
|---|---|---|---|
| **A. Query langsung ke tiap DB toko** (dipilih untuk Fase 1) | API pusat membuka koneksi tiap toko aktif (timeout pendek, 3–5 dtk) lalu menggabungkan hasil | Selalu terkini; tanpa tabel/job tambahan; cukup untuk beberapa toko | Melambat bila toko banyak; toko yang tak terjangkau tidak punya data |
| B. Snapshot stok didorong ke pusat (`store_stock_snapshots`) | Job tiap N menit atau saat stok berubah | Cepat; tetap ada walau DB toko sibuk/mati; dipakai laporan overall | Data bisa tertinggal; butuh job, tabel, dan penanganan konflik |

**Rekomendasi:** A sekarang. Pindah ke B bila toko > ±10, bila pencarian terasa lambat, atau saat laporan overall akuntansi (Fase 2) dibangun. Kuncinya `store_id` + `product_id` (kolom `products.uuid` tidak ada, dan tidak ada tabel pemetaan antar toko, D37), jadi peralihan tidak mengubah layar.

Aturan:
1. Pencarian dijalankan **per toko** (nama, sku, atau barcode toko itu sendiri) dan hasilnya ditampilkan **per toko**; tidak ada pencocokan antar toko karena sku dan nama berbeda dan itu diterima (D37).
2. Hasil dirinci **per toko × gudang** (termasuk gudang `dead_stock`, ditandai terpisah), dengan stok dasar + tampilan satuan besar, stok minimum, dan harga jual satuan default toko itu.
3. Toko yang gagal dihubungi menampilkan baris "tidak dapat dihubungi" **tanpa menggagalkan** seluruh hasil.
4. ~~**Kesegaran data** (peringatan register offline belum sinkron, `registers.last_synced_at`)~~ **gugur**: offline dibatalkan (D34), stok di server selalu terkini.
5. Hanya-baca, online, tanpa reservasi stok. Fase 1: **hanya Super Admin** (keputusan Anda); Admin Toko hanya melihat stok tokonya sendiri.

### 4.9 Costing: harga beli fluktuatif → FIFO per layer

**Istilah.** *FIFO* = barang yang **masuk lebih dulu keluar lebih dulu**; HPP penjualan memakai harga beli **tertua** yang masih tersisa. Yang Anda tulis, "harga beli terakhir keluar pertama", adalah *LIFO*. Setahu saya LIFO tidak diizinkan standar akuntansi Indonesia (PSAK 14) maupun aturan pajak penghasilan (hanya rata-rata atau FIFO) — mohon dikonfirmasi ke akuntan. Tujuan Anda (laba akurat saat harga beli naik-turun) dipenuhi FIFO; **Anda telah menyetujui FIFO**. Urutan konsumsi layer berada di satu kelas, sehingga bila kelak diubah, skema tabel tidak berubah.

**Dua "harga beli" yang berbeda tujuannya**
| Konsep | Dipakai untuk | Sumber |
|---|---|---|
| **Harga beli terakhir** (`products.cost_price`, per satuan dasar) | Basis harga jual berbasis persen, peringatan "harga jual < modal", tampilan untung % di daftar & katalog | Penerimaan terbaru (D6) |
| **Modal FIFO** (layer) | HPP tiap penjualan, laba kotor, nilai persediaan, nilai selisih opname | `stock_layers` |

**Contoh (Cat Tembok Putih 5kg, gudang utama):** layer 1 = 8 PAIL @ Rp 100.000 (Mei), layer 2 = 22 PAIL @ Rp 72.875 (Jul); harga jual PAIL Rp 116.600. Jual 10 PAIL → pendapatan 1.166.000; **HPP FIFO = 8 × 100.000 + 2 × 72.875 = 945.750**; laba **220.250**. Bila memakai harga beli terakhir saja (72.875) laba terlihat 437.250 — terlalu tinggi 217.000.

**Aturan**
1. Layer dibuat per **produk × gudang** dengan `unit_cost` per satuan dasar dan `entered_at` (kunci urutan FIFO). Sumber layer: penerimaan (satu layer per item), saldo awal, transfer masuk, retur ke dead stock, selisih opname lebih.
2. **Keluar** (penjualan, transfer keluar, opname kurang): konsumsi layer `entered_at` tertua dengan `remaining_quantity > 0` (row lock), tulis `stock_layer_allocations (direction = consume)`. **HPP item = Σ alokasi** (`sale_items.cost_total`).
3. **Pembalikan:** void & retur *resellable* memulihkan sisa pada **layer yang dipakai nota asli**, dari alokasi terakhir mundur (`direction = restore`); laba dibalik sebesar modal layer yang dipulihkan. Retur *dead stock* membuat **layer baru** di gudang Dead Stock dengan modal dan `entered_at` asal.
4. **Transfer antar-gudang:** konsumsi layer di gudang asal, buat layer di gudang tujuan dengan **modal dan `entered_at` yang sama** (umur persediaan tidak "diremajakan").
5. **Opname:** selisih kurang mengonsumsi layer tertua (nilai kerugian = modal layer); selisih lebih dan stok awal membuat layer bermodal **harga beli pembelian terbaru** barang itu (status Dipesan/Dikirim/Selesai; draf dan batal tidak dihitung), atau `cost_price` barang bila belum pernah dibeli. Layer ini selalu `is_cost_estimated`, sebab barangnya tidak datang dari pembelian itu. Barang yang datang dari pembelian **tidak** lagi dimasukkan lewat opname, melainkan lewat penerimaan gudang; selisih lebih di opname hanya koreksi hitungan.
6. **Stok minus (nota offline):** bila layer habis, sisanya dicatat pada **layer defisit** (`remaining_quantity` negatif) bermodal estimasi = harga beli terakhir, `is_cost_estimated = true`, plus `sync_issues`. Penerimaan berikutnya lebih dulu menutup layer defisit; HPP nota lama tidak dikoreksi otomatis (batasan yang diterima Fase 1; dapat di-*recost* manual kelak).
7. **Batal penerimaan:** hanya boleh bila layer dari penerimaan itu **belum terpakai sama sekali** (`remaining = original`); jika sudah terpakai → ditolak (gunakan opname/koreksi).
8. **Invarian:** per produk × gudang, `stocks.quantity = Σ stock_layers.remaining_quantity` (layer defisit negatif ikut dijumlah) = Σ `stock_movements.quantity`. Perintah `stock:rebuild` memeriksa dan memperbaiki ketiganya; dijalankan juga terjadwal. *(Rencana: yang sudah dibangun baru `stock:check-layers`, pemeriksa stok terhadap layer yang tidak memperbaiki; `stock:rebuild` belum ada.)*
9. **Offline:** kasir tidak perlu mengetahui modal; HPP dihitung di server saat nota diposting/disinkronkan, diurutkan `client_created_at`. Batasan: nota offline yang tersinkron setelah ada penerimaan baru dapat mengonsumsi layer yang lebih muda dari semestinya (selisih kecil, diterima).
10. **Migrasi:** saldo awal = satu layer per produk bermodal dari kolom *modal* di template opname (default usulan: harga beli aktif terakhir di DB lama). Transaksi lama **tidak** punya alokasi layer; HPP-nya turunan (`is_cost_estimated = true`).
11. **Pelaporan:** laba kotor = pendapatan − Σ HPP FIFO; **Nilai Persediaan** = Σ(`remaining_quantity` × `unit_cost`) per gudang (dead stock dipisah); layar detail barang menampilkan daftar layer.
12. **Kinerja:** konsumsi hanya membaca beberapa layer teratas per item (indeks `product_id, warehouse_id, remaining_quantity, entered_at`); dalam transaksi yang sama dengan penyimpanan nota.

**Status penerapan (tahap 1, branch `feature/fifo-costing`)**
- **Tabel:** `stock_layers` menyimpan **tiga angka terpisah per satuan dasar**: `purchase_cost` (harga beli), `freight_cost` (ongkir), dan `unit_cost` (jumlah keduanya, dipakai untuk HPP), plus `original_quantity`, `remaining_quantity`, `entered_at`, `is_cost_estimated`, dan `source_movement_id`. `stock_layer_allocations` mencatat tiap ambil (`consume`) dan kembali (`restore`); sebuah `restore` menunjuk ke ambil yang dibatalkannya (`restores_allocation_id`). `stock_movements` mendapat `cost_total` dan `is_cost_estimated`; `sale_items` mendapat `stock_movement_id`.
- **Satu pintu:** semua perubahan stok sudah lewat `StockService::record()`, jadi layer dijaga di situ untuk kelima jenis pergerakan: yang keluar mengambil dari layer tertua, yang masuk membuat layer (modal = `cost_price` produk bila pemanggil tidak memberi tahu, ditandai perkiraan).
- **Layer awal:** stok yang sudah ada menjadi satu layer per produk × gudang, bermodal `products.cost_price` satuan dasar (perkiraan), tanpa ongkir. Akibatnya HPP satuan non-dasar kini = modal satuan dasar × konversi, bukan lagi `product_units.cost_price` yang diisi sendiri.
- **Void dan retur** mengembalikan barang ke layer asal nota, dari ambilan terakhir mundur, tidak pernah lebih dari yang diambil. Bila masuk ke **gudang lain** (retur ke gudang retur) atau melebihi yang diambil, dibuat layer baru bermodal rata-rata tertimbang nota asal, dengan harga beli dan ongkir tetap terpisah.
- **Stok tanpa layer** (baris stok yang ditulis langsung, atau hitungan yang melampaui jumlah layer) tidak pernah ditolak: sisanya dibiayai seperti rumus lama (modal per satuan baris nota) dan ditandai perkiraan. Karena penjualan memblokir stok yang kurang, **layer defisit tidak diperlukan** dan butir 6 serta 9 di atas (nota offline) tidak berlaku.
- **`cost_price` produk tetap boleh diubah manual** di Form Harga dan tidak menyentuh layer yang sudah ada.
- **Penerimaan gudang (27 Nov 2026):** persetujuan penerimaan container membuat layer bermodal harga beli + ongkir baris packing list (7.2 butir 2 dan 13), dan pembatalan penerimaan yang sudah disetujui mengambil barangnya dari layer penerimaan itu sendiri (`StockLayerHint::reversing`, pergerakan `goods_receipt_cancel`), hanya bila layer itu masih utuh.
- **Belum:** perpindahan antar-gudang lewat opname pemeriksaan retur (layer tujuan memakai `cost_price` produk, bukan modal layer asal), nilai opname dari layer, laba kotor dari layer, dan daftar layer di detail barang. Laporan nilai persediaan (dengan Excel) dan perintah pemeriksa konsistensi `stock:check-layers` sudah ada, lihat 7.1 (tab Nilai stok di Laporan Stok).

---

## 5. BPMN (Swimlane)

> Flowchart bergaya BPMN (Mermaid). Pratinjau: [`diagram.html`](diagram.html) (R1) dan [`diagram-r2.html`](diagram-r2.html) (R2), dibangun dengan `docs/tools/build-diagram.cjs` (`MODE=r1|r2`). Blok bertanda `(R2)` di judul masuk halaman R2. File `.bpmn` standar bisa dibuat atas permintaan.

### 5.1 BPMN-0 — Gambaran Besar

```mermaid
flowchart TB
    subgraph PUSAT["Aplikasi Pusat (DB pusat)"]
        P1(["Login"]) --> P2{"Super Admin?"}
        P2 -->|"Ya"| P3["Dashboard Pusat: Master Toko (tambah toko), User & Akses"]
    end
    subgraph TOKO["Di dalam Toko (DB toko, R1 online)"]
        T0["Halaman Toko sesuai role"]
        T1["Barang: daftar, form, import Excel"]
        T2["Stok Opname (stok awal, tambah, koreksi)"]
        T3["Kasir + Pembayaran + Nota"]
        T3b["Buka / Tutup Shift"]
        T4["Retur"]
        T5["Surat Jalan"]
        T6["Pengeluaran"]
        T7["Tutup Hari"]
        K[("Histori Stok per Gudang")]
        T1 --> T2
        T2 -->|"selisih opname"| K
        T3 -->|"stok berkurang"| K
        T4 -->|"stok kembali: dijual / dead stock"| K
        T3 --> T3b
        T3 -.-> T5
        T3b --> T6
        T6 --> T7
    end
    P2 -->|"Tidak: langsung ke toko"| T0
    P3 -->|"klik toko"| T0
    T0 --> T1
    T0 --> T3
    AUD[("Audits tiap DB")]
    TOKO -.-> AUD
```

> R2 menambah: Form Harga & histori, Pembelian, Penerimaan kontainer, FIFO, Transfer gudang, Cek stok lintas toko, Audit Trail (BPMN-3b, 4, 6, 12, 13, 14).

### 5.2 BPMN-1 — Setup Toko Baru

```mermaid
flowchart TD
    subgraph SA["Super Admin"]
        A1(["Mulai"]) --> A2["Isi form toko: kode, nama, alamat, telepon"]
        A2 --> A2b["Buat database kosong + user di hPanel Hostinger, catat nama, user, password"]
        A2b --> A3["Isi nama DB, user, password di form; tentukan admin toko + register kasir"]
        A9(["Toko aktif, tombolnya tampil di Dashboard Pusat"])
    end
    subgraph SYS["Sistem"]
        S1{"Kode toko unik?"}
        S2["Simpan kredensial DB terenkripsi, uji koneksi ke database toko"]
        S3["Migrasi skema + tabel audits + seeder"]
        S3b["Buat gudang default: Main Warehouse dan Dead Stock, register, pengaturan"]
        S4{"Berhasil?"}
        S5["Rollback, status failed, simpan log"]
        S6["Simpan status active + audit"]
        S7["Opsional: impor barang awal dari Excel"]
    end
    A3 --> S1
    S1 -->|"Tidak"| A2
    S1 -->|"Ya"| S2 --> S3 --> S3b --> S4
    S4 -->|"Gagal"| S5 --> A2b
    S4 -->|"Ya"| S6 --> S7 --> A9
```

### 5.3 BPMN-2 — Login & Routing per Role

```mermaid
flowchart TD
    subgraph U["Pengguna"]
        U1(["Buka aplikasi"]) --> U2["Isi username dan password"]
        U9(["Bekerja"])
    end
    subgraph SYS["Sistem"]
        S1{"Kredensial valid?"}
        S2{"Super Admin?"}
        S3["Dashboard Pusat: tombol toko + Master Toko, Cek Stok, User"]
        S4{"Berapa toko yang boleh diakses?"}
        S5["Tolak: tidak punya akses toko"]
        S6["Pilih toko (kasus multi-toko, kelak)"]
        S7["Set koneksi DB toko, muat role di toko itu"]
        S8{"Role di toko?"}
        S9["Layar Kasir saja, tanpa menu samping"]
        S10["Dashboard Toko sesuai menu role"]
    end
    U2 --> S1
    S1 -->|"Tidak"| U2
    S1 -->|"Ya"| S2
    S2 -->|"Ya"| S3 --> U9
    S2 -->|"Tidak"| S4
    S4 -->|"0"| S5
    S4 -->|"1: langsung"| S7
    S4 -->|"lebih dari 1"| S6 --> S7
    S7 --> S8
    S8 -->|"cashier"| S9 --> U9
    S8 -->|"admin / warehouse"| S10 --> U9
```

### 5.4 BPMN-3 — Input / Ubah Barang (R1, sederhana)

```mermaid
flowchart TD
    subgraph ADM["Admin Toko"]
        A1(["Tambah / ubah barang"]) --> A2["Isi info: sku, nama, kategori, merek, stok minimum"]
        A2 --> A3["Pilih satuan dasar, tambah satuan lain + konversi"]
        A3 --> A4["Isi harga beli per satuan dasar dan harga jual nominal per satuan"]
        A4 --> A5["Tandai satuan boleh dijual dan satuan default"]
        A5 --> A6["Simpan"]
        A12(["Selesai: barang tampil di daftar dan kasir"])
    end
    subgraph SYS["Sistem"]
        S1{"Validasi: sku unik, 1 satuan dasar, konversi lebih dari 0 maks 3 desimal, harga tidak negatif, default jual boleh dijual"}
        S2{"Harga jual di bawah modal satuan?"}
        S3["Peringatan, butuh konfirmasi"]
        S4["Simpan barang + satuan, audit mencatat perubahan harga"]
    end
    A6 --> S1
    S1 -->|"Tidak lolos"| A2
    S1 -->|"Lolos"| S2
    S2 -->|"Ya"| S3 --> A4
    S2 -->|"Tidak"| S4 --> A12
```

### 5.4b BPMN-3b — Form Harga: Margin & Histori Harga (R2)

```mermaid
flowchart TD
    subgraph ADM["Admin Toko"]
        A1(["Tambah / ubah barang"]) --> A2["Isi info: sku, nama, kategori, merek"]
        A2 --> A3["Pilih satuan dasar, tambah satuan lain + konversi"]
        A3 --> A4["Tandai satuan boleh dibeli dan boleh dijual"]
        A4 --> A5["Isi harga beli terakhir per satuan dasar, lalu harga jual per satuan: nominal atau persen margin"]
        A5 --> A6["Simpan"]
        A12(["Selesai: barang + histori harga + persen untung (margin)"])
    end
    subgraph SYS["Sistem"]
        S1{"Validasi: sku unik, 1 satuan dasar, konversi lebih dari 0 maks 3 desimal, minimal satu satuan jual dan satu satuan beli"}
        S4["Hitung harga persen margin = modal / (1 - margin), tanpa pembulatan"]
        S5{"Harga jual di bawah modal?"}
        S6["Peringatan, butuh konfirmasi"]
        S7{"Harga berubah?"}
        S8["Tulis price_histories (lama, baru, sumber, user)"]
        S9["Simpan barang + satuan, audit"]
    end
    A6 --> S1
    S1 -->|"Tidak lolos"| A2
    S1 -->|"Lolos"| S4 --> S5
    S5 -->|"Ya"| S6 --> A5
    S5 -->|"Tidak"| S7
    S7 -->|"Ya"| S8 --> S9
    S7 -->|"Tidak / barang baru"| S9
    S9 --> A12
```

### 5.5 BPMN-4 — Penerimaan Kontainer Multi-Supplier (R2)

```mermaid
flowchart TD
    subgraph GD["Petugas Gudang"]
        G1(["Kontainer dikirim / tiba"]) --> G2["Buat penerimaan: no. kontainer, tanggal kirim, tanggal sampai, gudang tujuan"]
        G2 --> G3["Tambah blok supplier: PT, no. dokumen, tanggal dokumen; opsional Ambil dari pembelian (diterima sekali)"]
        G3 --> G4["Mulai bongkar: catat tanggal/jam mulai"]
        G4 --> G5["Per supplier: baris dari pembelian (qty diterima maksimal sisa, harga ikut pembelian) atau barang tanpa pembelian (harga manual); qty dokumen, diterima, rusak"]
        G5 --> G6{"Ada supplier lain di kontainer ini?"}
        G6 -->|"Ya"| G3
        G6 -->|"Tidak"| G7["Input biaya kontainer: freight, bea masuk, bongkar, lainnya"]
        G7 --> G8["Selesai bongkar, ajukan"]
    end
    subgraph ADM["Admin Toko"]
        A1["Periksa selisih dokumen vs aktual dan biaya"]
        A2{"Disetujui?"}
        A3["Posting"]
    end
    subgraph SYS["Sistem"]
        S1["Konversi qty ke satuan dasar"]
        S2["Tulis stock_movements goods_receipt, buat stock_layers (modal per satuan dasar, dari harga pembelian) di gudang tujuan, update stocks dan status pembelian terkait"]
        S3{"Harga beli dasar berubah?"}
        S4["Update cost_price, tulis price_histories sumber goods_receipt"]
        S5["Hitung ulang harga jual berbasis persen + histori"]
        S6(["Status received, dokumen terkunci. Biaya kontainer tersimpan, belum dialokasikan"])
    end
    G8 --> A1 --> A2
    A2 -->|"Tidak: kembalikan"| G5
    A2 -->|"Ya"| A3 --> S1 --> S2 --> S3
    S3 -->|"Ya"| S4 --> S5 --> S6
    S3 -->|"Tidak"| S6
```

### 5.6 BPMN-5 — Stok Opname (per Gudang)

```mermaid
flowchart TD
    subgraph ADM["Admin Toko"]
        A1(["Buat opname: gudang, tanggal, cakupan kategori & merek / barang terpilih"]) --> A2["Mulai: snapshot stok"]
        A6["Review selisih, isi alasan"]
        A7{"Setujui?"}
        A8["Posting"]
    end
    subgraph PT["Petugas Hitung"]
        P1["Hitung fisik per barang"] --> P2["Input qty fisik (boleh campur satuan)"]
        P3["Tandai selesai hitung"]
    end
    subgraph SYS["Sistem"]
        S1["Simpan snapshot per barang"]
        S2["Saat posting: stok sistem = snapshot + mutasi sejak snapshot"]
        S3["Selisih = fisik - stok sistem (satuan dasar)"]
        S4["Tulis stock_movements opname_adjustment, update stocks"]
        S5(["Sesi ditutup, laporan selisih"])
    end
    A2 --> S1 --> P1
    P2 --> P3 --> A6 --> A7
    A7 -->|"Tidak"| P1
    A7 -->|"Ya"| A8 --> S2 --> S3 --> S4 --> S5
```

### 5.7 BPMN-6 — Transfer Antar-Gudang (Satu Toko) — **ditunda ke backlog (D37)**

```mermaid
flowchart TD
    subgraph GD["Petugas Gudang / Admin"]
        G1(["Buat transfer: gudang asal, gudang tujuan"]) --> G2["Pilih barang, satuan, qty"]
        G2 --> G3["Posting"]
        G9(["Selesai"])
    end
    subgraph SYS["Sistem"]
        S1{"Stok gudang asal cukup?"}
        S2["Satu transaksi DB: transfer_out di asal + transfer_in di tujuan"]
        S3["Update stocks kedua gudang, audit"]
        S4["Tolak: stok tidak cukup"]
    end
    G3 --> S1
    S1 -->|"Tidak"| S4 --> G2
    S1 -->|"Ya"| S2 --> S3 --> G9
```

### 5.7b BPMN-6b — Transfer Antar-Toko (R2, D37, berbasis permintaan sejak 4 Des 2026; barang dipilih dari daftar barang pemberi sejak 8 Des 2026)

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

### 5.8 BPMN-7 — Penjualan Kasir (online)

```mermaid
flowchart TD
    subgraph KS["Kasir"]
        K1(["Buka layar Kasir"]) --> K2{"Shift terbuka?"}
        K3["Buka shift: modal terisi dari sisa laci kemarin (ubah = alasan wajib)"]
        K4["Cari / scan barang, pilih satuan dan qty"]
        K5{"Tambah barang lagi?"}
        K6["Isi nama pelanggan (opsional, teks bebas)"]
        K8["Bayar: tunai / transfer / QRIS / EDC"]
        K9["Batalkan transaksi sebelum bayar + pilih alasan"]
        K12["Serahkan nota"]
    end
    subgraph SYS["Sistem (server)"]
        D1["Ambil harga (hanya satuan boleh dijual)"]
        D2{"Stok cukup?"}
        D3["Blokir (kecuali toko mengizinkan stok minus)"]
        D4["Hitung total (dibulatkan ke atas bila toko mengaturnya)"]
        D5["Simpan satu transaksi atomik: client_uuid, nomor per register, snapshot harga, pembayaran, stok, kas"]
        D6["Cetak nota (browser print)"]
        D10["Catat sale_cancellations: item, total, user, alasan"]
    end
    K2 -->|"Tidak"| K3 --> K4
    K2 -->|"Ya"| K4
    K4 --> D1 --> D2
    D2 -->|"Kurang"| D3 --> K4
    D2 -->|"Cukup"| D4 --> K5
    K5 -->|"Ya"| K4
    K5 -->|"Batalkan"| K9 --> D10 --> K1
    K5 -->|"Selesai"| K6 --> K8 --> D5 --> D6 --> K12 --> K1
```

### 5.9 BPMN-8 — dibatalkan (D34)

Sinkronisasi offline ke server **tidak dibangun** (sistem online only). Penomoran BPMN-9 dan seterusnya dipertahankan agar rujukan lama tetap sah.

### 5.10 BPMN-9 — Buka & Tutup Shift (2 Shift per Hari)

```mermaid
flowchart TD
    subgraph KS["Kasir"]
        K0(["Awal shift: Buka Shift"]) --> K0b["Cek modal terisi dari sisa laci; ubah bila beda dan isi alasan"]
        K1(["Akhir shift: Tutup Shift"]) --> K2["Lihat ringkasan buta: hanya jumlah nota dan jumlah nota COD (tanpa nominal apa pun)"]
        K3["Hitung uang tunai di laci, input"]
        K5["Isi catatan (opsional; selisih tidak diberitahukan)"]
        K7["Tentukan uang yang ditinggal di laci; sisanya disetor ke Admin"]
        K8["Cetak Laporan Akhir Shift (versi buta: tanpa nominal sistem)"]
    end
    subgraph SYS["Sistem"]
        S0["Simpan cash_shifts open dengan opening_cash = sisa laci shift terakhir register (atau isian kasir + alasan)"]
        S2["Tunai seharusnya = modal + tunai masuk + DP pesanan tunai - refund tunai - DP void tunai - pengeluaran laci"]
        S3{"Selisih tidak nol?"}
        S4["Simpan pending_review + setoran, difference_status pending_approval; shift menunggu review"]
        S4b["Simpan closed + setoran, difference_status none"]
        S5["Sediakan Laporan Akhir Shift (buta untuk kasir, lengkap untuk Admin)"]
    end
    subgraph ADM["Admin Toko"]
        A1{"Setujui selisih kas?"}
        A2["difference_status approved + catatan; kekurangan kas dicatat sebagai pengeluaran 'Selisih kas', kelebihan hanya dilaporkan"]
        A3["Ditanggung kasir (difference_status rejected): selesai; berita acara dan penggantian uang dicatat di luar sistem"]
    end
    K0b --> S0
    K1 --> K2 --> K3 --> S2 --> S3
    S3 -->|"Ya"| K5 --> S4
    S3 -->|"Tidak"| S4b
    S4 --> K7
    S4b --> K7
    K7 --> S5 --> K8
    S4 --> A1
    A1 -->|"Ya"| A2
    A1 -->|"Tidak"| A3
```

### 5.11 BPMN-10 — Batal & Void Nota

```mermaid
flowchart TD
    subgraph KS["Kasir"]
        K1(["Transaksi bermasalah"]) --> K2{"Sudah dibayar?"}
        K3["Batalkan langsung + alasan"]
        K4["Ajukan void + alasan (online)"]
    end
    subgraph ADM["Admin Toko"]
        A1{"Setujui void?"}
    end
    subgraph SYS["Sistem"]
        S1["Catat sale_cancellations + audit, tanpa pengaruh stok/kas"]
        S0{"Nota di shift yang masih terbuka?"}
        S0b["Tolak: gunakan Retur"]
        S2["Tandai sales voided + alasan, user, waktu"]
        S3["stock_movements sale_void: stok kembali ke gudang asal; kas dibalik"]
        S4(["Nota ber-stempel VOID"])
        S5(["Ditolak"])
    end
    K2 -->|"Belum"| K3 --> S1
    K2 -->|"Sudah"| K4 --> S0
    S0 -->|"Tidak"| S0b
    S0 -->|"Ya"| A1
    A1 -->|"Ya"| S2 --> S3 --> S4
    A1 -->|"Tidak"| S5
```

### 5.12 BPMN-11 — Retur: Refund / Tukar Barang & Gudang Retur

```mermaid
flowchart TD
    subgraph KS["Kasir / Admin"]
        R1(["Cari nota asli"]) --> R2["Pilih item dan qty yang diretur + alasan"]
        R3["Barang retur menunggu di Gudang Retur (kasir tidak memilih nasib barang)"]
        R4{"Penyelesaian?"}
        R5["Refund: pilih metode pengembalian"]
        R6["Tukar: pilih barang pengganti di kasir"]
        R7["Bayar tambahan, atau terima kembalian tunai bila pengganti lebih murah"]
    end
    subgraph ADM["Admin Toko"]
        A1{"Setujui retur?"}
    end
    subgraph SYS["Sistem"]
        S1{"Qty tidak melebihi terjual dikurangi sudah diretur?"}
        S2["Tolak"]
        S3["stock_movements sale_return: barang masuk Gudang Retur milik gudang jual nota; dibagi ke stok jual / dead stock / barang DG lewat opname gudang retur (7.7)"]
        S4["Hitung nilai dari snapshot harga nota asli, update sales.return_status"]
        S4d{"Penyelesaian yang dipilih?"}
        S5["Refund: tunai dicatat sebagai kas keluar di shift berjalan"]
        S6["Tukar: buat penjualan baru, nilai retur dipotong otomatis (return_credit), selisih dibayar/dikembalikan"]
        S7["Audit + cetak bukti retur"]
        S8(["Selesai"])
        S9(["Ditolak"])
    end
    R1 --> R2 --> R3 --> R4
    R4 -->|"Refund"| R5 --> S1
    R4 -->|"Tukar"| R6 --> R7 --> S1
    S1 -->|"Tidak"| S2
    S1 -->|"Ya"| A1
    A1 -->|"Tidak"| S9
    A1 -->|"Ya"| S3 --> S4 --> S4d
    S4d -->|"Refund"| S5
    S4d -->|"Tukar"| S6
    S5 --> S7
    S6 --> S7
    S7 --> S8
```

### 5.13 BPMN-12 — Pembelian dari Supplier, Pengiriman & Penerimaan (diterima sekali) (R2)

```mermaid
flowchart TD
    subgraph ADM["Admin Toko"]
        A1(["Buat pembelian: supplier, no. nota supplier, tanggal, ekspedisi pengantar (opsional), perkiraan tiba di ekspedisi"]) --> A2["Isi barang: satuan (hanya yang boleh dibeli), qty, harga beli"]
        A3["Konfirmasi: nota dikunci (status ordered, Dipesan). Pembayaran dicatat terpisah lewat Tandai Dibayar kapan pun setelah konfirmasi (cara bayar + tanggal + catatan); nota yang belum dibayar ditandai di daftar dan di halaman nota. Nota tanpa tagihan (semua baris harga 0) tidak punya pembayaran"]
        A4["Buat pengiriman (7.1c): pilih ekspedisi, scan nota, isi packing list dari ekspedisi (no. container, jumlah, biaya per baris; jumlah boleh kurang dari nota bila barang memang kurang dari supplier), lalu isi tanggal berangkat; semua nota di dalamnya otomatis berstatus shipped, Dikirim, tanpa tombol manual"]
    end
    subgraph GD["Petugas Gudang"]
        G1(["Barang tiba dari ekspedisi: buat penerimaan"]) --> G2["Pilih Ambil dari pembelian"]
        G3["Cek fisik tiap baris: qty diterima dan qty rusak"]
        G4{"Jumlah dan kondisi sesuai nota?"}
        G5["Catat selisih per baris (kurang atau rusak); semuanya direfund, ongkirnya ikut bila kurang atau rusak di jalan"]
    end
    subgraph SYS["Sistem"]
        S1["Simpan purchases dan purchase_items, hitung total"]
        S2["Penerimaan diposting: tambah stok barang yang baik + layer FIFO memakai harga dari pembelian"]
        S3["Status completed, Selesai"]
    end
    A2 --> S1 --> A3
    A3 --> A4 --> G1
    G1 --> G2 --> G3 --> G4
    G4 -->|"Ya"| S2
    G4 -->|"Tidak"| G5 --> S2
    S2 --> S3
```

Pembelian **diterima sekali**: tidak ada status diterima sebagian. Barang yang kurang atau rusak tidak dikirim ulang (untuk sekarang) melainkan **selalu direfund**: kurang dari supplier (tidak pernah masuk ekspedisi) = nilai barang; kurang di jalan (ekspedisi) atau rusak = nilai barang **ditambah ongkir barang itu**. Refund hanya dicatat sebagai keputusan dan nominal, karena pencatatan uang masuk dari supplier belum ada.

### 5.14 BPMN-13 — Cek Stok Barang di Semua Toko (Master) — **ditunda ke backlog (D37)**

```mermaid
flowchart TD
    subgraph SA["Super Admin"]
        A1(["Buka Cek Stok Barang di Dashboard Pusat"]) --> A2["Cari barang: sku / nama"]
        A9(["Lihat stok per toko dan gudang"])
    end
    subgraph SYS["Sistem Pusat"]
        S1["Ambil sku dari kotak cari"]
        S2["Untuk setiap toko aktif: buka koneksi toko dengan timeout pendek"]
        S3{"Toko terjangkau dan punya barang dengan sku itu?"}
        S4["Baca stocks per gudang, harga jual default, stok minimum"]
        S5["Tandai: tidak dijual di toko ini, atau tidak dapat dihubungi"]
        S6["Gabungkan hasil, hitung total stok jual dan total dead stock"]
    end
    A2 --> S1 --> S2 --> S3
    S3 -->|"Ya"| S4 --> S6
    S3 -->|"Tidak"| S5 --> S6
    S6 --> A9
```

### 5.15 BPMN-14 — Costing FIFO: Layer Masuk, Keluar & Pembalikan (R2)

```mermaid
flowchart TD
    subgraph IN["Barang masuk"]
        I1["Penerimaan diposting / saldo awal / opname lebih / transfer masuk / retur dead stock"] --> I2["Buat stock_layers: qty awal, sisa, modal per satuan dasar, tanggal masuk"]
    end
    subgraph OUT["Barang keluar"]
        O1["Penjualan diposting di server, transfer keluar, opname kurang"] --> O2["Ambil layer gudang itu, urut tanggal masuk tertua dengan sisa lebih dari 0 (row lock)"]
        O2 --> O3{"Sisa layer cukup?"}
        O3 -->|"Ya"| O4["Kurangi sisa layer, catat stock_layer_allocations consume"]
        O3 -->|"Tidak"| O5["Habiskan layer, lanjut ke layer berikutnya"]
        O5 --> O7{"Semua layer habis, masih kurang?"}
        O7 -->|"Ya"| O8["Layer defisit bermodal harga beli terakhir, is_cost_estimated (hanya bila toko mengizinkan stok minus)"]
        O7 -->|"Tidak"| O4
        O4 --> O6["HPP item = jumlah (qty alokasi x modal layer)"]
        O8 --> O6
    end
    subgraph REV["Pembalikan"]
        R1["Void atau retur tetap dijual"] --> R2["Pulihkan sisa pada layer yang dipakai nota asli, dari alokasi terakhir mundur"]
        R3["Retur dead stock atau transfer gudang"] --> R4["Buat layer baru di gudang tujuan dengan modal dan tanggal masuk asal"]
    end
    I2 --> O2
    O6 --> R1
```

### 5.16 BPMN-15 — Surat Jalan (Pengantaran Barang)

```mermaid
flowchart TD
    subgraph KS["Kasir / Admin"]
        K1(["Nota selesai, barang akan diantar"]) --> K2["Pilih Buat surat jalan dari layar bayar atau Riwayat Nota"]
        K2 --> K3["Isi penerima, telepon, alamat (sopir tidak ditanya di sini)"]
        K3 --> K4["Pilih item dan qty kirim (maksimal sisa yang belum disuratjalankan)"]
        K5["Simpan dan cetak surat jalan"]
        K6["Admin memperbarui status: dikirim (pilih sopir), diterima, sebagian pulang, pulang semua"]
    end
    subgraph SYS["Sistem"]
        S1{"Nota selesai dan qty kirim tidak melebihi sisa baris nota?"}
        S2["Tolak, tampilkan sisa"]
        S3["Simpan delivery_notes + delivery_note_items, tanpa mengubah stok"]
        S4{"Ada qty pulang?"}
        S5["Status partially_delivered atau returned, tawarkan Buat Retur untuk item itu"]
        S6(["Status delivered, selesai"])
    end
    K4 --> S1
    S1 -->|"Tidak"| S2
    S1 -->|"Ya"| S3 --> K5 --> K6 --> S4
    S4 -->|"Ya"| S5
    S4 -->|"Tidak"| S6
```

### 5.17 BPMN-16 — Pengeluaran

```mermaid
flowchart TD
    subgraph U["Kasir / Admin"]
        U1(["Ada pengeluaran operasional"]) --> U2["Isi kategori, keterangan, nominal, penerima"]
        U2 --> U3{"Dibayar dari laci kasir?"}
    end
    subgraph SYS["Sistem"]
        S1{"Ada shift terbuka?"}
        S2["Tolak: buka shift dulu atau pilih sumber lain"]
        S3["Simpan expenses source drawer, kaitkan cash_shift_id"]
        S4["Kurangi tunai seharusnya shift"]
        S5["Simpan expenses source other, tanpa pengaruh kas shift"]
        S6(["Masuk laporan Z dan tutup hari"])
    end
    U3 -->|"Ya"| S1
    U3 -->|"Tidak"| S5
    S1 -->|"Tidak"| S2
    S1 -->|"Ya"| S3 --> S4 --> S6
    S5 --> S6
```

### 5.18 BPMN-17 — Tutup Hari

```mermaid
flowchart TD
    subgraph ADM["Admin Toko"]
        A1(["Akhir hari: buka Tutup Hari"]) --> A2["Pilih tanggal bisnis"]
        A5["Putuskan selisih kas: setujui atau ditanggung kasir"]
        A7["Tulis catatan lalu klik Tutup Hari"]
    end
    subgraph SYS["Sistem"]
        S1{"Semua shift tanggal itu sudah ditutup?"}
        S2["Tolak, tampilkan shift yang masih terbuka"]
        S3{"Ada selisih kas belum diputuskan atau retur pending?"}
        S4["Tampilkan ringkasan: penjualan per metode, retur, pengeluaran, tunai seharusnya, dihitung, selisih, setoran"]
        S6["Simpan daily_closings (snapshot angka) dan kunci transaksi tanggal itu"]
        S8(["Laporan harian siap cetak"])
    end
    A2 --> S1
    S1 -->|"Tidak"| S2
    S1 -->|"Ya"| S3
    S3 -->|"Ya"| A5 --> S4
    S3 -->|"Tidak"| S4
    S4 --> A7 --> S6 --> S8
```

---

## 6. ERD (nama tabel & kolom Inggris, jamak)

### 6.1 DB Pusat (1 database)

```mermaid
erDiagram
    users ||--o{ store_users : "assigned to"
    stores ||--o{ store_users : "has members"
    roles ||--o{ store_users : "held as"
    roles ||--o{ role_permissions : "grants"
    permissions ||--o{ role_permissions : "granted by"
    users ||--o{ permission_user : "given extra"
    permissions ||--o{ permission_user : "given to"
    stores ||--o{ store_provisioning_logs : "setup history"

    users {
        bigint id PK
        string name
        string username UK "used to sign in"
        string email UK "optional, not used to sign in"
        string password
        boolean is_super_admin
        boolean is_active
    }
    stores {
        bigint id PK
        string code UK "snake_case of store name, used in URL and database name store_code"
        string receipt_prefix "short prefix for document numbers, e.g. MU"
        string name
        string address
        string phone
        string db_name UK "full name incl. Hostinger prefix, e.g. u123456789_store_mitra_utama"
        string db_username "Hostinger: one user per database"
        text db_password "encrypted (Laravel Crypt)"
        string db_host "null = default server"
        enum status "provisioning, active, inactive, failed"
        string schema_version
    }
    store_users {
        bigint store_id PK, FK
        bigint user_id PK, FK
        bigint role_id FK "roles (super admin = users.is_super_admin, no role)"
    }
    roles {
        bigint id PK
        string name UK "admin, cashier, warehouse, or snake_case of the label"
        string label UK "shown in the UI"
        boolean is_system "shipped with the app: not renamed or deleted"
    }
    permissions {
        bigint id PK
        string name UK "e.g. stock_opnames.count, mirrors the Permission enum"
        string label
        string group
    }
    role_permissions {
        bigint role_id PK, FK
        bigint permission_id PK, FK
    }
    permission_user {
        bigint user_id PK, FK
        bigint permission_id PK, FK "extra permission on top of the role"
    }
    store_provisioning_logs {
        bigint id PK
        bigint store_id FK
        string step
        string result
        text message
        datetime created_at
    }
```

> DB pusat hanya memuat toko, user, dan akses (tidak ada katalog barang, D27). Tabel `audits` (paket Laravel Auditing) ada di DB pusat dan setiap DB toko; tidak digambar.

### 6.1b DB Pusat — Transfer antar-toko (R2, D37)

> Dokumen transfer hidup di DB pusat karena melibatkan dua toko; modelnya memakai trait `CentralConnection` dan **tidak** `Auditable`: sebuah audit akan jatuh di tabel `audits` toko yang sedang terbuka, jauh dari dokumennya, sedangkan siapa yang meminta, menyiapkan, mengirim, menerima, menolak, dan membatalkan sudah ada di kolom dokumen. Mutasi stoknya sendiri ditulis di DB tiap toko (`stock_movements`, tipe `transfer_out`, `transfer_in`, `transfer_cancel`, rujukan ke dokumen ini). Kolom barang tidak punya FK karena barangnya ada di DB toko. Tidak ada tabel pemetaan barang: sku dan nama berbeda antar toko dan itu diterima. Sejak 8 Des 2026 baris diisi dari sisi pemberi: saat meminta, peminta memilih barang dari daftar barang pemberi, jadi `from_*` (id, sku, nama, barcode barang pemberi) dan `requested_*` (jumlah dalam satuan barang pemberi) langsung terisi; `entered_*` dan `sent_*` diisi pemberi saat menyiapkan; `to_*` (barang peminta) **kosong untuk semua baris** sampai peminta mencocokkannya saat menerima. `is_added` hanya menandai barang pengganti dari pemberi (7.4c).

```mermaid
erDiagram
    stores ||--o{ stock_transfers : "gives (from_store_id)"
    stores ||--o{ stock_transfers : "asks and receives (to_store_id)"
    stock_transfers ||--|{ stock_transfer_items : "contains"

    stock_transfers {
        bigint id PK
        string number UK "TRF/{receipt_prefix of requester}/{yymm}/{running}"
        uuid client_uuid UK "idempotent submit of the request"
        bigint from_store_id FK "giver: prepares and sends"
        bigint to_store_id FK "requester: asks and receives"
        enum status "requested, prepared, sent, received, cancelled, rejected"
        enum pending_action "null, send, receive, cancel: the step on stock that is running or was interrupted"
        boolean has_variance "any received quantity differs from sent"
        datetime requested_at
        bigint requested_by
        datetime prepared_at
        bigint prepared_by
        datetime sent_at
        bigint sent_by
        datetime received_at
        bigint received_by
        datetime cancelled_at
        bigint cancelled_by
        string cancel_reason "request withdrawn or shipment taken back"
        datetime rejected_at
        bigint rejected_by
        string reject_reason
        text notes
    }
    stock_transfer_items {
        bigint id PK
        bigint stock_transfer_id FK
        boolean is_added "substitute added by the giver, not asked for"
        string base_unit_code "base unit shared by both sides of the line"
        bigint from_product_id "product in the giver store database, picked by the requester from the giver item list (or added by the giver); stays on the line even when the giver cannot give it"
        string from_sku "snapshot"
        string from_name "snapshot"
        string from_barcode "snapshot, null when the item has none; the receiving form suggests the requester item with the same barcode"
        string requested_unit_code "unit of the giver item the requester picked, null on an added line"
        decimal requested_quantity
        decimal requested_base_quantity "base unit"
        bigint to_product_id "product in the requester store database; null on every line until received"
        string to_sku "snapshot of the requester product, set when received"
        string to_name "snapshot of the requester product, set when received"
        string entered_unit_code "unit the giver typed, null while unfilled or when the giver cannot give the line"
        decimal entered_quantity
        decimal conversion_snapshot
        decimal sent_quantity "base unit; 0 for a line the giver cannot fill"
        int sent_packs "whole sealed packs inside sent_quantity"
        decimal selling_price "giver selling price of its default sale unit when prepared, information only"
        string selling_price_unit_code "unit of that price"
        decimal received_quantity "base unit, null until received or when nothing was sent"
        int received_packs
        string variance_note
    }
```

### 6.2 DB Toko — a. Master barang & harga (milik toko)

```mermaid
erDiagram
    categories ||--o{ products : "groups"
    brands ||--o{ products : "brands"
    units ||--o{ products : "base unit"
    products ||--|{ product_units : "sold in"
    units ||--o{ product_units : "unit type"

    products {
        bigint id PK
        string sku UK
        string barcode UK "opsional, kosong = sku"
        string name
        bigint category_id FK
        bigint brand_id FK "nullable"
        string base_unit_code FK "units.code of the base unit"
        decimal cost_price "copy of the base unit cost_price: last purchase price per base unit"
        decimal min_stock "base unit"
        boolean is_active
        boolean is_damaged_goods "DG product made by an opname"
        bigint damaged_from_product_id FK "nullable, the product the DG product was made from"
        string legacy_sku "old system id"
        datetime deleted_at
    }
    product_units {
        bigint id PK
        bigint product_id FK
        string unit_code FK "units.code, e.g. PCS"
        decimal conversion_factor "base units per 1 of this unit, 3 decimals"
        boolean is_base
        smallint sort_order "display order of unit chips"
        boolean is_sellable "may appear in POS"
        decimal cost_price "purchase price of this unit, 2 decimals; may differ per unit, defaults to base cost x conversion"
        decimal selling_price "exact, 2 decimals, no rounding"
        boolean is_default_sale "exactly one per product"
    }
    categories {
        bigint id PK
        string name UK
        bigint parent_id FK "nullable, empty in phase 1"
    }
    brands {
        bigint id PK
        string name UK
    }
    units {
        string code PK "short label and key, upper case, max 20 chars, e.g. PCS, DUS, KG"
        string name UK "description, e.g. Pieces"
    }
```

### 6.2r DB Toko — a2. Harga lanjutan: margin & histori (R2)

> Penambahan di atas tabel R1: tiga kolom baru di `product_units` dan tabel `price_histories`. Di R1 perubahan harga hanya tercatat di `audits` dan menjadi sumber backfill histori. **Yang dibangun (7 Des 2026) hanya tabel `price_histories`**, diisi awal dari `audits`; tiga kolom `product_units` (`price_mode`, `margin_percent`, `is_purchasable`) menunggu Form Harga, dan kolom mode di tabel histori ikut menunggu. Bentuk tabelnya sama dengan yang dibuat migrasi penerimaan barang, ditambah `unit_code`.
>
> **Penerimaan gudang (27 Nov 2026):** ikut menulis tabel ini (`type = purchase`, `source = goods_receipt`, `reference_type = goods_receipt`, per satuan dasar sehingga tanpa `unit_code`, hanya bila modalnya berubah). Penulis lainnya: Form Barang dan Ubah Harga Massal (`source = manual`).

```mermaid
erDiagram
    products ||--o{ price_histories : "price changes"
    product_units ||--o{ price_histories : "selling price of"

    product_units {
        enum price_mode "nominal, margin"
        decimal margin_percent "of selling price, below 100"
        boolean is_purchasable "may appear in goods receipts"
    }
    price_histories {
        bigint id PK
        bigint product_id FK
        bigint product_unit_id FK "null once the unit is removed"
        string unit_code "copy, so the row reads right after the unit is gone"
        enum type "purchase, selling"
        decimal old_value
        decimal new_value
        enum source "manual, goods_receipt, recalculation, import, migration (written so far: manual)"
        string reference_type
        bigint reference_id
        bigint user_id "no FK, other database"
        string user_name "copy"
        string note
        datetime created_at
    }
```

### 6.2a Skema Barang — ringkasan untuk persetujuan

**Tabel (semua di DB toko)**
| Tabel | Kolom penting | Kendala utama |
|---|---|---|
| `categories` | `name`, `parent_id` (kosong di Fase 1, kategori datar) | `name` unik |
| `brands` | `name` | `name` unik |
| `units` | `code` (**kunci**: label pendek huruf besar, mis. PCS, DUS, KG; tampil di layar dan nota), `name` (keterangan, mis. Pieces) | `code` kunci utama, `name` unik; mengganti `code` merambat ke `products` dan `product_units`; satuan yang sedang dipakai tidak bisa dihapus |
| `products` | `sku`, `barcode` (opsional, unik), `name`, `category_id` (wajib), `brand_id` (boleh kosong), `base_unit_code`, `cost_price` (salinan modal satuan dasar), `min_stock`, `is_active`, `legacy_sku` | `sku` unik per toko |
| `product_units` | `unit_code`, `conversion_factor`, `is_base`, `sort_order`, `is_purchasable`, `is_sellable`, `cost_price` (modal satuan ini), `price_mode`, `margin_percent`, `selling_price`, `is_default_sale`, `is_sealed_pack` (D35) | satu baris per barang × satuan |
| `price_histories` **(R2)** | harga lama → baru, mode, sumber, user | append-only |

**Kendala integritas**
1. Tepat **satu satuan dasar** per barang, `conversion_factor = 1`; `unique(product_id, unit_code)`; satuan dasar sama dengan `products.base_unit_code`.
2. `conversion_factor` > 0, maks **3 desimal**; semua satuan boleh berdesimal (kuantitas maks 3 desimal).
3. **`products.barcode` (opsional, unik)** diisi bila kemasan sudah punya barcode dari pabrik. Bila kosong, **`sku` yang berlaku sebagai barcode** (stiker yang dicetak toko memuat barcode kemasan sebagai Code 39, atau `sku` bila kosong; teks di stiker tetap `sku`). Scan di kasir mencocokkan `barcode` persis lebih dulu, bila tidak ada baru `sku` persis, barang masuk dalam satuan default jual, satuan tidak ditentukan oleh scan. Barcode satu barang tidak boleh sama dengan `sku` barang lain (dan sebaliknya) agar scan tidak ambigu. Barcode tidak disimpan per satuan.
4. Tepat satu `is_default_sale` per barang, dan satuan itu harus `is_sellable`; minimal satu satuan `is_sellable` dan satu `is_purchasable`.
5. `price_mode = nominal` → `margin_percent` kosong; `price_mode = margin` → 0 ≤ `margin_percent` < 100 dan `selling_price = modal_satuan / (1 − margin%/100)`; `selling_price` ≥ 0, 2 desimal, tanpa pembulatan (kecuali toko mengisi kelipatan pembulatan, keputusan 10).
6. Barang tidak aktif tidak muncul di kasir/penerimaan, tetap muncul di laporan & histori stok.
7. Satuan terkunci setelah ada stok/transaksi; konversi boleh diubah (penjualan lama memakai `conversion_snapshot`) kecuali selama opname berjalan, pesanan pelanggan belum selesai, atau untuk kemasan utuh yang masih berstok; barang bertransaksi tidak dapat dihapus; setiap perubahan harga menulis `price_histories`.
8. Paling banyak **satu** satuan per barang yang `is_sealed_pack` (kemasan utuh, mis. rol kawat); bukan satuan dasar dan harus `is_sellable` (D35).

**Penyesuaian dari tinjauan ulang**
| # | Perubahan | Alasan |
|---|---|---|
| a | `product_units.barcode` dihapus; barcode pindah ke `products.barcode` (opsional), kosong = `sku` dipakai sebagai barcode | Barcode pabrik ada di kemasan barang, bukan per satuan; barang tanpa barcode tetap bisa discan lewat `sku` |
| b | **Tanpa katalog pusat (v0.6)**: tidak ada `uuid`, `is_catalog_active`, `version`, `product_store_units`, `product_store_assignments` | Master cukup per toko (D27); lebih sederhana |
| c | `product_units.is_active` dihapus | Redundan dengan `is_purchasable`/`is_sellable` |
| d | `conversion_factor` `decimal(15,3)` | Presisi sama dengan kuantitas stok |
| e | `product_units.sort_order` | Urutan chip satuan di kasir konsisten |

**Sengaja tidak ada di Fase 1:** katalog bersama antar-toko, harga bertingkat berdasarkan jumlah (grosir), barcode per satuan, kategori bertingkat, varian (warna/ukuran) sebagai barang terpisah, foto barang.

### 6.3 DB Toko — b. Gudang & stok

```mermaid
erDiagram
    warehouses ||--o{ stocks : "holds"
    products ||--o{ stocks : "stocked as"
    warehouses ||--o{ stock_movements : "moves in"
    products ||--o{ stock_movements : "ledger"

    warehouses {
        bigint id PK
        string code UK
        string name
        enum type "sellable, dead_stock"
        boolean is_default
        boolean is_active
    }
    stocks {
        bigint product_id PK, FK
        bigint warehouse_id PK, FK
        decimal quantity "base unit, cache of ledger"
        int intact_packs "whole sealed packs inside quantity, 0 if the product has no sealed pack unit (D35)"
        datetime updated_at
    }
    stock_movements {
        bigint id PK
        bigint product_id FK
        bigint warehouse_id FK
        datetime moved_at
        enum type "opening_balance, sale, sale_void, sale_return, opname_adjustment"
        decimal quantity "signed base unit"
        decimal balance_after
        int pack_change "signed whole sealed packs, 0 if none (D35)"
        int packs_after
        string reference_type
        bigint reference_id
        bigint user_id
        string note
    }
```

### 6.3r DB Toko — b1. Transfer gudang — **ditunda ke backlog (D37)**

> Penambahan: dokumen transfer antar-gudang dan jenis mutasi stok baru. `stocks` dan `stock_movements` R1 tidak berubah strukturnya.

```mermaid
erDiagram
    warehouses ||--o{ stock_transfers : "source"
    warehouses ||--o{ stock_transfers : "destination"
    stock_transfers ||--|{ stock_transfer_items : "contains"
    products ||--o{ stock_transfer_items : ""

    stock_movements {
        enum type "adds: goods_receipt, goods_receipt_cancel, transfer_out, transfer_in"
    }
    stock_transfers {
        bigint id PK
        string number UK
        bigint source_warehouse_id FK
        bigint destination_warehouse_id FK
        enum status "draft, posted, cancelled"
        datetime transferred_at
        bigint created_by
        text notes
    }
    stock_transfer_items {
        bigint id PK
        bigint stock_transfer_id FK
        bigint product_id FK
        bigint product_unit_id FK
        decimal quantity
        decimal conversion_snapshot
        decimal base_quantity
    }
```

### 6.3b DB Toko — b2. Layer modal FIFO (R2)

```mermaid
erDiagram
    warehouses ||--o{ stock_layers : "holds"
    products ||--o{ stock_layers : "costed in"
    stock_layers ||--o{ stock_layer_allocations : "consumed or restored by"

    stock_layers {
        bigint id PK
        bigint product_id FK
        bigint warehouse_id FK
        enum source "goods_receipt, opening_balance, transfer_in, sale_return, opname_gain, deficit"
        string reference_type
        bigint reference_id
        datetime entered_at "FIFO order key, preserved when moved between warehouses"
        decimal original_quantity "base unit"
        decimal remaining_quantity "base unit, negative only for deficit layer"
        decimal unit_cost "per base unit"
        boolean is_cost_estimated
        datetime created_at
    }
    stock_layer_allocations {
        bigint id PK
        bigint stock_layer_id FK
        enum direction "consume, restore"
        string reference_type "sale_item, sale_return_item, transfer_item, opname_item"
        bigint reference_id
        decimal base_quantity
        decimal unit_cost
        datetime created_at
    }
```

> Invarian: per produk × gudang, `stocks.quantity = Σ stock_layers.remaining_quantity = Σ stock_movements.quantity`. `stock_movements` = ledger kuantitas; `stock_layers` + `stock_layer_allocations` = ledger biaya.

### 6.4 DB Toko — c. Stok opname

```mermaid
erDiagram
    warehouses ||--o{ stock_opnames : "counted in"
    stock_opnames ||--|{ stock_opname_items : "contains"
    products ||--o{ stock_opname_items : ""

    stock_opnames {
        bigint id PK
        string number UK
        bigint warehouse_id FK
        date opname_date
        enum scope "category, selected"
        bigint category_id FK
        bigint brand_id FK
        enum status "counting, review, posted, cancelled"
        datetime deleted_at "soft delete, set when cancelled in review"
        datetime snapshot_at
        string reason_code "e.g. inter_store_transfer, opening_balance"
        bigint created_by
        bigint approved_by
        datetime posted_at
    }
    stock_opname_items {
        bigint id PK
        bigint stock_opname_id FK
        bigint product_id FK
        decimal snapshot_quantity
        decimal counted_quantity
        int counted_packs "whole sealed packs among the counted, null if the product has none (D35)"
        decimal system_quantity_at_posting
        int system_packs_at_posting "null if the product has no sealed pack unit"
        decimal variance
        bigint reason_id FK "opname_reasons, why the variance"
        string note "free text, required above the large variance limit"
        datetime reviewed_at "admin reviewed the variance"
        bigint reviewed_by
        decimal dead_stock_quantity "damaged goods decision, base unit"
        decimal damaged_goods_quantity "to a DG product"
        decimal full_price_quantity "fine after all"
        decimal damaged_goods_price "DG selling price per base unit"
    }
    opname_reasons {
        bigint id PK
        string name UK
        enum behavior "plain, damaged"
        boolean is_system "the four every store starts with"
        boolean is_active
    }
    opname_reasons ||--o{ stock_opname_items : "explains"
```

### 6.4r DB Toko — c2. Pembelian & penerimaan kontainer (R2)

> Tabel baru R2: pemasok, pembelian, dan penerimaan kontainer (multi-supplier, biaya kontainer). Penerimaan merujuk baris pembelian dan menerima nota itu sekali (tanpa penerimaan sebagian).

```mermaid
erDiagram
    suppliers ||--o{ purchases : "supplies"
    carriers ||--o{ carrier_contacts : "people to call"
    carriers ||--o{ purchases : "carries (optional)"
    carriers ||--o{ shipments : "carries (required)"
    shipments ||--o{ purchases : "holds whole purchases"
    shipments ||--|{ shipment_containers : "our containers"
    shipment_containers ||--|{ shipment_lines : "packing list"
    purchase_items ||--o{ shipment_lines : "split over containers"
    shipment_containers ||--o{ goods_receipts : "received as (one not cancelled)"
    purchases ||--|{ purchase_items : "lines"
    products ||--o{ purchase_items : ""
    product_units ||--o{ purchase_items : "purchase unit"
    warehouses ||--o{ goods_receipts : "destination"
    goods_receipts ||--|{ goods_receipt_lines : "what was counted"
    shipment_lines ||--o{ goods_receipt_lines : "counted by"

    suppliers {
        bigint id PK
        string name
        string phone
        string province "free text, optional"
        string city "free text, optional"
        boolean is_active
    }
    carriers {
        bigint id PK
        string name UK
        string phone
        text address
        string province "free text, optional"
        string city "free text, where goods are taken in"
        smallint transit_days "usual days to the store"
        text notes
        boolean is_active
    }
    carrier_contacts {
        bigint id PK
        bigint carrier_id FK
        string name
        string phone
    }
    purchases {
        bigint id PK
        string number UK "PB/MU/2610/0001"
        bigint supplier_id FK
        string supplier_document_number "invoice or order number from supplier"
        date purchase_date
        date expected_date "ETA at the carrier, not at the store"
        bigint carrier_id FK "optional"
        bigint shipment_id FK "in at most one shipment"
        bigint warehouse_id FK "default destination"
        enum status "draft, ordered, shipped, completed, cancelled"
        decimal total_amount
        text notes
        bigint created_by
        bigint confirmed_by
        datetime confirmed_at
        date paid_date "empty for a nota with nothing to pay"
        decimal paid_amount "always the full total"
        enum payment_method "transfer, cash, other"
        string payment_notes
        bigint paid_by
        string cancel_reason
    }
    purchase_items {
        bigint id PK
        bigint purchase_id FK
        bigint product_id FK
        bigint product_unit_id FK "must be purchasable"
        decimal quantity "ordered, in purchase unit"
        decimal conversion_snapshot
        decimal base_quantity
        decimal unit_cost
        decimal base_unit_cost
        decimal subtotal
        string notes
    }
    shipments {
        bigint id PK
        uuid client_uuid UK
        string number UK "PG/MU/2610/0001"
        bigint carrier_id FK "required"
        string vessel_name
        date departure_date "from the packing list, may be ahead; filling it ships the purchases"
        date estimated_arrival_date "optional; else departure plus carrier transit_days"
        enum status "draft, shipped, cancelled"
        text notes
        bigint created_by
        datetime shipped_at
        string cancel_reason
    }
    shipment_containers {
        bigint id PK
        bigint shipment_id FK
        string number "unique within the shipment"
    }
    shipment_lines {
        bigint id PK
        bigint shipment_container_id FK
        bigint purchase_item_id FK
        decimal quantity "in the purchase unit"
        decimal base_quantity
        decimal freight_cost "carrier price for this line"
    }
    goods_receipts {
        bigint id PK
        uuid client_uuid UK
        string number UK "PN/MU/2611/0001"
        bigint shipment_container_id FK "at most one receipt that is not cancelled"
        bigint warehouse_id FK "selling warehouse"
        date arrival_date "not before the departure, not in the future"
        enum status "draft, submitted, received, cancelled"
        text notes
        bigint created_by
        bigint submitted_by
        datetime submitted_at
        bigint approved_by
        datetime received_at "set when approved"
        string cancel_reason
        datetime cancelled_at
    }
    goods_receipt_lines {
        bigint id PK
        bigint goods_receipt_id FK
        bigint shipment_line_id FK "unique with the receipt"
        decimal received_quantity "good, in the purchase unit"
        decimal damaged_quantity "in the purchase unit, not stocked"
        decimal purchase_cost "written when approved, per base unit"
        decimal freight_cost "written when approved, per base unit"
        decimal carrier_refund_amount "short on the carrier plus damaged"
        decimal supplier_shortage_quantity "only on the receipt that closes the purchase line"
        decimal supplier_refund_amount
        bigint stock_movement_id FK "the movement that put it on the shelf"
    }
```

### 6.5 DB Toko — d. Penjualan, pembatalan & retur

```mermaid
erDiagram
    registers ||--o{ sales : "rings up"
    cash_shifts ||--o{ sales : "contains"
    warehouses ||--o{ registers : "sells from"
    sales ||--|{ sale_items : "lines"
    sales ||--|{ sale_payments : "paid by"
    products ||--o{ sale_items : ""
    product_units ||--o{ sale_items : ""
    cash_shifts ||--o{ sale_cancellations : "logged in"
    sales ||--o{ sale_returns : "returned via"
    sale_returns ||--|{ sale_return_items : "lines"
    sale_items ||--o{ sale_return_items : "returns"
    warehouses ||--o{ sale_return_items : "restocked to"
    sales ||--o| sale_returns : "exchange sale"

    sales {
        bigint id PK
        uuid client_uuid UK "idempotency key"
        string number UK "INV/PREFIX/REGISTER/YYMM/0001"
        bigint register_id FK
        bigint cash_shift_id FK
        bigint warehouse_id FK
        datetime sold_at "client time"
        date business_date "operational date, from the shift"
        bigint cashier_id
        string cashier_name
        string customer_name "optional free text, e.g. buyer name on receipt"
        decimal subtotal
        decimal discount_total "reserved, 0 in phase 1"
        decimal total
        decimal paid_total
        decimal change_amount
        enum status "completed, voided"
        enum return_status "none, partial, full"
        string void_reason
        bigint voided_by
        datetime voided_at
        int print_count
        string legacy_number "old system id"
        decimal legacy_unpaid_amount "info only: old credit balance, no receivable module in phase 1"
        boolean is_price_estimated "migrated rows"
    }
    sale_items {
        bigint id PK
        bigint sale_id FK
        bigint product_id FK
        bigint product_unit_id FK
        string product_name "snapshot"
        string unit_name "snapshot"
        decimal quantity
        decimal conversion_snapshot
        decimal base_quantity
        decimal unit_price "price at sale time"
        decimal cost_total "FIFO cost of consumed layers, set on posting"
        boolean is_cost_estimated "migrated rows or deficit layer"
        boolean is_manual_price
        decimal subtotal
    }
    sale_payments {
        bigint id PK
        bigint sale_id FK
        enum method "cash, transfer, qris, edc, return_credit"
        decimal amount
        string reference
    }
    sale_cancellations {
        bigint id PK
        uuid client_uuid UK
        bigint register_id FK
        bigint cash_shift_id FK
        bigint cashier_id
        string cashier_name
        datetime cancelled_at
        int item_count
        decimal total
        string reason
        json items_snapshot
    }
    sale_returns {
        bigint id PK
        string number UK
        bigint sale_id FK
        bigint register_id FK
        bigint cash_shift_id FK
        datetime returned_at
        enum resolution "refund, exchange"
        enum refund_method "cash, transfer, qris, edc"
        decimal credit_amount "value of returned items"
        decimal refund_amount "paid back to customer"
        bigint exchange_sale_id FK
        enum status "pending, completed, rejected"
        string reason
        bigint requested_by
        bigint approved_by
    }
    sale_return_items {
        bigint id PK
        bigint sale_return_id FK
        bigint sale_item_id FK
        bigint product_id FK
        bigint product_unit_id FK
        decimal quantity
        decimal base_quantity
        decimal unit_price "from original sale"
        decimal cost_total "cost of restored layers"
        decimal refund_subtotal
        enum disposition "resellable, dead_stock; kosong untuk retur baru (masuk gudang retur)"
        bigint destination_warehouse_id FK
        string condition_note
    }
```

### 6.5b DB Toko — d2. Surat jalan

```mermaid
erDiagram
    sales ||--o{ delivery_notes : "delivered via"
    delivery_notes ||--|{ delivery_note_items : "lines"
    sale_items ||--o{ delivery_note_items : "delivered as"
    delivery_notes ||--|{ delivery_note_sales : "carries goods of"
    sales ||--o{ delivery_note_sales : "has goods on"
    delivery_notes ||--o{ delivery_note_taken_items : "customer already took"
    sale_items ||--o{ delivery_note_taken_items : "taken at the store"

    delivery_notes {
        bigint id PK
        string number UK "SJ/MU/2610/0001"
        bigint sale_id FK "receipt that owns the note"
        date business_date
        enum status "draft, shipped, delivered, partially_delivered, returned, cancelled"
        string recipient_name
        string recipient_phone
        text recipient_address
        string driver_name "name snapshot of the driver chosen at Tandai Dikirim"
        string vehicle_number "not asked anymore, only on older notes"
        datetime shipped_at
        datetime completed_at
        text notes
        int print_count
        bigint created_by
        string created_by_name
    }
    delivery_note_items {
        bigint id PK
        bigint delivery_note_id FK
        bigint sale_item_id FK
        bigint product_id FK
        bigint product_unit_id FK
        string product_name "snapshot"
        string unit_name "snapshot"
        decimal quantity "to deliver, sale unit"
        decimal quantity_delivered
        decimal quantity_returned "info only, stock restored via sale return"
    }
    delivery_note_sales {
        bigint delivery_note_id PK, FK
        bigint sale_id PK, FK "every receipt with goods on the note, the owner included"
    }
    delivery_note_taken_items {
        bigint id PK
        bigint delivery_note_id FK
        bigint sale_item_id FK "unique together with delivery_note_id"
        decimal quantity "already taken by the customer at the store, not delivered"
    }
    drivers {
        bigint id PK
        string name UK
        boolean is_active
    }
```

> Surat jalan **tidak menulis** `stock_movements`: stok sudah berkurang saat nota. `quantity_returned` hanya penanda; barang kembali ke stok lewat **Retur** nota.
>
> `delivery_note_taken_items` mencatat barang yang **sudah dibawa pelanggan dari toko** sebelum surat jalan dibuat. Tabelnya terpisah dari `delivery_note_items` supaya isi surat jalan, cetakan, dan hasil pengiriman hanya memuat barang yang benar-benar diantar. Catatan ini ikut surat jalan yang membuatnya: dibatalkan berarti jumlahnya kembali menjadi sisa.

### 6.6 DB Toko — e. Shift, pengeluaran & tutup hari

```mermaid
erDiagram
    registers ||--o{ cash_shifts : "opens"
    cash_shifts ||--o{ expenses : "drawer expenses"
    expense_categories ||--o{ expenses : "classifies"

    registers {
        bigint id PK
        string code UK "used in receipt number"
        string name
        bigint warehouse_id FK
        int last_sale_sequence "server mirror"
        boolean is_active
    }
    cash_shifts {
        bigint id PK
        uuid client_uuid UK
        bigint register_id FK
        date business_date "date the shift was opened"
        bigint cashier_id "no FK, other database"
        string cashier_name
        datetime opened_at
        decimal opening_cash "drawer_left_cash of the last closed shift on the register, or typed in"
        string opening_cash_note "reason when it differs from the carried-over cash"
        datetime closed_at "empty while a counted shift waits for review"
        bigint closed_by "central user who counted the drawer"
        datetime counted_at
        decimal expected_cash "opening + cash sales + order deposits - cash refunds - void refunds - drawer expenses"
        decimal counted_cash
        decimal cash_difference
        decimal deposit_amount "counted cash minus drawer_left_cash"
        decimal drawer_left_cash "cash left in the drawer for the next shift"
        enum status "open, pending_review, closed"
        enum difference_status "none, pending_approval, approved, rejected"
        bigint difference_approved_by
        datetime difference_approved_at
        text closing_note
        text approval_note
    }
    expense_categories {
        bigint id PK
        string name UK
        boolean is_active
    }
    expenses {
        bigint id PK
        uuid client_uuid UK
        string number UK "PGL/MU/2610/0001"
        date business_date
        bigint cash_shift_id FK "required when source is drawer"
        bigint expense_category_id FK
        enum source "drawer, other"
        string description
        string paid_to
        decimal amount
        enum status "recorded, voided"
        string void_reason
        bigint created_by
        string created_by_name
        datetime created_at
    }
    daily_closings {
        bigint id PK
        date business_date UK
        enum status "closed, reopened"
        int shifts_count
        int sales_count
        decimal total_sales
        decimal sales_cash
        decimal sales_transfer
        decimal sales_qris
        decimal sales_edc
        decimal total_returns
        decimal refunds_cash
        decimal expenses_drawer
        decimal expenses_other
        decimal total_expected_cash
        decimal total_counted_cash
        decimal total_cash_difference
        decimal total_deposit
        text notes
        bigint closed_by
        datetime closed_at
        bigint reopened_by
        datetime reopened_at
        string reopen_reason
    }
```

### 6.7 DB Toko — f. Pendukung

```mermaid
erDiagram
    settings {
        string key PK "allow_negative_stock, receipt_header, receipt_footer, paper_size, lock_sales_during_opname, receiving_requires_approval, receiving_requires_purchase, large_variance_threshold"
        text value
    }
    document_sequences {
        string type PK "sale, purchase, goods_receipt, opname, transfer, return"
        bigint register_id PK "0 if not per register"
        string period PK "YYMM"
        int last_number
    }
```

> Catatan desain ERD:
> - **Laba per item** = `unit_price × quantity − cost_total` (`cost_total` = jumlah alokasi layer FIFO). Retur membalik laba sebesar modal layer yang dipulihkan. (`discount_total` disiapkan nol; diskon Fase 2.)
> - `stocks.quantity` selalu = SUM(`stock_movements.quantity`) per produk-gudang; ada `stock:rebuild` dan uji konsistensi terjadwal.
> - **Stok yang bisa dijual** = SUM `stocks` di gudang `sellable`. Gudang `dead_stock` tidak muncul di kasir tetapi dilaporkan.
> - **Kredit/hutang pelanggan ditunda ke Fase 2** (tidak ada tabel `customers`/piutang di Fase 1). Nota hanya menyimpan `customer_name` (teks, opsional).
> - Tidak ada `DELETE` fisik pada dokumen bertransaksi; koreksi lewat `cancelled`/`voided` + mutasi balik.

---

## 7. Spesifikasi per Fitur (Fase 1)

### 7.0 F0 — Fondasi: Akses, Master Toko, Audit

**Peran**
| Peran | Lingkup | Menu setelah login |
|---|---|---|
| Super Admin (`users.is_super_admin`) | Semua toko + pusat | **Dashboard Pusat**: tombol toko, Master Toko, **Cek Stok Barang**, User & Akses |
| Admin Toko (`admin`) | 1 toko | Langsung ke **Dashboard Toko** (semua menu toko) |
| Petugas Gudang (`warehouse`) | 1 toko | **Stok Opname** dan **Surat Jalan** (lihat + cetak). Bawaan: menghitung opname, **tanpa** posting selisih (posting tetap Admin Toko; Super Admin boleh memberinya izin posting) |
| Peran buatan Super Admin | 1 toko | Menu mengikuti izin yang dicentang di **Pusat → Peran & Izin** |
| Cashier (`cashier`) | 1 toko | **Layar Kasir saja**, tanpa sidebar. Riwayat shift ini, cetak ulang, ajukan void/retur, buka/tutup shift ada **di dalam** layar kasir |

**Peran & izin**
1. Peran adalah baris di tabel `roles`; izin (`permissions`, mis. `stock_opnames.count`, `delivery_notes.view`, `shifts.review`) ditentukan kode, satu izin per kemampuan yang dicek di server. `role_permissions` menyatakan izin tiap peran; `permission_user` memberi **izin tambahan** ke satu user di luar perannya. Izin efektif user di toko = izin perannya + izin tambahannya. Super Admin (`users.is_super_admin`) memegang semua izin dan tidak punya peran toko.
2. Super Admin membuat peran baru dan mengatur izinnya di **Pusat → Peran & Izin**. Peran bawaan (`admin`, `cashier`, `warehouse`) izinnya boleh diubah tetapi namanya tetap dan tidak bisa dihapus; peran yang masih dipakai user tidak bisa dihapus. Perubahan izin peran dan izin tambahan user tercatat di audit.
3. Setiap rute toko dijaga middleware `permission:...` (cukup salah satu izin yang disebut); menu dan tombol di layar mengikuti izin yang sama, tetapi yang menegakkan tetap server. Pengguna tanpa izin `dashboard.view` diarahkan ke halaman pertama yang izinnya dimiliki.
4. Izin bawaan: Admin Toko = semua; Kasir = `cashier.use`; Petugas Gudang = `stock_opnames.count` + `delivery_notes.view`. Izin baru ditambahkan lewat migrasi yang memasukkan barisnya ke `permissions` (tes memeriksa enum dan tabel sama).
4b. **Peran Accounting dan peran hanya-lihat (16 Des 2026):** peran bawaan *Accounting* hanya melihat: ia memegang izin untuk membuka semua halaman toko (dashboard, barang, stok, pembelian, penjualan, kas, semua laporan, pengaturan) dan **tidak** memegang `cashier.use` maupun izin yang bertindak (`sales.void`, `cod.receive`, `cod.approve`, `purchases.pay`, `goods_receipts.approve`, `stock_opnames.post`, `delivery_notes.manage`). Karena banyak izin halaman bernama *manage* (membuka halaman sekaligus mengubah), penguncinya adalah penanda `roles.is_read_only` yang bisa diatur di Pusat → Peran & Izin (sakelar *Hanya lihat*): permintaan yang mengubah data (POST/PUT/PATCH/DELETE) dari peran itu ditolak oleh middleware `BlockWritesForReadOnlyRole`, dengan pesan "Peran X hanya bisa melihat dan mengunduh" (toast untuk form, JSON 403 untuk permintaan fetch). Yang tetap boleh: semua halaman GET, meminta file Excel (rute `*.export`), dan menghapus daftar unduhannya sendiri. Super Admin tidak terpengaruh. Catatan: cetak ulang nota dan surat jalan ikut tertolak karena mencatat jumlah cetak.
5. **Setiap menu punya izinnya sendiri.** Menu di sidebar (beserta halamannya) dijaga izin yang khusus untuknya, tidak dipakai bersama menu lain, supaya satu peran bisa diberi satu menu tanpa ikut mendapat menu lain (contoh: Petugas Gudang boleh melihat stok tetapi tidak omzet dan laba). Menu baru berarti: satu case baru di enum `Permission`, migrasi yang memasukkan barisnya ke `permissions` dan memberikannya ke peran yang harus tetap punya akses (mis. Admin Toko), middleware `permission:` di rute-rutenya, dan syarat `can` pada item menunya. Sub-fitur di dalam satu menu (tombol, aksi) boleh punya izin tambahan.

**Matriks persetujuan**
| Tindakan | Siapa mengajukan | Siapa menyetujui |
|---|---|---|
| Batal transaksi **sebelum bayar** | Kasir | Tidak perlu (dicatat di `sale_cancellations`) |
| Void **sesudah bayar** (shift berjalan) | Kasir | Admin |
| Void **nota COD** yang belum diantar | Kasir / Admin | Tidak perlu (alasan wajib, tercatat pada nota) |
| Retur | Kasir / Admin | Admin (Admin boleh langsung) |
| Selisih kas saat tutup shift | Otomatis | Admin |
| Penerimaan barang | Gudang | Admin (opsional via pengaturan) |
| Posting opname | Gudang/Admin | Admin |

**Aturan**
1. Hanya Super Admin yang membuat/menonaktifkan toko, user, dan akses. Toko **tidak dapat dihapus** dari aplikasi.
2. Kebijakan MVP: user non-super-admin ditugaskan ke **tepat satu toko** (pivot `store_users` dipertahankan untuk kelak). Bila kelak >1 toko → pemilih toko.
3. **Penamaan toko:** `stores.code` = **snake_case dari nama toko** (huruf kecil, angka, underscore; 3–40 karakter; unik; tidak bisa diubah). Nama DB = `store_{code}` (di Hostinger otomatis diberi **prefiks akun**, mis. `u123456789_store_mitra_utama`, dan disimpan penuh di `stores.db_name`), URL = `/t/{code}/`. Contoh: "Mitra Utama" → `mitra_utama` → DB `store_mitra_utama`. Sistem mengusulkan kode dari nama (spasi → `_`, tanpa tanda baca) dan Super Admin boleh mengedit sebelum disimpan. Karena kode panjang, **nomor dokumen** memakai `stores.receipt_prefix` (singkat, mis. `MU`, bisa diubah) agar nota thermal tetap ringkas.
4. Perubahan skema lewat `tenants:migrate` dengan laporan per toko; `stores.schema_version` terlihat di Master Toko.
5. Otorisasi di **backend** (izin per peran + izin tambahan per user, lihat **Peran & izin**); uji otomatis isolasi toko A vs B dan akses per peran.
6. Pengaturan toko: nama/alamat/footer nota, ukuran kertas, izinkan stok minus, wajib approval penerimaan, ambang selisih besar opname, kunci penjualan saat opname, kelipatan pembulatan harga jual dan total nota (`selling_price_step`, bawaan 0 = tanpa pembulatan). (Tidak ada batas hari retur.)
7. **Register**: kode, nama, gudang jual; perangkat terdaftar bisa dicabut Admin.

**Edge case:** provisioning gagal → status `failed` + "Coba lagi" idempoten; akses dicabut saat login → request berikutnya 403 (offline: ditolak saat sinkron berikutnya).

---

### 7.1 F1 — Barang & Harga (per toko)

**Pembagian rilis (v0.8, D33)**
| Bagian | R1 (form barang sederhana) | R2 |
|---|---|---|
| Info barang | sku, nama, kategori, merek, stok minimum, aktif | — |
| Satuan | satuan dasar + satuan lain, **konversi** (dengan kalkulator konversi), boleh dijual, satuan default | boleh dibeli (terkait penerimaan) |
| Harga | **harga beli (modal) per satuan** (boleh berbeda tiap satuan; otomatis = modal dasar × konversi sampai diisi sendiri) dan **harga jual nominal per satuan** dengan **kolom margin dua arah** (aturan 13); **Ubah Harga Massal** (aturan 14); peringatan bila harga jual < modal | **Form Harga**: mode margin, pratinjau perubahan, persen untung (margin) per satuan |
| Histori | tidak ada layar; perubahan tercatat teknis di `audits` | **Histori perubahan harga jual/modal** (`price_histories`, tab Histori Harga, laporan), diisi awal dari `audits` |
| Detail barang | Ringkasan + Histori Stok | tab Histori Harga, daftar layer FIFO |
Aturan 2, 3, dan 5 di bawah (mode margin tersimpan, persen untung per satuan di Detail Barang, histori) berlaku **mulai R2**; aturan lain, termasuk aturan 12 sampai 14 (kalkulator konversi, margin dua arah di form, ubah harga massal), berlaku sejak R1.

**Layar:** Daftar Barang (dengan jendela Ubah Harga Massal, R1) · Form Barang (tab *Info*, *Satuan & Harga*) · Detail Barang (*Ringkasan*, *Histori Harga*, *Histori Stok*) · Master Kategori / Merek / Satuan / Supplier (semua milik toko) · Import Excel (barang + stok awal).

**Field barang:** `sku`, nama, kategori, merek (opsional), satuan dasar, stok minimum, aktif; per satuan: konversi, boleh dibeli, boleh dijual, mode harga (nominal/margin), nilai, harga jual, satuan default jual; harga beli terakhir (per satuan dasar).

**Aturan bisnis**
1. Tepat **1 satuan dasar** (`conversion_factor = 1`); konversi > 0, **maks 3 desimal**; semua satuan boleh berdesimal (kuantitas maks 3 desimal).
2. **Mode margin:** `selling_price = modal_satuan / (1 − margin_percent/100)`, `modal_satuan = product_units.cost_price`; `margin_percent` ≥ 0 dan < 100. Contoh: modal 72.875 dan margin 37,5 % → 116.600. **Tanpa pembulatan** (D16; kecuali toko mengisi kelipatan pembulatan), disimpan 2 desimal. Basis = **harga beli terakhir** (`cost_price`).
3. **Persen untung = margin** (dari harga jual) = `(harga jual − modal) / harga jual`, ditampilkan per satuan bersama nominal untung (A7). Untuk mode nominal, margin dihitung dari harga yang diketik.
4. Harga jual < modal → peringatan + konfirmasi.
5. `price_histories` append-only, otomatis tiap perubahan `cost_price`/`selling_price` (sumber: manual, penerimaan, hitung ulang, import); harga beli berubah → harga mode margin dihitung ulang (sumber `recalculation`).
6. **Satuan boleh dibeli / boleh dijual:** hanya satuan `is_purchasable` muncul di Penerimaan; hanya `is_sellable` di Kasir. Admin Toko mengubahnya di Form Harga (diaudit). Batasan: minimal 1 satuan jual & 1 satuan beli; satuan default jual harus boleh dijual; satuan yang dipakai di dokumen draft tidak boleh dimatikan.
7. Satuan terkunci setelah ada stok/transaksi; konversi boleh diubah (penjualan lama memakai `conversion_snapshot`) kecuali selama opname berjalan, pesanan pelanggan belum selesai, atau untuk kemasan utuh yang masih berstok; satuan yang pernah dipakai tidak bisa dihapus (hanya dimatikan lewat dua penanda di atas); barang yang punya stok atau pernah bertransaksi (termasuk masuk opname) tidak bisa dihapus, hanya dinonaktifkan. Barang yang belum punya stok maupun transaksi boleh dihapus permanen oleh Admin (SKU bisa dipakai lagi; kondisi terakhirnya tetap ada di `audits`).
8. `sku` unik per toko, dan form barang baru sudah mengisinya otomatis (prefiks nota toko + nomor berikutnya, mis. `MU3471`; boleh diubah). `barcode` opsional dan unik: diisi bila kemasan sudah punya barcode, bila kosong `sku` dipakai sebagai barcode. Scan di kasir mencocokkan `barcode` atau `sku` persis, barang masuk dalam satuan default jual; satuan lain dipilih kasir sesudahnya. Barcode barang tidak boleh sama dengan `sku` barang lain (dan sebaliknya). Stiker yang dicetak toko (butir 16) memuat barcode kemasan sebagai Code 39 (atau `sku` bila barcode kosong), dengan teks `sku` di bawahnya.
9. Import Excel (tombol *Mass Insert* di Daftar Barang, supaya tidak tertukar dengan tombol *Excel* yang mengunduh): template, validasi per baris, pratinjau sebelum simpan; histori sumber `import`. Dipakai juga untuk stok awal (`opening_balance`) dan migrasi. **Ekspor Excel** daftar barang (tombol Excel di Daftar Barang, izin `products.manage`; file dibuat di latar belakang dan diambil lewat entri Unduhan di sidebar, lihat *Unduhan Excel di latar belakang* di bagian laporan stok): semua halaman sesuai pencarian, filter, dan urutan yang tampil, dalam dua sheet: *Barang* (satu baris per barang: stok jual dan dead stock dalam satuan dasar, harga beli, satuan dan harga jual utama, status, kondisi) dan *Satuan & Harga* (satu baris per satuan: isi, harga beli, harga jual, dijual atau tidak).
10. Lintas toko dicocokkan lewat `sku` (4.3); "salin barang dari toko lain" = ekspor/import Excel (R2).
11. **Satuan** dikelola Admin Toko di **Pengaturan Toko** (kartu *Satuan*, sejak 3 Nov 2026 tidak lagi halaman sendiri; daftarnya punya kotak cari kode atau nama, urut dengan klik judul kolom kode, nama, atau dipakai, dan halaman 10, 25, 50, atau 100 satuan, diatur di server) (tambah, ubah nama atau kode, hapus) dan bisa ditambah lewat jendela "Tambah satuan baru" di Form Barang tanpa kehilangan isian form. Satuan di Form Barang hanya bisa dipilih dari yang sudah ada. Mengganti kode merambat ke semua barang dan dicatat di log aplikasi (kode lama, kode baru, pengguna), karena audit trail menyimpan id angka dan kode satuan adalah kunci teks; satuan yang dipakai barang tidak bisa dihapus.
12. **Kalkulator konversi (5 Nov 2026):** di kolom Konversi tiap satuan non dasar ada tombol *Hitung*. Isi kalimatnya dari salah satu sisi: "1 DUS = … KALENG" (konversi = angkanya) atau "1 KALENG = … DUS" (konversi = 1 ÷ angkanya), jadi tidak perlu menghitung 0,1 sendiri. Hasilnya diisikan ke kolom Konversi dan tetap tunduk pada maks 3 desimal; hasil yang tidak pas dalam 3 desimal (mis. 1 DUS = 12 PCS dilihat dari sisi DUS menjadi 0,083) diberi **peringatan** supaya satuan terkecil dijadikan satuan dasar, karena stok dihitung dalam satuan dasar. Tombol nonaktif untuk satuan yang terkunci.
13. **Margin dua arah di Form Barang (5 Nov 2026):** tiap satuan punya kolom *Margin (%)* di antara Modal dan Harga jual. Mengisi margin mengisi harga jual = `modal / (1 − margin%)` (margin dari harga jual, bukan markup; 0,01 sen terdekat, contoh modal 72.875 dan margin 37,5 % → 116.600); mengubah harga jual mengisi margin = `(harga jual − modal) / harga jual`; mengubah modal (termasuk modal satuan lain yang mengikuti modal dasar) **menjaga harga jual** dan menggeser margin. Margin 100 % atau lebih tidak punya harga dan ditandai merah; harga jual 0 mengosongkan margin. **Margin tidak disimpan** (tidak ada kolom `margin_percent` di R1): selalu dihitung dari modal dan harga jual; mode margin tersimpan yang ikut menghitung ulang harga saat modal berubah tetap R2.
14. **Ubah Harga Massal (5 Nov 2026, Admin):** bukan halaman sendiri: dikerjakan di **Daftar Barang** lewat centang di tiap baris dan tombol *Ubah Harga (N)* di bilah atas halaman (muncul setelah ada yang dicentang, supaya terjangkau tanpa menggulir kembali) yang membuka jendela, sehingga tidak berpindah halaman. **Memilih barang:** daftar yang sama dengan pencarian (nama, SKU) dan filter kategori, merek, status, dan kondisi; barang dicentang satu per satu, atau satu halaman sekaligus (centang di judul kolom), atau *Pilih semua N hasil* (jadi cukup menyaring kategori dan merek tertentu lalu memilih semuanya; daftar id-nya baru diminta ke server saat tombol diklik, tidak dikirim di setiap tampilan daftar). Centang bertahan saat mencari, menyaring, dan pindah halaman, dan dikosongkan setelah perubahan diterapkan. Paling banyak **500 barang** sekali ubah (diukur ±15 md per barang dengan jejak audit menyala, 200 barang ±3 detik, supaya tetap di dalam batas waktu satu request web; untuk lebih banyak, ubah per kategori atau merek). **Perubahan:** satuan yang diubah (semua, atau hanya satu satuan; **nominal Rp wajib memilih satu satuan** karena tambahan Rp yang sama tidak masuk akal untuk PCS dan DUS isi 12, ditolak di server bila kosong); *Harga beli (modal)* dengan persen (5 = naik 5 %, −3 = turun 3 %; harus lebih dari −100 %) nominal Rp (boleh negatif), atau **setarakan** ke satu harga tertentu (mis. 55.000, tidak boleh negatif; semua satuan yang diubah memakai angka itu, jadi batasi ke satu satuan bila harganya beda per satuan); *Harga jual* dengan persen, nominal Rp, **setarakan** (sama seperti modal), **atur margin** (0 sampai kurang dari 100 %, harga = modal ÷ (1 − margin)), atau **pertahankan margin sekarang** (harga baru = modal baru × harga lama ÷ modal lama; hanya berarti bila modal ikut diubah). Bila keduanya diubah, modal dihitung lebih dulu dan aturan margin memakai modal yang baru. Hitungan per satuan, tepat, dibulatkan ke 2 desimal saja (D16). **Pratinjau menyatu dengan jendela:** pengaturan di kiri dan pratinjau di kanan; pratinjau dihitung otomatis sesaat setelah isian lengkap atau diubah (nilai lama dan baru per satuan, 100 barang pertama yang berubah; total dihitung semua), dan *Terapkan* hanya aktif bila pratinjau yang tampil sesuai isian terakhir dan ada harga yang berubah, jadi yang diterapkan selalu yang sudah dilihat: pratinjau membawa sidik jari seluruh hasil hitungan (semua barang yang dipilih, bukan hanya 100 yang ditampilkan), dan saat menerapkan server menghitung ulang di bawah kunci lalu **menolak tanpa menyimpan apa pun** bila sidik jarinya beda (mis. admin lain mengubah harga di antaranya); jendela tetap terbuka dan pratinjau dihitung ulang supaya admin melihat angka barunya. Satuan yang tidak bisa diubah dengan benar **dilewati** beserta alasannya: modal atau harga jadi negatif atau melebihi batas kolom harga (13 digit sebelum koma), modal 0 untuk margin, modal atau harga 0 untuk mempertahankan margin (bila aturan harga jual gagal, modal satuan itu ikut tidak diubah dan alasannya menyebut hal itu); satuan yang tidak dijual tidak ikut perubahan harga jual. **Menerapkan:** hitungan diulang di server dalam satu transaksi dengan kunci baris barang (bukan angka dari pratinjau), tiap satuan disimpan lewat modelnya sehingga tercatat di `audits` (sumber isi awal `price_histories` di R2), modal satuan dasar ikut menjadi `products.cost_price`, dan barang yang berubah menaikkan `version` sehingga Form Barang yang sudah terbuka ditolak saat disimpan ("diubah orang lain"). Barang yang sudah dihapus di antara pilih dan terapkan menghentikan seluruh proses. Konversi dan satuan tidak disentuh. **Belum:** ubah massal atribut lain (kategori, merek, stok minimum, aktif), pengaturan satuan banyak per barang sekaligus, dan impor Excel harga.

15. **Kemasan utuh (dibangun, 5 Nov 2026, D35):** di Form Barang tiap satuan non dasar punya kotak *Utuh* (hanya satu per barang, harus bisa dijual). Contoh: kawat, MTR satuan dasar dan ROL = 100 MTR yang ditandai utuh; stok 400 MTR dengan 3 rol utuh dan dua sisa 50 MTR dibaca "3 ROL + 100 MTR", bukan "4 ROL", di daftar barang, kasir, opname, dan histori stok. **Menyalakan** tanda itu pada barang yang sudah punya stok mengisi rol utuh dengan tebakan = stok ÷ konversi dibulatkan ke bawah (opname berikutnya yang meluruskan); **mematikannya** mengosongkan hitungan. Satuan kemasan wajib bilangan bulat saat dijual dan saat dihitung opname. Aturan penjualan, void, dan retur ada di 7.5 butir 13, opname di 7.3 butir 22.
16. **Cetak Barcode (Admin):** barcode tidak disimpan; dibuat dari `sku` saat dicetak. Di **Daftar Barang** Admin mencentang barang (cara memilih sama dengan butir 14) lalu menekan tombol *Cetak Barcode (N)* di bilah atas, yang membuka jendela: satu baris per **barang** (bukan per satuan) dengan jumlah label per barang, **ukuran stok** label (bawaan 99 x 15 mm, untuk printer Argox CP-2140M), dan **label ke samping** (bawaan 3 label sejajar). Cetak berjalan dari jendela tersendiri. Isi label: nama barang di atas, barcode **Code 39** dari SKU, SKU di bawahnya; tanpa harga dan tanpa satuan. Batas: paling banyak **200 barang**, **500 label per barang**, dan **500 label** sekali cetak. SKU yang berisi karakter di luar jangkauan Code 39 (selain angka, huruf, spasi, dan `- . $ / + %`) **tidak bisa dicetak**. Hanya Admin.

**Detail barang — Histori Harga:** tab *Harga Beli* / *Harga Jual*: Tanggal · Lama → Baru · Δ% · Mode · Sumber · Oleh · Catatan (+ tautan dokumen). Ringkasan: harga beli terakhir, harga jual & **untung (margin) per satuan**. Daftar layer FIFO menyusul di R2.

**Histori Harga — dibangun 7 Des 2026** (bagian dari R2 yang tidak bergantung pada Form Harga):
1. **Tabel `price_histories`** di DB toko (6.2r), append-only dan tidak diaudit. Satu baris per perubahan satu harga dari satu satuan: harga beli (`purchase`) atau harga jual (`selling`), nilai lama dan baru, sumber, pelaku, dan salinan kode satuan dan nama pelaku supaya baris tetap terbaca setelah satuan dihapus atau pelaku diganti namanya. Bentuk tabelnya **sama dengan tabel yang dibuat migrasi penerimaan barang** di branch `feature/purchasing-flow` (kolom `type` dan `source` bertipe ENUM, `source` memuat `manual`, `goods_receipt`, `recalculation`, `import`, `migration`), ditambah satu kolom `unit_code`; migrasi mana pun yang berjalan lebih dulu membuat tabelnya, yang lain hanya menambah kolom. Menghapus satuan yang punya histori melepas tautannya (barisnya tetap, dengan `unit_code`), dan menghapus barang untuk selamanya ikut menghapus historinya.
2. **Ditulis oleh** `PriceHistoryService::recordChangesOf()`, dipanggil tepat setelah satuan disimpan dan di dalam transaksi yang sama: oleh **Form Barang** dan **Ubah Harga Massal**, keduanya bersumber `manual`; yang massal diberi catatan "Ubah harga massal", karena itu bukan dokumen dan tidak punya sumber sendiri. Hanya harga yang benar-benar berubah yang ditulis, dan satuan yang baru dibuat tidak punya harga lama, jadi **harga awal barang baru bukan sebuah perubahan**. Harga beli yang diset penerimaan barang dicatat per satuan dasar tanpa satuan (`product_unit_id` kosong); halaman menampilkan satuan dasar untuk baris itu. Fitur lain yang mengubah harga satuan (FIFO, satuan kembaran barang DG) harus memanggil layanan yang sama dengan sumbernya sendiri; sampai itu dibangun, perubahan dari jalur itu belum masuk histori.
3. **Isi awal dari `audits`** (migrasi toko `create_price_histories_table`, `PriceHistoryBackfill`): perubahan `cost_price` dan `selling_price` satuan yang tercatat di jejak audit disalin dengan waktu dan pelaku aslinya (nama dicari di DB pusat), semuanya bersumber `manual`, dan yang URL auditnya memuat `products/bulk-prices` diberi catatan "Ubah harga massal". Satuan yang sudah dihapus tidak punya barang untuk ditampilkan, jadi barisnya dilewati. Berjalan sekali, saat `tenants:migrate`, **hanya bila tabelnya dibuat oleh migrasi ini**: tabel yang sudah dibuat penerimaan barang berisi penerimaan, yang perubahan modalnya juga ada di jejak audit, jadi menyalinnya akan menghitungnya dua kali.
4. **Layar:** halaman *Histori Harga* per barang (`products/{barang}/price-history`, izin `products.manage`, Admin Toko): ringkasan harga beli, harga jual, dan untung per satuan, lalu dua tab *Harga Jual* dan *Harga Beli* berisi Tanggal · Satuan · Lama · Baru · Ubah (persen) · Sumber · Oleh, terbaru di atas, 25 per halaman. Dibuka dari ikon jam di tiap baris Daftar Barang dan dari tombol *Histori Harga* di Form Barang.
5. **Saat digabung dengan penerimaan barang** (`feature/purchasing-flow`): kedua branch membuat tabel yang sama, jadi pembuatan `price_histories` di migrasi penerimaan barang perlu dijaga dengan `Schema::hasTable` (atau dihapus dari sana), karena toko yang sudah memakai versi `main` sudah memilikinya. Berkas `PriceHistory`, `PriceHistorySource`, dan `PriceHistoryType` ada di kedua branch: ambil versi branch ini, yang memuat semua case dan model milik mereka ditambah `label()`, `column()`, dan `unit_code`.
6. **Belum:** mode harga margin yang tersimpan (kolom `price_mode`, `margin_percent`) dan karena itu kolom *Mode* serta sumber `recalculation`; kolom catatan dan tautan dokumen sudah ada di tabel tetapi belum ada yang mengisinya; laporan histori lintas barang; impor Excel yang mengubah harga (impor hanya membuat barang baru).

**Laporan Stok — tab Nilai stok dan daftar layer FIFO — dibangun 9 Des 2026** (izin `reports.view`, tanpa menu baru karena ini tab di Laporan Stok; sempat dijadikan menu sendiri dengan izin sendiri pada 15 Des 2026, lalu dikembalikan menjadi tab karena nilai persediaan tidak perlu dipisah dari laporan stok):
1. **Nilai persediaan** = jumlah (`remaining_quantity` × `unit_cost`) semua layer yang masih bersisa, dipecah menjadi bagian harga beli dan ongkos kirim (`purchase_cost`, `freight_cost`), bagian **estimasi** (layer `is_cost_estimated`: stok awal dan selisih lebih opname), dan nilai per jenis gudang (jual, dead stock, retur). Ini modal barang yang benar-benar ada di rak; tab *Posisi stok* tetap memakai harga beli terakhir dan hanya perkiraan.
2. **Tabel per barang:** isi layer, modal rata-rata, nilai, dan layer tertua; bisa dicari, difilter kategori, dan diurutkan. Dua kondisi bisa difilter lewat kartu atau pilihan: *Modal estimasi* dan *Layer tidak cocok*.
3. **Layer tidak cocok:** jumlah di layer seharusnya sama dengan stok (`stocks.quantity`) di tiap gudang. Barang yang berbeda di salah satu gudang ditandai dan dihitung, karena nilainya salah sebesar selisih itu. Penyebab yang diharapkan: stok negatif, atau stok yang ditulis tanpa layer. Menyamakannya lewat opname.
4. **Daftar layer per barang** (`reports/stock/valuation/{barang}`): layer dalam urutan diambil (tertua dulu) dengan tanggal masuk, gudang, sumber (jenis pergerakan yang membuatnya), jumlah awal dan sisa, harga beli, ongkir, modal, dan nilai sisa; yang sudah habis disembunyikan kecuali diminta. Di atasnya tabel per gudang yang membandingkan stok dengan isi layer.
5. **Excel (15 Des 2026):** tombol *Excel* di kanan atas tab (`reports/stock/valuation/export`, izin `reports.view`) mengunduh dua lembar: *Ringkasan* (nilai persediaan, harga beli, ongkos kirim, modal estimasi, nilai per jenis gudang, jumlah barang dan layer, barang yang layernya tidak cocok; seluruh toko, tidak terpengaruh filter) dan *Per barang* (SKU, barang, kategori, satuan, isi layer, stok, modal rata-rata, nilai, layer tertua, penanda *Sebagian estimasi* dan *Layer tidak cocok*, dengan baris *Jumlah* nilai di akhir). *Per barang* memuat semua halaman dengan pencarian, kategori, kondisi, dan urutan yang tampil di layar, dibaca lewat service dan resource yang sama dengan layar. Daftar layer per barang tidak ikut, karena layer semua barang sekaligus terlalu panjang; ia tetap di halaman barangnya.
6. **Perintah `php artisan stock:check-layers` (15 Des 2026):** memeriksa semua toko berstatus Aktif satu per satu (`$store->run`), per barang dan gudang membandingkan `stocks.quantity` dengan jumlah `remaining_quantity` layer (layer defisit negatif ikut dijumlah; stok tanpa layer dan layer tanpa baris stok sama-sama selisih), lalu mencetak tabel selisih tiap toko. **Hanya melaporkan, tidak memperbaiki** (penyamaan lewat stok opname). Kode keluar non-nol bila ada toko yang berselisih, dan juga bila ada toko yang databasenya tidak terjangkau (toko itu dicatat di log dan dilewati, toko lain tetap diperiksa), sebab pemeriksaan yang melewati satu toko belum membuktikan toko itu beres. Logikanya di `StockLayerConsistencyService`.
7. **Nilai per tanggal (15 Des 2026):** kolom *Nilai per tanggal* di atas tab (param `as_of`, hari sebelum hari ini; hari ini, hari depan, atau isian yang bukan tanggal berarti sekarang, seperti di tab Posisi stok) menampilkan seluruh tab, kartu, tabel, daftar layer per barang, dan Excel, sebagai keadaan **akhir hari itu**. Tidak ada salinan harian yang disimpan: tiap layer mengingat jumlah awalnya (`original_quantity`) dan setiap pengambilan atau pengembalian (`stock_layer_allocations`) beserta waktu pergerakannya, sehingga sisa layer pada suatu saat = jumlah awal − pengambilan + pengembalian sampai saat itu, hanya untuk layer yang sudah masuk (`entered_at`). Nilainya dihitung ulang dengan `StockValuationService::layersFrom()`, yang menggantikan tabel `stock_layers` dengan subquery bernama sama, jadi semua rumus tab ini (nilai, estimasi, pecahan gudang, layer tertua) tetap satu. Stok pembanding untuk penanda *Layer tidak cocok* adalah saldo `stock_movements` sampai akhir hari itu (`stocksFrom()`), bukan tabel `stocks` yang hanya tahu saldo sekarang. Batas: hanya sejak layer pertama (`first_layer_on`; sebelum itu tampil 0 disertai peringatan), dan tanggal yang pergerakannya pernah dikoreksi mundur (`moved_at` diubah) ikut berubah. Excel memuat baris *Posisi akhir hari* dan nama berkasnya memakai tanggal itu. Diukur pada toko dev (4.068 barang, 2.291 layer): ringkasan 0,17 detik, satu halaman tabel 0,3 detik.
8. **Belum:** cetak dan penjadwalan `stock:check-layers`.

**Daftar barang:** pencarian (nama/sku/barcode), filter kategori, merek, status, & kondisi (normal atau DG, butir 21 di 7.3), lencana DG, centang untuk ubah harga massal (butir 14) dan cetak barcode (butir 16), stok dalam satuan dasar dan dipecah satuan besar (mis. "7 DUS + 2 PAIL"), badge di bawah minimum.

**Edge case:** dua user edit harga bersamaan → optimistic locking; modal 0 + mode margin → harga 0 + peringatan; margin harga persen menghasilkan sen → ditampilkan apa adanya.

---

### 7.1b F2-0 — Pembelian dari Supplier — **R2**

**Tujuan:** mencatat **apa yang dibeli** dari supplier (nota pembelian/pesanan) terpisah dari **kedatangan fisik** (penerimaan, 7.2). Satu pembelian **diterima sekali** oleh gudang; satu kontainer bisa memuat banyak pembelian dari banyak supplier.

**Layar:** Daftar Pembelian (filter status, supplier, tanggal) · Form Pembelian · Detail (item, ekspedisi, status, penerimaan yang merujuk) · Laporan pembelian per supplier.

**Header:** nomor (`PB/{prefiks}/{YYMM}/{seq}`), supplier, **no. nota/invoice supplier**, tanggal pembelian, **ekspedisi** (opsional, dipilih dari master ekspedisi toko), **perkiraan tiba di ekspedisi** (`expected_date`, bukan tiba di toko), gudang tujuan default, catatan.
**Item:** barang, satuan (**hanya yang boleh dibeli**), qty pesan, **harga beli per satuan** → qty dasar, harga beli dasar, subtotal. Jumlah yang benar-benar diterima dicatat di penerimaan (7.2), bukan di baris pembelian.
**Status:** `draft → ordered → shipped → completed`, atau `cancelled`. Label: Draft · **Dipesan** · **Dikirim** · **Selesai** · Dibatalkan.

**Aturan bisnis**
1. Draft boleh diubah bebas; **`ordered`** (Dipesan) = pembelian dikonfirmasi (Admin), barang dan harga terkunci. **Konfirmasi tidak mensyaratkan pembayaran**: toko sering membayar belakangan, jadi pembayaran adalah langkah terpisah, **Tandai Dibayar**, yang bisa dilakukan kapan pun setelah nota dikonfirmasi (saat dipesan, dikirim, maupun selesai; tidak untuk draft dan nota dibatalkan). Nota yang sudah dikonfirmasi tetapi belum dibayar ditandai **Belum dibayar** di daftar (bisa difilter) dan di halaman nota. Nota yang semua barisnya berharga 0 (tidak ada tagihan) tidak punya pembayaran dan tidak pernah ditandai belum dibayar.
2. Pembelian **tidak mengubah stok, `cost_price`, maupun layer FIFO** — itu terjadi saat **penerimaan diposting** (stok baru ada ketika barang benar-benar datang).
3. **`shipped`** (Dikirim): barang sudah dibawa ekspedisi menuju toko (di jalan). Statusnya **terisi otomatis ketika tanggal berangkat pengiriman yang memuat nota itu diisi** (7.1c); **tidak ada tombol "tandai dikirim"**. Ini terjadi setelah barang sampai di ekspedisi (perkiraan tiba di ekspedisi, 7.1b header), bukan saat supplier menyerahkannya. **`completed`** (Selesai): terisi saat semua container yang memuat barang nota ini sudah diterima dan diposting oleh gudang (7.2 butir 8 dan 9).
4. Penerimaan merujuk **baris pembelian** (`goods_receipt_items.purchase_item_id`) dan **menerima seluruh nota sekali**: tidak ada diterima sebagian, tidak ada tutup sisa. Qty kurang atau rusak dicatat sebagai selisih di penerimaan (7.2 butir 12).
5. **Batal** hanya bila barang belum dikirim (`draft` atau `ordered`); sesudah `shipped` nota tidak bisa dibatalkan.
6. **Tidak ada kirim ulang (untuk sekarang):** barang yang kurang atau rusak selalu **direfund** (butir 8; 7.2 butir 12), tidak diganti dengan nota baru. Harga baris tetap boleh 0 (tidak boleh negatif), untuk barang gratis dari supplier.
7. Modal FIFO dan harga beli terakhir memakai **harga di pembelian** (dikonversi ke satuan dasar). Penerimaan tanpa pembelian tetap dimungkinkan dengan harga manual, kecuali pengaturan `receiving_requires_purchase` diaktifkan.
8. **Pembayaran** dicatat di nota itu sendiri (bukan tabel terpisah): `paid_date`, `paid_amount` (= total nota, selalu lunas), `payment_method` (`transfer`, `cash`, `other`), `payment_notes`, `paid_by`. Pembayaran **dicatat terpisah, tidak terhubung ke kas toko atau menu Pengeluaran**; bukti bayar memakai lampiran nota. Tanggal bayar tidak boleh di masa depan. Pembayaran selalu **lunas sekali bayar**: DP dan cicilan **tidak** termasuk, dan tanda dibayar yang sudah dicatat belum bisa dibatalkan. Tidak ada laporan utang usaha; yang tersedia hanya tanda dan filter Belum dibayar di daftar nota. Nota yang sudah dibayar lalu dibatalkan: pengembalian uang diurus di luar sistem (dialog pembatalan memberi peringatan). **Refund** barang kurang atau rusak (7.2 butir 12: nilai barang, ditambah ongkirnya bila kurang di ekspedisi atau rusak) hanya dicatat sebagai keputusan dan nominal, tanpa pencatatan uang masuk.
9. Peran: Admin membuat/konfirmasi/tandai dikirim; Warehouse hanya membaca dan menerima barang. **Tandai Dibayar memakai izin sendiri `purchases.pay`** (di atas `purchases.manage`), diberikan ke Admin Toko; Super Admin memegang semua izin. Konfirmasi nota cukup dengan `purchases.manage`.
10. **Ekspedisi** adalah master per toko (`carriers`: nama, telepon, alamat, **provinsi dan kota tempat barang diterima**, **estimasi lama kirim ke toko dalam hari** `transit_days`, catatan, aktif; kontak lebih dari satu di `carrier_contacts`: nama + telepon) dengan izin dan menu sendiri (`carriers.manage`, grup Pembelian). **Provinsi dan kota** (supplier: lokasinya; ekspedisi: tempat menerima barang) berupa **teks bebas opsional** dengan saran dari isian yang pernah dipakai; master provinsi/kota resmi belum ada dan bisa menyusul (pencocokan kota memakai teks apa adanya, tanpa membedakan huruf besar-kecil). **Default ekspedisi di nota:** memilih supplier otomatis memilih ekspedisi yang kotanya sama bila hanya ada satu; bila ada beberapa atau tidak ada, ekspedisi di kota itu tampil paling atas dan pilihan tetap bisa diganti ke ekspedisi kota lain. Seperti supplier, ekspedisi tidak dihapus, hanya dinonaktifkan; yang nonaktif tidak bisa dipilih di pembelian baru, tetapi tetap melekat di pembelian yang sudah memakainya.

---

### 7.1c F2-0b — Pengiriman Ekspedisi — **R2**

**Tujuan:** mencatat satu kali pengiriman beberapa nota pembelian lewat satu ekspedisi, beserta **packing list dari ekspedisi** (container, barang, dan biaya). Pengiriman tidak mengubah stok; barang diterima gudang per container (7.2).

**Layar:** Daftar Pengiriman (filter ekspedisi dan status; cari nomor, kapal, no. container) · Form Pengiriman · Detail (packing list per container dengan sub total, total biaya).

**Header:** nomor (`PG/{prefiks}/{YYMM}/{seq}`), **ekspedisi (wajib)**, kapal (opsional), **tanggal berangkat** (sesuai packing list), **estimasi sampai di toko** (opsional, diketik dari packing list atau ekspedisi; tidak boleh sebelum tanggal berangkat), catatan. Bila estimasi tidak diisi, perkiraan tiba di toko = tanggal berangkat + `transit_days` ekspedisi (hanya ditampilkan).
**Nota:** satu atau lebih nota pembelian berstatus `ordered` (sudah dikonfirmasi; boleh belum dibayar). **Satu nota hanya masuk satu pengiriman** (`purchases.shipment_id`). Nota dimuat dengan scan atau ketik nomor nota (atau nomor nota supplier); semua barang nota langsung muncul.
**Packing list:** satu baris per container dan per baris nota: **no. container**, **jumlah** (dalam satuan nota), dan **biaya** dari ekspedisi (harga kubikasi per baris, boleh 0). Satu baris nota bisa **terbagi ke beberapa container** (contoh: semen 1000 sak dengan 100 sak per container menjadi 10 baris). Isian awal tiap barang adalah seluruh jumlahnya di container terakhir yang dipakai, jadi tinggal mengisi no. container dan biaya.
**Status:** `draft → shipped` (+ `cancelled`).

**Aturan bisnis**
1. Pengiriman draft boleh diubah bebas (nota ditambah atau dikeluarkan, packing list diganti). Packing list diisi setelah dokumen dari ekspedisi ada; selama belum berangkat disimpan sebagai draft.
2. **Mengisi tanggal berangkat = berangkat:** pengiriman menjadi `shipped`, semua nota di dalamnya otomatis `shipped` (Dikirim) dan mengikuti ekspedisi pengiriman. Tidak ada tombol "tandai dikirim". Tanggal berangkat adalah yang tertera di packing list dan **boleh tanggal rencana di masa depan**, karena packing list terbit sebelum kapal berangkat.
3. **Syarat berangkat:** packing list terisi dan **setiap nota punya barang di container**. Jumlah di container **boleh kurang dari nota**, bila barang memang kurang sebelum masuk ekspedisi: kekurangannya dianggap **kurang dari supplier** dan direfund (7.2 butir 12), dan ditampilkan sebagai "Kurang dari nota" di form dan halaman detail. Jumlah di container **tidak boleh melebihi** nota, juga saat masih draft. Tiap baris wajib no. container dan biaya (boleh 0).
4. Nomor container disimpan seragam (huruf besar, spasi dirapikan); baris dengan container dan barang yang sama dijumlahkan.
5. Setelah berangkat, pengiriman terkunci dan tidak bisa dibatalkan. Pengiriman draft bisa dibatalkan (alasan wajib) dan notanya bebas lagi. Nota yang sudah masuk pengiriman tidak bisa dibatalkan; keluarkan dulu dari pengiriman.
6. Biaya per baris (`shipment_lines.freight_cost`, **opsional: kosong dianggap 0**, untuk barang yang ongkirnya tidak berarti dan sudah tertutup margin; **total ongkir container** (`shipment_containers.freight_total`) **wajib diisi** untuk setiap container di packing list (di form otomatis terisi jumlah ongkir barangnya dan boleh diubah bila tagihan ekspedisi lebih besar; nol diperbolehkan): sisa yang belum terisi di baris **tidak dibagi ke barang** (barang bermargin tipis akan tampak mahal) melainkan dicatat sebagai **pengeluaran kategori "Ongkir"** (sumber Lainnya, dibayar ke ekspedisi, satu pengeluaran per container, deskripsi "Sisa ongkir {no. pengiriman}, {container}") pada saat pengiriman disimpan sebagai berangkat (final), bertanggal hari itu; kategorinya dibuat otomatis saat pertama dipakai, dan pengeluaran ini **tetap dicatat walaupun hari itu sudah ditutup** (angka tutup hari yang sudah tersimpan tidak ikut berubah); total tidak boleh lebih kecil dari biaya barisnya, dan draf belum mencatat apa pun; laporan pembelian per supplier menampilkan jumlah ongkir notanya) adalah **dasar pembagian ongkir ke modal barang** (diputuskan, 7.2 butir 13): ekspedisi sudah menghitungnya per baris menurut volume, jadi tidak ada rumus pembagian sendiri.
7. **File packing list** (PDF, Excel, Word, atau foto; maksimal 10 MB per file dan 10 file per pengiriman) dilampirkan di pengiriman: saat membuat atau mengubah draft, atau kapan saja sesudahnya selama pengiriman belum dibatalkan. File disimpan di penyimpanan privat dan dibuka lewat rute yang memeriksa izin.
8. Izin: `shipments.manage`, Admin Toko saja.
9. **Sengaja tidak dicatat:** koli, ukuran, dan volume (m³) per baris; semuanya dilihat dari file packing list. Penerimaan per container dibangun di 7.2; halaman detail pengiriman menampilkan nomor dan status penerimaan tiap container.

---

### 7.2 F2a — Penerimaan Gudang (per Container, dari packing list) — **R2 (R1 memakai opname)** — **dibangun 27 Nov 2026**

**Menu:** *Penerimaan Gudang* di grup Pembelian (`/t/{kode}/goods-receipts`), izin `goods_receipts.manage` (Admin Toko dan Petugas Gudang). **Menyetujui** penerimaan (barang masuk stok), mengembalikannya ke draft, dan membatalkan yang sudah disetujui memakai izin sendiri `goods_receipts.approve` (bawaan: Admin Toko saja; toko bisa memberikannya ke peran lain, misalnya Admin Gudang yang ditambah Super Admin di Pusat → Peran & Izin).

**Layar:** Daftar Penerimaan (di atasnya kartu **Container menunggu diterima**, yaitu container dari pengiriman `shipped` yang belum punya penerimaan; tombol *Terima container*) · Form (cek barang) · Detail (hasil cek, modal, refund, tombol sesuai status). Halaman Pengiriman menampilkan nomor dan status penerimaan di tiap container.

**Header:** nomor `PN/{prefiks}/{YYMM}/{seq}`, **container** (satu container satu penerimaan; no. container, ekspedisi, kapal, dan tanggal berangkat ikut pengirimannya), **tanggal sampai** (tidak sebelum tanggal berangkat, tidak di masa depan), **gudang tujuan** (gudang jual yang aktif; bawaannya gudang tujuan nota pertama di container), catatan.
**Baris:** satu per baris packing list container itu, dalam satuan nota: *di packing list · diterima · rusak · kurang*. Isian awal = semua diterima, tidak ada yang rusak, jadi petugas hanya mengetik yang berbeda. Diterima + rusak tidak boleh melebihi isi packing list; **kurang = packing list − diterima − rusak** (hilang di ekspedisi).
**Dibangun lebih sempit dari rancangan awal (sengaja):** tidak ada blok supplier per penerimaan, tidak ada baris tanpa pembelian (maka pengaturan `receiving_requires_purchase` tidak ada), tidak ada biaya kontainer terpisah (ongkir sudah per baris di packing list), tidak ada waktu bongkar mulai/selesai, dan tidak ada status `unloading`. Harga selalu dari baris pembelian dan tidak bisa diubah di penerimaan.

**Status:** `draft → submitted → received` (+ `cancelled`). Petugas mengisi dan **mengajukan** (harus ada barang yang diterima atau rusak); yang berizin `goods_receipts.approve` **menyetujui** (= `received`, barang masuk stok) atau **mengembalikan ke draft**. Draft dan diajukan bisa **dibatalkan** dengan alasan (container bebas diterima lagi); yang sudah `received` dibatalkan lewat tombol terpisah yang memakai izin approve (butir 5).

**Aturan bisnis**
1. *(Rancangan awal tentang satu kontainer banyak supplier tidak berlaku: container adalah baris packing list, dan nota supplier berbeda tampil sebagai baris terpisah dengan nomor nota dan nama supplier.)*
2. Stok bertambah **hanya saat disetujui**, di gudang tujuan, lewat `StockService` dengan pergerakan `goods_receipt` (`reference` = penerimaan); qty rusak dan kurang tidak masuk stok. Persetujuan membuat **satu layer FIFO per baris** (`stock_layers`: `purchase_cost` = harga beli per satuan dasar dari baris pembelian, `freight_cost` = ongkir baris ÷ qty dasar yang dikirim, `entered_at` = waktu persetujuan) dan menyimpan angkanya di baris penerimaan. Barang berkemasan utuh yang dibeli dalam satuan kemasannya (ROL) menambah `intact_packs` sebanyak rol utuh yang diterima; selain itu hitungan rol menunggu opname berikutnya.
3. Modal baru (harga beli + ongkir per satuan dasar) menjadi `products.cost_price` (dan modal tiap satuan = modal dasar × konversi), counter `version` barang naik supaya form barang yang sedang terbuka ditolak, dan perubahannya ditulis ke `price_histories` (`source = goods_receipt`, per satuan dasar) bila berubah dari yang lama. Yang terakhir disetujui menang. Ringkasan *N barang berubah modal* tampil di halaman detail sebelum disetujui. Harga jual tidak diubah (belum ada mode margin di kode; hitung ulang harga persen menunggu Form Harga). Baris berharga 0 tidak bermasalah: modalnya ongkir ÷ qty, bukan 0.
4. Validasi tanggal: `departure_date ≤ arrival_date ≤ hari ini`.
5. Setelah `received` jumlahnya terkunci; koreksi = **batalkan penerimaan yang sudah disetujui** (izin approve, alasan wajib): pergerakan `goods_receipt_cancel` mengeluarkan barang dari **layer yang dibuat penerimaan itu** (bukan layer tertua), nota yang `completed` kembali `shipped`, dan container bisa diterima lagi. **Ditolak bila sebagian layer itu sudah terpakai** (terjual, atau dikurangi opname); gunakan opname. `cost_price` tidak dikembalikan otomatis; riwayat harganya menunjukkan perubahan itu dan harga bisa diatur lagi.
6. Persetujuan memakai izin sendiri (tiga langkah di atas), bukan pengaturan toko.
7. Total nilai barang diterima dan total refund tampil di detail (informasi).
8. **Penerimaan per container:** gudang menerima container satu per satu sesuai urutan bongkar, tidak harus bersamaan. Barang yang diterima adalah baris packing list container itu (nota, barang, jumlah), jadi satu baris nota yang terbagi ke beberapa container diterima bertahap. Harga/modal diambil dari baris pembelian (tidak bisa diubah di penerimaan; koreksi harga lewat pembelian baru sebelum dikirim).
9. **Nota tidak punya status diterima sebagian:** nota tetap `shipped` selama masih ada container yang memuat barangnya yang belum diterima, dan menjadi `completed` saat container terakhirnya diposting (7.1b). Pembatalan penerimaan mengembalikan nota ke `shipped`.
10. *(Dihapus: tidak ada baris tanpa pembelian, jadi tidak ada `receiving_requires_purchase`.)*
11. **Ekspedisi wajib** ada di pengiriman (7.1c, `shipments.carrier_id`) dan penerimaan container mengikutinya; nota pembelian sendiri boleh tanpa ekspedisi sampai masuk pengiriman.
12. **Pengecekan gudang dan refund:** gudang membandingkan barang yang datang dengan nota: qty diterima dan qty rusak per baris. Selisihnya **selalu direfund** (tidak ada kirim ulang untuk sekarang) dan nominalnya dicatat, menurut penyebabnya:
    - **Kurang dari supplier** (sudah kurang sebelum masuk ekspedisi, terlihat di pengiriman sebagai "Kurang dari nota", 7.1c butir 3): refund **nilai barangnya saja**, karena barang itu tidak pernah memakai ongkir.
    - **Kurang di ekspedisi** (ada di packing list tetapi tidak sampai): refund **nilai barang + ongkir barang itu** (ongkir per satuan × qty yang kurang, butir 13).
    - **Rusak:** refund **nilai barang + ongkir barang itu**, dan barang rusak tidak masuk stok (butir 2).
    Ongkir barang yang direfund tidak dibebankan ke barang yang baik dan tidak dicatat sebagai kerugian.
    **Dibangun:** nominalnya dihitung dan disimpan per baris penerimaan saat disetujui. `carrier_refund_amount` = (harga beli + ongkir per satuan dasar) × (kurang di ekspedisi + rusak, dalam satuan dasar). `supplier_shortage_quantity` dan `supplier_refund_amount` (qty × harga di nota, tanpa ongkir) ditulis di penerimaan yang menutup baris nota itu, yaitu container terakhir dari baris itu yang disetujui. Hanya dicatat dan tampil di detail penerimaan; tidak ada pencatatan uang masuk.
13. **Ongkir masuk modal (dibangun 27 Nov 2026):** modal per satuan dasar pada layer penerimaan = `base_unit_cost` pembelian + (`shipment_lines.freight_cost` baris itu ÷ qty dasar barisnya). Biaya per baris diambil apa adanya dari packing list (7.1c butir 6), tanpa rumus pembagian lain. Modal baru ini yang masuk layer FIFO, `cost_price`, dan rumus harga jual margin. Karena tiap penerimaan punya ongkir berbeda, modal tidak lagi bisa memakai "harga beli terakhir" saja: **FIFO per layer (D22) harus dibuat lebih dulu atau bersamaan**. Barang berharga 0 dari supplier tetap menerima ongkirnya, jadi modalnya ongkir ÷ qty, bukan 0. **Ongkir satuan:** dihitung dari jumlah yang dikirim (biaya baris ÷ qty baris), jadi tidak berubah walau ada barang rusak atau kurang di jalan; bagian ongkir barang itu (ongkir per satuan × qty) ikut direfund (butir 12), sehingga modal barang yang baik tetap harga beli + ongkir per satuan.

**Edge case:** barang belum ada → "Tambah barang cepat" langsung dari form (membuat barang di toko ini); draft menggantung → filter "draft > 7 hari".

---

### 7.3 F2b — Stok Opname — **R1 (satu-satunya cara mengatur/menambah stok selain transaksi)**

**Layar:** Daftar Opname · Form (header + tabel hitung) · Laporan Selisih.
**Header:** gudang, tanggal, **cakupan** (`category` = kategori dan/atau merek, `selected` = barang terpilih; **tidak ada cakupan semua barang**), kode alasan opname (`routine`, `stock_increase`, `opening_balance`; alasan tiap barang yang selisih dipilih per barang, butir 18).
**Alur:** buat (langsung berstatus menghitung, snapshot diambil saat dibuat; tidak ada draft dan tidak ada langkah mulai) → tambah barang & isi hitungan (boleh campur satuan, semua satuan) → selesai hitung → review → posting (Admin).

**Aturan bisnis**
1. Penjualan tetap berjalan; stok sistem saat posting = snapshot + mutasi sejak snapshot; selisih = fisik − stok sistem. Opsi "kunci penjualan saat opname".
2. Kosong ≠ 0; aksi eksplisit "tandai belum dihitung = 0".
3. Posting menulis `opname_adjustment` hanya untuk selisih ≠ 0; selisih besar (ambang pengaturan) wajib catatan. **Costing:** di **R1** nilai selisih = selisih × harga beli terakhir (estimasi); setelah FIFO (R2) selisih kurang mengonsumsi layer tertua (nilai kerugian = modal layer) dan selisih lebih membuat layer bermodal harga beli pembelian terbaru, atau `cost_price` bila belum pernah dibeli (`is_cost_estimated`).
4. Satu barang-gudang tidak boleh ada di dua opname aktif.
5. **Saldo awal migrasi:** opname berkode `opening_balance` yang menulis `opening_balance` (7.11).
6. ~~Opname parsial `inter_store_transfer` dipakai sebagai jembatan transfer antar-toko~~ Digantikan dokumen transfer antar-toko (7.4c, D37); alasan ini tidak lagi dipilih.
7. **R1 hanya opname:** tidak ada dokumen penerimaan/pembelian; barang yang datang dihitung lewat opname (cakupan *kategori & merek* atau *barang terpilih*) dan selisih positif menambah stok.
8. Harga beli **tidak** diubah dari opname; diisi manual di Form Harga (histori harga mencatatnya). Penerimaan yang menjadi sumber otomatis harga beli datang di R2.
9. Kode alasan opname yang bisa dipilih untuk opname baru: `routine` (**Opname Rutin**, cek berkala tanpa kejadian khusus), `opening_balance`, `stock_increase` (penambahan/barang datang). `stock_increase` **sementara tetap bisa dipilih** sampai penerimaan gudang lancar dan stok stabil; barang datang seharusnya lewat pembelian dan penerimaan gudang, dan setelah itu alasan ini direncanakan menjadi alasan lama. `damaged`, `lost`, `inter_store_transfer`, `correction` tidak lagi bisa dipilih (Rusak dan Hilang kini alasan per barang, butir 18) dan hanya tersisa di opname lama. **Import Excel hasil hitung** didukung (kolom sku, satuan, qty).
10. **Cara hitung di layar (dibangun):** satu barang dihitung dari satu atau beberapa baris satuan (mis. 5 DUS + 3 PAIL), dijumlahkan ke satuan dasar dan disimpan sebagai satu `counted_quantity`. Hitungan tersimpan ditampilkan kembali dalam satuan dasar.
11. **Barang yang belum dihitung dilewati saat posting** (stok tidak berubah). Tombol *Tandai yang belum dihitung = 0* adalah satu-satunya cara menjadikannya 0. *Selesai hitung* butuh minimal satu barang terhitung.
12. **Cakupan *kategori & merek*** (pilih kategori, merek, atau keduanya; minimal salah satu) membuat daftar barang saat opname **dibuat** (snapshot); barang yang sedang dipegang opname aktif lain di gudang yang sama dilewati dan jumlahnya diberitahukan, dan bila tidak ada barang yang cocok opname tidak jadi dibuat. Cakupan *barang terpilih*: daftar mulai kosong; barang ditambah/dihapus lewat pencarian selama menghitung. **Tambah barang sekaligus menghitung:** dialog *Tambah dan hitung barang* meminta jumlah bersama barangnya, dalam satu atau beberapa satuan (mis. 1 ROL + 200 MTR), lalu tetap terbuka untuk barang berikutnya, sehingga satu rak dihitung tanpa dua langkah per barang.
13. **Status:** menghitung → review → diposting; review boleh kembali ke menghitung; batal boleh sampai sebelum posting. **Batal saat masih menghitung menghapus opname permanen** beserta hitungannya (nomornya tidak dipakai lagi; stok tidak berubah karena belum ada yang diposting). **Batal saat review adalah soft delete:** status menjadi *dibatalkan* dan `deleted_at` terisi, sehingga opname tersembunyi dari daftar (hanya terlihat lewat filter status *Dibatalkan*) tetapi hitungannya tetap tersimpan sebagai catatan dan barangnya bebas lagi. Opname aktif = menghitung atau review. Status *draft* sudah dihapus (opname langsung berstatus menghitung); opname draft lama dihapus oleh migrasi 18 Nov 2026. Nomor dokumen `OPN/{prefix}/{yymm}/{urut 4 digit}` (urut per bulan dari tanggal opname, lewat `document_sequences`). Alasan `opening_balance` menulis pergerakan bertipe `opening_balance`, alasan lain `opname_adjustment`.
14. **Opname Rutin:** alasan `routine` adalah bawaan form. **Tidak ada opname semua barang** (tidak realistis untuk ribuan barang): cek rutin dilakukan per barang terpilih atau per kategori/merek. **Tidak ada tombol "semua sesuai sistem"**: setiap barang yang dicek harus diisi hitungannya satu per satu supaya petugas tetap teliti; bila semuanya cocok, posting tidak menulis pergerakan stok dan opname tercatat sebagai bukti cek.
15. **Mode jumlah datang (alasan `stock_increase`, Penambahan stok):** yang diisi adalah jumlah barang yang datang, bukan total di rak, dan jumlah itu **ditambahkan** ke stok saat posting (`variance` = jumlah yang diisi, `balance_after` = stok live + jumlah). Tampilan menjadi *Jumlah datang* dan *Stok setelah*; alasan lain tetap memakai total fisik. Karena yang ditambahkan hanya yang datang, penjualan antara pengisian dan posting tidak membuat salah hitung. Jumlah tidak boleh negatif (pengurangan memakai alasan Rusak/Hilang/Koreksi). Item yang dikosongkan dilewati.
16. **Pengaturan opname (dibangun, 3 Nov 2026, di Pengaturan Toko):** *Ambang selisih besar* (rupiah, kosong = tanpa batas): saat posting, barang yang selisihnya (selisih × harga beli terakhir) melebihi ambang wajib punya catatan di barisnya (kecuali opname *Stok awal* dan *Penambahan stok*, yang seluruh hitungannya memang selisih); kalau ada yang kosong posting ditolak dengan lima nama pertama dan jumlah sisanya, sebelum satu pun stok berubah, dengan petunjuk Hitung Ulang untuk mengisi catatan. Ambang berupa bilangan bulat rupiah dan lebih dari 0; kosong = tanpa batas. *Kunci penjualan barang yang sedang dihitung*: bila aktif, barang yang ada di opname berstatus Menghitung atau Review tidak bisa dijual di gudang itu (kasir menolak dengan pesan, dan tombol satuan barang itu nonaktif bertanda "sedang opname"); opname yang sudah diposting atau dibatalkan tidak mengunci. **Belum dibangun:** import Excel hasil hitung, dan laporan selisih terpisah (angka selisih dan nilai estimasi sudah tampil di halaman opname).
17. **Histori Stok (dibangun):** halaman `/stock-history` membaca `stock_movements` terbaru dulu, dengan filter barang (pencarian), gudang, dan rentang tanggal. Kolom: waktu, nomor dokumen (opname, nota, retur), barang, jenis, masuk, keluar, saldo setelahnya (satuan dasar), gudang. Semua perubahan stok wajib lewat `StockService` yang menulis `stocks` dan satu baris `stock_movements` sekaligus. **Stok barang pada satu tanggal:** bila barang dan tanggal *Sampai* sama-sama dipilih, kartu di atas tabel menjawab "stok barang X per tanggal Y (akhir hari)": jumlah semua catatan sampai akhir hari itu, dipisah gudang jual, dead stock, dan retur menunggu diperiksa, jadi barang yang tidak bergerak pada tanggal atau tahun itu tetap terjawab. Bila belum ada catatan sebelum tanggal itu, kartu tidak menulis 0 melainkan "stoknya tidak diketahui" beserta tanggal catatan pertama barang itu, karena buku stok baru dimulai saat toko memakai sistem (transaksi lama baru masuk lewat migrasi R2). Izinnya tetap `stock_history.view`. Ekspor Excel menyusul.
18. **Alasan selisih per barang (dibangun, 5 Nov 2026):** tiap barang yang selisih diberi alasan dari daftar milik toko: *Pembelian*, *Cek stok*, *Hilang*, *Rusak* (tabel `opname_reasons`). Admin menambah, mengganti nama, atau menonaktifkan alasan di **Pengaturan Toko** (kartu *Alasan selisih opname*); alasan tidak dihapus supaya opname lama tetap punya namanya. Keempat alasan bawaan tidak bisa dinonaktifkan dan *Rusak* selalu meminta keputusan barang rusak (butir 20); alasan yang ditambah Admin hanya dicatat. Alasan boleh dipilih sejak menghitung, dan dapat diubah di langkah review; alasan yang sudah dinonaktifkan tetap dipakai barang yang sudah memilihnya. Teks bebas lama menjadi **Catatan** per barang (kolom `note`); catatan itu yang diminta ambang selisih besar (butir 16). Alasan di form buat opname disederhanakan menjadi Opname Rutin, Penambahan stok, dan Stok awal (butir 9).
19. **Review selisih (dibangun, 5 Nov 2026):** pada **Opname Rutin**, sebelum posting setiap barang yang selisih wajib: (a) punya alasan, (b) bila alasannya Rusak, punya keputusan barang rusak, dan (c) ditandai **sudah direview** oleh Admin (kolom *Direview*; centang per barang atau tombol *Tandai yang lengkap di halaman ini sudah direview*). Centang hanya bisa bila alasan dan keputusan lengkap, dan dicentang otomatis begitu tindakan terakhir selesai: memilih alasan (alasan selain Rusak) atau menyimpan keputusan barang rusak yang lengkap; Admin tetap bisa melepasnya. Halaman memuat KPI *Selisih sudah direview* dan filter *Selisih belum direview*; perubahan disimpan dengan *Simpan Review* dan otomatis disimpan sebelum posting. Pemeriksaan diulang saat posting terhadap stok yang terkunci saat itu (penjualan di tengah review bisa mengubah selisih); bila ada yang belum lengkap, posting ditolak dengan daftar barangnya (paling banyak 5 nama) sebelum satu pun stok berubah. *Hitung ulang* menghapus semua tanda review (alasan dan keputusan tetap). Penambahan stok, Stok awal, dan opname lama (alasan opname yang tidak bisa dipilih lagi) tidak diminta review.
20. **Keputusan barang rusak (dibangun, 5 Nov 2026):** untuk alasan Rusak (hanya selisih kurang, dan hanya pada opname gudang jual: barang DG dibuat di gudang opname itu, jadi dari gudang dead stock atau retur tidak bisa dijual) Admin membagi jumlah yang kurang menjadi tiga bagian yang harus berjumlah pas dengan selisih, dalam satuan dasar: **dead stock** (barang yang sama pindah ke gudang dead stock, tidak dijual di kasir), **barang DG** (dijual sebagai barang baru berharga sendiri, butir 21; harga jual satuan dasar wajib diisi), dan **layak jual harga penuh** (ternyata tidak rusak, tetap di stok jual dan tidak diubah). Dialog menyediakan jalan pintas *Semua dead stock* dan *Semua layak jual penuh*, dan saat harga DG diisi menampilkan **harga jual asli dan modal** barang per satuan dasar sebagai acuan, serta margin dari harga yang diketik. Saat posting, **seluruh jumlah yang kurang** (mis. 8 rusak) keluar dari stok jual gudang opname dalam satu pergerakan, supaya Histori Stok menunjukkan semuanya sudah dicek; lalu dead stock bertambah di gudang dead stock, stok barang DG bertambah di gudang opname, dan yang layak jual penuh **kembali** ke stok jual dalam pergerakan sendiri bercatatan "layak jual penuh, kembali ke stok jual" (semuanya `opname_adjustment` dengan catatan alasan, catatan barang, dan tujuannya). Saldo akhir stok jual = hasil hitung + bagian layak jual penuh (mis. dihitung 7 dari 10 dan 3 layak jual penuh: rak akhir 10). `variance` di baris tetap selisih hasil hitung. Keputusan disimpan di baris (`dead_stock_quantity`, `damaged_goods_quantity`, `full_price_quantity`, `damaged_goods_price`) dan dibuang bila alasan diganti ke yang biasa. Bila barang DG-nya sudah ada, dialog menyebut namanya, SKU, dan **harga jualnya sekarang** per satuan dasar (dipakai sebagai isian awal; harga yang diisi menggantikannya). **Konfirmasi posting** meringkas barang rusak: per barang jumlah dead stock, barang DG (harga baru, harga asli, dan harga DG yang sudah ada bila beda), dan layak jual penuh, beserta **rugi** dan **loss profit**. Rugi dihitung dari harga beli: dead stock rugi sebesar harga beli × jumlah, barang DG rugi hanya bila harga DG di bawah harga beli, yaitu (harga beli − harga DG) × jumlah. Selisih harga yang masih di atas harga beli dihitung sebagai loss profit, juga pada barang yang rugi: dead stock (harga jual asli − harga beli) × jumlah, barang DG (harga jual asli − yang lebih besar antara harga DG dan harga beli) × jumlah. Layak jual penuh tidak rugi dan tidak loss profit. Enam barang pertama ditampilkan; total menghitung semuanya.
21. **Barang DG (dibangun, 5 Nov 2026):** dibuat saat posting dari keputusan DG, satu per barang asal (`products.is_damaged_goods`, `damaged_from_product_id`): nama "(DG) nama asli", SKU "SKU asli-DG", kategori, merek, satuan dasar, satuan dan konversi sama, modal sama. **Modal barang DG mengikuti modal barang asal setiap kali stok masuk** (R1 memakai harga beli terakhir tanpa lapisan per batch, jadi batch DG berikutnya tidak masuk dengan modal lama); modal barang DG yang diubah sendiri di Form Barang tertimpa pada batch berikutnya. Admin mengisi harga jual satuan dasar; satuan lain yang dijual mengikuti harga itu dikali konversinya. Bila barang DG-nya sudah ada, dipakai lagi (stok bertambah, dan harganya disesuaikan bila beda). Ditolak (saat memutuskan dan lagi saat posting) bila SKU DG sudah dipakai barang lain, atau barang itu sendiri sudah barang DG (barang DG hanya bisa ke dead stock atau layak jual penuh). Gagalnya posting tidak meninggalkan barang DG (satu transaksi). Setelah itu barang DG adalah barang biasa: dijual di kasir, diubah di Form Barang, dan bisa dihitung di opname. **Daftar Barang** punya filter *Kondisi* (semua, normal, DG) dan lencana DG. **Belum:** opname tidak otomatis menyarankan harga DG, dan DG tidak dikembalikan menjadi barang normal.
22. **Opname barang berkemasan utuh (dibangun, 5 Nov 2026, D35):** barang yang punya satuan `is_sealed_pack` dihitung dengan dua kelompok: yang masih utuh ditulis dalam satuan kemasan (3 ROL), sisa potongan dalam satuan lebih kecil (100 MTR). Hitungan menyimpan `counted_quantity` (400) **dan** `counted_packs` (3); jumlah satuan kemasan harus bilangan bulat, dan hitungan tersimpan ditampilkan kembali terpisah (3 ROL + 100 MTR) supaya menyimpan ulang tidak menghilangkan rol utuhnya. Saat posting rol utuh di rak menjadi yang dihitung (untuk mode *jumlah datang*, ditambah). **Selisih rol utuh saja** (total meter sama, tetapi rol utuhnya beda) tetap ditulis sebagai pergerakan `opname_adjustment` berjumlah 0 dengan `pack_change`, tanpa butuh alasan atau review karena selisih meternya nol. Bila hitungannya dibuat sebelum barang itu berkemasan utuh (`counted_packs` kosong), rol utuh dipertahankan sejauh stok baru masih memuatnya. Pada barang rusak, perubahan rol utuh ditulis di pergerakan pertama (barang keluar dari rak).

---

### 7.4 F2c — Transfer Antar-Gudang — **ditunda ke backlog (D37)**

**Layar:** Daftar Transfer · Form (asal, tujuan, barang/satuan/qty).
**Aturan:** (1) asal ≠ tujuan; (2) stok asal cukup; (3) posting = satu transaksi DB menulis `transfer_out` + `transfer_in`, update `stocks` kedua gudang, dan **memindahkan layer FIFO** (modal dan `entered_at` tetap); (4) terkunci setelah `posted`, koreksi via transfer balik atau `cancelled` dengan mutasi balik; (5) dipakai memindah dead stock ke gudang jual (dijual lagi).

---

### 7.4b F2d — Cek Stok Barang di Semua Toko (Master/Pusat) — **ditunda ke backlog (D37)**

*Ditunda 4 Des 2026.* Orang toko saling menghubungi lewat telepon atau chat untuk menanyakan barang. Transfer Antar-Toko (7.4c) hanya membaca daftar barang dan stok mentah gudang jual toko pemberi di form permintaan (8 Des 2026), bukan layar cek stok per toko. Rancangan awalnya (4.8): query langsung ke DB tiap toko, hanya Super Admin, hasil per toko × gudang. Sempat dirancang sebagai menu *Stok Toko Lain* untuk orang toko (3 Des 2026) lalu dibatalkan. Dibuka lagi bila diperlukan.

---

### 7.4c F2e — Transfer Antar-Toko — **R2, dikerjakan lebih dulu (D37)**

*Rancangan 3 Des 2026, direvisi 4 Des 2026, **dibangun 4 Des 2026** sebagai "kirim langsung", lalu **diubah menjadi berbasis permintaan 4 Des 2026**, dan **8 Des 2026 cara memilih barangnya dibalik**: peminta memilih dari daftar barang pemberi, lalu mencocokkannya dengan barang sendiri saat menerima (alur di bawah): `StockTransferService` (dokumen pusat) dan `StockTransferStockPoster` (mutasi stok toko), halaman *Transfer Antar Toko*, surat permintaan dan surat jalan cetak, dan kolom *Transfer* di laporan Pergerakan. Satu hal berbeda dari rancangan: modelnya tidak `Auditable` (lihat 6.1b).* Alurnya di BPMN-6b (5.7b), tabelnya di 6.1b. Ringkasan yang bisa dibaca sendiri: [analisis-transfer-antar-toko.md](analisis-transfer-antar-toko.md).

**Revisi 4 Des 2026 (komentar pemakai toko):** tidak ada pemetaan barang (`store_product_links` dibatalkan) dan tidak ada layar cek stok toko lain. Sku dan nama barang yang sama memang berbeda antar toko, dan itu **sengaja diterima**: pemakai toko ingin saling menghubungi toko pemilik barang (untuk menanyakan apakah bisa diambil) sebelum barang berpindah, bukan mengandalkan sistem mencocokkan atau menampilkan stok toko lain.

**Revisi 4 Des 2026 (alur permintaan):** transfer dimulai oleh toko yang **butuh** barang, bukan oleh toko yang mengirim. Peminta membuat permintaan dan mencetak surat permintaan; pemberi mengonfirmasi, memeriksa barang, boleh menambah barang pengganti, lalu mengirim dengan surat jalan baru; peminta mengecek barang yang datang. Percakapan soal barang yang kosong atau penggantinya tetap **di luar sistem**; sistem hanya mencatat hasilnya. Sistem tidak mengunci stok pemberi selama menunggu.

**Revisi 8 Des 2026 (barang dipilih dari daftar barang pemberi):** peminta tidak lagi menulis barangnya sendiri. Contoh: Tamir butuh cat merek ABC, tetapi toko tujuan hanya punya DEF; Tamir memilih DEF dari daftar barang toko tujuan, pemberi menyiapkan DEF, dan saat barang tiba Tamir mencocokkan DEF dengan barang yang sudah ada di tokonya atau membuatnya sebagai barang baru. Akibatnya pemberi tidak perlu memasangkan barang lagi, dan risiko salah pasang hanya tinggal di sisi peminta saat menerima. Daftar barang pemberi dibaca lewat **koneksi baca sementara** yang dibentuk dari `stores.db_*` pemberi (tanpa mengganti koneksi bawaan, cache, atau session toko yang terbuka), hanya untuk barang aktif (nama, sku, barcode, merek, satuan) dan hanya baca; **tanpa modal**.

**Revisi 8 Des 2026 (stok pemberi ikut tampil):** form permintaan juga menampilkan **stok mentah** gudang jual (Main Warehouse) pemberi di samping tiap barang, di hasil pencarian dan di baris terpilih ("Stok di toko tujuan ..."). Stok dibaca di query dan koneksi baca sementara yang sama dengan daftar barang (maksimal 20 baris per pencarian, satu sub-query tambahan pada `stocks`), jadi biayanya kecil. Angkanya **tidak dikurangi pesanan Inden** dan hanya petunjuk memilih toko dan barang: pemberi tetap yang menentukan saat Kirim, dan cek stok di sana tidak berubah. Barang tanpa stok tampil paling akhir. Modal tetap tidak pernah dibaca. Ini bukan layar cek stok per toko: D21, 4.8, dan 7.4b tetap ditunda, dan tidak ada tabel pemetaan atau alias barang.

**Layar** (toko, grup menu *Stok*, satu menu *Transfer Antar Toko* dengan dua tab): **Permintaan Saya** (yang diminta toko ini dari toko lain; lencana = kiriman yang menunggu diterima; tombol *Buat Permintaan*) dan **Permintaan Masuk** (yang diminta toko lain dari toko ini; lencana = permintaan yang menunggu disiapkan atau dikirim). Keduanya punya filter status, tanggal, dan cari nomor. Lencana pada menu = jumlah keduanya. Detail dokumen memuat tombol sesuai status dan izin: *Konfirmasi*, *Tolak*, *Batalkan*, *Lanjutkan* (bila terhenti), form *Siapkan barang*, form *Terima barang*, dan cetak *Surat Permintaan* serta *Surat Jalan*.

**Hubungan dengan Penerimaan Gudang** (pembelian, branch `feature/purchasing-flow`): dokumen dan layarnya **dipisah**, karena logikanya berbeda (packing list, persetujuan, dan layer FIFO di pembelian; permintaan antar toko dan konfirmasi langsung di transfer). Setelah branch itu digabung, kartu *menunggu diterima* di Penerimaan Gudang juga menampilkan jumlah kiriman transfer yang menunggu, dengan tautan ke tab *Permintaan Saya*, tanpa menggabungkan kodenya.

**Aturan:**
1. **Alur dan status.** `requested` (**Diminta**) → `prepared` (**Disiapkan**) → `sent` (**Dikirim**: stok pemberi sudah keluar) → `received` (**Diterima**: stok peminta sudah masuk). Dua akhir lain: `cancelled` (**Dibatalkan**: peminta menarik permintaan selagi Diminta, atau pemberi membatalkan kiriman) dan `rejected` (**Ditolak**: pemberi menolak sebelum mengirim). Peminta = toko yang butuh (`to_store_id`, yang juga menerima); pemberi = toko yang punya barang (`from_store_id`, yang menyiapkan dan mengirim). Kolom `pending_action` (`send`, `receive`, `cancel`) menandai langkah yang menyentuh stok dan sedang berjalan atau terhenti di tengah (jaringan atau DB toko mati), dengan tombol *Lanjutkan*.
2. **Urutan penulisan** (dua DB tidak bisa satu transaksi). Langkah yang tidak menyentuh stok (meminta, konfirmasi, simpan persiapan, tolak, tarik permintaan) cukup satu penulisan ke dokumen pusat; `UPDATE` bersyarat pada status dan `pending_action` memutuskan dua permintaan yang datang bersamaan. Langkah yang menyentuh stok (kirim, terima, batal kiriman): (a) pusat **mengklaim** dokumen dengan `UPDATE` bersyarat, sehingga dua klik tidak menjalankan langkah yang sama dua kali; (b) toko menulis mutasinya dalam satu transaksi tokonya sendiri, **idempoten** (sebelum menulis, cek apakah mutasi dengan tipe dan rujukan dokumen itu sudah ada per barang); (c) pusat menutup langkah (status baru, `pending_action` dikosongkan). Langkah yang terhenti aman diulang. Tiap sisi hanya menulis ke DB tokonya: pemberi di halaman toko pemberi, peminta di halaman toko peminta, jadi tidak ada penulisan lintas DB dalam satu permintaan.
3. **Meminta.** Peminta memilih **toko yang dimintai** (toko aktif mana saja, bukan toko sendiri) dan barang dari **daftar barang toko itu** (cari nama, sku, barcode, atau merek; paling banyak 20 hasil, pencarian ditunda sebentar setelah berhenti mengetik), dengan satuan dan jumlah. Baris menyimpan snapshot id, sku, nama, barcode, dan satuan dasar barang pemberi, serta jumlah diminta (dalam satuan yang dipilih dan dalam satuan dasar). Daftar dibaca lewat koneksi baca sementara ke DB pemberi (satu koneksi MySQL singkat per pencarian, ditutup di akhir pembacaan); bila DB pemberi tidak terjangkau, permintaan tidak bisa dibuat dan form menampilkan pesan. Yang dibaca barang (nama, sku, merek, satuan) beserta **stok mentah gudang jual** pemberi (tampil di hasil pencarian dan di baris terpilih, barang tanpa stok paling akhir; **tidak dikurangi pesanan Inden**, hanya petunjuk karena pemberi tetap yang menentukan saat Kirim), **tanpa modal**. Surat Permintaan bisa dicetak sejak saat ini. Peminta bisa **membatalkan** permintaannya (alasan wajib) selama masih Diminta; setelah pemberi mengonfirmasi, pembatalan lewat pemberi (menolak).
4. **Konfirmasi dan menyiapkan.** Admin Toko atau Petugas Gudang pemberi menekan *Konfirmasi*, status jadi Disiapkan. Pada status ini, per baris permintaan, barangnya sudah barang pemberi (yang dipilih peminta), jadi pemberi **tidak memasangkan barang lagi**: ia hanya mengisi satuan dan jumlah yang bisa dikirim, boleh lebih kecil dari yang diminta, dan **0** untuk yang tidak bisa dipenuhi (barisnya dan barangnya tetap tercatat di dokumen). Pemberi boleh **menambah baris pengganti** (barang miliknya yang tidak diminta; barang aktif). *Simpan* boleh diulang sampai dikirim, dan tiap simpan menggantikan baris pengganti sebelumnya. Satu barang tidak boleh dipakai dua baris yang dikirim. Membicarakan barang yang kosong atau penggantinya dengan peminta dilakukan **di luar sistem** (telepon atau chat). Pemberi bisa **menolak** (alasan wajib) selama Diminta atau Disiapkan.
5. **Kirim** oleh Admin Toko pemberi (`stock_transfers.manage`): menyimpan baris lalu mengurangi stok. Validasi: minimal satu baris dengan jumlah di atas nol; stok jual (Main Warehouse) cukup, dengan baris stok dikunci urut menurut barang seperti penjualan; **kemasan utuh yang disisihkan pesanan (Inden) tidak ikut**, dan satuan kemasan hanya mengambil rol utuh (aturan `SealedPackStock`, D35). Stok minus tidak dibuat. Stok **tidak dikunci** saat Disiapkan, jadi barang bisa terjual di kasir sebelum dikirim; sistem menolak kirim bila stok tidak cukup dan pemberi menyesuaikan jumlahnya. Bila rak sudah tidak cukup saat mutasi ditulis, klaim dilepas (status kembali Disiapkan, `pending_action` kosong) supaya baris bisa diubah. Surat Jalan memuat hanya baris yang terkirim, dengan nama barang pemberi.
6. **Terima: peminta mengecek dan mencocokkan.** Tiap baris yang terkirim (yang diminta maupun pengganti) dicocokkan peminta dengan **barang tokonya sendiri** (aktif, **satuan dasar sama**; satu barang untuk satu baris). Form terima mulai dari **saran**: barang aktif peminta dengan **nama yang persis sama** (huruf besar-kecil diabaikan) dan satuan dasar sama; bila tidak ada, yang **barcodenya sama** dengan snapshot `from_barcode`; bila tidak ada, kosong. **Sku tidak pernah dibandingkan**, karena tiap toko menomori barangnya sendiri. Saran satu barang hanya untuk satu baris, dan semua saran bisa diganti atau dikosongkan. Barang yang belum ada di toko peminta dibuat langsung dari barisnya lewat tombol *Barang baru*: dialog berisi nama, SKU, kategori (pilih atau ketik baru), harga beli dan harga jual per satuan dasar kiriman, dan barangnya langsung terpilih di baris itu; hanya untuk yang juga berizin `products.manage` (Admin Toko), dan satuan dasarnya harus sudah ada di toko; barang itu hanya punya satuan dasar, satuan lain, barcode, dan merek dilengkapi di Daftar Barang. Per baris yang terkirim peminta mengisi **jumlah diterima** (bawaan = jumlah kirim, satuan dipilih dari satuan barang itu); baris yang tidak dikirim (0) tidak perlu diisi. Jumlah yang berbeda dari kiriman **wajib diberi catatan** dan menandai dokumen `has_variance`. Stok masuk ke **Main Warehouse** sebesar jumlah diterima (`transfer_in`). Kemasan utuh ikut bila barang itu punya satuan kemasan dengan konversi yang sama, paling banyak sebanyak jumlah diterima memuatnya; bila tidak, seluruhnya eceran. Selisih **tidak dikoreksi otomatis** di pemberi: Admin memutuskannya (mis. opname di toko pemberi), dan daftar bisa disaring menurut status.
7. **Batal kiriman** hanya selama `sent` (belum diterima), oleh pemberi (`stock_transfers.manage`), dengan alasan wajib; stok pemberi dikembalikan lewat `transfer_cancel`. Peminta yang menolak barang menghubungi pemberi untuk membatalkan. Kesalahan yang baru ketahuan setelah `received` diselesaikan lewat transfer balik: permintaan baru dari toko yang tadinya pemberi.
8. **Harga dan modal.** Baris dokumen mencatat **harga jual** satuan default barang pemberi (`selling_price` dan `selling_price_unit_code`) saat disiapkan, sebagai informasi bagi peminta saat menentukan harga jualnya sendiri (diputuskan 4 Des 2026). **Modal pemberi tidak dicatat dan tidak ditampilkan** ke toko peminta. Modal toko peminta **tidak diubah otomatis** (di `main` modal masih harga beli terakhir per toko, D6); bila barang yang diterima belum punya harga beli, nilai stok dan laba barang itu nol sampai diisi. Saat FIFO dari branch pembelian digabung, layer di toko peminta butuh modal pemberi (sumber `transfer_in`, modal dan `entered_at` tetap, 4.9 butir 4): kolom modal ditambahkan saat itu lewat migrasi dan tetap tidak ditampilkan ke peminta.
9. **Hak akses** (menu *Transfer Antar Toko* tampil bila punya salah satu izin ini, dan kedua tab selalu tampil; daftar dan detail dibatasi ke toko peminta atau pemberi dokumen, toko lain mendapat 404). Tanpa izin baru: dua izin yang sudah ada, labelnya diperbarui lewat migrasi. `stock_transfers.receive` (*minta, siapkan, dan terima barang*) bawaan **Admin Toko dan Petugas Gudang**: membuat permintaan, menarik permintaan, mengonfirmasi dan menyimpan persiapan, menolak, dan menerima. `stock_transfers.manage` (*kirim barang dan batalkan kiriman*) bawaan **Admin Toko**: mengirim dan membatalkan kiriman. Peran lain diatur Super Admin lewat Peran & Izin.
10. **Dampak ke laporan dan histori.** Laporan Stok → *Pergerakan* mendapat kolom **Transfer** (`transfer_out` + `transfer_in` + `transfer_cancel`, bertanda); tanpa kolom ini rumus awal + terjual + void + retur + opname = akhir tidak lagi menutup. Histori Stok menampilkan "Transfer ke {toko}" atau "Transfer dari {toko}" dengan nomor dokumen sebagai tautan. Transfer bukan penjualan: tidak masuk omzet atau laba. Laporan selisih opname tidak lagi tercemar barang yang dikirim ke toko lain.
11. **Satu-satunya pembacaan DB toko lain: daftar barang pemberi beserta stok mentah gudang jualnya** (diubah 8 Des 2026; sebelumnya tidak ada pembacaan lintas DB sama sekali). Hanya baca, hanya barang aktif (stok ikut dibaca di query yang sama, tanpa modal), lewat koneksi sementara yang dibentuk dari `stores.db_*` pemberi dan ditutup di akhir pembacaan; tenancy tidak pernah diinisialisasi untuk toko pemberi, jadi koneksi bawaan, cache, dan session tetap milik toko yang terbuka. Terjadi hanya di form *Buat Permintaan* (jarang, bukan jalur kasir) dan saat permintaan disimpan (barang dan satuannya diperiksa ulang di DB pemberi). Penulisan tetap hanya ke DB toko sendiri, dan dokumen ada di DB pusat. Layar cek stok per toko tetap tidak ada.
12. **Nomor dokumen:** `TRF/{prefiks toko peminta}/{yymm}/{urut}`; satu nomor dipakai Surat Permintaan dan Surat Jalan. Urutan per prefiks dan bulan disimpan di tabel urutan milik pusat, karena `document_sequences` yang ada milik tiap toko.
13. **Cetak.** Kedua kertas **berbentuk dan berjalur sama dengan surat jalan penjualan** (7.6): form 9,5 × 5,5 inci, teks ESC/P lewat QZ Tray ke printer *Surat Jalan* di Pengaturan toko yang mencetak, dan dialog cetak browser bila QZ Tray tidak dipakai atau gagal. Keduanya memakai lembar surat jalan yang sama, tanpa nomor nota (transfer bukan penjualan) dan tanpa alamat pengantaran, dengan keterangan di kop. *Surat Permintaan* (sejak Diminta): kop toko peminta, keterangan "PERMINTAAN PENGIRIMAN", "Kepada" toko pemberi, baris barang (nama barang pemberi) dan satuan menurut pilihan peminta, kolom cek, catatan, dan dua tanda tangan (peminta, pemberi). *Surat Jalan* (sejak Dikirim): kop toko pemberi, keterangan "TRANSFER ANTAR TOKO", penerima toko peminta (nama dan telepon), tanggal kirim, baris barang menurut pemberi (satuan yang diketik), kolom cek, catatan, dan empat tanda tangan seperti surat jalan lama. Keduanya dibuka dari tombol di detail dokumen dan boleh diulang oleh kedua toko; tidak ada hitungan cetak.
14. **Belum dirancang:** ekspor Excel, gudang selain Main Warehouse, layer FIFO (menunggu branch pembelian digabung), penguncian stok selama Disiapkan, dan mengubah permintaan setelah dikonfirmasi. Stok bebas (dikurangi pesanan Inden) di form permintaan; yang tampil sekarang stok mentah. **Sengaja tidak dibuat:** pemetaan atau alias barang antar toko dan layar cek stok per toko (D21, 4.8, 7.4b); bisa diangkat lagi bila salah cocok barang sering terjadi.

**Migrasi 8 Des 2026:** kolom `from_barcode` ditambahkan ke `stock_transfer_items`. Permintaan cara lama yang belum mengirim apa pun (status Diminta atau Disiapkan, tanpa langkah yang terhenti) dibatalkan otomatis dengan alasan "Cara meminta barang diganti ... Buat permintaan baru", karena barisnya belum punya barang pemberi. Transfer yang sudah Dikirim, atau yang langkahnya terhenti, selesai seperti biasa (baris yang sudah punya barang peminta tetap tidak bisa diganti saat terima).
15. **Pengujian (feature test, DB nyata):** meminta tidak menggerakkan stok dan menomori per toko peminta; toko tujuan sendiri atau nonaktif ditolak; permintaan yang sama dua kali jadi satu; konfirmasi hanya oleh pemberi; tolak (alasan wajib, tidak setelah dikirim) dan tarik permintaan (tidak setelah dikonfirmasi); meminta dari daftar barang pemberi (barang dan satuan diperiksa di DB pemberi, barang nonaktif atau satuan bukan miliknya ditolak, pencarian daftar barang hanya untuk toko aktif lain, stok mentah gudang jual pemberi ikut tampil di hasil pencarian, tidak dikurangi pesanan Inden, barang tanpa stok paling akhir, dan modal tidak ikut), menyiapkan satuan dan jumlah, simpan ulang, baris nol yang barangnya tetap tercatat, barang pengganti, dan barang ganda ditolak; kirim memotong stok dan membuat mutasi, stok kurang ditolak dan baris bisa diubah, kemasan utuh yang dipesan Inden tidak ikut, rol utuh dan potongan; hanya pemberi berizin `manage` yang bisa mengirim; terima ke barang pilihan peminta untuk tiap baris, saran barang (nama persis, lalu barcode, lalu kosong; satuan dasar beda dan barang yang sudah disarankan ke baris lain dilewati), baris tidak terkirim tanpa isian, selisih wajib catatan; batal kiriman mengembalikan stok; langkah terhenti lalu diulang tidak menggandakan mutasi, dan kirim yang tidak lagi tertutup stok dilepas; lencana, tab, tombol di detail per status dan izin, kertas cetak, dan kolom Transfer di laporan Pergerakan menutup rumus stok.

---

### 7.5 F3a — Penjualan (Kasir) — online di Fase 1a, offline di Fase 1b

**Layar kasir (satu layar, tanpa sidebar):** bar atas (toko, register, kasir, shift; **Fase 1b: status koneksi + jumlah belum tersinkron + status backup lokal**), pencarian/scan, hasil dengan chip satuan, keranjang, nama pelanggan (teks opsional), total, **Bayar (F9)**, **Tahan (F4)**, **Batal (F8)**, tombol *Riwayat Shift*, *Retur*, *Surat Jalan*, *Pengeluaran*, *Tutup Shift*; di layar bayar ada opsi **Buat surat jalan**.

**Aturan bisnis**
1. Penjualan hanya bila ada **shift terbuka** di register.
2. Harga dari cache lokal `selling_price` satuan terpilih; hanya satuan `is_sellable`; ganti satuan → harga & cek stok dihitung ulang.
3. Cek stok terhadap gudang register: **online** kurang → blokir (atau peringatan bila stok minus diizinkan); **offline** kurang → peringatan saja (D8).
4. Pembayaran: `cash`, `transfer`, `qris`, `edc` (dipilih kasir); `return_credit` hanya dibuat otomatis oleh alur Tukar Barang (7.7). Boleh campur; total dibayar harus ≥ total. Tunai → kembalian. **Tidak ada kredit/hutang** (D19).
5. Nama pelanggan hanya teks opsional untuk dicetak di nota (`sales.customer_name`).
6. Simpan atomik: `sales` + `sale_items` (snapshot nama, satuan, konversi, harga) + `sale_payments` + stok. **HPP FIFO (`cost_total`) dihitung server** saat posting/sinkron (4.9); perangkat kasir tidak memerlukan modal.
7. Nomor nota `INV/{receipt_prefix}/{register}/{YYMM}/{seq}` (mis. `INV/MU/K1/2610/0125`); `client_uuid` = idempotency key.
8. **Batal sebelum bayar:** langsung oleh kasir dengan alasan; dicatat di `sale_cancellations` (item, total, user, waktu); tidak memengaruhi stok/kas. **Void sesudah bayar:** ajukan → Admin menyetujui, hanya di shift berjalan, online (A2, A6). **Pengecualian:** nota COD yang belum diantar (7.5).
9. Total nota = jumlah subtotal item, dibulatkan **ke atas** ke kelipatan `selling_price_step` di Pengaturan Toko, pengaturan yang sama dengan pembulatan harga jual (bawaan 0 = apa adanya). Contoh: 26.800 dengan kelipatan 1.000 menjadi 27.000. Subtotal tiap baris tidak berubah, dan nota hanya mencetak total bulatnya: tidak ada baris pembulatan. Selisihnya (200) dicatat diam-diam di `sales.rounding_amount` (nota lama = 0) dan dihitung sebagai **laba** hari itu di laporan penjualan (masuk penjualan kotor dan laba kotor, tidak masuk laba per barang). Kembalian dan pembayaran memakai total bulat. Retur mengembalikan harga barangnya saja, bukan selisih pembulatan. Total pesanan pelanggan dibulatkan dengan aturan yang sama supaya uang muka lunas tetap menutup nota saat barang diambil.
10. Harga manual hanya bila role mengizinkan; `is_manual_price` + audit.
11. Cetak ulang menambah `print_count`; ke-2 dst. bertanda **SALINAN**; nota void bertanda **VOID**. Nota dicetak dari **bingkai tersembunyi** di halaman yang sedang dibuka (lebar 58, 76, atau 80 mm sesuai Pengaturan Toko) sehingga layar kasir tidak berubah.
12. Kasir hanya melihat nota **shift sendiri**; Admin melihat semua.
13. **Barang berkemasan utuh (dibangun, 5 Nov 2026, D35):** untuk barang yang punya satuan `is_sealed_pack` (rol kawat), stok total yang cukup belum berarti kemasannya cukup. Server memproses baris keranjang menurut urutan keranjang (kunci stok per barang diurutkan menurut id barang) dan mengambilnya satu per satu dari rak. ROL utuh yang disisihkan pesanan siap-ambil (`customer_order_items.is_sealed_pack`, ditambah 16 Nov 2026) tidak ikut dihitung: tidak bisa dijual utuh maupun dibuka untuk satuan lebih kecil, dan katalog kasir menampilkan hanya ROL yang bisa dijual. Void/retur hanya menambah ROL utuh bila satuan baris itu masih satuan kemasan barang dengan konversi yang sama. Mengubah atau melepas satuan kemasan pada barang yang sudah bertransaksi meminta konfirmasi di form dan menulis mutasi stok berjumlah 0 agar rantai `packs_after` tidak putus. Aturan per baris: satuan kemasan hanya boleh sampai rol utuh yang tersisa dan harus bilangan bulat (ditolak "ROL utuh tidak cukup, tersisa 3 ROL utuh"); satuan lebih kecil mengambil eceran dulu, lalu **membuka rol** secukupnya bila eceran habis (`sale` dengan `pack_change` negatif). Contoh 3 ROL utuh + 100 MTR eceran: jual 4 ROL ditolak; jual 3 ROL + 100 MTR lolos; jual 150 MTR membuka 1 rol (utuh 3 → 2, sisa eceran 50). Total dalam satuan dasar tetap dicek lebih dulu. Baris nota menyimpan `is_sealed_pack` sebagai snapshot. **Void dan retur:** satuan kemasan kembali sebagai rol utuh; rol yang sudah terlanjur dibuka tetap terbuka dan potongannya kembali sebagai eceran; sisa pecahan dari retur kembali sebagai eceran. Layar kasir menonaktifkan tombol satuan kemasan saat rol utuh habis, menampilkan stok sebagai "3 ROL + 100 MTR", dan menandai baris yang melebihi rol utuh.

**Nota:** template (Vue/HTML) dengan header toko, nomor, tanggal, kasir, nama pelanggan (bila diisi), item, total, pembayaran, kembalian, footer; layout final menyusul. Browser print (D11); berfungsi offline (1b).

**Edge case:** harga berubah saat di keranjang → peringatan sebelum bayar; scan barang nonaktif/tidak boleh dijual → ditolak; refresh/crash → keranjang pulih dari IndexedDB; dua tab → satu aktif per register.


**Kasir dasar (dibangun, online):** halaman `/t/{kode}/cashier` untuk semua pengguna toko (Kasir, Admin, Super Admin); Kasir yang membuka dashboard diarahkan ke sini.
- **Cakupan:** buka/tutup shift, kasir (cari nama/SKU/barcode, scan barcode kemasan atau SKU, pilih satuan, ubah jumlah desimal, keranjang tersimpan per shift di browser), pembayaran campur (tunai, transfer, QRIS, EDC; kembalian hanya dari tunai), nota tersimpan beserta pengurangan stok (`stock_movements` tipe `sale`). Pintasan: F9 bayar, F8 kosongkan keranjang, F2 fokus pencarian.
- **Aturan yang diterapkan server:** harga dan modal dibaca dari `product_units` (bukan dari layar kasir); stok kurang = **diblokir untuk nota penjualan** (jumlah semua baris satu barang dijumlahkan dalam satuan dasar; kekurangan dialihkan ke pesanan pelanggan, D36); satuan harus `is_sellable` dan barang aktif; `client_uuid` mencegah dobel simpan; nomor nota `INV/{prefix}/{register}/{yymm}/{urut}` per register per bulan; HPP = jumlah × modal satuan (R1).
- **Shift:** satu shift terbuka per register dan per kasir; modal awal = `cash_shifts.drawer_left_cash` shift tertutup terakhir di register itu (isian kasir bila register belum pernah punya shift); `expected_cash` = modal awal + tunai diterima - kembalian - refund tunai - pengeluaran laci + DP pesanan tunai - DP void tunai yang dikembalikan; selisih tidak nol membuat shift `pending_review` (catatan kasir tidak wajib karena selisih tidak diberitahukan) dan `difference_status = pending_approval`; setoran = tunai dihitung − uang yang ditinggal di laci. Hanya pembuka shift atau Admin yang boleh menutup.
- **Kunci selama shift terbuka:** pengguna yang punya shift terbuka tidak bisa **logout** dan tidak bisa membuka **halaman pusat** sampai shift ditutup. Halaman toko (dashboard, barang, opname, histori stok, satuan) tetap terbuka supaya Admin bisa mengecek stok di tengah shift; ada tombol *Kembali ke Kasir* di bagian atas, dan tombol Keluar disembunyikan. Server yang menegakkan: middleware \`shift.remember\` mencatat di sesi setiap halaman toko apakah pengguna punya shift terbuka (juga menangkap shift yang tertinggal setelah login ulang), dan \`shift.closed\` mengunci logout dan halaman pusat berdasarkan catatan itu setelah dicek ke DB toko. Menutup browser tidak ditangani.
- **Riwayat Nota (dibangun):** halaman `/t/{kode}/sales` dan detail nota **hanya untuk Admin dan Super Admin** (semua nota, bisa disaring per kasir); Kasir tidak bisa membukanya, termasuk detail nota miliknya sendiri, dan hanya memakai dialog nota shift berjalan di layar kasir (yang sudah memuat isi nota). Bawaan menampilkan nota hari ini; filter tanggal (dari–sampai, kosong = semua tanggal), cari nomor atau nama pelanggan, status (selesai/void). Ringkasan jumlah dan total hanya menghitung nota selesai (nota void tetap tampil di daftar). Di layar kasir tombol *Riwayat Nota* membuka **dialog nota shift berjalan** (terbaru di atas, cari nomor atau pelanggan, klik nota untuk melihat isinya), dengan tombol *Cetak/Cetak ulang*, *Surat jalan*, *Retur* dan *Void* (hanya *Void* yang nonaktif, "Segera"; void nota COD lewat tombol *COD* di bar kasir) dan tautan ke halaman riwayat lengkap untuk nota lama; halaman itu tetap bisa dibuka selama shift terbuka. **Cetak** lewat cetak browser (kertas 58, 76, atau 80 mm sesuai Pengaturan Toko, margin kertas 0 supaya header dan footer browser tidak ikut tercetak; **format mengikuti nota toko**: nama toko, alamat, dan telepon di tengah; *No*, *Tanggal*, *Kasir*; tiap barang dua baris (nama, lalu `jumlah satuan x Rp. harga` dan subtotal); garis putus-putus; *Total*, tiap metode bayar, dan *Kembalian* rata kanan, dengan sisa COD bernama *Kekurangan (COD)*; catatan tidak dapat ditukar kecuali ada perjanjian, lalu *Terimakasih Telah Berbelanja* dan nomor nota): server menambah \`print_count\`, cetakan pertama adalah asli dan ke-2 dst. bertanda **SALINAN**; nota void bertanda **VOID**. Void nota non COD belum ada.
- **Register bawaan:** `K1` (Kasir 1, gudang Main Warehouse) dibuat oleh seeder toko; register tambahan dibuat manual lewat database toko (tabel `registers`), layar kelola register belum ada.
- **Tanda retur di Riwayat Nota (16 Des 2026):** nota yang sudah ada barang kembali (retur disetujui) diberi chip *Retur sebagian* atau *Diretur* di daftar dan di detail nota, memakai kolom `sales.return_status`. Di detail nota, baris barang yang diretur diberi keterangan "Diretur 2 dari 5 SAK" (atau "Diretur semua"), dan ada bagian *Retur* berisi tiap retur dari nota itu (nomor, waktu, penyelesaian, nilai, status; retur yang masih menunggu persetujuan ikut tampil tetapi tidak dihitung sebagai barang kembali). Nomor retur menjadi tautan ke halaman retur bagi yang punya izin `returns.manage`; yang tidak punya hanya melihat nomornya.
- **COD dan void COD (dibangun, 3 Nov 2026):** *COD* adalah metode bayar di layar bayar: sisa tagihan dibayar saat barang diantar. **Boleh sebagian** (DP tunai/transfer/QRIS/EDC lalu sisanya COD), tetapi COD hanya satu baris dan harus tepat sisa tagihan (tidak ada kembalian). **Surat jalan wajib:** form bayar memakai **nama pelanggan** sebagai penerima (kolomnya wajib diisi bila COD dipilih, tidak ada isian nama penerima kedua) dan meminta alamat (telepon opsional; sopir dipilih nanti saat *Tandai Dikirim*, kendaraan tidak dipakai), dan surat jalan untuk seluruh isi nota dibuat **dalam transaksi yang sama** dengan nota, jadi tidak bisa terlewat dan tidak ada surat jalan tanpa nota; dialog nota selesai memuat tombol *Cetak Surat Jalan*. **COD bukan uang di laci:** tidak memengaruhi tunai seharusnya (uang COD diterima di luar laci, dan caranya bayar belum diketahui). Ringkasan **Tutup Shift** dan Detail Shift menampilkan **COD sudah diantar** dan **COD belum diantar** (jumlah nota dan nominal COD per nota; *sudah diantar* = ada surat jalan yang berakhir Terkirim atau Sebagian terkirim; surat jalan yang masih jalan, Kembali, atau tanpa surat jalan = belum). Tutup Hari hanya menyimpan total COD hari itu (`sales_cod`), tanpa pemisahan sudah atau belum diantar. Tombol *COD* di bar kasir membuka daftar nota COD yang belum diantar **dari semua hari** dengan aksi *Sudah diantar* (surat jalan yang masih berjalan dikirim lalu diselesaikan penuh; selisih barang lewat halaman surat jalan Admin) dan *Void*. **Void COD:** Kasir **dan** Admin (Admin juga dari halaman nota), alasan wajib, **kapan pun nota dibuat** (dijual hari ini, ditolak saat diantar besok). Syarat: nota berstatus selesai dan punya COD, belum ada barang yang diterima, tanpa retur, bukan nota pengganti retur, dan hari berjalan belum ditutup. Nota dari hari yang sudah tertutup tetap boleh di-void pada hari berikutnya. **Pengecualian dari D17:** void ini tidak menunggu persetujuan Admin, jadi jejaknya ada pada nota (pembatal, waktu, alasan) dan pada tunai seharusnya shift pembatal yang berkurang sebesar DP tunai, sehingga hitungan fisik laci tetap harus cocok. Efeknya: nota **Void**, stok kembali ke gudang asal (`sale_void`), surat jalan draft/dikirim dibatalkan. **DP dikembalikan:** DP tunai keluar dari laci shift yang sedang berjalan milik pembatal (mengurangi tunai seharusnya; wajib ada shift berjalan); DP non tunai wajib diisi rekening penerima (dicatat saja, tidak masuk kas laci). Nota void tetap dihitung sebagai uang yang pernah masuk (DP) pada shift dan harinya, tetapi keluar dari jumlah dan total penjualan. **Void dicatat di hari bisnis void** (`sales.void_business_date`, 10 Nov 2026): hari bisnis shift berjalan milik pembatal, jadi sama dengan hari tempat DP tunainya dibukukan walau shift melewati tengah malam, atau hari void bila pembatal tidak punya shift (Admin tanpa shift, tanpa DP tunai). Tutup Hari menyimpan `voids_count` dan `total_voids` per hari itu, bukan tanggal nota, dan menampilkan daftar nota void hari itu (nomor, tanggal jual, alasan, pembatal) di halaman dan laporan cetak; snapshot hari nota dijual tidak berubah. **Aturan teknis:** surat jalan nota dikunci selama void atau tanda *Sudah diantar* diproses, jadi Admin yang menyelesaikan atau membatalkan surat jalan yang sama pada saat itu menunggu. Kesalahan aksi COD dijawab dengan kode `4223` dan bentuk `{code, message, more_info}`. Daftar COD kasir memuat 50 nota terbaru dan memberi tahu bila ada yang lebih lama. **Pembayaran di muka sesudah nota (27 Nov 2026):** pelanggan yang membayar sebagian sebelum barang diantar dicatat lewat tombol *Bayar di muka* (halaman Riwayat Nota dan daftar COD kasir; izin `cod.receive`) ke tabel `cod_advance_payments`, boleh beberapa kali. **Jumlahnya boleh sebagian atau penuh, tetapi tidak boleh melebihi sisa tagihan COD** (nota yang sudah telanjur dibuat sebagai COD boleh dilunasi sebelum diantar; sebaliknya, saat nota dibuat, baris COD wajib lebih dari 0 dan tepat sisa tagihan, jadi nota tidak bisa dibuat langsung lunas sebagai COD). Sisa itulah yang ditagih saat diantar (pelunasan menuntut `expected_amount` = COD dikurangi retur dikurangi pembayaran di muka); bila sudah lunas di muka, tidak ada uang yang diterima saat diantar. **Nama pelanggan** yang dikosongkan di layar bayar disimpan sebagai `Umum`. Tunai masuk laci shift penerima (wajib shift Open), non tunai boleh tanpa shift; keduanya ikut `cod_received` shift dan tutup hari. Hanya sebelum barang diantar; sesudahnya lewat penerimaan uang COD biasa. **Nota yang sudah punya pembayaran di muka tidak bisa di-void** (barang yang tidak jadi diambil lewat Retur), berbeda dari DP yang dibayar saat nota dibuat, yang tetap dikembalikan saat void. **Belum:** void nota non COD (tetap Retur), pengajuan void dengan persetujuan Admin, dan setoran COD ke kas.
- **Pesanan pelanggan / PO (dibangun, 5 Nov 2026, D36):** untuk barang yang belum ada. **Alur:** (1) barang stok kosong tetap bisa dimasukkan ke keranjang (stok habis diberi label *bisa dipesan*); (2) saat **Bayar**, bagian yang tersedia dihitung dari stok (mengurangi yang sudah disisihkan untuk pesanan siap diambil, dan mengikuti aturan kemasan utuh no. 13) dan sisanya jadi pesanan, ditampilkan di layar bayar sebagai *Nota penjualan* dan *Pesanan (PO)*; contoh pesan kawat 100 m dan cat 2 kaleng dengan stok kawat 50 m: nota penjualan kawat 50 m, nota pesanan kawat 50 m + cat 2 kaleng, pelanggan membawa dua nota; (3) form pesanan meminta **nama dan telepon pelanggan (wajib)**, perkiraan datang, *dibeli dari* (teks bebas) dan **DP opsional dan tidak diisi terpisah:** di kotak Pesanan ada kotak centang **"Pelanggan bayar pesanan sekarang (uang muka)"**, bawaan **mati**. Mati: pesanan belum dibayar dan kelebihan bayar di atas nota penjualan adalah **kembalian**, seperti kasir biasa. Dicentang: kasir hanya mengisi jumlah yang diterima, **kelebihan di atas nota otomatis jadi DP pesanan** (paling besar total pesanan), dan hanya kelebihan di atas itu yang jadi kembalian (dari tunai). Tanpa nota penjualan, kolom pembayaran baru tampil setelah kotak dicentang. Layar bayar menampilkan *Nota penjualan*, *Pesanan (PO)* dan *Uang muka dari kelebihan bayar* yang dihitung, dan bila tidak ada barang yang tersedia (tanpa nota penjualan) pembayaran boleh dikosongkan. **DP dibayar bersama nota dalam satu pembayaran:** baris pembayaran di layar bayar adalah satu uang yang diterima untuk nota penjualan **dan** DP sekaligus, jadi pelanggan bisa membayar semuanya (mis. nota 600.000 + pesanan 200.000 = 800.000) dan kembaliannya dihitung sekali, hanya dari tunai. Server (`TenderSplitter`) membagi pembayaran: nota ditutup dulu menurut urutan baris, sisanya jadi DP (bisa beberapa metode); kembalian tetap tercatat di nota sebagai kelebihan tunai, sedangkan laci hanya menyimpan tunai yang benar-benar diterima. COD tidak bisa digabung dengan DP; (4) satu transaksi membuat nota penjualan (bila ada yang tersedia) dan pesanan sekaligus (`CheckoutService`), keduanya idempoten lewat `client_uuid`-nya sendiri; bila seluruh keranjang kosong hanya pesanan yang dibuat; (5) barang yang datang dimasukkan lewat **stok opname** (alasan Pembelian, mode jumlah datang), lalu tombol *Pesanan* di bar kasir → **Barang sudah datang** (ditolak bila stok belum cukup) membuat pesanan **siap diambil** dan jumlahnya **disisihkan**: katalog kasir dan cek stok penjualan lain mengurangi stok tersedia sebesar pesanan siap diambil (tidak ada perubahan pada ledger stok); (6) **Ambil pesanan** membuat nota penjualan biasa dengan baris dan **harga terkunci** milik pesanan (bila harga jual berubah, baris nota ditandai `is_manual_price`), DP masuk sebagai pembayaran `order_deposit`, kasir hanya membayar sisanya (bila DP sudah lunas tidak ada yang dibayar), pesanan **Selesai** dan terhubung ke nota (`sale_id`); hanya bisa di register yang gudangnya sama dan tidak bisa sebagian atau digabung dengan barang lain; (7) **Batalkan** (kasir atau Admin, alasan wajib, kapan pun sebelum selesai): DP tunai keluar dari laci shift yang berjalan milik pembatal, DP non tunai wajib rekening penerima, pesanan **Dibatalkan** dan penyisihan stok dilepas. **Kas:** DP tunai menambah tunai seharusnya shift tempat DP diterima dan pengembalian menguranginya; pembayaran `order_deposit` pada nota pengambilan tidak dihitung lagi (seperti `return_credit`). **Tutup Hari** menyimpan `order_deposits_received` dan `order_deposits_refunded` (semua metode, menurut tanggal shift) terpisah dari angka penjualan. Nota pengambilan pesanan tidak bisa di-void (pakai Retur), dengan atau tanpa DP. **Daftar pesanan** di layar kasir memuat paling banyak 50 pesanan terbuka (siap diambil, lalu stok sudah cukup, lalu menunggu barang; tanggal perkiraan terdekat dulu, tanpa tanggal terakhir); pencarian nomor, nama atau telepon dijalankan server atas semua pesanan terbuka, dan hitungan lencana serta tab berasal dari jawaban yang sama. **Penyisihan stok:** tanda *barang sudah datang* dan penjualan mengunci baris stok dulu, baru membaca jumlah yang disisihkan dengan bacaan terkunci, sehingga dua pesanan atau satu pesanan dan satu penjualan tidak menyisihkan barang yang sama dua kali. **Cetak:** Nota Pesanan (80 mm, nomor, pelanggan, barang, total, DP, sisa; SALINAN/DIBATALKAN) lewat `print_count` dan alamat bertanda tangan seperti nota; kesalahan aksi pesanan dijawab dengan kode `4224`. **Belum:** dokumen pembelian ke supplier dan penerimaan (R2), tabel pelanggan, ambil sebagian, DP hangus, ubah baris pesanan (batalkan lalu buat ulang), barang non katalog, dan laporan atau halaman Admin khusus pesanan.
- **Kasir cepat dengan keyboard (7 Nov 2026):** **F4** menahan keranjang yang sedang berjalan (tersimpan di browser per shift, seperti keranjang) dan, saat keranjang kosong, memanggil keranjang yang ditahan; memanggil satu keranjang saat keranjang lain terisi menahan yang terisi lebih dulu supaya tidak ada yang hilang; tombol *Tahan (F4)* ada di bawah keranjang, di samping *Batal* dan *Bayar* (berubah menjadi *Panggil* bila keranjang kosong), dengan lencana jumlah keranjang yang ditahan. **F7** membuka *Pesanan*, F2 fokus ke pencarian, F8 mengosongkan, F9 bayar; pintasan tertulis di tombolnya. **Memilih barang dengan keyboard:** panah atas/bawah menyorot hasil pencarian, kiri/kanan memilih satuannya, Enter menambahkan (satu hasil atau scan barcode, yang berarti SKU persis, tetap langsung masuk dalam satuan bawaan, yaitu satuan `is_default_sale`; scan tidak memilih satuan, kasir memilihnya sesudahnya). **Mengubah keranjang:** saat kolom cari kosong, panah atas/bawah memilih baris keranjang, **+** dan **-** mengubah jumlahnya (paling sedikit 1), Delete menghapus baris, Esc melepas pilihan. **Halaman kosong** menampilkan **barang sering dijual** (sampai 20 barang dengan baris nota terbanyak dalam 30 hari terakhir di gudang register; **hanya yang stoknya masih ada** dan bisa dijual saat itu, jadi yang nonaktif, stok habis, seluruh stoknya disisihkan untuk pesanan, atau sedang diopname tidak tampil): satu klik, atau **Alt+1 sampai Alt+9** untuk sembilan pertama, menambahkannya dalam satuan bawaan. Bar atas tetap memuat semua tombolnya (*Riwayat Nota*, *Retur*, *COD*, *Pesanan* dengan pintasan F7, *Pengeluaran*, *Tutup Shift*, *Dashboard*); tidak ada menu *Lainnya*. **Cetak nota otomatis** adalah pengaturan toko (`auto_print_receipt`, bawaan mati, di Pengaturan Toko): bila hidup, nota (atau nota pesanan bila tidak ada nota penjualan) terbuka untuk dicetak begitu transaksi selesai, sekali per transaksi; browser kasir harus mengizinkan pop-up. Enter pada jumlah kosong **tidak** berarti uang pas: pembayaran tetap harus diisi.
- **Dialog Pesanan (7 Nov 2026):** kolom cari terfokus dan bisa discan (nomor pesanan, nama atau telepon; Enter pada satu hasil langsung memulai aksinya); daftar dibagi tiga tab dengan hitungan: **Siap diambil**, **Perlu ditandai datang** (stok sudah cukup), **Menunggu barang**; mencari melihat semua tab sekaligus. Tiap baris punya satu tombol utama sesuai statusnya, sedangkan cetak dan batalkan ada di menu titik tiga. Pesanan yang uang mukanya sudah menutup seluruh total diberi tanda **LUNAS** dan tombolnya *Serahkan barang (lunas)* hanya meminta konfirmasi bertuliskan bahwa pesanan sudah lunas, lalu membuat nota pengambilan tanpa layar bayar. Nomor pesanan dicetak sebagai **barcode Code 39** di nota pesanan dan di bagian pesanan pada nota bayar gabungan, supaya pengambilan cukup discan.
- **COD penuh ditahan sampai semuanya datang (7 Nov 2026):** bila nota penjualan dibayar **COD** dalam checkout yang juga membuat pesanan, di layar bayar muncul kotak centang **"Antar bersama pesanan"** (bawaan dicentang). Dicentang: nota COD dibuat **tanpa surat jalan** (barang tetap keluar dari stok dan disimpan di toko; kolom penerima tidak ditanya, alamat ada di form Pesanan), dan seluruh pembayaran COD diselesaikan sekali saat barang pesanan datang: ambil pesanan dengan COD, kotak *Antar sekalian barang nota … yang belum diantar* dicentang, satu surat jalan memuat barang kedua nota, dan dialog menyebut total yang ditagih di pintu (COD nota penjualan + sisa pesanan). Tidak dicentang: perilaku lama (surat jalan nota penjualan dibuat saat itu juga). Kotak ini hanya ada bila pesanan dibuat; server menolak `is_delivery_held` tanpa pesanan. **Penghubung nota dan surat jalan:** tabel `delivery_note_sales` mencatat setiap nota yang barangnya ada di sebuah surat jalan (surat jalan tetap punya satu nota pemilik, `sale_id`), dan `Sale::deliveryNotes()` kini berarti *surat jalan yang membawa barang nota ini*; dari situlah status COD *sudah diantar*, daftar COD kasir, dan penandaan *Sudah diantar* bekerja untuk kedua nota sekaligus (menandai salah satu menyelesaikan surat jalan gabungan, jadi keduanya terkirim). **Void:** nota penjualan yang barangnya ada di surat jalan gabungan milik nota pengambilan **tidak bisa di-void** selama surat jalan gabungannya belum dibatalkan (barang nota penjualan lalu kembali bebas); nota pengambilan pesanan sendiri tidak bisa di-void sama sekali. DP tetap tidak bisa digabung dengan COD.
- **Satu lembar nota untuk bayar dan pesanan (6 Nov 2026):** nota penjualan dan pesanan yang dibuat dalam satu checkout tetap dua catatan (stok dan kasnya berbeda), tetapi **dicetak di satu kertas**: nota bayar memuat bagian *PESANAN PS/…* di bawah totalnya (telepon, perkiraan datang, barang, total pesanan, uang muka, *sisa dibayar saat diambil*, pesan bawa nota ini). Agar kertasnya cocok hitungannya, bagian total memuat *Uang muka pesanan* dan *Total dibayar* (nota + DP), dan baris pembayaran digabung per metode (nota + DP); kembalian tetap kembalian nota. Dialog setelah bayar memuat satu tombol *Cetak Nota + Pesanan*. Pesanan yang dibatalkan tidak dicetak di nota; pesanan yang berdiri sendiri (seluruh keranjang kosong) tetap dicetak sebagai *Nota Pesanan*, juga dari daftar *Pesanan*.
- **Antar sekali jalan, satu surat jalan (6 Nov 2026):** pesanan yang dibuat bersama nota penjualan (`origin_sale_id`) tetap terhubung ke nota itu. Surat jalan **tidak** bisa dibuat saat pesanan dibuat (barangnya belum ada); bila pelanggan ingin semuanya diantar sekali, barang nota asal dibiarkan belum diantar, lalu saat barang pesanan datang dan diantar (**COD**, atau tombol *Surat Jalan* pada nota pengambilan) **satu surat jalan memuat barang kedua nota**, jadi tidak ada dua lembar kertas dan dua pengantaran. Di layar bayar COD saat mengambil pesanan ada kotak centang (bawaan: dicentang) *Antar sekalian barang nota … yang belum diantar* yang menyebut barangnya; dialog *Surat Jalan* di kasir menambahkan baris nota asal bertanda *dari nota …*. Surat jalan tetap menempel ke nota pengambilan (`sale_id`) sementara barisnya boleh berasal dari nota asal; sisa yang bisa diantar dihitung per baris nota di semua surat jalan yang tidak dibatalkan, sehingga membatalkan surat jalan gabungan membebaskan barang kedua nota. Kertas mencantumkan semua nomor nota. **Beda tanggal kirim:** bila barang nota asal sudah diantar lebih dulu (mis. COD saat bayar) atau kotak centang dimatikan, surat jalannya memang terpisah. Daftar *Pesanan* menampilkan nota asal dan barang yang belum diantar. **Sopir** tidak ditanya saat membuat surat jalan, dan **kendaraan tidak dipakai**. Daftar sopir disimpan di **Pengaturan Toko** (kartu *Sopir*: tambah, ganti nama, aktif/nonaktif; tidak dihapus; tabel `drivers`) sampai master data karyawan ada, dan dipilih di dialog **Tandai Dikirim** pada halaman surat jalan Admin (hanya sopir aktif, boleh dikosongkan; bila belum ada sopir dialog menautkan ke pengaturan). Surat jalan menyimpan **nama** sopir saat itu (`driver_name`), jadi mengganti nama atau menonaktifkan sopir tidak mengubah surat jalan lama, dan nama itu tercetak di surat jalan. Menandai *Sudah diantar* dari daftar COD kasir tidak memilih sopir. Retur barang dari nota asal tetap lewat nota asalnya.
- **Penanda pesanan dan retur (6 Nov 2026):** daftar *Pesanan* menampilkan stok tiap pesanan yang masih Dipesan: **"Stok sudah cukup"** (tombol *Barang sudah datang* ditebalkan) atau **"Stok belum cukup, kurang …"**; dihitung dari stok sekarang dikurangi yang sudah disisihkan, pesanan paling lama dilayani dulu, dan pesanan yang sudah tercukupi mengambil bagiannya sebelum pesanan berikutnya dicek (jadi dua pesanan tidak sama-sama dinyatakan cukup untuk satu stok). Pesanan siap diambil tampil paling atas, lalu yang stoknya sudah cukup. Tombol *Pesanan* di bar kasir memberi **lencana**: merah = jumlah pesanan yang stoknya sudah cukup tetapi belum ditandai datang, hijau = jumlah siap diambil, abu-abu = jumlah terbuka; lencana disegarkan tiap 60 detik karena barang masuk dari layar lain. Tombol *Retur* di bar kasir bergambar lencana merah berisi jumlah retur **shift ini** yang menunggu persetujuan Admin (shift tidak bisa ditutup sebelum itu), dan menu *Retur* di sidebar Admin berisi jumlah retur yang menunggu di seluruh toko.
- **Metode bayar (5 Nov 2026):** pilihan metode di layar bayar berupa tombol terpisah berikon dengan jarak antar tombol, dan *Tambah metode bayar* (bayar campur) berdiri di baris sendiri dengan keterangan, terpisah dari pintasan nominal tunai.
- **Belum dibangun:** tahan (F4), batal dengan catatan (`sale_cancellations`), void nota non COD, harga manual, dan satu register aktif per tab.
---

### 7.6 F3b — Shift & Kas (2 Shift per Hari)

**Layar:** Buka Shift · Tutup Shift (ringkasan buta, hitung tunai, setoran; kasir tidak melihat tunai seharusnya maupun selisih, dan catatan tidak wajib karena selisih tidak diberitahukan; server hanya mengirim jumlah nota, jumlah nota COD, dan modal awal untuk nilai bawaan "ditinggal di laci") · Laporan Akhir Shift (cetak, butir 8) · (Admin) **Rekap Shift & Approval Selisih**.

**Aturan bisnis**
1. Satu shift `open` per register; kasir tidak bisa menjual tanpa shift. Lazimnya 2 shift/hari (pagi–siang, siang–sore); jumlah shift tidak dibatasi sistem.
2. **Modal kas awal = sisa laci:** layar Buka Shift mengisi `opening_cash` dengan `drawer_left_cash` shift tertutup terakhir di register yang dipilih (disimpan per shift, bukan per register; tidak ada lagi modal tetap). Kasir boleh mengubahnya, tetapi **alasan wajib** (`opening_cash_note`, tampil di detail shift) supaya selisih tidak bisa ditutupi dengan mengetik modal lebih kecil. Register yang belum pernah punya shift tertutup meminta modal diisi manual. Server membandingkan dengan sisa laci yang dibacanya sendiri, bukan dengan nilai dari layar.
3. `expected_cash = opening_cash + penjualan tunai (setelah kembalian) + DP pesanan tunai - refund tunai - DP void tunai yang dikembalikan - pengeluaran dari laci (7.7c)`.
4. Tutup shift: input `counted_cash`; `cash_difference = counted - expected`; selisih tidak nol: catatan kasir tidak wajib (kasir tidak diberi tahu), shift berstatus `pending_review` dan baru `closed` setelah keputusan, `difference_status = pending_approval`. `counted_at` mencatat kapan laci dihitung dan `closed_by` siapa yang menghitung; `closed_at` terisi saat shift benar-benar tertutup.
5. **Setoran dan sisa laci:** saat menutup, kasir mengisi **ditinggal di laci** (`drawer_left_cash`, bawaan layar = modal shift itu, paling banyak tunai yang dihitung; tidak boleh lebih dari tunai dihitung dan tidak boleh negatif). `deposit_amount = counted_cash − drawer_left_cash`; angka ini jadi modal awal yang ditawarkan ke shift berikutnya di register itu. Shift yang ditutup sebelum perubahan ini dianggap meninggalkan modal awalnya.
6. **Approval selisih:** Review berjenjang (D9): Admin Toko memutuskan shift kasir, Super Admin memutuskan shift Admin Toko dan shiftnya sendiri; keputusan berupa menyetujui/menolak dengan catatan di Rekap Shift; shift berselisih **menahan register-nya** dan mengunci pemiliknya di layar kasir (pesan menyebut peninjaunya) sampai diputuskan; selisih belum disetujui tampil di dashboard Admin.
7. Tutup shift diblokir bila masih ada nota belum tersinkron dan perangkat online; jika benar-benar offline boleh ditutup lokal berstatus *pending sync*, server menghitung ulang `expected_cash` saat sinkron.
8. **Laporan Akhir Shift (dibangun, 10 Nov 2026):** dicetak dari bingkai tersembunyi (kertas 58, 76, atau 80 mm sesuai Pengaturan Toko) dengan kop toko, shift, register, kasir, jam buka dan tutup, dan kolom tanda tangan *Kasir* dan *Penerima setoran*. **Kasir** mencetaknya dari dialog *Shift ditutup* (tombol *Cetak Laporan Shift*), atau dari layar terkunci bila shift menunggu review, dan mendapat **versi buta** yang sejalan dengan D9: jumlah nota, jumlah nota COD sudah dan belum diantar, modal awal, tunai yang dihitung, ditinggal di laci, setoran, dan catatannya sendiri, **tanpa nominal sistem apa pun** (penjualan, metode bayar, retur, tunai seharusnya, selisih). Hanya kasir pemilik shift yang bisa mencetaknya dari layar kasir (Admin yang menjadi kasir shift itu pun mendapat versi buta), dan hanya bila shift sudah dihitung (bukan shift berjalan). **Admin** mencetak **versi lengkap** dari halaman detail Rekap Shift (tombol *Cetak Laporan Shift*, hanya shift yang sudah dihitung): total penjualan dan jumlah per metode (dengan baris *Sudah termasuk DP nota void*), COD sudah dan belum diantar, retur, DP pesanan tunai, retur tunai, DP void dikembalikan, pengeluaran dari laci beserta daftarnya, tunai seharusnya, dihitung, selisih, setoran, sisa laci, catatan, dan keputusan selisih bila ada. Laporan harian (7.7d) tetap dicetak dari Tutup Hari.
9. Sesudah semua shift hari itu ditutup dan selisihnya diputuskan, Admin menjalankan **Tutup Hari** (7.7d).

**Dibangun (Rekap Shift, Admin):** menu *Rekap Shift* (grup Kas & Harian) → daftar semua shift terbaru dulu dengan filter nama kasir, status shift (berjalan/ditutup), status selisih, dan rentang tanggal; kolom shift/register, tanggal, kasir, jam, penjualan (total dan jumlah nota), selisih kas, dan keputusan; pita peringatan bila ada selisih menunggu. Halaman detail menampilkan penjualan per metode (tunai sudah dikurangi kembalian dan retur tunai), retur di shift itu (tautan ke retur), modal (beserta alasannya bila berbeda dari sisa laci), tunai seharusnya, dihitung, selisih, setoran, uang yang ditinggal di laci, dan catatan kasir. Selisih `pending_approval` diputuskan di sini dengan **Setujui/Tolak** dan **catatan wajib**; hasilnya (`approved`/`rejected`, pemutus, waktu, catatan) tersimpan dan tidak bisa diputuskan lagi. Setiap keputusan meminta **konfirmasi dialog** karena tidak bisa diubah. Pilihan Admin: **Setujui**, atau **Ditanggung kasir** (di database tetap `rejected`; bukan "tolak" kosong, melainkan aksinya: Admin membuat **berita acara di luar sistem** dan kasir **mengganti uangnya**). **Ditanggung kasir langsung dianggap selesai:** sistem hanya mencatat keputusan, catatan Admin (mis. nomor berita acara), dan menutup shift; berita acara dan penggantian uang oleh kasir dicatat **di luar sistem** (tidak ada tahap "belum diganti", tombol tandai, grup Dashboard, atau filter tindak lanjut; kolom `followed_up_by/at` dihapus). Shift baru tertutup setelah keputusan dibuat. Di Dashboard, baris *Selisih kas* pada kartu Perlu tindakan menuju Rekap Shift yang sudah difilter menunggu persetujuan. Laporan Akhir Shift (butir 8) dicetak dari halaman ini.

---

### 7.7 F3c — Retur (Refund / Tukar Barang) — **R1**

**Layar:** Retur dari Riwayat Nota → pilih item/qty → penyelesaian → persetujuan (barang masuk Gudang Retur) → bukti retur; Daftar Retur (Admin).

**Aturan bisnis**
1. Retur selalu merujuk nota asli (A4); qty ≤ terjual − sudah diretur. **Tidak ada batas hari** (D18).
2. **Gudang Retur:** setiap gudang jual punya **satu gudang retur** (tipe `returns`, kolom `returns_for_warehouse_id` menunjuk gudang jual itu; toko lama dibuatkan lewat migrasi, toko baru lewat seeder). Barang yang diretur masuk gudang retur milik **gudang tempat nota itu menjual**, histori stok `sale_return`. Stok di sana **tidak dijual** dan tidak dihitung sebagai stok jual atau dead stock; daftar barang hanya menampilkan "+ X retur menunggu". Kasir/Admin **tidak memilih** "dijual lagi / dead stock" (kolom `sale_return_items.disposition` kosong untuk retur baru; hanya terisi pada retur lama). Berlaku untuk semua retur: refund, tukar barang, dan retur dari surat jalan. Uang, kredit, dan tukar barang tetap diselesaikan saat retur disetujui.
2a. **Pemeriksaan retur (opname gudang retur):** opname untuk gudang retur selalu berupa *Pemeriksaan Retur* (alasan dan cakupan tidak ditanyakan; alasan per barang juga tidak diisi). Barangnya otomatis semua yang menunggu di gudang itu. Setelah dihitung, **setiap barang yang dihitung wajib diputuskan** (dead stock + barang DG + kembali ke stok jual = jumlah dihitung) dan ditandai sudah direview. Selisih dari catatan ditulis dulu sebagai penyesuaian. Saat diposting, tiap unit dipindah: ke **stok jual gudang asal** (gulungan utuh kembali sebagai gulungan utuh), ke **gudang dead stock**, atau ke **barang DG** ("(DG) nama") di gudang asal; gudang retur kembali kosong. **Retur baru yang barangnya sedang diperiksa tidak bisa disetujui** (ditolak dengan pesan: selesaikan atau batalkan pemeriksaannya dulu), karena barang yang masuk setelah dihitung akan terbaca sebagai selisih kurang lalu ikut dilepas tanpa dipilah; barang yang tidak ikut diperiksa tidak tertahan. Barang yang sudah dipegang pemeriksaan lain di gudang retur yang sama dilewati saat pemeriksaan dibuat (pemeriksaan membuat klaim gudang dengan kunci baris gudang, seperti opname biasa). Penanganan dead stock lanjutan (jual diskon, musnah, retur supplier) = Fase 2.
3. **Nilai** dari `unit_price` snapshot nota asli; laba dibalik sebesar modal **layer FIFO yang dipulihkan** (`cost_total`). Retur masuk gudang retur; layer FIFO baru dipindah ke tujuan akhirnya saat pemeriksaan diposting (FIFO sendiri baru di R2).
4. **Default metode refund** mengikuti metode pembayaran nota asli (bisa diubah); kredit/hutang pelanggan tidak ada di Fase 1.
5. **Refund:** metode `cash`/`transfer`/`qris`/`edc`; tunai tercatat sebagai kas keluar di shift berjalan.
6. **Tukar barang:** barang pengganti dipilih **di layar Retur** (bukan lewat tab metode bayar kasir) → sistem membuat penjualan baru terhubung (`exchange_sale_id`) dan memotong nilai retur otomatis (`return_credit`, internal); bila pengganti lebih mahal pelanggan membayar selisih; bila lebih murah **selisih boleh dikembalikan tunai**.
7. **Approval Admin wajib** (`pending → completed/rejected`); Admin boleh langsung. Stok & kas baru berubah saat `completed`.
8. `sales.return_status` otomatis `none/partial/full`; laporan menampilkan penjualan bersih.
9. Retur online saja (A6).

**Dibangun (tahap refund):** menu *Retur* (Admin): daftar dengan filter status, tanggal, dan cari nomor retur/nota/pelanggan, lencana jumlah retur yang menunggu; *Retur Baru* memilih nota selesai yang masih punya barang untuk diretur (atau dari tombol *Buat Retur* di halaman nota dan surat jalan); halaman detail dengan *Setujui*/*Tolak* dan *Cetak* bukti retur (bingkai cetak tersembunyi, 58, 76, atau 80 mm sesuai Pengaturan Toko). Dari layar kasir: tombol **Retur** di bar atas membuka dialog *Cari Nota* (ketik **nomor nota lengkap**; nomor sebagian tidak menemukan apa pun, jadi Kasir tidak bisa menelusuri nota lama) lalu form retur; tombol *Retur* di dialog nota shift tetap ada. Kasir boleh mengajukan retur untuk **nota mana pun** milik toko (pelanggan bisa kembali ke kasir lain atau di hari lain), tetapi hasilnya selalu **mengajukan** (status `pending`) sampai Admin memastikan barang memang bisa diretur; Admin yang memakai layar kasir langsung **selesai**. Barang yang diretur masuk **Gudang Retur** (butir 2), tanpa pilihan tujuan di dialog; metode refund bawaan = cara bayar terbanyak di nota (tunai/transfer/QRIS/EDC). Nilai = harga nota asli; `cost_total` = bagian modal baris nota. Nomor `RET/{prefiks}/{yymm}/{urut}`.
- Retur `pending` **sudah mengunci jumlahnya** (jumlah retur ≤ terjual − pending − selesai); stok dan kas baru berubah saat disetujui; ditolak = jumlah dibebaskan lagi.
- Retur dibuat di shift berjalan pembuatnya (`cash_shift_id`). Refund **tunai** yang selesai mengurangi tunai seharusnya di laci shift itu (Rekap Shift Admin menampilkan *Retur disetujui* dan *Retur tunai*; kasir tidak melihatnya saat tutup shift). **Shift tidak bisa ditutup selama masih ada retur `pending` di shift itu**, supaya kas shift yang sudah ditutup tidak berubah.
- `sales.return_status` menjadi `partial`/`full` dari retur yang **selesai**. Stok masuk lewat `StockService` (tipe `sale_return`, rujukan retur).
- **Cetak:** satu kertas untuk retur = **bukti retur** (58, 76, atau 80 mm, bukan nota kredit: toko tidak punya piutang atau PPN di Fase 1); refund tidak membuat nota penjualan. Dari layar kasir, bukti retur **dicetak otomatis di jendela baru** setelah *Ajukan/Simpan Retur* (kotak centang *Cetak bukti retur* bisa dimatikan; bila pop-up diblokir browser, retur tetap tersimpan dan kasir diberi tahu). Bukti yang belum disetujui bertanda *MENUNGGU PERSETUJUAN*. Pada tukar barang, **nota pengganti** (nota penjualan biasa) bisa dicetak dari halaman retur (*Cetak Nota Pengganti*) dan dari dialog retur kasir (*Nota pengganti*) setelah retur disetujui, lewat cetak nota biasa (tercatat di jumlah cetak, ke-2 dst. bertanda SALINAN).
- **Rekening penerima:** uang yang dikembalikan lewat transfer, QRIS, atau EDC wajib disertai **rekening penerima** (teks bebas: bank, nomor, atas nama; `sale_returns.refund_account`), baik pada refund maupun pada sisa nilai di tukar barang. Tunai, atau tukar barang tanpa sisa yang dikembalikan, tidak memerlukannya (nilai yang terkirim dibuang). Rekening tampil di halaman retur dan bukti retur.
- **Tukar barang (dibangun):** di form Retur (Admin) dan dialog Retur di layar kasir, pilihan **Refund / Tukar barang**. Pada tukar barang, kasir/Admin mencari barang pengganti (satuan dan jumlah), lalu sistem menghitung nilai pengganti (harga hari ini) terhadap nilai barang yang diretur: **pelanggan menambah** selisih (satu pembayaran tunai/transfer/QRIS/EDC; tunai boleh lebih dan diberi kembalian) atau **sisa nilai dikembalikan** lewat metode refund; pas = tanpa tambahan. Pembayaran yang kurang ditolak saat diajukan. Nota pengganti dibuat **saat retur disetujui** (retur Admin langsung), di shift dan atas nama kasir pengaju: pembayarannya `return_credit` sebesar nilai retur yang terpakai ditambah pembayaran pelanggan, stok pengganti keluar saat itu, dan terhubung lewat `exchange_sale_id`. Pilihan pelanggan dan pembayarannya disimpan di `sale_returns.exchange_data` selama menunggu persetujuan. Harga dihitung ulang saat disetujui: bila stok kurang atau harga naik sampai pembayaran tidak cukup, persetujuan gagal dengan alasannya dan retur tetap `pending` (tidak ada yang berubah). Ringkasan shift: `returns_total` = nilai barang yang diretur; uang tunai dari tambahan pelanggan dan kembalian refund masuk ke tunai laci.
- **Belum:** layer FIFO (R2), cek stok pengganti saat mengajukan (baru saat disetujui), penolakan dengan alasan, dan `client_uuid` anti-kirim-ganda (tombol dikunci saat menyimpan).

---

### 7.7b F3f — Surat Jalan — **R1**

**Tujuan:** dokumen pengantaran barang untuk nota yang barangnya diantar ke pelanggan (mengikuti `delivery_orders` lama: penerima, alamat, status antar, jumlah antar/terantar/pulang).

**Layar:** Daftar Surat Jalan (filter status/tanggal) · Form Surat Jalan (dibuat dari nota) · Cetak · Perbarui Status (hanya Admin). Di layar kasir: opsi **Buat surat jalan** setelah pembayaran dan tombol *Surat Jalan*; di Riwayat Nota: aksi *Surat jalan*.
**Header:** nomor `SJ/{prefiks}/{YYMM}/{seq}`, nota pemilik (dan nota lain yang barangnya ikut), nama penerima, telepon, alamat, tanggal kirim, catatan. **Sopir** tidak ditanya saat surat jalan dibuat: dipilih dari daftar sopir toko saat *Tandai Dikirim* dan disimpan sebagai nama saat itu; kendaraan tidak dipakai.
**Item:** dipilih dari baris nota — barang, satuan, qty nota, qty yang sudah disuratjalankan, **qty kirim ini**.
**Status:** `draft → shipped → delivered` / `partially_delivered` / `returned`, atau `cancelled`.

**Aturan bisnis**
1. Surat jalan selalu merujuk **nota selesai** (nota pemilik); jumlah qty di semua surat jalan aktif untuk satu baris nota ≤ qty baris itu (kirim bertahap boleh, satu nota bisa punya beberapa surat jalan). Satu surat jalan boleh membawa baris dari **dua nota** bila nota pemilik mengambil pesanan yang dibuat bersama nota lain (tabel `delivery_note_sales`); batas qty tetap dihitung per baris nota di semua surat jalan aktif. **Barang yang sudah diambil pelanggan di toko** diisi di kolom *Diambil* form surat jalan (admin): jumlah itu tidak ikut diantar, tetapi tidak dihitung lagi sebagai *Sisa*; diantar + diambil ≤ sisa baris itu. Surat jalan tetap butuh minimal satu barang yang diantar, dan jumlah diambil gugur bila surat jalannya dibatalkan.
2. **Tidak mengubah stok** (stok sudah berkurang saat nota). `quantity_returned` hanya penanda; barang yang kembali ke toko diselesaikan lewat **Retur** nota (layar menawarkan tombol "Buat Retur").
3. Kasir/Admin membuat dan mencetak (kasir hanya untuk nota miliknya, termasuk surat jalan gabungan yang memuat barang nota miliknya); **mengubah status (kirim, selesai, batal) hanya lewat halaman Admin**. Selesai bila setiap item punya delivered + returned = qty kirim.
4. Cetak A4/setengah A4 **tanpa harga** (pengaturan `delivery_note_show_prices`, default mati) dengan kolom tanda tangan pengirim dan penerima; cetak ulang bertanda **SALINAN**.
5. Void nota COD membatalkan sendiri surat jalannya yang masih draft atau dikirim; void ditolak bila ada surat jalan yang berakhir Terkirim atau Sebagian terkirim (barang sudah diterima), sedangkan surat jalan Kembali tidak menghalangi. Untuk nota yang barangnya ikut di surat jalan gabungan milik nota pengambilan pesanan, void ditolak selama surat jalan gabungan itu masih draft atau dikirim (batalkan dulu); begitu Kembali atau Dibatalkan, void boleh.
6. Tutup hari tidak mensyaratkan surat jalan selesai (hanya peringatan jumlah yang belum selesai). Offline = R3.

**Dibangun (Admin):** menu *Surat Jalan* (di atas Retur) → daftar dengan filter status, tanggal, dan cari nomor/penerima/nomor nota; *Surat Jalan Baru* memilih nota selesai (cari nomor atau pelanggan, hanya yang masih punya barang untuk diantar) atau dari tombol *Buat Surat Jalan* di halaman nota. Penerima, alamat, dan jumlah per barang (bawaan = sisa nota; baris yang berasal dari nota lain yang terhubung diberi tanda *dari nota …* dan bawaannya 0, supaya barang nota lain hanya ikut bila Admin mengisinya). Alur status: draft → *Tandai Dikirim* (memilih sopir dari daftar sopir toko, boleh kosong) → *Selesaikan Pengiriman* (isi jumlah yang kembali per barang; sisanya terkirim; hasilnya Terkirim, Sebagian terkirim, atau Kembali) atau *Batalkan* (draft/dikirim). Nomor `SJ/{prefiks}/{YYMM}/{urut}`. Tidak mengubah stok. Cetak lewat browser **di jendela/tab baru** (halaman lembar surat jalan yang langsung membuka dialog cetak; layar asal tidak berubah; kertas continuous form dot matrix 9,5 x 5,5 inci (satu surat jalan per lembar; lebih dari sekitar sepuluh barang berlanjut ke lembar berikutnya dengan judul tabel diulang), huruf monospace hitam pekat tanpa bayangan, margin kertas 0 supaya header dan footer browser tidak tercetak, tanpa harga; **format mengikuti surat jalan kertas toko**: kiri atas *TOKO {nama}*, telepon, *No DO*, tanggal dan jam dibuat, nama dan telepon penerima, nomor nota, serta pengantar; kanan atas *Alamat Pengantaran*; tabel *Nama Barang*, kolom centang kosong untuk penyiap menandai barang yang sudah disiapkan, *Jumlah*, dan *Satuan*; empat kolom paraf **Pembuat, Penyiap, Pengantar, Penerima**; cetak ke-2 dst. bertanda SALINAN). Jendela dibuka saat tombol diklik, jadi browser yang memblokir pop-up akan menampilkan pesan agar pop-up diizinkan. **Dari layar kasir:** Kasir membuat dan mencetak surat jalan untuk **nota miliknya sendiri** tanpa meninggalkan layar kasir, lewat tombol *Surat jalan* di dialog nota shift dan tombol *Surat Jalan* di dialog setelah pembayaran. Dialognya memuat surat jalan yang sudah dibuat untuk nota itu (dengan *Cetak/Cetak ulang*) dan form baru (penerima, telepon, alamat, jumlah per barang, bawaan = sisa nota) dengan tombol *Buat* dan *Buat & Cetak*. Mengubah status (kirim, selesai, batal) tetap di halaman Admin. **Pencarian dan tampilan surat jalan gabungan:** daftar menemukan surat jalan lewat nomor nota pemilik maupun nota lain yang barangnya ikut, dan kolom *Nota* memuat semuanya. **Buat Retur:** setelah surat jalan selesai dan ada barang yang kembali, halaman surat jalan menawarkan tombol *Buat Retur* untuk **tiap nota tempat barang itu dijual** (retur dibuat lewat nota asalnya), bukan selalu nota pemilik. **Belum:** pengaturan tampil harga, dan ubah data surat jalan setelah dibuat (batalkan lalu buat ulang).

---

### 7.7c F3g — Pengeluaran — **R1**

**Tujuan:** mencatat uang keluar operasional (bensin, galon, listrik, upah harian, dll.). Menggantikan konsep "kas masuk/keluar".

**Layar:** Daftar Pengeluaran (filter tanggal, kategori, sumber) · Form Pengeluaran · Master Kategori Pengeluaran (Admin). Di layar kasir: tombol *Pengeluaran* (sumber laci).
**Field:** tanggal bisnis, kategori, keterangan, nominal, penerima/vendor, **sumber** (`drawer` / `other`).

**Aturan bisnis**
1. **Sumber laci (`drawer`):** wajib ada shift terbuka; tercatat di shift tersebut dan **mengurangi `expected_cash`**. **Sumber lain (`other`):** dibayar di luar laci; tidak memengaruhi kas shift.
2. Kasir mencatat pengeluaran `drawer` (hanya di shift sendiri); Admin dapat mencatat `drawer`/`other`.
3. Kategori bawaan (seed): Operasional, Listrik/Air, Transport/Bensin, Upah/Gaji, ATK/Perlengkapan, Lain-lain; Admin dapat menambah.
4. Koreksi = **void oleh Admin** dengan alasan (tidak ada hapus); diaudit; hari yang sudah ditutup terkunci.
5. Masuk laporan Z, laporan harian (tutup hari), dan laporan pengeluaran per kategori/periode.

**Dibangun:** menu *Pengeluaran* (Admin, di grup Kas & Harian) → daftar dengan ringkasan *Dari laci / Sumber lain / Total* (pengeluaran dibatalkan tidak dihitung), filter kategori, sumber, status, tanggal, dan cari nomor/keterangan/penerima. Tombol *Pengeluaran* membuka form (kategori, nominal, keterangan, dibayar ke, sumber). Sumber **Laci kasir** memilih laci dari shift yang sedang berjalan (tombolnya nonaktif bila tidak ada shift) dan mewarisi tanggal bisnis shift itu; sumber **Lainnya** punya tanggal sendiri (bawaan hari ini, tidak boleh di masa depan) dan tidak menyentuh kas. Nomor `PGL/{prefiks}/{YYMM}/{urut}`; `client_uuid` mencegah dobel simpan. Tombol *Kategori* membuka dialog tambah, ubah nama, dan aktif/nonaktif (kategori tidak dihapus; kategori nonaktif tidak bisa dipilih untuk pengeluaran baru); enam kategori bawaan dibuat seeder toko. **Dari layar kasir:** tombol *Pengeluaran* di bar atas membuka dialog untuk mengambil uang dari laci **shift sendiri** (kategori, nominal, keterangan, dibayar ke) beserta daftar yang sudah diambil di shift itu; kasir tidak memilih sumber atau shift dan tidak bisa membatalkan. **Efek ke kas:** `ShiftService::summarize()` mengurangi `expected_cash` dengan pengeluaran laci yang tercatat (menambah `drawer_expenses`); dialog Tutup Shift, Rekap Shift, dan Detail Shift menampilkannya. Pencatatan mengunci baris shift, jadi tidak ada pengeluaran yang masuk saat shift sedang ditutup. **Batalkan** (Admin, alasan wajib, ada dialog konfirmasi) tidak menghapus: baris tetap tampil sebagai *Dibatalkan* dengan alasan dan nama pembatal. **Pengeluaran laci dari shift yang sudah ditutup tidak bisa dibatalkan**, karena tunai seharusnya sudah dihitung dan selisihnya diputuskan di Rekap Shift; pengeluaran sumber lain bisa dibatalkan kapan saja sampai tutup hari ada. **Belum:** kunci hari tertutup (menunggu Tutup Hari), laporan pengeluaran per kategori, dan cetak.

---

### 7.7d F3h — Tutup Hari — **R1**

**Tujuan:** penutupan akhir hari oleh Admin: rekonsiliasi semua shift, snapshot laporan harian, dan penguncian transaksi.

**Layar:** Tutup Hari (pilih tanggal, checklist prasyarat, ringkasan angka, catatan, tombol *Tutup Hari*) · Laporan Harian (cetak) · Riwayat Tutup Hari. Memakai layar Rekap Shift untuk memutuskan selisih kas.

**Prasyarat (checklist):** semua shift pada `business_date` berstatus `closed`; semua selisih kas **sudah diputuskan** (disetujui atau ditanggung kasir); tidak ada retur `pending`. *Peringatan saja:* surat jalan belum selesai, void pending.
**Ringkasan:** jumlah nota, penjualan per metode, retur & refund tunai, pengeluaran (laci / lain), tunai seharusnya total, tunai dihitung total, selisih total, setoran total.

**Aturan bisnis**
1. Hanya Admin; hari tanpa transaksi boleh ditutup. Satu `daily_closings` per tanggal bisnis.
2. **Tanggal bisnis** = tanggal buka shift (`cash_shifts.business_date`); shift yang melewati tengah malam tetap memakai tanggal buka. `sales` dan `expenses` mewarisi tanggal bisnis shift.
3. **Efek penguncian:** shift tidak dapat dibuka pada tanggal itu, dan pengeluaran sumber lain pada tanggal itu tidak dapat ditambah atau dibatalkan (pengeluaran laci terkunci lewat shift yang sudah ditutup). Nota hari itu tetap dapat di-void pada hari berikutnya (void nota COD, 7.5): voidnya dibukukan pada hari void, dan snapshot hari tertutup tidak berubah. Retur atas nota dari hari yang sudah tertutup tetap boleh, tetapi dicatat pada tanggal bisnis berjalan. Opname tidak terkunci.
4. **Buka kembali** hanya oleh Super Admin dengan alasan (diaudit); status `reopened` dan harus ditutup ulang.
5. Angka di `daily_closings` adalah **snapshot** saat tutup; laporan harian mencetak snapshot itu (bukan menghitung ulang).
6. Tutup hari **menggantikan** laporan Z gabungan; laporan Z per shift tetap ada.

**Dibangun:** menu *Tutup Hari* (Admin, grup Kas & Harian) → `/t/{kode}/daily-closings/{tanggal}` (alamat tanpa tanggal membuka hari ini; tanggal yang belum tiba tidak ditemukan). Halaman memuat judul tanggal dengan *Ganti tanggal*, kartu **Sebelum menutup**, catatan penutupan, tombol *Tutup Hari & Kunci Transaksi* (ada dialog konfirmasi), kartu **Ringkasan**, dan **Riwayat** sepuluh hari terakhir yang ditutup atau dibuka kembali. Daftar prasyarat: *shift masih terbuka*, *selisih kas belum diputuskan* (dengan tautan ke shift), dan *retur menunggu persetujuan* menghalangi tombol; *surat jalan belum selesai* hanya pengingat. Hari tanpa transaksi boleh ditutup. Penutupan mengunci semua register lebih dulu (shift yang dibuka, pengeluaran sumber lain yang dicatat atau dibatalkan pada saat yang sama menunggu atau ditolak oleh hari yang tertutup), mengecek ulang daftar di dalam transaksi database, dan menyimpan snapshot ke `daily_closings` (jumlah shift dan nota, penjualan per metode dengan tunai setelah kembalian, retur disetujui dan refund tunai, pengeluaran laci dan sumber lain, serta tunai seharusnya, dihitung, selisih, dan setoran dari shift hari itu). Retur dihitung ke hari shift tempat retur dibuat. **Hari tertutup menampilkan snapshot**, bukan hitungan baru, dan punya tombol *Cetak Laporan Harian* (A4 di jendela baru; angka dari snapshot ditambah baris per shift). **Penguncian yang berlaku:** buka shift pada tanggal itu ditolak; pengeluaran sumber lain pada tanggal itu tidak bisa ditambah atau dibatalkan (pengeluaran laci sudah terkunci lewat shift yang ditutup). **Buka Kembali** hanya Super Admin, alasan wajib; status menjadi *Dibuka kembali* (kunci terlepas) dan hari ditutup ulang pada baris yang sama dengan alasan tetap tersimpan. **Belum:** nota void, pengubahan nota, serta retur atas nota lama belum punya aturan kunci karena void nota belum dibangun. **Pengingat di dashboard (14 Des 2026):** kartu *Perlu tindakan* memuat grup *Hari belum ditutup*: hari bisnis yang sudah lewat, punya shift, dan belum berstatus ditutup (hari yang dibuka kembali dihitung belum ditutup); hari tanpa shift dan hari ini tidak ikut. Lima hari tertua ditampilkan, masing-masing menaut ke halaman Tutup Hari hari itu, dan jumlah seluruhnya masuk hitungan *Perlu tindakan*. Hanya tampil bagi yang punya izin `daily_closings.manage`, karena yang lain tidak bisa menindaklanjutinya.

---

### 7.8 F3d — Pelanggan, Kredit & Piutang — **DITUNDA ke Fase 2** (revisi 3)

Dihapus dari Fase 1 sesuai permintaan (wireframe 16 dan 23 dihapus/diubah): tidak ada master pelanggan, metode bayar hutang, pembayaran hutang, maupun daftar piutang.
- Nota hanya menyimpan `customer_name` (teks opsional).
- **Hutang lama dari DB lama** (281 nota, ±Rp 389,6 juta): daftar diekspor ke Excel untuk penagihan manual; nominalnya disimpan di `sales.legacy_unpaid_amount` sebagai info.
- Rencana saat dibangun nanti (Fase 2, ±8–10 hari kerja): `customers`, `sales.outstanding_amount/payment_status`, `customer_payments` + alokasi per nota, umur hutang, retur yang mengurangi hutang, pembayaran hutang di kasir. Desain lengkapnya ada di riwayat dokumen v0.3.3.

---

### 7.9 F3e — Sinkronisasi, Backup Lokal & Antrean Masalah — **Fase 1b**

**Layar (Admin):** Status Perangkat (register, terakhir sinkron, antrean, **status backup lokal**) · Antrean Masalah (`sync_issues`) dengan aksi *Selesaikan* + catatan · **Impor file backup**.
**Aturan:** (1) tiap isu menyimpan konteks nota/barang; (2) `negative_stock` ditutup setelah stok dikoreksi; (3) dashboard Admin menampilkan jumlah isu terbuka; (4) impor file backup memakai idempotensi `client_uuid`, sehingga aman walau sebagian sudah tersinkron.

---

### 7.10 Laporan & Audit

**Dibangun (3 Nov 2026):**
- **Pengaturan Toko** (Admin, menu *Pengaturan Toko*, `/t/{kode}/settings`, tabel `settings` toko yang kini punya `id` supaya bisa diaudit): *Nota dan cetakan* (nama di nota, alamat, telepon, teks penutup nota, lebar kertas 58, 76, atau 80 mm; yang dikosongkan memakai data toko, teks penutup bawaannya catatan tidak dapat ditukar dan "Terimakasih Telah Berbelanja"), dipakai oleh nota, bukti retur, surat jalan, dan laporan; lebar kertas mengatur ukuran halaman nota dan bukti retur (76 mm untuk printer struk dot matrix seperti Epson TM-U220B); *Printer struk* dan *Printer surat jalan* (nama printer seperti di Windows, mis. Epson TM-U220B dan Epson LX-310) dengan toggle *Cetak langsung lewat QZ Tray*: bila aktif dan QZ Tray terpasang di komputer kasir, struk dan surat jalan langsung dicetak ke printernya tanpa dialog cetak (tombol *Cek QZ Tray* mengisi nama dari printer komputer itu, tombol *Tes* mencetak halaman uji); tanpa QZ Tray, atau bila gagal, dialog cetak browser dipakai dan nama printer hanya diingatkan di tombol cetak; *Stok opname* (ambang selisih besar dan kunci jual, lihat 7.3 butir 16), *Alasan selisih opname*, dan *Sopir*. **Satu tombol Simpan** di atas halaman menyimpan semuanya sekaligus dalam satu transaksi (pengaturan, alasan, dan sopir: ganti nama, nyalakan atau matikan, dan nama baru yang ditambahkan ke daftar); tombol itu baru aktif setelah ada perubahan. Satuan di bawahnya tetap disimpan satu per satu di dialognya, karena daftarnya berhalaman dan bisa dihapus. Modal awal shift tidak diatur di sini: ia ikut sisa laci shift sebelumnya (7.6). Semua pengaturan cetak memakai margin kertas 0 supaya header dan footer browser tidak ikut tercetak.
- **Laporan Penjualan** (Admin, grup menu *Laporan* sendiri di sidebar, item *Laporan Penjualan*, `/t/{kode}/reports/sales`; laporan lain ditambahkan sebagai item di grup yang sama): periode bebas (bawaan satu bulan penuh ini, tanggal 1 sampai akhir bulan, jadi hari yang belum lewat tampil tanpa penjualan; kedua tanggal wajib diisi, kolom yang dikosongkan diberi tanda wajib dan laporan tidak dimuat ulang, dan rentang yang tidak lengkap di alamat dianggap tidak diisi, jadi kembali ke bulan ini, paling lama 366 hari; awal yang melewati akhir ditukar). Isinya penjualan bersih (penjualan nota selesai dikurangi retur disetujui pada **hari bisnis shift tempat retur dibuat**, sama dengan Tutup Hari dan Dashboard, jadi retur pukul 00:30 dari shift yang dibuka kemarin masuk ke hari kemarin; nota void tidak dihitung), jumlah nota, laba kotor estimasi (penjualan dikurangi modal saat dijual, dikurangi laba barang yang diretur; modal = harga beli terakhir sampai FIFO R2). Urutan di layar: grafik per hari di paling atas (dua batang per hari, penjualan bersih dan laba kotor, pada satu skala dan satu dasar supaya naik-turunnya terbaca), kartu ringkasan di bawahnya (tiap kartu memuat **perbandingan dengan periode sebelumnya**: ▲/▼ persen untuk penjualan bersih, nota, dan laba; periode pembandingnya sepanjang hari periode ini yang sudah lewat, tepat sebelum periode ini, jadi bulan yang belum selesai dibanding separuh bulan sebelumnya, bukan sebulan penuh; tanpa persen bila periode sebelumnya nol; ditambah **nota biasa** dan margin laba; nota biasa = **median** nilai nota dan median jumlah jenis barang per nota, bukan rata-rata, karena beberapa nota besar menarik rata-rata jauh dari yang dibeli kebanyakan pelanggan; dihitung database dengan window function, nota void dan di luar periode tidak ikut; rata-rata nilai nota ditampilkan kecil di sebelahnya karena rata-rata × jumlah nota = penjualan, dan selisihnya dengan median menunjukkan seberapa besar nota besar menentukan omzet), laba per barang (**paginasi di server**, pilihan 7, 15, atau 30 per halaman dan mulai dari 7, semua barang bisa dibuka; param `products_page` dan `products_per_page`, halaman di luar jangkauan jadi halaman terakhir, ukuran di luar pilihan jadi 7), metode bayar dan **penjualan per kategori atau merek** bersebelahan (menggantikan per kasir, yang sengaja tidak ada lagi di layar maupun lembar cetak karena yang laku lebih menggambarkan barangnya daripada kasir yang melayani; tabel server-side dengan tombol pilih Kategori/Merek, 5 atau 10 baris per halaman, urut menurut nama, penjualan, laba, atau margin dengan klik judul kolom, bawaan penjualan terbesar; angkanya dari baris barang yang sama dengan tabel laba per barang, jadi setelah retur dan dengan rugi dead stock, dan jumlahnya sama; barang tanpa kategori atau merek satu baris sendiri; param `groups_by`, `groups_page`, `groups_per_page`, `groups_sort`, `groups_direction`), lalu dua kartu **retur**: **nasib barang retur** (bernilai modal, karena satuan barang berbeda tidak bisa dijumlah: yang diretur pada periode; hasil pemeriksaan gudang retur yang diposting pada periode, dipecah menjadi bisa dijual lagi (harga penuh), barang rusak (DG, dijual lebih murah) dan dead stock beserta persennya dari yang diputuskan, yang bisa berasal dari retur sebelum periode karena pemeriksaan tidak terikat pada retur tertentu; dan isi gudang retur saat ini yang menunggu diperiksa, berapa pun periodenya) dan **barang paling sering diretur** (5 teratas beserta persennya dari yang terjual pada periode itu); **sengaja tidak ada void atau retur per kasir dan tidak ada alasan retur**, karena yang kembali lebih menggambarkan barang yang dijual daripada orang yang menjualnya (kasir bisa saja kebagian barang yang jelek) dan alasan diketik bebas sehingga terlalu luas untuk dibaca; dimuat sebagai deferred props `return_details`, lalu tabel per hari di paling bawah (semua hari periode ditampilkan, terlama di atas seperti grafik, karena datanya satu paket dengan grafik). Layar memuat bagiannya sebagai **deferred props** Inertia (`summary` = total, per hari, dan jumlah barang tanpa harga beli; `comparison` = periode sebelumnya dan persen perubahannya; `payments` = metode bayar; `products` = satu halaman laba per barang; `groups` = satu halaman penjualan per kategori atau merek), masing-masing satu grup sehingga halaman tampil dulu dengan kerangka dan tiap bagian terisi sendiri-sendiri; ganti halaman barang hanya meminta `products` (partial reload), bagian lain tidak dihitung ulang. Lembar cetak tetap satu paket (`report`) dengan 30 barang teratas, per hari (hari tanpa penjualan tetap tampil), per metode bayar (angka **penjualan sebelum retur**: retur tidak terikat pada kasir atau metode bayar nota aslinya, sehingga kartu metode bayar menutup dengan baris *Penjualan*, *Retur disetujui*, dan *Penjualan bersih*; tunai setelah kembalian, COD terpisah menjadi *sudah diantar* dan *belum diantar*, dan uang muka pesanan serta kredit retur muncul bila ada, sehingga semua baris menjumlah ke penjualan), dan 30 barang dengan laba terbesar beserta margin dan jumlah barang seluruhnya. **Void** dibukukan pada **hari bisnis void** (seperti Tutup Hari, lihat 7.5): nota yang dijual di satu hari dan di-void di hari lain tetap tampil di penjualan hari jualnya dan di kolom *Void* hari void, tidak pernah dua kali atau tak ada; kolom itu muncul bila ada void pada periode. Barang yang terjual tanpa harga beli diberi peringatan (labanya sama dengan penjualannya). Retur membalik seluruh laba barang yang kembali karena barangnya menunggu di gudang retur; yang kemudian diputuskan **dead stock** (lewat Pemeriksaan Retur, atau lewat opname rutin berkeputusan Rusak) dicatat sebagai **rugi sebesar modalnya** (jumlah dead stock × modal saat opname diposting), dikurangkan dari laba pada tanggal posting opname: tampil sebagai kolom `dead_stock_loss` per hari, keterangan "sudah dikurangi rugi dead stock" di kartu laba dan lembar cetak, dan ditambahkan ke kolom *Modal* barang di tabel laba per barang (barang yang hanya punya dead stock pada periode itu ikut terdaftar dengan laba negatif). Dead stock dari opname yang tidak membuat selisih tidak dihitung, karena barangnya tidak jadi dipindah. Barang yang diputuskan **DG** tidak dihitung saat posting: ia dijual kemudian sebagai barang DG dengan modal barang asal, sehingga harga di bawah modal sudah tampil sebagai laba yang lebih kecil saat terjual (menghitungnya di posting berarti dua kali). Selisih kurang yang bukan Rusak (hilang, dan sebagainya) belum masuk laporan ini. Periode yang lebih panjang dari 366 hari dipotong dari awalnya dan halaman memberi tahu, dengan kolom tanggal ikut disesuaikan. Tombol *Cetak* membuka lembar A4 di jendela baru. **Belum:** ekspor Excel untuk tab Ringkasan, Laba bersih, Barang & kategori, Retur & void, dan Selisih kas.
- **Laporan Stok** (Admin, izin sama `reports.view` yang kini berlabel *Lihat laporan (penjualan dan stok)*, item *Laporan Stok* di grup *Laporan*, `/t/{kode}/reports/stock`): stok **saat ini**, tanpa filter tanggal (tanggal baru dipakai nanti pada laporan pergerakan stok per periode). Tiga bagiannya dimuat sebagai **deferred props**, masing-masing satu grup (`summary`, `groups`, `positions`), sehingga halaman tampil dulu dan tiap bagian terisi sendiri: **kartu ringkasan** (barang aktif; nilai stok jual estimasi = stok × harga beli terakhir; di bawah minimum; stok habis; stok negatif; dead stock dan retur menunggu diperiksa, keduanya bernilai modal; kartu hitungan bisa diklik untuk mempersempit tabel di bawahnya), **nilai stok jual per kategori atau merek** (server-side, 5 atau 10 baris, terbesar dulu beserta porsinya; barang tanpa kategori atau merek satu baris sendiri) dan **posisi stok per barang** (server-side, 15, 30, atau 50 per halaman, bawaan urut nama; kolom stok jual, dead stock, retur menunggu, harga beli, dan nilai stok jual; **semua kolom bisa diurutkan dengan klik judulnya**, klik lagi membalik arah, kolom baru dimulai dari A ke Z untuk nama dan dari terbesar untuk angka, barang yang sama nilainya tetap urut nama, dan urutan dikerjakan server sehingga berlaku lintas halaman; nilai stok jual diurutkan dengan stok negatif dihitung nol; cari nama atau SKU, kategori, merek, dan kondisi stok; param `search`, `category`, `brand`, `status`, `positions_page`, `positions_per_page`, `positions_sort` (`name`, `sellable_stock`, `dead_stock`, `returns_stock`, `cost_price`, `sellable_value`), `positions_direction`, `groups_by`, `groups_page`, `groups_per_page`; halaman di luar jangkauan jadi halaman terakhir, nilai yang bukan pilihan diabaikan). Isinya barang aktif dan barang nonaktif yang masih punya stok. Nilai hanya dihitung dari stok yang ada: stok negatif dihitung terpisah (kartu *Stok negatif*, tanda merah di tabel) dan tidak mengurangi nilai, dan barang berstok tanpa harga beli bernilai nol serta diberi peringatan. Jumlah antar-barang tidak dijumlahkan karena satuannya berbeda, hanya nilainya. *Di bawah minimum* memakai definisi yang sama dengan daftar barang dan dashboard (termasuk yang habis dan punya minimum); barang nonaktif tidak pernah dianggap menipis atau habis. **Tab Perputaran** (`/t/{kode}/reports/stock/restock`, izin `reports.view` yang sama; dulu bernama *Perlu restok*, alamatnya tidak diubah): seberapa cepat stok berputar dan, karena itu, apa yang perlu dibeli. Tampilan bawaannya *Perlu dibeli*: barang yang stok jualnya tidak akan cukup, beserta berapa hari stoknya bertahan dan berapa yang disarankan dibeli. Tombol *Semua barang* (param `show=all`) menampilkan semua barang aktif yang punya stok jual atau terjual pada periode itu, termasuk barang rusak (DG) yang tidak punya saran beli, dengan urutan bawaan yang paling banyak terjual dulu; barang nonaktif dan yang hanya punya dead stock atau stok retur tidak ikut. **Rata-rata terjual per hari** = penjualan nota selesai pada N hari terakhir dibagi N, atau dibagi jumlah hari sejak nota selesai pertama toko bila itu lebih sedikit dari N, supaya toko yang riwayatnya masih pendek tidak dibaca menjual lebih lambat dari kenyataan (pilihan 6 bulan, 1 tahun, atau 2 tahun, yaitu 365, 180, atau 730 hari, bawaan 1 tahun; param `window`; pilihan sependek 7 atau 30 hari sengaja tidak ada karena barang yang perputarannya lambat baru terbaca lajunya dari penjualan yang lebih panjang, dan ringkasan stok memakai pilihan pertama ini untuk barang terlaris dan yang paling cepat habis; nota void tidak dihitung, retur tidak dikurangkan). **Stok yang diinginkan** = yang terbesar antara stok minimum barang dan rata-rata terjual per hari × jumlah hari cukup (pilihan 7, 14, atau 30 hari, bawaan 14; param `cover`). **Saran beli** = stok yang diinginkan dikurangi stok jual sekarang (stok negatif dihitung nol), dibulatkan ke atas ke satuan dasar; barang masuk daftar bila saran belinya lebih dari nol, yaitu di bawah minimum atau akan habis dalam jumlah hari cukup itu. **Cukup untuk** = stok jual ÷ rata-rata terjual per hari: 0 bila habis, kosong bila barang tidak terjual pada periode itu (ia masuk daftar karena minimumnya, dan diurutkan setelah yang terjual). Barang rusak (DG) tidak ikut karena tidak dibeli, begitu juga barang nonaktif. Kolom *Perputaran* = terjual ÷ stok jual sekarang (kosong bila stoknya habis; makin besar makin cepat laku, dan di bawah 1× berarti stok sekarang lebih banyak daripada yang terjual), *Nilai stok* = stok jual × harga beli terakhir, dan *Cukup untuk* tampil dalam tahun bila setahun atau lebih. Stok yang dipakai adalah stok hari ini, bukan rata-rata selama periode, jadi barang yang lama habis tampak lebih cepat berputar daripada kenyataannya. Kartu (deferred `summary`): **perputaran stok** seluruhnya (harga pokok barang yang terjual pada periode, `sale_items.cost_total`, ÷ nilai stok jual sekarang, dengan keterangan setara stok habis tiap berapa hari), jumlah barang perlu dibeli, perkiraan biaya beli (saran × harga beli terakhir, estimasi; barang tanpa harga beli dihitung nol dan diperingatkan), jumlah barang habis padahal laku, dan jumlah di bawah minimum. Bila penjualan yang tercatat lebih pendek daripada periode, tampil pemberitahuan berisi tanggal nota selesai pertama (`first_sale_on` dan `history_days` pada `summary`), seperti tab *Tidak terjual*. Tabel (deferred `products`) server-side, 15, 30, atau 50 per halaman, filter kategori, dan semua kolomnya bisa diurutkan dengan klik judul (bawaan paling mendesak dulu, yaitu *Cukup untuk* naik, atau yang paling banyak terjual dulu pada *Semua barang*; param `sort` = `days_left`, `name`, `sellable_stock`, `sold_quantity`, `turnover`, `stock_value`, `suggested_quantity`, `suggested_cost`, `direction`, `category`, `show`, `page`, `per_page`). Jumlah saran ditampilkan dalam satuan besar bila ada (mis. 2 DUS + 3 PCS).

**Tab tambahan Laporan Penjualan** (izin `reports.view` yang sama, periode dan batas 366 hari yang sama): **Laba bersih** (`/t/{kode}/reports/sales/net-profit`) = laba kotor tab Ringkasan dikurangi pengeluaran berstatus tercatat pada periode, baik dari laci kasir maupun sumber lain (pengeluaran yang dibatalkan tidak dihitung); isinya empat kartu (penjualan bersih, laba kotor, pengeluaran, laba bersih beserta margin bersih), pengeluaran per kategori, dan tabel per hari yang ada penjualan atau pengeluaran; karena modal memakai harga beli terakhir, laba bersih juga perkiraan. **Selisih kas** (`/t/{kode}/reports/sales/cash-differences`) = shift yang sudah dihitung pada periode (menurut hari bisnis; shift yang masih berjalan tidak ikut), selisih = uang yang dihitung kasir dikurangi yang seharusnya ada di laci, jadi minus berarti kas kurang; kas kurang dan kas lebih dijumlahkan terpisah supaya kekurangan satu shift tidak tertutup kelebihan shift lain; ada ringkasan per kasir (yang paling kurang dulu), jumlah selisih yang menunggu keputusan admin, dan daftar shift yang selisih (15 per halaman, terbaru dulu, param `shifts_page`) beserta keputusannya (menunggu persetujuan, disetujui, atau ditanggung kasir). **Kelas ABC** ada di tab *Barang & kategori*, bukan tab sendiri: barang diurutkan dari laba terbesar lalu dijumlahkan, yang membentuk 80% laba pertama kelas A, 15% berikutnya kelas B, sisanya kelas C; barang yang menambah melewati batas tetap di kelas awalnya, jadi barang dengan laba terbesar selalu A; barang yang tidak untung kelas C; kelas dihitung dari semua barang periode itu (bukan dari halaman yang tampil), ditunjukkan pada kolom *Kelas* dengan persen kumulatifnya, dan tabel bisa disaring ke satu kelas (param `products_abc` = `A`, `B`, atau `C`).

**Tab Tidak terjual** (`/t/{kode}/reports/stock/idle`, izin `reports.view` yang sama; Laporan Stok kini punya empat tab, *Posisi stok*, *Perputaran*, *Tidak terjual*, dan *Pergerakan*, lewat komponen `StockReportTabs`; tiap tab adalah halaman dengan alamat sendiri, supaya filternya tidak bertabrakan dan hanya yang dilihat yang dihitung): barang aktif yang **masih punya stok jual tetapi tidak ada nota selesai** dalam sekian hari terakhir (pilihan 30, 60, 90, 180, atau 365 hari, bawaan 365 karena ada barang yang perputarannya lambat; param `days`), beserta **modal yang tertahan** (stok jual × harga beli terakhir). Dua bagiannya dimuat sebagai deferred props, masing-masing satu grup (`summary`, `products`). Kartu: jumlah barang tidak terjual, modal tertahan beserta porsinya dari nilai seluruh stok jual barang aktif, dan jumlah yang belum pernah terjual; peringatan bila ada barang tanpa harga beli (nilainya nol). Bila penjualan yang tercatat lebih pendek daripada jumlah hari yang dipilih (atau belum ada sama sekali), tampil pemberitahuan berisi tanggal nota selesai pertama, karena "tidak terjual" belum bisa dipastikan (`first_sale_on` dan `history_days` pada `summary`). Tabel server-side (15, 30, atau 50 per halaman; param `page`, `per_page`, `category`), urut modal tertahan terbesar dulu, dengan tanggal terakhir terjual (hari bisnis nota, berapa pun lamanya) dan berapa hari lalu. Aturannya: hanya stok di gudang jual (dead stock dan retur menunggu sudah punya kartu sendiri); barang nonaktif tidak ikut karena sudah tidak dijual; nota void bukan penjualan, jadi barang yang hanya pernah terjual di nota void dihitung belum pernah terjual; retur **tidak** mengurangi penjualan (barang yang terjual lalu diretur tetap dianggap terjual); **stok opname tidak dihitung sebagai penjualan** (kalau dihitung, stok awal hasil opname membuat semua barang tampak terjual dan daftarnya selalu kosong); barang yang belum pernah terjual tampil dengan label *Belum pernah terjual*, termasuk yang baru ditambahkan, karena stok yang belum laku sama sekali justru yang dicari laporan ini. Arti "bergerak" di tab *Pergerakan* berbeda: di sana semua pencatatan stok. **Tab Pergerakan** (`/t/{kode}/reports/stock/movements`, izin `reports.view` yang sama): bagaimana stok jual tiap barang bergerak dalam satu periode, dibaca dari buku stok (`stock_movements`). Periode bebas seperti Laporan Penjualan (bawaan bulan ini, paling lama 366 hari, awal yang melewati akhir ditukar; param `from`, `to`). Kolom per barang: **awal periode**, **terjual**, **void nota**, **retur**, **opname**, dan **akhir periode**, dalam satuan dasar barang dan bertanda seperti di buku stok (penjualan bernilai minus), sehingga awal + terjual + void + retur + opname = akhir. *Opname* memuat penyesuaian opname dan saldo awal. Hanya gudang jual yang dibaca: dead stock dan gudang retur adalah stok lain; barang yang kembali ke gudang retur baru sampai ke rak lewat pemeriksaan, yang berupa opname, jadi kolom *Retur* hanya retur yang langsung masuk rak. Hari yang dipakai adalah hari kalender pergerakan, seperti Histori Stok, bukan hari bisnis. Hanya barang yang bergerak pada periode itu yang tampil (barang yang sudah dihapus tetap tampil, karena itu sejarah). Tiga kartu (deferred `summary`): jumlah barang bergerak, nilai modal yang keluar lewat penjualan (terjual dikurangi void dan retur), dan nilai modal perubahan karena opname (plus = stok lebih ditemukan, minus = stok kurang), semuanya memakai harga beli terakhir, jadi estimasi; satuan antar-barang tidak dijumlahkan. Tabel (deferred `products`) server-side, 15, 30, atau 50 per halaman, bawaan urut nama, dengan pencarian nama, SKU, atau barcode dan filter kategori. Semua kolom bisa diurutkan dengan klik judulnya (aturan arah seperti tab Posisi stok; kolom *Terjual* diurutkan menurut jumlah yang terjual, jadi "terbesar dulu" berarti yang paling banyak terjual, bukan angka minus yang terbesar; *Opname* dan *Akhir periode* menurut angkanya yang bertanda; barang yang sama nilainya tetap urut nama). Param `search`, `category`, `page`, `per_page`, `sort` (`name`, `opening_quantity`, `sold_quantity`, `voided_quantity`, `returned_quantity`, `counted_quantity`, `closing_quantity`), `direction`; halaman di luar jangkauan jadi halaman terakhir, nilai yang bukan pilihan diabaikan.

**Ekspor Excel (14 Des 2026):** tab *Posisi stok*, *Perputaran*, *Tidak terjual*, dan *Pergerakan* masing-masing punya tombol *Excel* di kanan atas yang mengunduh tabelnya (`/t/{kode}/reports/stock/{positions,restock,idle,movements}/export`, izin `reports.view`). Isinya semua barang di semua halaman, dengan filter dan urutan yang sedang tampil di layar (halaman dan ukuran halaman diabaikan); bacanya lewat service dan resource yang sama dengan layar, sehingga file dan layar tidak bisa berbeda. Jumlah dalam satuan dasar barang (kolom *Satuan*), uang dan jumlah berupa angka, tanpa baris jumlah. Nama file `Laporan <nama laporan> <toko> <tanggal atau periode>.xlsx`. **Belum:** cetak untuk keempat tab, dan ekspor tab *Ringkasan* dan *Selisih opname*, dan filter gudang. (Tab *Nilai stok* punya Excel-nya sendiri sejak 15 Des 2026; lihat 7.1.)

**Unduhan Excel di latar belakang (16 Des 2026):** tombol *Excel* di Daftar Barang dan keempat tab laporan stok tidak lagi mengunduh langsung. Tombol meminta file lewat POST ke alamat ekspor yang sama (filter di query string); server mencatatnya di tabel toko `report_exports` (pemilik, judul, status Menunggu/Diproses/Siap diunduh/Gagal, sheet dan jumlah baris yang sudah ditulis) lalu menjawab `202` seketika. File ditulis sesudah respons terkirim (`dispatch(...)->afterResponse()`, tanpa antrean karena hosting bersama tidak punya worker) ke `storage/app/private/report-exports/{kode toko}/`. Jendela kecil di pojok kanan bawah (ada bila pengguna punya `products.manage`, `reports.view`, `purchase_reports.view`, atau `expense_reports.view`) muncul selama ada file yang belum diunduh (sedang disiapkan atau siap, juga yang gagal selama 10 menit) dan memuat daftar file milik pengguna itu sendiri: progres diperbarui tiap 2,5 detik selama ada yang diproses, dengan tombol unduh dan hapus. Jendela bisa dikecilkan menjadi tab kecil ("2 laporan disiapkan" atau "1 laporan siap diunduh") dan hilang sendiri saat semua file sudah diunduh. Baris yang tidak bergerak 5 menit (proses mati di tengah) ditandai Gagal. File dihapus begitu diunduh (barisnya langsung hilang dari daftar); yang tidak pernah diunduh disimpan 3 hari, lalu perintah `report-exports:prune` (terjadwal harian lewat `schedule:run`) menghapusnya. Ekspor laporan lain (penjualan, pembelian, pengeluaran, nilai persediaan) dan ekspor pusat masih mengunduh langsung.

**Fase 1 (toko):** penjualan harian/periode (per kasir, metode bayar, **bersih setelah retur**), laba kotor per barang (HPP FIFO), **nilai persediaan FIFO per gudang**, stok per gudang (jual vs dead stock), stok minimum, histori stok, **pembelian per supplier (dipesan vs diterima, sisa)**, penerimaan per supplier/kontainer (nilai barang & biaya kontainer), selisih opname, rekap shift & selisih kas, **pengeluaran per kategori**, **retur**, **laporan harian (tutup hari)**; (1b) antrean sinkronisasi. Ekspor Excel/PDF.
**Audit Trail:** per model/user/tanggal (old → new) di pusat dan toko.
**Laporan Pembelian (15 Des 2026)** (Admin, menu *Laporan Pembelian* di grup *Laporan*, izin sendiri `purchase_reports.view` yang diberikan ke Admin Toko lewat migrasi; dua tab, masing-masing halaman dengan alamat sendiri, periode bebas seperti Laporan Penjualan dengan batas 366 hari, tombol *Excel* di kanan atas, dan datanya satu deferred prop `report`): **Per supplier** (`/t/{kode}/reports/purchases`) = nota yang ditulis pada periode (menurut tanggal nota; status Dipesan, Dikirim, dan Selesai, sedangkan Draft dan Dibatalkan tidak dihitung), per supplier dengan nilai nota terbesar dulu: jumlah nota, **dipesan** (jumlah nota), **diterima** (barang yang diterima baik pada penerimaan yang disetujui, menurut harga di baris nota, jadi penerimaan yang dibatalkan tidak dihitung), **belum datang** (pada nota yang masih Dipesan atau Dikirim: nilai nota dikurangi yang sudah diterima) dan **rusak dan kurang** (pada nota yang Selesai: nilai nota dikurangi yang diterima baik, yaitu yang rusak atau kurang dan diklaim ke ekspedisi atau supplier); dipesan = diterima + belum datang + rusak dan kurang, sehingga angkanya selalu menutup. **Penerimaan** (`/t/{kode}/reports/purchases/receiving`) = penerimaan gudang yang disetujui pada periode (menurut tanggal barang tiba), per supplier barangnya dengan modal terbesar dulu: jumlah penerimaan, **nilai barang** (diterima baik × harga nota), **ongkos ekspedisi** (biaya ekspedisi per satuan dasar yang dicatat saat disetujui × yang diterima baik), **modal** (keduanya), **barang rusak** (nilai yang tiba rusak, tidak masuk modal), dan **klaim ekspedisi** dan **klaim supplier** (jumlah yang dicatat saat penerimaan disetujui). Satu penerimaan (satu kontainer) bisa memuat barang beberapa supplier dan dihitung sekali untuk tiap supplier, tetapi hanya sekali pada jumlah penerimaannya. Uang dikirim sebagai string desimal. Berkas Excel: `reports/purchases/export` dan `reports/purchases/receiving/export`, satu lembar masing-masing dengan baris jumlah di akhir.

**Laporan Pengeluaran (15 Des 2026)** (Admin, menu *Laporan Pengeluaran* di grup *Laporan*, izin sendiri `expense_reports.view` yang diberikan ke Admin Toko lewat migrasi, `/t/{kode}/reports/expenses`): pengeluaran tercatat pada periode menurut hari bisnisnya; pengeluaran yang dibatalkan tidak dihitung dan hanya dihitung terpisah (kartu *Dibatalkan*). Kartu: total beserta jumlah catatan dan rata-ratanya, dari **laci kasir** dan dari **sumber lain**, dan yang dibatalkan. Lalu **per kategori** (terbesar dulu, dengan batang, jumlah catatan, pecahan laci dan sumber lain, dan porsinya; pengeluaran tanpa kategori satu baris sendiri), **per hari** (hanya hari yang ada pengeluaran, terlama dulu), dan **pengeluaran terbesar** (10 teratas). Dimuat sebagai dua deferred props dalam grup sendiri (`summary` dan `largest`). Tab *Laba bersih* di Laporan Penjualan tetap memuat pengeluaran per kategori untuk membandingkannya dengan laba. Excel (`reports/expenses/export`) berisi tiga lembar: *Per kategori*, *Per hari*, dan *Rincian* (setiap pengeluaran dengan nomor, kategori, sumber, penerima, dan keterangan, dibaca satu per satu supaya setahun tidak ditahan di memori).

**Laporan Gabungan (15 Des 2026)** (hanya Super Admin, menu *Laporan Gabungan* di Pusat, `/pusat/laporan`; sebelumnya dicatat sebagai Fase 2): penjualan semua toko berdampingan untuk akuntansi, periode bebas seperti Laporan Penjualan. Per toko: penjualan kotor, retur, penjualan bersih, jumlah nota, laba kotor, pengeluaran, dan laba bersih, ditambah jumlahnya dan margin laba kotor. Angkanya **sama dengan Laporan Penjualan tiap toko** (hari bisnis yang sama, perkiraan modal yang sama), karena dibaca lewat service yang sama (`SalesReportService::periodTotals`) di dalam database tiap toko; nama toko menaut ke laporan penjualannya pada periode itu. Toko yang masih disiapkan atau gagal disiapkan tidak ditampilkan (belum punya data); toko nonaktif tetap tampil dengan label. Toko yang databasenya tidak bisa dihubungi tetap tampil tanpa angka dan **tidak ikut dijumlahkan**, dengan peringatan jumlah toko yang hilang, supaya satu toko yang bermasalah tidak menjatuhkan seluruh laporan dan jumlahnya tidak disangka seluruh toko. Setiap toko memakai service laporan yang baru karena service itu mengingat hari yang sudah dihitung menurut periode, dan yang dipakai bersama akan memberikan hari toko pertama kepada semua toko sesudahnya. Dimuat sebagai satu deferred prop `report`, dan ada ekspor Excel (`/pusat/laporan/export`, satu lembar *Per toko* dengan baris jumlah).

---

### 7.11 F4 — Migrasi Data Lama (`mitra_utama_existing` → sistem baru)

**Ruang lingkup:** barang, merek, stok, transaksi **milik Mitra Utama saja** (hutang lama = info saja, tanpa modul piutang) (`barangs.owners_id = 1`). **Data Cahaya Baru diabaikan** (keputusan Anda). Migrasi dikerjakan di M4 ("itu nanti"); yang perlu dipastikan sekarang adalah **skema barang** (6.2a). Artisan command **idempoten**, *dry-run*, laporan rekonsiliasi.

**Penyaringan "Mitra Utama saja"**
| Data | Aturan |
|---|---|
| Barang | **1.759** barang Mitra Utama (1.748 aktif) dimigrasi; 2.078 barang Cahaya Baru tidak. Sku lama disimpan di `legacy_sku` |
| Stok awal | Opname fisik barang Mitra Utama (template per gudang) |
| Nota murni Mitra Utama (±32.960) | Dimigrasi apa adanya |
| Nota murni Cahaya Baru (±35.223) | **Diabaikan** |
| **Nota campuran (19.661 ≈ 22 %)** | Hanya **baris barang Mitra Utama** yang diambil (±52.621 nota total yang memuat barang Mitra Utama). Total nota = jumlah subtotal baris tersebut (harga turunan) → ditandai `is_price_estimated = true`; pembayaran dibagi **proporsional terhadap porsi Mitra Utama**; `legacy_unpaid_amount` nota hutang campuran idem |
| Rekonsiliasi | Pembanding kewajaran: pendapatan kas harian lama untuk Mitra Utama (`kasirs.pendapatan_mu`, ±Rp 1,81 miliar). Total hasil migrasi akan **lebih kecil** dari total DB lama karena data Cahaya Baru dibuang |
| Hutang lama | Hanya nota hutang yang memuat barang Mitra Utama (nominal = porsi Mitra Utama); **diekspor ke Excel** untuk penagihan manual |

| Data lama | Tujuan | Aturan & temuan |
|---|---|---|
| `barangs` (3.837; **dimigrasi hanya 1.759 milik Mitra Utama**), `jenis` (227), `satuans` (39) | `products`, `categories`, `units` (di DB toko) | `legacy_sku`; normalisasi spasi (`MU 2409` vs `MU0922`) + cek bentrok; `status_aktif` → `is_active`; barcode lama **tidak diimpor** (kolom `products.barcode` dibiarkan kosong, sehingga `sku` yang dipakai sebagai barcode; isi nanti lewat form barang, 7.1 butir 8) |
| `brands` (513; semua barang punya merek) | `brands`, `products.brand_id` | Dimigrasi semua |
| `owners` (2: Mitra Utama, Cahaya Baru) | Mitra Utama → toko (`stores`); Cahaya Baru → diabaikan | Tidak ada tabel `owners`; kode toko Mitra Utama `mitra_utama` (DB `store_mitra_utama`) |
| `raks` (2), `gudangs` (1: MU-Besar) | `warehouses`: `Main Warehouse` (+ `Dead Stock`) | Rak tidak dimigrasi (arsip) |
| `konversi` aktif | `product_units` | ±96 % bernilai 1. **137 barang multi-satuan:** skrip menghasilkan **Excel berisi tebakan faktor** (mis. nama satuan "50 METER" → 50 × METER); Anda tinjau/koreksi; impor kembali. Barang satuan tunggal otomatis |
| Satuan boleh dibeli/dijual per toko | `product_units.is_purchasable/is_sellable` | Awal: semua satuan boleh keduanya; diatur Admin Toko setelah migrasi |
| `konversi.margin` (mis. 60 untuk harga 72.875 → 117.000) | — | Nilai lama bermakna **markup**, bukan margin → tidak diimpor sebagai persen; harga jual diimpor sebagai **nominal**, margin dihitung otomatis |
| `konversi` histori (baris soft-deleted) | `price_histories` (sumber `migration`) | Dipakai juga untuk menurunkan harga transaksi lama |
| `barangs.jumlah_rak`, `stock_moves`, `jumlah_raks` | `stock_movements.opening_balance` + satu `stock_layers` per produk | **Tidak dapat dipakai.** Opname fisik sebelum go-live; impor dari Excel per gudang (skrip + template). Template memuat kolom **modal per satuan dasar** (default usulan = harga beli aktif terakhir di DB lama) untuk layer awal |
| `transaksis` (88.161, Agu 2021–Okt 2026; hanya yang memuat barang Mitra Utama), `detail_transaksi`, `pembayarans` | `sales`, `sale_items`, `sale_payments` | **De-duplikasi** baris detail; harga item diturunkan dari histori `konversi` pada tanggal nota; total header = `transaksis.total_pembayaran` (kebenaran; nota campuran = jumlah baris Mitra Utama); selisih disimpan sebagai penyesuaian + `is_price_estimated = true` |
| Metode bayar | `sale_payments.method` | Tunai→`cash`, Transfer→`transfer`, QRIS→`qris`, EDC & Kartu→`edc` |
| `status_pembayaran = hutang` (281 nota, ±Rp 389,6 jt) | `sales` (nota `completed`), `sales.legacy_unpaid_amount = kredit` | **Tanpa identitas pelanggan** (280 atas nama "UMUM") dan tanpa catatan pembayaran. Fase 1 tidak punya modul piutang: nominal disimpan sebagai info dan daftar notanya diekspor ke Excel untuk penagihan manual |
| `status_pembayaran = pending` (15), nota tanpa catatan pembayaran (347) | Ditinjau manual | Kemungkinan keranjang tak selesai; daftar diekspor untuk keputusan |
| `nama_pembeli` selain "UMUM" (12 nilai, banyak isian sembarang) | `sales.customer_name` (teks) | Tidak dijadikan `customers` |
| `kasirs` (1.828 baris kas harian), `delivery_orders`, `return_barangs`, `kupons` | Tidak dimigrasi (arsip) | Konfirmasi bila retur lama perlu dimigrasi |

**Validasi (diukur, Jun–Okt 2026, setelah de-duplikasi):** 7.533 nota → **6.730 (89 %) cocok persis**, 583 (8 %) selisih < 5 %, ~3 % selisih lebih besar (diduga harga manual/diskon). Tahun lama belum diuji; pengujian penuh bagian dari pekerjaan migrasi.
**HPP historis:** transaksi lama tidak punya layer FIFO; HPP diturunkan dari baris `beli` pada tanggal itu bila ada dan ditandai `is_cost_estimated = true`; jika tidak ada → `null` dan laporan laba sebelum go-live ditandai *tidak akurat*. FIFO akurat berlaku mulai go-live.
**Cutover:** (1) bekukan sistem lama → (2) impor delta transaksi → (3) opname fisik semua gudang → (4) impor saldo awal → (5) ekspor daftar hutang lama ke Excel → (6) rekonsiliasi (jumlah nota, total per bulan, per metode) → (7) go-live. Simulasi penuh (*dry-run*) minimal 2 kali.

---

## 8. Kebutuhan Non-Fungsional & Keamanan

| Area | Kebutuhan |
|---|---|
| Kinerja | Pencarian barang < 300 ms (server) dan < 100 ms (cache lokal) pada ±4–50 rb barang; simpan nota lokal < 300 ms |
| Konsistensi | Mutasi stok hanya via `StockService` + transaksi DB + row lock; uji konkurensi |
| Offline (Fase 1b) | Uji otomatis: offline seharian → online, sinkron ganda, crash di tengah sinkron, jam perangkat salah, dua tab, cache terhapus + pemulihan dari file backup |
| Keamanan | Hash password, throttle login, policy per role di backend, sesi perangkat dapat dicabut, isolasi tenant diuji otomatis, data lokal minim |
| Audit | `laravel-auditing` di semua DB (4.7) |
| Backup | Server: harian per DB + uji restore (14–30 hari). PC kasir: file backup lokal (4.4) |
| Pemeliharaan | `tenants:migrate` + `schema_version`; log provisioning; antrean job dengan retry |
| Pengujian | Unit test Price/Purchase/Stock/**Costing FIFO**/Return service (termasuk invarian stok = Σ layer); feature test posting, void, retur, shift, sinkron; uji migrasi data |
| Kompatibilitas | Chrome/Edge terbaru (PC); layout kasir 1366×768; PWA terpasang di PC register |
| Navigasi | Setiap perpindahan halaman berupa tautan sungguhan (`<a href>`), supaya klik kanan → "Buka di tab baru", Ctrl/Cmd+klik, dan klik tengah bekerja: menu sidebar, nomor dokumen di daftar, dan tombol tambah/ubah. Klik biasa tetap navigasi Inertia tanpa reload (`visitUnlessNewTab`). Baris tabel yang bisa diklik tetap boleh, asal kolom pertamanya tautan. Aksi yang mengubah data (simpan, batal, void) tetap tombol, bukan tautan |

---

## 9. Roadmap

> **Urutan terbaru (v0.7, D26):** **R1 Inti** = operasional harian toko (peta menu di 0.3) → **R2** = pembelian, penerimaan kontainer, FIFO, transfer/multi-gudang, cek stok lintas toko, salin barang antar toko, migrasi transaksi lama, layar audit, laporan lengkap → **R3** = offline (Fase 1b). Tabel M1–M4 berikut adalah pengelompokan lama sebagai acuan urutan; isi R1 terbaru ada di 0.3.

**Fase 1a — go-live online (urutan pengerjaan)**
| M | Isi | Catatan |
|---|---|---|
| M1 | Tenancy, login + routing role, master toko, user/akses, audit, **master barang per toko**, barang & harga, import Excel | API **offline-ready** sejak awal (4.4) |
| M2 | Gudang & histori stok, **costing FIFO**, **pembelian dari supplier**, penerimaan kontainer (merujuk pembelian, diterima sekali), opname, **transfer antar-toko** (antar-gudang ditunda, D37), cek stok lintas toko (pusat) | |
| M3 | Kasir online + shift & kas + nota + batal/void + laporan dasar | Layar kasir Quasar |
| M4 | Retur (refund/tukar) + migrasi data (Mitra Utama) + UAT + deploy | **Go-live online, pilot 1 toko** |

**Fase 1b — offline (sesudah go-live)**
| M | Isi | Catatan |
|---|---|---|
| M5 | Offline PWA, sinkronisasi, backup lokal + antrean masalah | Biaya & risiko terbesar; didahului prototipe 3–5 hari di PC kasir nyata |

**Backlog (dicatat, tidak dikerjakan di Fase 1):** pelanggan, kredit & piutang (dihapus dulu), laporan overall akuntansi (role Accounting), transfer antar-gudang (D37; transfer antar-toko dan cek stok lintas toko sudah masuk), alokasi biaya kontainer, utang usaha / pembayaran bertahap ke supplier (bayar di muka penuh sudah dicatat di nota), penanganan dead stock lanjutan, diskon, moving average, ESC/POS langsung, PPN, retur ke supplier, fallback server localhost (hanya bila backup file tidak memadai).

---

## 10. Status Pertanyaan

### 10.1 Terjawab
| Topik | Jawaban |
|---|---|
| Master barang | **Per toko saja** (tanpa katalog pusat/publish); kebijakan satuan beli/jual diatur Admin Toko |
| Stok opname | **Masuk R1** untuk pengaturan stok |
| Penerimaan di R1 | **Tidak ada**; stok murni dari stok opname (penerimaan & pembelian = R2) |
| Modul tambahan R1 | **Buka/tutup kas, retur, surat jalan, tutup hari, pengeluaran** masuk R1; tambah toko di Master |
| Form Harga & histori harga | **Ditunda ke R2**; R1 memakai form barang sederhana (harga beli + harga jual nominal) |
| Transfer antar-toko | Fase 2; opname parsial dulu |
| Stok awal | Opname fisik OK selama bisa dimigrasi |
| Konversi 137 barang | Lewat Claude + impor Excel |
| Retur | Tanpa batas hari, approval Admin, selisih tunai boleh; dead stock nanti |
| Shift | 2/hari, modal dari sisa laci, selisih butuh approval |
| Offline | 1 kasir/toko, PC, bisa seharian, backup lokal — **dikerjakan di belakang (Fase 1b)** |
| Kredit & hutang pelanggan | **Dihapus dulu** (wireframe 16 & 23); merek tetap |
| Tukar barang pada retur | **Tetap ada**; barang pengganti dipilih di layar Retur, potongan nilai retur otomatis (bukan metode bayar kasir) |
| Piutang lama (Rp 389,6 jt, 281 nota) | Info saja (`legacy_unpaid_amount`) + ekspor Excel; tanpa modul piutang |
| Pembelian dari supplier | **Modul terpisah** dari penerimaan kontainer; penerimaan merujuk pembelian dan menerimanya sekali |
| Owner | **Owner = nama toko**; **hanya Mitra Utama** yang menjadi toko, Cahaya Baru diabaikan; tidak ada laporan/atribut owner |
| Void/retur saat offline | Cukup menunggu online |
| Backup lokal | Pilih yang paling mudah → **file backup otomatis** (PWA), bukan server localhost |
| Kebijakan satuan boleh dibeli/dijual | Pusat mengisi nilai awal; **Admin Toko juga bisa mengubah** di daftar barang tokonya |
| Approval selisih kas bila Admin tidak hadir | Shift menunggu review (kasir terkunci, register tertahan); diputuskan Admin Toko untuk shift kasir dan Super Admin untuk shift Admin Toko, Super Admin bisa memutuskan shiftnya sendiri |
| Persen untung | **Margin saja** (tanpa markup) |
| Hostinger | **hPanel (Cloud/Business), bukan VPS**; DB toko dibuat manual, antrean via cron |
| Pembulatan | Tidak ada (bawaan); satu kelipatan pembulatan di Pengaturan Toko dipakai untuk harga jual dan untuk total nota (ke atas, selisihnya tidak dicetak) |
| Void | Sebelum bayar langsung (dicatat); sesudah bayar approval |
| Role Accounting | Setuju, nanti (Fase 2) |
| Cek stok lintas toko | **Hanya Super Admin** untuk sekarang (Admin Toko hanya melihat stok tokonya sendiri) |
| Costing | **FIFO** (tertua keluar dulu); basis harga jual persen (margin) tetap **harga beli terakhir** |

### 10.2 Konfirmasi yang masih dibutuhkan (ada default; tidak memblokir)
1. **Prefiks nomor nota** Mitra Utama: usul `MU` (kode toko `mitra_utama` sudah diputuskan; prefiks hanya untuk nomor dokumen agar ringkas). Boleh diubah.
2. **Skema barang (6.2a):** ada empat penyesuaian dari tinjauan ulang (tanpa kolom barcode, dua penanda aktif barang, hapus `product_units.is_active`, faktor konversi maks 3 desimal). Mohon dikonfirmasi.
3. *(Nanti, saat migrasi M4)* Nota campuran lama: hanya bagian barang Mitra Utama yang diambil dan totalnya dihitung ulang — setuju?
4. ~~**Penerimaan tanpa pembelian**~~ *(selesai 27 Nov 2026: penerimaan hanya dari baris packing list, jadi tidak ada penerimaan tanpa pembelian.)*
5. **Selama offline belum ada (Fase 1a):** cukup cadangan manual (catat di buku, Admin input *nota susulan* dengan tanggal/jam asli; ±2 hari kerja) atau tidak perlu?
6. **Tanda * pada daftar menu Anda** (surat jalan, tutup hari, pengeluaran): saya menafsirkannya sebagai **modul baru yang ditambahkan**, bukan "nanti". Benar?
7. **Surat jalan tidak mengubah stok** (hanya dokumen antar; barang pulang lewat Retur) — sesuai? Dicetak **tanpa harga**?
8. **Tutup hari mengunci** transaksi tanggal itu (void/ubah tidak bisa; buka kembali hanya Super Admin) — sesuai?
9. **Pengeluaran** punya dua sumber (laci kasir / lainnya) dan menggantikan "kas masuk/keluar" — sesuai?
10. **User & akses minimal** dianggap bagian dari Master (tanpa itu tidak ada yang bisa login) — setuju?
11. **Void sederhana oleh Admin** tetap ada di R1 sebagai katup pengaman (tidak disebut di daftar Anda) — setuju?
12. **Persen untung (margin) tidak ditampilkan di R1** (ikut Form Harga di R2); R1 hanya menampilkan harga jual dan modal nominal. Sesuai, atau persen untung read-only tetap diinginkan di R1 (±1 hari kerja)?

---

## 11. Langkah Berikutnya
1. Konfirmasi (atau biarkan default) bagian 10.2; freeze ERD v1 dan scope M1.
2. Prototipe teknis offline 3–5 hari (offline seharian → antre → sinkron → pemulihan dari file backup) di PC kasir nyata — **dijadwalkan sebelum Fase 1b**, bukan di awal.
3. (Opsional) migrasi Laravel (pusat + tenant) dari ERD v0.3.3 dan skrip profil/ekstraksi data lama.
4. Mulai M1: scaffold Laravel + tenancy + Laravel Auditing + Quasar PWA.
