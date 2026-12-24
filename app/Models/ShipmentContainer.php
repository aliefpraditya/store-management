<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Lives in the store database. One of our containers on a shipment, by the number the carrier gives it. Containers are received
 * at the warehouse one by one, which is why they are records of their own. For a carrier that goes over land the "container" is
 * a truck load and the number its plate. The number may be empty while it is not known, in which case it is the only load of its
 * shipment without one.
 */
#[Fillable(['number', 'freight_total'])]
class ShipmentContainer extends Model implements AuditableContract
{
    use Auditable;

    /**
     * `freight_total` is what the carrier billed for the whole container, when the packing list says so.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['freight_total' => 'decimal:2'];
    }

    private const UNNUMBERED_LABEL = '(tanpa nomor)';

    /** The number for screens and notes, which have to say something when it is not known. */
    public function displayNumber(): string
    {
        return $this->number ?? self::UNNUMBERED_LABEL;
    }

    /**
     * @return BelongsTo<Shipment, $this>
     */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /**
     * @return HasMany<ShipmentLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(ShipmentLine::class)->orderBy('id');
    }

    /**
     * Every receipt made of this container, cancelled ones included; at most one of them is not cancelled.
     *
     * @return HasMany<GoodsReceipt, $this>
     */
    public function receipts(): HasMany
    {
        return $this->hasMany(GoodsReceipt::class)->orderByDesc('id');
    }
}
