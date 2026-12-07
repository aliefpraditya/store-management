<?php

namespace App\Enums;

use App\Models\GoodsReceipt;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\StockOpname;
use App\Models\StockTransfer;
use Illuminate\Database\Eloquent\Model;

/**
 * What a stock movement points at (`stock_movements.reference_type`). A short name, not a class name, so the
 * ledger survives class renames.
 */
enum StockReferenceType: string
{
    case StockOpname = 'stock_opname';
    case Sale = 'sale';
    case SaleReturn = 'sale_return';
    case GoodsReceipt = 'goods_receipt';
    case StockTransfer = 'stock_transfer';

    /**
     * @return class-string<Model>
     */
    public function modelClass(): string
    {
        return match ($this) {
            self::StockOpname => StockOpname::class,
            self::Sale => Sale::class,
            self::SaleReturn => SaleReturn::class,
            self::GoodsReceipt => GoodsReceipt::class,
            self::StockTransfer => StockTransfer::class,
        };
    }
}
