<?php

namespace App\Enums;

use App\Models\OpnameReason;

/**
 * What an opname as a whole is for. Only the two marked selectable can be chosen for a new opname; the others stay so the
 * opnames made before keep their label: some come from before the reason of a variance was chosen per item (the item's own
 * {@see OpnameReason}), and {@see self::StockIncrease} from before goods that arrive were received through a purchase.
 */
enum StockOpnameReason: string
{
    case Routine = 'routine';
    case OpeningBalance = 'opening_balance';
    case StockIncrease = 'stock_increase';
    case Damaged = 'damaged';
    case Lost = 'lost';
    case InterStoreTransfer = 'inter_store_transfer';
    case Correction = 'correction';

    /** The inspection of a returns warehouse: what is counted there is sent on (shelf, dead stock or DG) when it is posted. */
    case ReturnsCheck = 'returns_check';

    /**
     * With this reason the admin types what arrived, not the total on the shelf, and that quantity is added to the stock. It
     * can no longer be chosen ({@see self::isSelectable()}) but an opname already made with it is still counted and posted so.
     */
    public function isArrivalCount(): bool
    {
        return $this === self::StockIncrease;
    }

    /**
     * Whether a new opname may be chosen with this reason. The inspection of a returns warehouse is not chosen: it is what
     * an opname of a returns warehouse always is.
     */
    public function isSelectable(): bool
    {
        return in_array($this, [self::Routine, self::OpeningBalance], true);
    }

    public function isReturnsCheck(): bool
    {
        return $this === self::ReturnsCheck;
    }

    /**
     * A routine count finds variances the admin has to explain and review item by item before posting: why (the item's
     * reason), and for damaged goods where they go. The inspection of returned goods is reviewed the same way, and also
     * decides where every counted unit goes. Arrivals and opening stock are the count itself, and the legacy reasons were
     * made before this existed.
     */
    public function requiresVarianceReview(): bool
    {
        return in_array($this, [self::Routine, self::ReturnsCheck], true);
    }

    /**
     * Whether a variance worth more than the store's limit needs a note on its row. Not for opening stock and arrivals:
     * there the whole count is the variance, and the opname's own reason already says why.
     */
    public function needsNoteForLargeVariance(): bool
    {
        return ! in_array($this, [self::OpeningBalance, self::StockIncrease], true);
    }

    /**
     * Whether the opname counts what is on the shelf, so a variance is stock that went missing or turned up. Not opening
     * stock (the first count), an arrival (what came in is typed) or the inspection of a returns warehouse (it sends units on).
     */
    public function isStockCheck(): bool
    {
        return ! in_array($this, [self::OpeningBalance, self::StockIncrease, self::ReturnsCheck], true);
    }

    /**
     * @return list<self>
     */
    public static function stockChecks(): array
    {
        return array_values(array_filter(self::cases(), fn (self $reason): bool => $reason->isStockCheck()));
    }

    /**
     * @return list<self>
     */
    public static function selectable(): array
    {
        return array_values(array_filter(self::cases(), fn (self $reason): bool => $reason->isSelectable()));
    }

    public function label(): string
    {
        return match ($this) {
            self::Routine => 'Opname Rutin',
            self::OpeningBalance => 'Stok awal',
            self::StockIncrease => 'Penambahan stok',
            self::Damaged => 'Rusak',
            self::Lost => 'Hilang',
            self::InterStoreTransfer => 'Transfer antar toko',
            self::Correction => 'Koreksi',
            self::ReturnsCheck => 'Pemeriksaan Retur',
        };
    }
}
