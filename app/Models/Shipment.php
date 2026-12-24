<?php

namespace App\Models;

use App\Enums\CarrierType;
use App\Enums\ShipmentStatus;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Database\Factories\ShipmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Lives in the store database. One trip of whole purchases with a carrier, with the carrier's packing list as containers and
 * lines. Filling in `departure_date` is what makes it shipped and its purchases shipped with it. A shipment without a carrier
 * is a purchase the store delivers itself, made already shipped when that purchase is confirmed. `created_by` is a central
 * user id (no foreign key across databases).
 */
#[Fillable(['client_uuid', 'number', 'carrier_id', 'vessel_name', 'departure_date', 'estimated_arrival_date', 'status', 'notes', 'created_by', 'created_by_name', 'shipped_at', 'cancel_reason', 'cancelled_at'])]
class Shipment extends Model implements AuditableContract
{
    /** @use HasFactory<ShipmentFactory> */
    use Auditable, HasFactory;

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'departure_date' => 'date',
            'estimated_arrival_date' => 'date',
            'status' => ShipmentStatus::class,
            'shipped_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public const BY_STORE_LABEL = 'Armada toko';

    public function isDeliveredByStore(): bool
    {
        return $this->carrier_id === null;
    }

    /** The carrier's name for screens, which say who brings the goods even when it is the store itself. Needs `carrier` loaded. */
    public function carrierName(): string
    {
        return $this->carrier?->name ?? self::BY_STORE_LABEL;
    }

    /** What the load is worded as: the carrier's type, or a truck of the store's own. Needs `carrier` loaded. */
    public function loadType(): CarrierType
    {
        return $this->carrier?->type ?? CarrierType::Land;
    }

    /**
     * When the shipment is expected at the store: the estimate that was typed, or else the departure date plus the days the
     * carrier usually takes; empty while neither is known. Needs `carrier` loaded.
     */
    public function expectedArrivalDate(): ?Carbon
    {
        if ($this->estimated_arrival_date !== null) {
            return $this->estimated_arrival_date;
        }

        if ($this->departure_date === null || $this->carrier?->transit_days === null) {
            return null;
        }

        return $this->departure_date->copy()->addDays($this->carrier->transit_days);
    }

    /** Whether the shipment should have reached the store before the given day; false while no arrival date is known. Needs `carrier` loaded. */
    public function isOverdueAt(CarbonInterface $today): bool
    {
        return $this->expectedArrivalDate()?->lt($today->copy()->startOfDay()) ?? false;
    }

    /**
     * @return BelongsTo<Carrier, $this>
     */
    public function carrier(): BelongsTo
    {
        return $this->belongsTo(Carrier::class);
    }

    /**
     * @return HasMany<Purchase, $this>
     */
    public function purchases(): HasMany
    {
        return $this->hasMany(Purchase::class)->orderBy('id');
    }

    /**
     * @return HasMany<ShipmentAttachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(ShipmentAttachment::class);
    }

    /**
     * @return HasMany<ShipmentContainer, $this>
     */
    public function containers(): HasMany
    {
        return $this->hasMany(ShipmentContainer::class)->orderBy('id');
    }
}
