# Changelog

All notable changes to Mitra Hub are recorded here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added
- **Nilai stok**, a new tab of the stock report: what the stock is worth by its FIFO layers (what is left of each layer at its cost, purchase price and freight shown apart), with the part that is only an estimate and the value in each kind of warehouse. The table lists every item with its quantity in layers, average cost, value and oldest layer, and can be narrowed to the items costed by an estimate or whose layers do not add up to their stock.
- A purchase note can be **paid at the moment it is confirmed**: the confirm window has a "Langsung dibayar" tick that asks how and when it was paid, and turns the button into **Konfirmasi & Bayar**. The confirmation and the payment are saved together (a refused payment leaves the note a draft), and the tick only appears for a user who may pay (`purchases.pay`) and a note with a bill.
- The **stock opname list** now shows who made each opname under its date, and can be narrowed to one user.
- The **stock opname detail** has a history: when it was made, finished counting, counted again, reviewed and posted, and by whom.
- A **layer list per item**, opened from the table: its layers in the order they are taken, with where each came from, plus, per warehouse, the stock against what the layers hold, so a layer that does not add up shows where.

### Changed
- **Paying a purchase note is now a step of its own.** **Konfirmasi** locks the note without asking for a payment, since a store often pays later; **Tandai Dibayar** (permission `purchases.pay`, now named for what it does) records the payment in full whenever it happens after the confirmation, while the goods are on the way or after they arrived. A confirmed note with a bill that is not marked paid shows **Belum dibayar** on the list (which can be narrowed to unpaid or paid notes) and on the note page. A note can be confirmed by anyone who may manage purchases; before, confirming a note with a bill needed the payment permission.
- The **Cat Campur** category is now called **NIPPON PAINT TINTING**. Stores that have it keep their items, and every item in it is put out of sale, so it cannot be picked at the till and only the tinting window offers it.
- The opname reason **Penambahan stok** can be chosen again for a new opname, which reverses the 1.3.0 note that removed it. It stays available until receiving goods through a purchase and the warehouse receiving runs smoothly and the stock is stable. Goods that arrive should still go through a purchase and a receipt; a count of arrivals costs its layer at the latest purchase price and marks it as an estimate.

## [1.3.0] - 2026-12-07

Fourth release: a store can now **buy from suppliers and receive the goods at the warehouse**, stock is costed by **FIFO layers with the carrier's freight included**, every price change of an item is kept in a **price history**, and the app now runs on the **WIT** clock. Still online only, still R1 scope plus what the stores asked for.

### Added

#### Purchasing
- New menus **Supplier** and **Ekspedisi** (under Data Master), **Nota Pembelian**, **Pengiriman** and **Penerimaan Gudang** (under Pembelian), each with a permission of its own.
- **Suppliers** keep an address, province and city, e-mail, NPWP and several contacts. **Carriers** (jasa logistik) have contacts, province and city, and a usual transit time; a purchase picks one, defaulting to the carrier in the supplier's city.
- A **purchase note** lists what was bought in the unit it was bought in, with the supplier's nota number and a photo or PDF of it. Its status goes **Draft → Dipesan → Dikirim → Selesai** (or Dibatalkan, with a reason): there is no partial receipt. **Konfirmasi & Bayar** pays the note in full in advance (permission `purchases.pay`; recorded on the note only, there is no payment ledger). A replacement nota may list free goods at price 0.
- A **shipment** sends whole purchases with one carrier. The carrier's packing list is written down as containers and lines (how much of a purchase line is in which container and what the carrier charged for it), and a line can be split over several containers. Filling in the departure date ships the purchases; the departure may be a planned future date, an estimated arrival is shown, and the packing list files (PDF, Excel, Word or photo, 10 MB each, 10 per shipment) can be attached. A container may hold **less than the nota says**, never more; the difference is a shortage on the supplier's side.
- **Warehouse receiving, one container at a time**: the warehouse checks what arrived good, what arrived damaged and what is short at the carrier (draft → submitted → received). Approving a receipt needs `goods_receipts.approve` (Admin Toko); preparing it needs `goods_receipts.manage` (Admin Toko and Petugas Gudang). Approving puts the good goods on the shelf and completes the purchases whose containers are all received. An approved receipt can be taken back only while its own layer is untouched.
- **Shortages and damage are always refunded, never resent**: goods short from the supplier at their value, goods short at the carrier or damaged at their value plus their freight. The refund is worked out and kept per line as a decision and an amount; the money coming back is not recorded anywhere yet.

#### FIFO costing
- Every stock movement now keeps **layers**: goods coming in make a layer worth what they cost, goods going out are taken from the oldest layer first, and the cost is written on the movement. A layer keeps the purchase price and the freight apart.
- The **freight** of a receipt line is the carrier's price for that packing list line divided by its quantity, added to the cost per base unit; the good units' cost does not change when others are short or damaged. Approving a receipt also moves the product's purchase price to that cost.
- Sales, voids and returns follow the layers: a void or return puts goods back into the layers they came from, never more than was taken. **Tinted paint** costs its base and every colorant from their own layers.
- Stock that no layer holds (opening stock, a count surplus) gets a layer costed at what the latest confirmed purchase paid, or at the product's cost price when it was never bought, and stays marked as an **estimate**. Existing stock became one estimated layer per product and warehouse.

#### Price history
- Every change of the purchase or selling price of a unit, made in the item form, in the bulk price change or by a warehouse receipt, is written to **Histori Harga** (old and new value, source, user). A page per item lists them by price, with the prices and margin of each unit now; it opens from the item list and the item form. The price changes the audit trail recorded before were copied in with their original time and user.

#### Reports and stock history
- The stock report's **Pergerakan** tab has a **Penerimaan** column (net of receipts taken back) next to **Transfer**, so opening + sold + voided + returned + received + transferred + counted still adds up to closing.

### Changed
- **Timezone**: the app now runs on **Asia/Jayapura (WIT, UTC+9)** instead of Asia/Jakarta, so times match the shop clock and the day closes at midnight WIT. Receipts, delivery notes and reports **print on the store's clock** with the zone name next to the time, whatever the zone of the printing browser; the screens follow the browser and also show the zone name.
- A **unit conversion** can be changed after an item has history, because every sale line keeps the conversion it was made with. It is refused while the item is in a running count or an unfinished customer order, and for a sealed pack while stock is held. The form asks for confirmation; the unit code stays locked.
- The opname reason **Penambahan stok** can no longer be chosen for a new opname, since goods arrive through a purchase and a receipt; opnames already made with it still count and post. A surplus found by a count stays allowed.
- The stock movement types are added to the column instead of rewriting the list, so migrations from different branches cannot drop each other's types.

### Fixed
- Purchase pages that lost their layout, and the **Konfirmasi & Bayar** dialog that crashed on open.

### Known limitations
- Rows saved before this release keep the **WIB** clock time they were stored with; they are not shifted to WIT.
- A purchase is paid in full in advance; there is no instalment, no supplier debt and no ledger of the refunds coming back. There is no return to a supplier and no resending of short goods.
- A purchase is in at most one shipment, and a purchase in a shipment cannot be cancelled.
- The Excel import does not write the price history.
- Cost per layer is also what gross profit reads, but the reports of **stock value** and the layer list per product are not built yet, nor a command that checks the layers for consistency.

### Upgrade notes
- No new packages. Run `php artisan migrate` for the central database (the new permissions, given to the Admin Toko; the Petugas Gudang gets `goods_receipts.manage`) and `php artisan tenants:migrate` for every store database (purchasing, shipments, receipts, FIFO layers, price history and the new stock movement types). The migrations can run in any order against a database that already holds transfers or price history.
- Build the frontend assets with `npm run build` before deploying.
- Other roles can be given the new permissions under Pusat → Peran & Izin.

## [1.2.0] - 2026-12-04

Third release: stores can **move stock between each other** through a request that the store holding the goods prepares and sends, and an admin can **import items from an Excel file**. Still online only, still R1 scope plus what the stores asked for.

### Added

#### Transfers between stores
- New menu **Transfer Antar Toko** under Stok, with two tabs: **Permintaan Saya** (what this store asked of others) and **Permintaan Masuk** (what others asked of this store). A badge on the menu counts the transfers waiting for this store: requests to prepare or send and shipments to receive.
- The store that **needs** goods starts the transfer. The flow is **Diminta → Disiapkan → Dikirim → Diterima**:
  1. **Diminta**: the requester picks its **own** items and quantities from its own catalogue and prints the *Surat Permintaan*. It can withdraw the request, with a reason, until the other store takes it on.
  2. **Disiapkan**: an Admin Toko or Petugas Gudang of the other store confirms the request. For each requested line it pairs one of **its own items**, types how many it can give (less than asked, or 0 when it has none: the line stays on the document) and may add **substitute** items. What can be given is agreed by phone or chat; the system records the outcome. It can reject the request, with a reason, before anything is sent.
  3. **Dikirim**: an Admin Toko sends it. This is when the giver's stock goes down, and the *Surat Jalan* is printed. A shipment can be taken back, with a reason, until it is received; the stock returns.
  4. **Diterima**: the requester counts what arrived. A line it asked for already has its item; a substitute is matched to one of its own items. A quantity that differs from what was sent needs a note and marks the document **Ada selisih**. The requester's stock goes up only now.
- Stores name the same article differently, and that is accepted: there is **no item mapping and no view of another store's stock**. Each store only reads and writes its own database; the document lives in the central database. Both stores must use the same base unit for the two items of a line.
- A substitute the requester has no item for yet can be made from its own receiving line with the **Barang baru** button (name, SKU, category, cost and selling price per base unit). It needs the permission to manage items, which the Admin Toko holds.
- Sealed packs and Inden are respected: a roll sent by the roll takes a whole pack, metres that outrun the loose wire open one, and goods set aside for a customer order are not sent. The product picker of the forms shows each item's stock and puts what is out of stock last.
- The document shows the giver's **selling price** to the requester as a hint for its own price; the giver's cost is never shown. Each step names **who** did it and when.
- A step that stopped halfway (the two databases cannot share a transaction) shows a warning and a **Lanjutkan** button that finishes it without moving stock twice.
- **Papers**: both the *Surat Permintaan* and the *Surat Jalan* print on the delivery note form, **through QZ Tray to the store's delivery note printer** (or the browser print dialog when QZ Tray is off), headed *PERMINTAAN PENGIRIMAN* and *TRANSFER ANTAR TOKO*, without a receipt number or delivery address.
- Numbers are `TRF/{prefix of the requesting store}/{yymm}/{running}`, one for both papers.
- Stock history shows "Transfer ke {store}" or "Transfer dari {store}" with the document number, and the stock report's **Pergerakan** tab has a new **Transfer** column so opening + sold + voided + returned + counted + transferred still adds up to closing. A transfer is not a sale: it does not touch turnover or profit.
- Two permissions: `stock_transfers.receive` (ask, prepare, reject, withdraw and receive) for the Admin Toko and Petugas Gudang, and `stock_transfers.manage` (send, and take a shipment back) for the Admin Toko.

#### Items
- **Excel import**: an admin downloads a template from the item list, fills it in (one row per unit of an item, rows with the same SKU make one item with its extra units) and imports it. The file is checked first and a **preview** shows the items ready, SKUs already in the store, problem rows by spreadsheet row number, and the categories and brands that would be created. Import only **creates new SKUs**, saves each item on its own and leaves out an item with any problem whole, so sending the same file twice is harmless. The rules are those of the item form; a number with a thousands separator is refused because 12.500 can be read two ways. Needs the permission to manage items; at most 1,000 rows and 2 MB per file.

#### Documentation
- Inter-store transfer in `docs/analisis-sistem.md` (decision D37, BPMN-6b, the central ERD and section 7.4c) and a standalone summary in `docs/analisis-transfer-antar-toko.md`.

### Changed
- The delivery note sheet and its form-printer text can also carry the papers of a stock transfer (own heading and labels, no receipt number, optional delivery address). Delivery notes of sales print exactly as before.
- The product picker returns the units an item can be counted in, and its stock when asked for.
- UI explanations stay short and the detail goes to a tooltip (project rule in `CLAUDE.md`).

### Known limitations
- The giver's stock is **not set aside** while a request is Disiapkan, so an item can still be sold at the till before it is sent; sending refuses when the stock no longer covers it and the giver adjusts the quantity.
- A request cannot be edited after the other store has confirmed it: reject or withdraw it and ask again. Stock mistakes found after **Diterima** are fixed by a transfer back, not by cancelling.
- Transfers move stock between the **main sellable warehouses** only; transfers between warehouses of one store are not built. The cost of the requester's item is not changed by a transfer (cost is still the last purchase price, FIFO per layer comes in R2).
- An item made from a transfer has its base unit only; other units, a barcode and a brand are added later in the item list. Its base unit must already exist in the store.
- The Excel import only creates items; it does not update existing SKUs.
- Not included yet: purchases and container receiving, price history, cross-store stock lookup and the audit trail screen (all R2). Credit, debt and customers are out of scope.

### Upgrade notes
- No new packages. Run `php artisan migrate` for the central database (the transfer tables and the two new permissions, given to the Admin Toko; the Petugas Gudang gets `stock_transfers.receive`) and `php artisan tenants:migrate` for every store database (new stock movement types, added without touching existing ones). Other roles can be given the permissions under Pusat → Peran & Izin.
- Build the frontend assets with `npm run build` before deploying.
- Printing the transfer papers through QZ Tray needs the store's **delivery note printer** to be set in the store settings.
- A store's SKU suggestion follows the prefix of its receipt code, so a store whose items already carry another prefix (for example `MB…` items in a store coded `MBT`) should have its receipt prefix aligned first.

## [1.1.0] - 2026-12-03

Second release: the cashier sells **Nippon tinted paint**, receipts and labels print straight to the store's printers, roles and permissions are editable, and the sales and stock reports, customer orders (Inden) and COD grow. Still online only, still R1 scope plus what the first stores asked for.

### Added

#### Tinting (Nippon mixed paint)
- **Tinting window** on the cashier (a green button under the search box, or F6): pick the base, add the colorants the machine mixed in, and type the price the Nippon system shows. A tinted paint is **one receipt line sold by the can**: the price, the base and the colorants are for one can, and the number of cans is set on the cart line like any other quantity.
- Stock of the base **and of every colorant** goes down with the cans, and the cost of the line is the base plus every colorant, so the existing profit reports stay right. Mixed paint cannot go back on the shelf, so a tinted line **cannot be returned or voided**.
- The receipt names the line by its colour ("12345 - Vinilex Krem") and prints no base or colorants; the cart line shows both, cut to one row with the full list as a tooltip.
- **Templates**: a mix (colour, base, size, colorants) can be saved and picked again. New menu **Template Tinting** under Barang (permission `tinting_templates.manage`) lists every template with the cans sold and when last sold, the unsold first, and deletes one without touching receipts.
- **Cat Campur** category in every store: the bases and colorants are kept there and are never sold directly (the item form takes no selling unit for them). The tinting window searches only this category. Sales of tinted paint land in it through the base.
- **Profit per colour**, split into base cost and colorant cost, in the products tab of the sales report.

#### Roles and permissions
- Roles are now rows of a table with their own permissions, edited under Pusat → Peran & Izin; extra permissions can be given to a single user. A new role, **Petugas Gudang** (counts stock and prints delivery notes), comes with it. **Every menu has a permission of its own**, so a role can be given one menu without another.
- New permissions arrive with their own migrations (receiving COD money, approving COD differences, the order history, the tinting templates) and are given to the Admin Toko.

#### Printing
- Receipts and delivery notes print **straight to a named printer through QZ Tray**: a 76 mm dot-matrix receipt as the printer's own text (font A, paper cut, drawer opened), a delivery note as form text, and the shift report and a short day-close report as ESC/POS. An admin can print a receipt again from the receipt history, and the printer settings have a test button.
- **Barcode stickers print straight to the label printer** and the sheet can be shifted sideways; **price labels** can be printed from the item list.

#### Cashier
- Keyboard navigation through the search results, the cart lines and their units, **quick access items** (Alt+1…9) in the empty cart, keyboard shortcuts in the payment window, and Tab to the quantity after adding an item. The shortcut legend is a tooltip.
- The till warns before ringing up the same cart again, and keeps a checkout's codes across a reload, so a reload never makes a second receipt.
- A receipt is **in store or delivered**; the customer defaults to "Umum".
- A line sold in a decimal quantity can be rounded up to a step the store sets (store setting); a whole quantity is never rounded.

#### Customer orders (Inden) and COD
- Customer orders are called **Inden**: a **deposit (DP)** can be taken from the payment screen, the slip prints on a paper of its own, the **Riwayat Inden** page lists them, orders and receipts link to each other, the PO number prints on the receipt and the delivery note, and a delivery note is offered when an order is collected.
- **COD settlement**: the money of a delivered COD receipt is confirmed in two steps (received, then approved when it differs), with their own permissions. Part of a COD bill, or all of it, can be paid **before delivery**; COD is handled on the delivery note.

#### Items and stock
- The SKU is filled in automatically, an item can carry its **packaging barcode**, the item list can be sorted, and the category and brand filters are searchable.
- A unit whose conversion nobody confirmed (brought over from the old system) is flagged and **cannot be sold until its real content is filled in**. The base unit of an item with no stock can be changed.
- **Bulk price change** asks for confirmation when a price would fall under its modal, and offers only the units of the picked items.
- **Stock opname** is created already counting, with products added together with their count; one reason can cover all unexplained variances; the reason **Dimusnahkan** writes off dead stock.
- **Stock report** in tabs: summary with charts and value per group, positions (including past ones), restock (the soonest to run out), idle stock, stock movements and the opname variances (only shortages count).

#### Reports
- The **sales report** is split into tabs: a summary with charts, comparison with the earlier period and grouping per category or brand; a receipt list grouped by day with day details and an Excel export of a year; products and categories with every column sortable; returns and voids; and the busy hours and days.
- A **detailed sales report** as PDF and Excel, and the receipts of the day in the day-closing report.

#### Moving from the old system
- Complete, rerunnable SQL scripts for the old items and barcodes of Mitra Utama (they flag units of unknown content), and the old system's sales after each opname are taken off the store stock until the cutover.

#### Application and deployment
- The app is named **Mitra Hub**, with its own favicon. A GitHub Actions workflow builds the app for Hostinger, which is deployed by rsync from `main` (SSH key or password) and runs the central and store migrations after each build; every request is routed into `public/`.
- An active store can change its database user, host and password; the new credentials are tested before they are saved.
- Navigation opens in a new tab from the sidebar, the lists and the add/edit buttons, the menu labels show in the mobile drawer, and the cashier button stays at the top of the sidebar.
- Per-feature technical documentation with ERD and BPMN in `docs/`.

### Changed
- A stock opname has no draft status any more (a migration removes it).
- The long explanations of the store settings are info tooltips.

### Fixed
- Clearing a cashier search box no longer leaves a non-text value in it.
- A COD receipt counts as delivered on any note that carries its goods.
- The base unit of an item is no longer flagged as unconfirmed, and the unit rows of the item form stay on one line when a unit is not valid.
- An item with no dead stock shows zero in the item list instead of a broken dash.
- Review findings on drivers, combined delivery notes, customer orders and the till's order list.

### Known limitations
- Cost is still the **last purchase price**, tinted paint included; FIFO per layer comes in R2.
- A tinting template can only be deleted or saved over, not edited, and the price of a tinted paint is typed from the Nippon system by the cashier.
- Not included yet: purchases and container receiving, transfers between warehouses, price history, cross-store stock lookup and the audit trail screen (all R2). Credit, debt and customers are out of scope.

### Upgrade notes
- Run `composer install` and `npm install` (new packages: `openspout/openspout` for Excel, `qz-tray` for printing).
- Run `php artisan migrate` for the central database and `php artisan tenants:migrate` for every store database. Existing users keep their role; the new permissions are given to the Admin Toko, and can be given to other roles under Pusat → Peran & Izin.
- Build the frontend assets with `npm run build` before deploying.
- Direct printing needs **QZ Tray** running on the cashier computer.
- To use tinting, put the bases and colorants in the **Cat Campur** category (created by the migration) and enter them as items.

## [1.0.0] - 2026-11-16

First release: **R1 Core**, the day-to-day running of a store, online only (no offline/PWA). Scope and business rules are in [docs/analisis-sistem.md](docs/analisis-sistem.md) (in Indonesian).

### Added

#### Multi-store, access and audit
- One central database (stores, users, store access) and **one database per store**; a store is identified by the path `t/{store_code}/...`.
- Username login with three roles: **Super Admin** (central dashboard), **Store Admin** and **Cashier** (cashier screen only). Everyone except a Super Admin goes straight to their store.
- Store master with provisioning of the store database (migrations and seed data), including a log and a "Try again" button. Store databases are created by hand and never created or dropped automatically.
- User and store-access management; the minimum password length is a setting.
- Audit trail (laravel-auditing) in the central database and in every store database, including item price changes.

#### Items and prices
- Item list and form per store: SKU, name, category, brand, base unit and other units with **conversion**, cost per unit, selling price per unit, sellable units and the cashier's default unit, minimum stock. Prices are not rounded and carry no VAT.
- Two-way margin (price ↔ margin %, `price = cost / (1 − margin)`), a **conversion calculator**, and **bulk price change** from the item list with a preview; a change is refused when it no longer matches the preview.
- **Sealed packs** (e.g. a roll of wire): stock stays one number in the base unit, together with a count of the packs that are still whole. A pack can only be sold whole while it is whole, a smaller unit cuts loose pieces first and only then opens a pack, and void/return put whole packs back correctly.
- Per-store unit settings, **barcode label** printing from the SKU (Code 39), and sample data imports (items and opening stock).

#### Stock
- **Stock opname** is the only way to enter or correct stock outside transactions: opening stock, physical count, variance, reason, Admin review, then posting. It supports counting arrivals, counting whole packs, and a decision for damaged goods (dead stock, a DG item, or back to sellable stock).
- Three fixed warehouses: the sellable warehouse, **Returns Warehouse** and **Dead Stock**, and a stock history (ledger) for every movement.
- Returned goods wait in the Returns Warehouse until they are inspected through an opname; approving a return waits while the same goods are being inspected.

#### Sales and cashier
- **Cashier** screen with item search and barcode scan, best sellers in an empty cart, in-stock items listed before sold-out ones, and money fields with thousands separators.
- **Split payments** (cash, transfer, QRIS, EDC), change, printed receipts, and a receipt history. Every transaction carries a `client_uuid`, so a double submit does not make a second receipt.
- **Cancel** before payment is direct (and logged); **void** after payment needs an Admin.
- **COD** with a required delivery note, including voiding a COD receipt by a cashier or an Admin while the goods have not reached the customer.
- **Customer orders** (goods not in stock yet): deposit, goods marked as arrived and set aside from stock, then collected through a receipt. Cancelling gives the deposit back.
- **Delivery notes**: the driver is picked from the store's list when the note is shipped, several receipts can share one note, stock is not changed, and notes print in the store's own format.
- **Returns**: refund or exchange (exchange is the default), Admin approval with no day limit, refund accounts, and return printing.

#### Cash, expenses and closing
- **Open/close shift** with opening cash carried over from the previous shift's drawer, deposits, blind closing, and tiered differences: a difference that does not match is held for Admin/Super Admin review. The shift recap and the end-of-shift report print each deduction apart.
- **Expenses** from the cash drawer or another source, with categories.
- **Day closing** locks the transactions of that business date, with a daily report and a reopening by someone authorised.

#### Reports and store settings
- Daily and period sales reports (by payment method, by item, returns) and a simple **profit** report based on the last cost; the cost of units sent to dead stock is deducted from profit on the day the opname is posted.
- Store settings: automatic receipt printing, locking sales while an opname is counting, the variance limit that needs a note, and more.

### Known limitations
- Online only; offline, PWA and sync were dropped from the plan.
- Cost is the **last purchase price** (a receipt's cost of goods is an estimate); FIFO per layer comes in R2.
- Not included yet: purchases and container receiving, transfers between warehouses, price history, cross-store stock lookup and the audit trail screen (all R2). Credit, debt and customers are out of scope (old debts are information only).
- Store provisioning runs synchronously inside the request; a queued job waits for the Hostinger deployment decision.
- The still-open code review findings (all minor or accepted) are in [docs/hasil-review-kode.md](docs/hasil-review-kode.md).

### Upgrade notes
- Run `php artisan migrate` for the central database and `php artisan tenants:migrate` for every store database.
- Build the frontend assets with `npm run build` before deploying.
