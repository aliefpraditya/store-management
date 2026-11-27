<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Lives in the store database. What the warehouse found for one packing list line: `received_quantity` good and
 * `damaged_quantity` damaged, in the unit the purchase line was bought in. What is in neither is short on the carrier's side.
 * The costs, refunds and `stock_movement_id` are written when the receipt is approved and stay as they were then.
 */
#[Fillable(['goods_receipt_id', 'shipment_line_id', 'received_quantity', 'damaged_quantity', 'purchase_cost', 'freight_cost', 'carrier_refund_amount', 'supplier_shortage_quantity', 'supplier_refund_amount', 'stock_movement_id'])]
class GoodsReceiptLine extends Model implements AuditableContract
{
    use Auditable;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'received_quantity' => 'decimal:3',
            'damaged_quantity' => 'decimal:3',
            'purchase_cost' => 'decimal:4',
            'freight_cost' => 'decimal:4',
            'carrier_refund_amount' => 'decimal:2',
            'supplier_shortage_quantity' => 'decimal:3',
            'supplier_refund_amount' => 'decimal:2',
        ];
    }

    /**
     * What the packing list holds that was neither received nor found damaged: it went missing on the carrier's side. Needs
     * `shipmentLine` loaded.
     */
    public function carrierShortageQuantity(): BigDecimal
    {
        return BigDecimal::of((string) $this->shipmentLine->quantity)
            ->minus((string) $this->received_quantity)
            ->minus((string) $this->damaged_quantity);
    }

    /**
     * @return BelongsTo<GoodsReceipt, $this>
     */
    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class);
    }

    /**
     * @return BelongsTo<ShipmentLine, $this>
     */
    public function shipmentLine(): BelongsTo
    {
        return $this->belongsTo(ShipmentLine::class);
    }

    /**
     * @return BelongsTo<StockMovement, $this>
     */
    public function stockMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class);
    }
}
