<?php

namespace App\Services;

use App\Enums\PriceHistorySource;
use App\Enums\PriceHistoryType;
use App\Models\GoodsReceipt;
use App\Models\PriceHistory;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Moves a product's purchase price (its `cost_price`, per base unit) to what the latest goods receipt says it cost, or to
 * the sending store's on a transfer, and writes the change to the price history. Each unit's own purchase price follows as the base cost times its conversion, as the unit costs
 * are derived everywhere else since FIFO. The product's save counter moves with it, so an item form that was open before is
 * refused instead of silently putting the old price back. Callers wrap it in their own transaction.
 */
class ProductPurchasePriceService
{
    /**
     * Sets the price when it differs from the current one (to the cent); returns whether it did.
     *
     * @param  BigDecimal  $baseUnitCost  the cost of one base unit with the freight in it
     */
    public function setFromReceipt(Product $product, BigDecimal $baseUnitCost, GoodsReceipt $receipt, User $approver): bool
    {
        return $this->set($product, $baseUnitCost, PriceHistorySource::GoodsReceipt, 'goods_receipt', $receipt->id, $approver);
    }

    /**
     * The same, for a modal taken over from the store that sent the goods on a transfer.
     *
     * @param  BigDecimal  $baseUnitCost  the sending store's modal of one base unit
     */
    public function setFromTransfer(Product $product, BigDecimal $baseUnitCost, StockTransfer $transfer, User $receiver): bool
    {
        return $this->set($product, $baseUnitCost, PriceHistorySource::StockTransfer, 'stock_transfer', $transfer->id, $receiver);
    }

    private function set(Product $product, BigDecimal $baseUnitCost, PriceHistorySource $source, string $referenceType, int $referenceId, User $user): bool
    {
        $lockedProduct = Product::query()->withTrashed()->with('productUnits')->lockForUpdate()->findOrFail($product->id);

        $newCost = $baseUnitCost->toScale(2, RoundingMode::HalfUp);
        $oldCost = BigDecimal::of((string) $lockedProduct->cost_price)->toScale(2);

        if ($newCost->isEqualTo($oldCost)) {
            return false;
        }

        foreach ($lockedProduct->productUnits as $productUnit) {
            $productUnit->forceFill(['cost_price' => (string) $baseUnitCost->multipliedBy((string) $productUnit->conversion_factor)->toScale(2, RoundingMode::HalfUp)])->save();
        }

        $lockedProduct->forceFill(['cost_price' => (string) $newCost, 'version' => $lockedProduct->version + 1])->save();

        PriceHistory::query()->create([
            'product_id' => $lockedProduct->id,
            'type' => PriceHistoryType::Purchase,
            'old_value' => (string) $oldCost,
            'new_value' => (string) $newCost,
            'source' => $source,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'user_id' => $user->id,
            'user_name' => $user->name,
        ]);

        return true;
    }
}
