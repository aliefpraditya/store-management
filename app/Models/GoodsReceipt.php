<?php

namespace App\Models;

use App\Enums\GoodsReceiptStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Lives in the store database. The warehouse's check of one container of a shipment: what arrived good and what arrived damaged
 * on every line of its packing list. Approving it (`received`) puts the good goods in `warehouse_id` and sets the cost of
 * what it brought. `created_by`, `submitted_by` and `approved_by` are central user ids (no foreign key across databases).
 */
#[Fillable(['client_uuid', 'number', 'shipment_container_id', 'warehouse_id', 'arrival_date', 'status', 'notes', 'created_by', 'created_by_name', 'submitted_by', 'submitted_by_name', 'submitted_at', 'approved_by', 'approved_by_name', 'received_at', 'cancel_reason', 'cancelled_at'])]
class GoodsReceipt extends Model implements AuditableContract
{
    use Auditable;

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'arrival_date' => 'date',
            'status' => GoodsReceiptStatus::class,
            'submitted_at' => 'datetime',
            'received_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<ShipmentContainer, $this>
     */
    public function container(): BelongsTo
    {
        return $this->belongsTo(ShipmentContainer::class, 'shipment_container_id');
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return HasMany<GoodsReceiptLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(GoodsReceiptLine::class)->orderBy('id');
    }
}
