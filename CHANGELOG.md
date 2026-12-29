# Changelog

All notable changes to Mitra Hub are recorded here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [1.6.0] - 2026-12-29

Seventh release: **working between stores, and shorter screens**. A store can look through the items of another store and copy one into its own list, and the goods it receives from a transfer can bring the sender's modal with them. Labels and hints all over the app are shorter and use one word for one thing.

### Added

#### Items
- **Toko Lain** on the item list: browse another store's items with their stock and price, and **copy** one into a new item of ours. The form opens filled in (units, prices and modal included) to be checked and saved. An item we already have is marked, and can still be copied. It has its own permission, `products.copy_from_store`, given to Admin Toko.

#### Transfers
- **Samakan modal** when receiving a transfer: a line whose modal differs from the sender's shows both figures and a box, ticked by default, that takes over the sender's modal (shown in brackets). The item's modal, the stock layer received and the price history (source *Transfer toko*) follow it. Only users with `products.copy_from_store` see the sender's modal and can take it over.

### Changed
- **Shorter labels, hints and messages** on screens, printed sheets, Excel files and validation errors. Explanations moved into tooltips or were dropped.
- **One term for one thing**: DP, Modal, Margin, Mass Insert, Estimasi Tiba, Ongkir, Kosongkan and Cetak Ulang. The import column "Harga Beli" is now **Modal**; a file made from the old template still imports.
- The cashier page is split into smaller components and composables (internal).
- **Laporan shift** reads in the order it adds up: the COD receipts of the shift are listed before **Penjualan kotor**, which includes them, and **Pelunasan COD** (money received, not a new sale) has its own section. The same on the page, the printed report and the printer text.

### Upgrade notes
- No new packages. Run `php artisan migrate` for the central database and `php artisan tenants:migrate` for every store database, then build the frontend with `npm run build` before deploying.
- Central migrations: the `products.copy_from_store` permission and `stock_transfer_items.applied_cost`. Store migration: the *Transfer toko* price history source.
- When the store whose modal is the newest receives goods from a store whose modal is old, untick **Samakan modal**.

## [1.5.0] - 2026-12-24

Sixth release: **shipping costs and the dashboard**. The freight of a container is no longer shared over its goods (which made thin-margin items look expensive): the carrier's bill is entered per container, and what the goods do not carry is booked as an expense. The warehouse and the dashboard now say which containers should have arrived by now, the dashboard is grouped by area, and item search understands the many ways a size is written. Still online only, still R1 scope plus what the stores asked for.

### Added

#### Purchasing and shipping
- **Total ongkir per container** on the shipment form: the carrier's bill for the container, required for every container (zero is allowed). It is filled in from the freight typed on the container's lines and can be changed. The Ringkasan card is a compact table with the bill, and what part of it no line carries.
- **The freight no goods carry is booked as an expense.** When a shipment is saved with a departure date, each container's bill minus the freight on its lines (the **Ongkir** typed per item, optional) is booked as one expense in the new category **Ongkir** (source *Lainnya*, not from the drawer), dated that day and paid to the carrier, with the description "Sisa ongkir {shipment}, {container}". The category is made the first time it is needed. It is booked even when that day is already closed (the saved figures of a closed day do not change). A bill smaller than the lines is refused, and a draft books nothing, so editing or cancelling a draft never needs an expense taken back.
- **Muatan terlambat**: containers whose expected arrival date (the estimate typed, or the departure date plus the carrier's usual days) has passed without a receipt are counted on **Penerimaan Gudang** (a red chip next to the waiting count, with the date in red on the card) and on the dashboard. A container with no expected date is never counted.
- The **purchase per supplier** report shows the freight charged on the notas that are in a shipment.

#### Dashboard
- The **Perlu tindakan** card is split into one column per area: **Penjualan** (returns and COD waiting for approval, unfinished delivery notes), **Shift & kas** (cash differences waiting for review, days not closed) and **Barang & gudang** (overdue containers, returned goods not inspected), each with its own count. An area with nothing to do is left out. The overdue containers are shown only to users who may manage warehouse receiving, and each links to its receiving form.

#### Items and sales
- A **Modal + PPN** box on the item form: ticking it raises the modal by the store's PPN rate (new store setting `vat_rate`, 11% by default) and the selling price by the same amount, rounded up to the selling price step; unticking takes both back. The tick is kept on the item (`products.is_cost_plus_vat`) so the form opens as it was saved.
- A **Diambil** column on the delivery note form for goods the customer already took at the store: that quantity is not delivered but no longer counts as left to deliver, and cancelling the note gives it back. Stock is untouched, since it left when the receipt was paid.
- **Item search** (till and item list) finds a size in any spelling ("1 1/2", "11/2", "1,5" and "1.5", "5KG" and "5 KG", "L", "LT" and "LTR"), also finds by **category name** ("cat avian" finds an Avian paint), and with no sort chosen lists the names that start with a typed word before the ones that only mention it.

### Changed
- A container's freight is **never split over its goods any more**. Only the freight typed on a line goes into the cost of those goods (divided by the quantity in the base unit); the rest of the bill is the expense above. The column heading "Biaya" is now **Ongkir** on the shipment form, list and detail.
- A nota **does not need to be paid** to be loaded into a shipment: it only has to be confirmed (status Dipesan). The refusal message says so.
- The status **Dikirim** of a nota and of a shipment is blue (it was orange).
- The **running shifts** of the dashboard are one line of chips above the figures instead of a card.
- The item list and its Excel file open with **active items first**, then by name; choosing the name column still orders by name alone.

### Known limitations
- A shipment that had already departed before this release keeps its lines as saved: its bill reads as the total of its lines and no expense is booked for it.
- The automatic day close looks at today and the three days before it, so a day missed for longer (for instance while the cron was not running) is closed by hand.

### Upgrade notes
- No new packages. Run `php artisan migrate` for the central database and `php artisan tenants:migrate` for every store database, then build the frontend with `npm run build` before deploying.
- Store database migrations: `shipment_containers.freight_total` (the carrier's bill, empty for containers saved before), `delivery_note_taken_items` (the Diambil quantities) and `products.is_cost_plus_vat`. The migration that adds `shipment_lines.is_freight_split` is followed by one that drops it again, so run them together.
- A store with no `vat_rate` setting uses 11%. The setting is in **Pengaturan**.
- **The cron `schedule:run` every minute is still required** (see 1.4.0): without it days are never closed by the system, waiting customer orders are only served when stock changes, and old export files pile up. Check that the host has it.
- No new permissions: the overdue containers use `goods_receipts.manage`.

## [1.4.0] - 2026-12-21

Fifth release: the **cashier and the stock reports** got most of the work. Purchases can be paid in their own step, stock is valued by its FIFO layers in a new report, net profit has a tab of its own, the day closes by itself, customer orders are set aside as the goods arrive and can be collected in parts, and the cashier search is sorted the way the cashier wants. Still online only, still R1 scope plus what the stores asked for.

### Added

#### Purchasing
- **Paying a purchase note** is its own step, and a note can also be **paid at the moment it is confirmed**: the confirm window has a "Langsung dibayar" tick that asks how and when it was paid and turns the button into **Konfirmasi & Bayar**. The confirmation and the payment are saved together (a refused payment leaves the note a draft). The tick only appears for a user who may pay (`purchases.pay`) and a note with a bill. See *Changed* for the new **Tandai Dibayar** step.
- **Armada toko**: a supplier can be marked as delivering with the store's own fleet (or collected by the store, no carrier). The mark is ticked on a new nota (and can be unticked); confirming such a nota creates a shipment with no carrier that is already shipped, so the goods go straight to the warehouse receiving queue and costing and refunds work as before.
- Carriers have a **type** (container or land), and the container number or plate is optional since it is not always known.
- A supplier can be **added from the new purchase form** (a button beside the supplier field, shown with `suppliers.manage`); typing a new supplier or carrier name opens its window with the name filled in, and the new one is picked on save.
- The **purchase form lines** are a table like the stock opname. One search box shows each item's stock, and each result has a check box: tick several and add them together with **Tambah N** (or Enter). **Pernah Dipesan** lists what was ordered from the chosen supplier before (confirmed notas only, newest first) with the latest unit and price, to tick and add many at once.
- A **draft** nota can keep lines without a quantity or price, since the supplier's nota is often entered before every figure is known; its total counts only the complete lines. Confirming (and Konfirmasi & Bayar) is refused while a line is incomplete, and the detail page marks the empty cells.

#### Reports
- **Nilai stok**, a new tab of the stock report: what the stock is worth by its FIFO layers (what is left of each layer at its cost, purchase price and freight shown apart), with the part that is only an estimate and the value in each kind of warehouse. The table lists every item with its quantity in layers, average cost, value and oldest layer, and can be narrowed to the items costed by an estimate or whose layers do not add up to their stock.
- **Nilai per tanggal**: the valuation can be shown as it stood at the end of a past day (cards, table, layer list and Excel file), for a month-end figure. Before the first layer the value reads 0 with a warning.
- A **layer list per item**, opened from the table: its layers in the order they are taken, with where each came from, plus, per warehouse, the stock against what the layers hold, so a layer that does not add up shows where.
- **Perputaran & saran beli** (the restock tab, now also holding the turnover): per active product what sold in the period, what is on the shelf, how many times it turned over and how long the stock lasts, in a to-buy view and an all-products view, plus the store's overall turnover (cost of goods sold over stock value). The sales pace is read over 6 months, 1 year or 2 years so slow movers show; the idle stock report gains a 1 year option.
- **Laba bersih** (net profit) tab of the sales report, next to the receipt list: gross sales to net profit step by step (returns, cost of goods, dead stock loss, expenses), gross margin, a daily gross/expense/net chart, the change against the previous period on each card, the five most profitable and the five most loss-making items, and a warning for items sold without a purchase price. Expense figures link to the filtered expense list. The summary tab shows net profit on its card and chart.
- **Selisih kas** tab of the sales report: counted shifts of the period, cash missing and cash found added up apart, per cashier and shift by shift with the admin's decision.
- **ABC class** on the products table of the sales report (A = first 80% of the profit, B = next 15%, C = the rest, losses are C), with a class filter and each product's own share of the profit.
- **Purchase and receiving per supplier** and **expenses per category** reports, each with its own permission (`purchase_reports.view`, `expense_reports.view`) and Excel export, and a central **cross-store sales report** for owners.
- **Excel export** on the four stock report tabs, the stock valuation and a new **Daftar Barang** (item list) export. The file is read through the same service as the screen, with the filter and order on screen and all pages.
- Excel files are made **in the background**: the request answers at once and a small window in the bottom-right corner lists the files not yet downloaded with their progress; it can be folded into a tab, and a file is deleted as soon as it is downloaded.
- The printed sales summary sheet carries expenses and net profit.
- Item names in the items report and on the net profit tab link to the item form, and the stock history links each movement to its document and each product to its history (links only for users who may open the target page).

#### Cashier
- **Search** matches every typed word in any order against the name, SKU, barcode or brand ("profil 350" finds "PROFIL ... 350") and loads 20 items at a time with **Show more** (and ArrowDown on the last item); the order of the results is described under *Cashier search* below. A scanner typing straight after Enter no longer glues codes together or loses a scanned item.
- A store can set a **fixed cash amount to leave in the drawer** when a shift closes (Pengaturan, under Harga jual); the close shift window starts from it, capped at the cash counted, and the cashier can still change it.
- **Receipt totals round up to the store's selling price step** (`selling_price_step`): the difference is kept quietly in the receipt, not printed, and counted as profit in the sales report. Returns refund the goods only, and an order total uses the same rounding so a deposit paid in full still covers the receipt.
- The **shift report** (page, print and 76 mm roll) now lists the payment methods under the receipt count, then gross sales, returns and drawer expenses as deductions, ending with a bold **Pendapatan bersih**.
- An approved **cash shortage** of a shift is booked as a **Selisih kas** expense of the store on the shift's business day, in the same save; a shortage left to the cashier is not booked, a surplus is only reported and can no longer be left to the cashier.
- A cash advance on a COD sale asks for the amount paid and the cash handed over and shows the change; only the amount paid is recorded.
- The **tinting templates** page can change a template (colour code and name, base and size, colorants, suggested price); a template cannot become the colour, base and size of another. Receipts are never touched.
- A **print button on each row** of the receipt history reprints in one step.
- **Uang muka pesanan** (order deposits taken and given back that day) shows on the day closing page, the A4 report and the roll text.
- Every toast has a **close button**, and every cashier dialog an X.

#### Day close and dashboard
- A day is **closed automatically** once the store's closing time (default 22:00, a switch and a time in the store settings) has passed and its checklist is clear: no shift at all or every shift closed and settled, cash differences decided, no waiting returns or COD approvals. It looks at today and the three days before it. A day with something open still waits for an admin, and a day a Super Admin reopened is never closed again by the system. Such a day shows **Sistem (otomatis)** as who closed it.
- The **Perlu tindakan** card of the dashboard lists the five oldest past days not closed yet, each linking to its **Tutup Hari** page, and the goods waiting in a returns warehouse to be inspected with a button that opens the inspection opname (or continues the one already going). The **Stok Opname** menu shows how many kinds of goods wait, and the opname list has a banner with the same button.
- The store dashboard names the cashier, register and counting time of each shift waiting for a cash-difference decision, oldest first; the central dashboard shows a count per store that links to the filtered shift recap.

#### Accounts and roles
- A user can **change their own password** (dialog in the sidebar and the cashier header), checked against the current password; other devices are signed out when the password changes, and a deactivated account is signed out on its next request.
- A new **Accounting** role looks at every page and downloads Excel files but changes nothing and cannot open the till. Roles have a **read-only** switch (on the Pusat roles form): a read-only role is refused every request that would change data, except asking for an Excel file and clearing its own downloads.

#### Tools
- New menu **Alat > Ganti Metode Bayar** (permission `payment_corrections.manage`) looks a receipt up by number (typing part of it lists the newest receipts that contain it) and moves one of its payments to another money method (cash, transfer, QRIS, EDC). Only the method changes. It is refused for voided receipts, COD, return credit and order deposit, for a closed business day, for cash moved from or to a shift whose cash was already counted, and for cash that gave change. Every change is kept with who, from what, to what and why.

#### Items and stock
- The **Excel import** can update items that already exist: a checkbox, "Perbarui barang yang sudah ada", makes a filled cell that differs change the item's name, category, brand, barcode, minimum stock, status and unit purchase and selling prices (through the item form's rules, so version, audit and price history follow). An empty cell changes nothing, and sending the same file again changes nothing. New units, conversions, the Dijual column and the base unit still go through the item form. The import button is renamed **Mass Insert** so it is not mistaken for the Excel download.
- The **stock opname list** shows who made each opname under its date and can be narrowed to one user; the **opname detail** has a history of when it was made, finished counting, counted again, reviewed and posted, and by whom. The items of an opname (counts, reasons, damaged-goods decisions) are audited.
- In an **opening-balance opname** each row says the stock already there, and once a count is typed, that the stock will be **replaced** by it, not added to.
- A change in the sealed pack count of an item is a **PackAdjustment** stock movement carrying the user, not an anonymous opname adjustment; taking more whole packs than are on the shelf is refused with a clear message.
- Two commands that only report: `stock:check-layers` (stock per item and warehouse against what its FIFO layers hold) and `stock:check-ledger` (stock and intact pack count against the stock movements), each over every active store.

#### Printing
- **Barcode stickers** print as **EAN-13** (a 13-digit barcode with a valid check digit) or **Code 128** (anything else), drawn in whole printer dots at a fixed width, centred, so they stay small and scan; PPLB prints the same two, PPLA and PPLZ keep Code 39. The label printer test prints an item with a 13-digit barcode first.

#### Customer orders (Inden)
- **Goods are set aside by themselves as they arrive.** Whatever raises the stock of an item (a stock count, an approved goods receipt) serves the lines waiting for it, the oldest order first, and keeps that part apart from what the till can sell. The "Barang sudah datang" button is gone. The orders that were served are named on the opname and on the goods receipt, and the count and the receipt tell which orders the goods would serve before they are posted. An order whose lines are all set aside is **Siap diambil**; the till and the order list show how much of a line is set aside. The hourly command `orders:set-aside` is the net under this for anything the arrival hook missed.
- **An order can be collected in parts.** The customer takes what is ready now and the rest later: the pickup window picks the lines and quantities, **every pickup is its own receipt** (and, when it is delivered, its own delivery note, so one order can have several), and the deposit is spent in order, never beyond what a pickup costs. The order stays open until every line is taken. Cancelling closes only the lines not yet taken and refunds only the deposit that is not used. A receipt that collects an order still cannot be voided.
- **WhatsApp button** on an order that is ready: opens a chat with the customer with the message already written (nothing is sent or tracked by the app).
- **An open order can be corrected**: its address, expected date and note can be changed (the goods and prices cannot).

#### Cashier search
- The search ignores the **inch mark** (`pvc 1"` finds "Pipa pvc 1 C Abu abu"). Straight and typographic quotes count as spaces.
- The results can be **sorted by name and by price**, either way, one or both (the one picked first weighs most); the choice is kept in the browser. An exact SKU or barcode always comes first. With no choice the order is by name, the dearest first among equal names, in-stock before sold-out last; with several words typed, a name that holds them side by side comes before one that only has them apart.
- When Enter finds nothing the till says **Barang "xxx" tidak ditemukan** and the box stays empty, instead of putting the old text back later.

#### Net profit and stock counts
- **Selisih stok** in the net profit: what stock counts found missing is a loss, and what they found extra offsets it, worked out at FIFO cost on the day the count is posted, and taken off the net profit like an expense (the gross profit does not change). Opening stock, arrival counts, returns inspections and shortages decided as damaged goods are left out because they are counted elsewhere. It shows as a step in the net profit tab, a column per day, a line on the printed report and a column in the report across stores (screen and Excel).

#### Shipments
- A shipment is **Diterima** once every one of its containers has an approved receipt, and goes back to **Dikirim** when one of those receipts is taken back, so it no longer stays "Dikirim" for good. The shipment list can be narrowed to it.


### Changed
- **Paying a purchase note is now a step of its own.** **Konfirmasi** locks the note without asking for a payment, since a store often pays later; **Tandai Dibayar** (permission `purchases.pay`, now named for what it does) records the payment in full whenever it happens after the confirmation, while the goods are on the way or after they arrived. A confirmed note with a bill that is not marked paid shows **Belum dibayar** on the list (which can be narrowed to unpaid or paid notes) and on the note page. A note can be confirmed by anyone who may manage purchases; before, confirming a note with a bill needed the payment permission.
- **Transfers between stores**: the store asking for goods now picks the **giver's own items** from the giver's item list (with the giver's stock as a hint) instead of writing items of its own for the giver to pair. The giver only sets unit and quantity per line and may still add substitutes; the requester pairs each line with an item of its own when the goods arrive, starting from a suggestion (exact name, else barcode, never SKU).
- The **Cat Campur** category is now called **NIPPON PAINT TINTING**. Stores that have it keep their items, and every item in it is put out of sale, so it cannot be picked at the till and only the tinting window offers it. A tinting line only accepts items of that category.
- The opname reason **Penambahan stok** can be chosen again for a new opname, which reverses the 1.3.0 note that removed it. It stays available until receiving goods through a purchase and the warehouse receiving runs smoothly and the stock is stable. Goods that arrive should still go through a purchase and a receipt; a count of arrivals costs its layer at the latest purchase price and marks it as an estimate.
- **Order deposits**: with an order in the cart, the money paid beyond the receipt (up to the order total) is the deposit; the cashier no longer ticks a DP box or types it. An order alone shows the payment methods straight away.
- A **delivery note** needs the recipient's address on every note (the cashier dialog and the admin form, as checkout already did); phone stays optional.
- The sales and stock reports use one vocabulary: **Penjualan kotor** (before returns) and **Penjualan bersih** (after), **Menipis** only for below minimum, **Hampir habis**, **Terlaris** and **Modal tertahan**. Duplicate views were dropped (the shortage pie, the hour and weekday bars, the daily profit chart, the "Paling untung" list), long notes moved into tooltips, and every report shares one period bar. The best and worst items lists show returns beside the sold figures. The busy-time report opens on the number of receipts.
- The **stock and sales reports are lighter** on a store with a long history (one aggregate for stock totals, fewer requests per page, new indexes).
- **Cashier safeguards**: a payment that got no answer says the receipt may not be saved and that pressing Pay again cannot double it; a refused sale refreshes the cart and names the items whose stock moved; a line with quantity 0 asks to be removed; two cans of different colours no longer trigger the repeat-receipt warning, which now watches a 10 second window. Dialogs with typed input ask before discarding; closing a shift asks to confirm the typed counts (the blind close is kept) and a drawer expense asks to confirm the amount; the COD forms use the money input and save with Enter. Print dialogs can be left when printing fails, with Reprint offered. The till keeps the keyboard when the cashier returns from another tab, and the order tab stays after an action.
- A **return** dialog shows a load error with a retry instead of saying everything was returned, and has a button that fills every line with what can still be returned.
- The shift lock no longer keeps a cashier from logging out when the store was switched off.
- The count-everything-as-zero button of a stock opname asks first.
- Info tips explain **Tunai dihitung**, the difference and the deposit on the day close and shift pages.
- Central models (user, role, store, app setting) are audited in the central database also while a store is open; older audits already written to store databases stay where they are.
- Store settings a save does not mention are left as they are (a blank value still clears it to its default).
- The deploy workflow fails with an error when the `HOSTINGER_*` secrets are missing, and still runs the migrations and clears the caches after one step fails, with the run red if any step failed.
- "Container" is written **"Kontainer"** everywhere it shows (the load name and number label, the search boxes, a validation message, the permission label and the note on the stock movement of a receipt).
- Texts that still said the cost of goods is the last purchase price now say it follows the FIFO layers.
- An order's link to its receipt moved from the order to the receipt (`sales.customer_order_id`), since an order can have several.


### Fixed
- Barcode stickers: a negative sideways shift moved only the second and third columns, and captions were centred for a narrower font than the label printer's, so names sat to the right of the barcode and ran past the sticker edge.
- The receipt that collects a paid order kept the name "Umum" instead of the order's customer.
- A paid, non-COD **delivery** was recorded as taken at the store and got no delivery note, because checkout never sent the in-store or delivery choice. The delivery note list called a COD sale paid in advance "not received" while its page said settled, and the receipt page offered a new delivery note with nothing left to put on one.
- A receipt whose goods all came back in approved returns kept the **Belum diantar** chip, the sidebar badge and the **Buat Surat Jalan** button.
- The day-closing reminder of COD receipts with no money received counted COD of other days; it now counts only receipts sold on the day being closed.
- Deleting an item that was only ordered, bought, returned, on a delivery note or in a tinting line ended in a server error instead of the has-transactions message, and its units stayed unlocked.
- Inactive products were marked as under their minimum in the stock table.
- The receipt history showed "no receipts" when it failed to load, and gave no hint that its list stops at the newest 50.
- The unit suffix of the return quantity input covered the number.


### Known limitations
- The Accounting role is not given to any user automatically: assign it per store user.
- Excel files are written inside the web request after the response is sent (there is no queue worker). A process killed halfway shows the file as failed.
- Files never downloaded are removed after 3 days.
- Stock layers that disagree with the stock are only reported by `stock:check-layers`, never fixed; fix them with a stock opname.
- The receipt of an order pickup cannot be voided, as before; a wrong pickup is corrected by a return.
- The dead stock loss in the profit is still valued at the product's last purchase price, not at the FIFO cost of the goods.
- Notes written on stock movements before this release keep the word "container".


### Upgrade notes
- No new packages. Run `php artisan migrate` for the central database and `php artisan tenants:migrate` for every store database, then build the frontend with `npm run build` before deploying.
- **Cron `schedule:run` every minute is now required.** `routes/console.php` schedules `orders:set-aside` (hourly, serves waiting customer orders with stock that arrived), `daily-closings:auto-close` (every five minutes, for every active store) and `report-exports:prune` (daily, removes Excel files not downloaded after 3 days). Without cron, days are never closed by the system and old export files pile up.
- **No queue worker is needed for the background Excel exports**: they run after the response in the web process, so `queue:work --stop-when-empty` is not required for them.
- New central permissions: `purchase_reports.view` and `expense_reports.view` (given to the Admin Toko) and `payment_corrections.manage` (given to no role: only a Super Admin holds it until it is given under Pusat > Peran & Izin). The label of `purchases.pay` changed; who holds it does not.
- The migration adds the read-only switch to roles and creates the system role **Accounting** (read-only, with the permissions that open pages and none of the acting ones such as the till, void, COD, paying purchases, approving or posting). Assign it to the users who need it.
- Store database migrations that rewrite or remove data: the **Cat Campur** category is renamed to **NIPPON PAINT TINTING** (merged into one the store already made) and every item in it is put out of sale; **stock transfers** still Diminta or Disiapkan with nothing sent are **withdrawn** (the requester must make a new request, picking the giver's items); `sale_cancellations`, `sales.legacy_number`, `sales.is_price_estimated`, `registers.last_sale_sequence`, `cash_shifts.client_uuid` and `stock_opname_items.snapshot_quantity` are dropped (the migration that drops the first five has a `down()` that puts empty columns back).
- New store settings in **Pengaturan**: closing time and a switch for the automatic day close (default on, 22:00), and the cash left in the drawer at shift close (empty means the opening cash, as before). `selling_price_step` now also rounds receipt totals up, so a store that set it will see receipt totals change.
- New tables and columns are created in each store database (report exports, payment corrections, receipt rounding amount, store delivery on suppliers and purchases, carrier type, nullable purchase line amounts, nullable `closed_by` of a day closing, `client_uuid` on stock opnames, the PackAdjustment movement type, report indexes).
- `stock:check-layers` and `stock:check-ledger` can be run after deploying to see whether any store's stock disagrees with its layers or ledger; they only report.
- Customer orders and shipments (store database migrations): orders get `ready_quantity`/`ready_base_quantity` per line and a new `customer_order_arrivals` table, and orders that were ready or completed are filled in; collecting in parts moves the link from `customer_orders.sale_id` to `sales.customer_order_id` (existing links are copied, then `sale_id` is dropped) and adds `deposit_used` and collected quantities, with completed orders filled in; the shipment status gets the value `received` and shipments whose containers are all received are moved to it. The central migration only changes the label of the `goods_receipts.manage` permission ("Kontainer").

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
