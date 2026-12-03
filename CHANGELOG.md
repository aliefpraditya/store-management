# Changelog

All notable changes to Mitra Hub are recorded here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and versions follow [Semantic Versioning](https://semver.org/).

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
