<?php

namespace App\Enums;

/**
 * Where a price change came from (`price_histories.source`). The item form and the bulk price change write `Manual`; the other
 * cases are the sources of the features that write history when they are built, such as the goods receipt that sets a cost.
 */
enum PriceHistorySource: string
{
    case Manual = 'manual';
    case GoodsReceipt = 'goods_receipt';
    case Recalculation = 'recalculation';
    case Import = 'import';
    case Migration = 'migration';
    case StockTransfer = 'stock_transfer';

    public function label(): string
    {
        return match ($this) {
            self::Manual => 'Manual',
            self::GoodsReceipt => 'Penerimaan barang',
            self::Recalculation => 'Hitung ulang',
            self::Import => 'Mass Insert',
            self::Migration => 'Migrasi',
            self::StockTransfer => 'Transfer toko',
        };
    }
}
