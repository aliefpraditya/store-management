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

    public function label(): string
    {
        return match ($this) {
            self::StockOpname => 'Stok opname',
            self::Sale => 'Pembatalan nota',
            self::SaleReturn => 'Retur',
            self::GoodsReceipt => 'Penerimaan barang',
            self::StockTransfer => 'Transfer stok',
        };
    }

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

    /**
     * The route of the page that shows the document, and the name its address gives the document.
     *
     * @return array{route: string, parameter: string}
     */
    private function page(): array
    {
        return match ($this) {
            self::StockOpname => ['route' => 'tenant.stock-opnames.show', 'parameter' => 'stock_opname'],
            self::Sale => ['route' => 'tenant.sales.show', 'parameter' => 'sale'],
            self::SaleReturn => ['route' => 'tenant.returns.show', 'parameter' => 'sale_return'],
            self::GoodsReceipt => ['route' => 'tenant.goods-receipts.show', 'parameter' => 'goodsReceipt'],
            self::StockTransfer => ['route' => 'tenant.stock-transfers.show', 'parameter' => 'stock_transfer'],
        };
    }

    /**
     * The permissions that open the page of the document, any one of them (the same as the route's `permission:` middleware):
     * a link to a document is only given to someone who can open it.
     *
     * @return list<Permission>
     */
    public function viewPermissions(): array
    {
        return match ($this) {
            self::StockOpname => [Permission::StockOpnamesCount, Permission::StockOpnamesPost],
            self::Sale => [Permission::SalesView],
            self::SaleReturn => [Permission::ReturnsManage],
            self::GoodsReceipt => [Permission::GoodsReceiptsManage],
            self::StockTransfer => [Permission::StockTransfersManage, Permission::StockTransfersReceive],
        };
    }

    /**
     * The address of the page of one document of this type, in the store whose tenancy is initialized.
     */
    public function urlOf(int $referenceId): string
    {
        $page = $this->page();

        return route($page['route'], ['tenant' => tenant('code'), $page['parameter'] => $referenceId]);
    }
}
