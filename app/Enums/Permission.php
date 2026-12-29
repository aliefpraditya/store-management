<?php

namespace App\Enums;

/**
 * Everything a store user may be allowed to do. The values are the `permissions.name` rows, so a new case needs a
 * migration that inserts its row before a role can be given it (a test fails while the two differ).
 */
enum Permission: string
{
    case DashboardView = 'dashboard.view';
    case CashierUse = 'cashier.use';
    case ProductsManage = 'products.manage';
    case ProductsCopyFromStore = 'products.copy_from_store';
    case TintingTemplatesManage = 'tinting_templates.manage';
    case StockOpnamesCount = 'stock_opnames.count';
    case StockOpnamesPost = 'stock_opnames.post';
    case StockHistoryView = 'stock_history.view';
    case SuppliersManage = 'suppliers.manage';
    case CarriersManage = 'carriers.manage';
    case PurchasesManage = 'purchases.manage';
    case PurchasesPay = 'purchases.pay';
    case ShipmentsManage = 'shipments.manage';
    case GoodsReceiptsManage = 'goods_receipts.manage';
    case GoodsReceiptsApprove = 'goods_receipts.approve';
    case StockTransfersManage = 'stock_transfers.manage';
    case StockTransfersReceive = 'stock_transfers.receive';
    case SalesView = 'sales.view';
    case SalesVoid = 'sales.void';
    case OrdersView = 'orders.view';
    case DeliveryNotesView = 'delivery_notes.view';
    case DeliveryNotesManage = 'delivery_notes.manage';
    case ReturnsManage = 'returns.manage';
    case CodReceive = 'cod.receive';
    case CodApprove = 'cod.approve';
    case ShiftsReview = 'shifts.review';
    case ExpensesManage = 'expenses.manage';
    case DailyClosingsManage = 'daily_closings.manage';
    case ReportsView = 'reports.view';
    case PurchaseReportsView = 'purchase_reports.view';
    case ExpenseReportsView = 'expense_reports.view';
    case SettingsManage = 'settings.manage';
    case PaymentCorrectionsManage = 'payment_corrections.manage';

    public function label(): string
    {
        return match ($this) {
            self::DashboardView => 'Lihat dashboard toko',
            self::CashierUse => 'Pakai layar kasir (jual, shift, struk, retur & pengeluaran kasir)',
            self::ProductsManage => 'Kelola barang (daftar, ubah, harga massal, label)',
            self::ProductsCopyFromStore => 'Lihat dan salin barang toko lain (termasuk modal)',
            self::TintingTemplatesManage => 'Lihat dan hapus template tinting',
            self::StockOpnamesCount => 'Stok opname: buat dan hitung',
            self::StockOpnamesPost => 'Stok opname: review selisih dan posting',
            self::StockHistoryView => 'Lihat histori stok',
            self::SuppliersManage => 'Kelola supplier',
            self::CarriersManage => 'Kelola ekspedisi',
            self::PurchasesManage => 'Kelola nota pembelian (buat, ubah, konfirmasi, batalkan)',
            self::PurchasesPay => 'Tandai nota pembelian dibayar',
            self::ShipmentsManage => 'Kelola pengiriman ekspedisi (buat, isi packing list, batalkan)',
            self::GoodsReceiptsManage => 'Kelola penerimaan gudang (cek barang per kontainer, ajukan, batalkan)',
            self::GoodsReceiptsApprove => 'Setujui penerimaan gudang (barang masuk stok, batalkan yang sudah disetujui)',
            self::StockTransfersManage => 'Transfer stok antar toko: kirim barang dan batalkan kiriman',
            self::StockTransfersReceive => 'Transfer stok antar toko: minta, siapkan, dan terima barang',
            self::SalesView => 'Lihat riwayat nota semua kasir',
            self::SalesVoid => 'Void nota',
            self::OrdersView => 'Lihat riwayat inden semua kasir',
            self::DeliveryNotesView => 'Lihat dan cetak surat jalan',
            self::DeliveryNotesManage => 'Buat, kirim, selesaikan, dan batalkan surat jalan',
            self::ReturnsManage => 'Kelola retur (buat, setujui, tolak)',
            self::CodReceive => 'Terima uang COD (konfirmasi pelunasan)',
            self::CodApprove => 'Setujui selisih penerimaan uang COD',
            self::ShiftsReview => 'Rekap shift: putuskan selisih kas',
            self::ExpensesManage => 'Kelola pengeluaran',
            self::DailyClosingsManage => 'Tutup hari dan buka kembali',
            self::ReportsView => 'Lihat laporan (penjualan dan stok)',
            self::PurchaseReportsView => 'Lihat laporan pembelian (per supplier dan penerimaan)',
            self::ExpenseReportsView => 'Lihat laporan pengeluaran',
            self::SettingsManage => 'Ubah pengaturan toko dan satuan',
            self::PaymentCorrectionsManage => 'Alat: ganti metode bayar nota yang salah dipilih',
        };
    }

    public function group(): string
    {
        return match ($this) {
            self::DashboardView => 'Umum',
            self::ProductsManage, self::ProductsCopyFromStore, self::TintingTemplatesManage, self::StockOpnamesCount, self::StockOpnamesPost, self::StockHistoryView, self::StockTransfersManage, self::StockTransfersReceive => 'Barang & Stok',
            self::SuppliersManage, self::CarriersManage => 'Data Master',
            self::PurchasesManage, self::PurchasesPay, self::ShipmentsManage, self::GoodsReceiptsManage, self::GoodsReceiptsApprove => 'Pembelian',
            self::CashierUse, self::SalesView, self::SalesVoid, self::OrdersView, self::DeliveryNotesView, self::DeliveryNotesManage, self::ReturnsManage, self::CodReceive, self::CodApprove => 'Penjualan',
            self::ShiftsReview, self::ExpensesManage, self::DailyClosingsManage => 'Kas & Harian',
            self::ReportsView, self::PurchaseReportsView, self::ExpenseReportsView, self::SettingsManage => 'Laporan & Pengaturan',
            self::PaymentCorrectionsManage => 'Alat',
        };
    }

    /**
     * The store page that this permission opens, where someone who may not see the dashboard lands (first match wins).
     */
    public function landingRouteName(): string
    {
        return match ($this) {
            self::DashboardView => 'tenant.dashboard',
            self::CashierUse, self::CodReceive, self::CodApprove => 'tenant.cashier.index',
            self::ProductsManage, self::ProductsCopyFromStore => 'tenant.products.index',
            self::TintingTemplatesManage => 'tenant.tinting-templates.index',
            self::StockOpnamesCount, self::StockOpnamesPost => 'tenant.stock-opnames.index',
            self::StockHistoryView => 'tenant.stock-history.index',
            self::SuppliersManage => 'tenant.suppliers.index',
            self::CarriersManage => 'tenant.carriers.index',
            self::PurchasesManage, self::PurchasesPay => 'tenant.purchases.index',
            self::ShipmentsManage => 'tenant.shipments.index',
            self::GoodsReceiptsManage, self::GoodsReceiptsApprove => 'tenant.goods-receipts.index',
            self::StockTransfersManage, self::StockTransfersReceive => 'tenant.stock-transfers.index',
            self::SalesView, self::SalesVoid => 'tenant.sales.index',
            self::OrdersView => 'tenant.orders.index',
            self::DeliveryNotesView, self::DeliveryNotesManage => 'tenant.delivery-notes.index',
            self::ReturnsManage => 'tenant.returns.index',
            self::ShiftsReview => 'tenant.shifts.index',
            self::ExpensesManage => 'tenant.expenses.index',
            self::DailyClosingsManage => 'tenant.daily-closings.index',
            self::ReportsView => 'tenant.reports.sales',
            self::PurchaseReportsView => 'tenant.reports.purchases',
            self::ExpenseReportsView => 'tenant.reports.expenses',
            self::SettingsManage => 'tenant.settings.index',
            self::PaymentCorrectionsManage => 'tenant.payment-corrections.index',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $permission): string => $permission->value, self::cases());
    }
}
