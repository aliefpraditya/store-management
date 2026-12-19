<?php

namespace App\Models;

use App\Enums\DeliveryNoteStatus;
use App\Enums\PaymentMethod;
use App\Enums\SaleFulfillment;
use App\Enums\SaleReturnProgress;
use App\Enums\SaleStatus;
use Brick\Math\BigDecimal;
use Database\Factories\SaleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Lives in the store database. A receipt: never deleted, corrected by voiding. Only changes are audited.
 */
#[Fillable(['client_uuid', 'number', 'register_id', 'cash_shift_id', 'warehouse_id', 'sold_at', 'business_date', 'cashier_id', 'cashier_name', 'customer_name', 'subtotal', 'discount_total', 'rounding_amount', 'total', 'paid_total', 'change_amount', 'status', 'fulfillment', 'customer_order_id'])]
class Sale extends Model implements AuditableContract
{
    /** @use HasFactory<SaleFactory> */
    use Auditable, HasFactory;

    /** What a receipt names as its customer when the cashier did not ask for a name. */
    public const GENERAL_CUSTOMER_NAME = 'Umum';

    /** @var list<string> */
    protected array $auditEvents = ['updated'];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'sold_at' => 'datetime',
            'business_date' => 'date',
            'voided_at' => 'datetime',
            'void_business_date' => 'date',
            'void_cash_refund' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'rounding_amount' => 'decimal:2',
            'total' => 'decimal:2',
            'paid_total' => 'decimal:2',
            'change_amount' => 'decimal:2',
            'legacy_unpaid_amount' => 'decimal:2',
            'status' => SaleStatus::class,
            'fulfillment' => SaleFulfillment::class,
            'return_status' => SaleReturnProgress::class,
        ];
    }

    /**
     * @return HasMany<SaleItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    /**
     * Every return made from this receipt, whatever its status.
     *
     * @return HasMany<SaleReturn, $this>
     */
    public function returns(): HasMany
    {
        return $this->hasMany(SaleReturn::class);
    }

    /**
     * @return HasMany<SalePayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(SalePayment::class);
    }

    /**
     * The customer order made together with this receipt, when part of the cart was in stock and the rest was ordered.
     *
     * @return HasOne<CustomerOrder, $this>
     */
    public function madeOrder(): HasOne
    {
        return $this->hasOne(CustomerOrder::class, 'origin_sale_id');
    }

    /**
     * The customer order this receipt was made to hand over a part of, when it is the collection of one.
     *
     * @return BelongsTo<CustomerOrder, $this>
     */
    public function collectedOrder(): BelongsTo
    {
        return $this->belongsTo(CustomerOrder::class, 'customer_order_id');
    }

    /**
     * The delivery notes that carry goods of this receipt: its own, and a combined note of another receipt that also takes
     * these goods. Whether the goods were delivered, and whether the receipt can still be voided, follow these notes.
     *
     * @return BelongsToMany<DeliveryNote, $this>
     */
    public function deliveryNotes(): BelongsToMany
    {
        return $this->belongsToMany(DeliveryNote::class, 'delivery_note_sales');
    }

    /**
     * Completed receipts to be delivered whose goods did not reach the customer yet: no delivery note of theirs has
     * delivered goods, which is also the case while there is no note at all. A receipt whose goods all came back in returns
     * has nothing left to deliver, so it is not pending.
     *
     * @param  Builder<Sale>  $query
     */
    public function scopePendingDelivery(Builder $query): void
    {
        $query->where('status', SaleStatus::Completed)
            ->where('fulfillment', SaleFulfillment::Delivery)
            ->where('return_status', '!=', SaleReturnProgress::Full)
            ->whereDoesntHave('deliveryNotes', fn (Builder $notes) => $notes->whereIn('delivery_notes.status', DeliveryNoteStatus::withDeliveredGoods()));
    }

    /**
     * The money received for the COD part once the goods were delivered; none until then.
     *
     * @return HasOne<CodSettlement, $this>
     */
    public function codSettlement(): HasOne
    {
        return $this->hasOne(CodSettlement::class);
    }

    /**
     * Money paid on the COD part before the goods were delivered, up to the whole of it.
     *
     * @return HasMany<CodAdvancePayment, $this>
     */
    public function codAdvancePayments(): HasMany
    {
        return $this->hasMany(CodAdvancePayment::class);
    }

    /**
     * What is left to pay when the goods are delivered; zero for a sale that is not COD. Needs `payments` loaded.
     */
    public function codAmount(): string
    {
        return (string) $this->amountPaidBy([PaymentMethod::Cod])->toScale(2);
    }

    /**
     * The cash taken in advance, after the change that was handed back. Needs `payments` loaded.
     */
    public function cashDeposit(): BigDecimal
    {
        return $this->amountPaidBy([PaymentMethod::Cash])->minus((string) $this->change_amount);
    }

    /**
     * What was paid in advance by transfer, QRIS or EDC, which goes back to an account rather than out of a drawer.
     * Needs `payments` loaded.
     */
    public function nonCashDeposit(): BigDecimal
    {
        return $this->amountPaidBy([PaymentMethod::Transfer, PaymentMethod::Qris, PaymentMethod::Edc]);
    }

    /**
     * @param  list<PaymentMethod>  $methods
     */
    private function amountPaidBy(array $methods): BigDecimal
    {
        return $this->payments
            ->whereIn('method', $methods)
            ->reduce(fn (BigDecimal $sum, SalePayment $payment): BigDecimal => $sum->plus((string) $payment->amount), BigDecimal::zero());
    }

    public function isCod(): bool
    {
        return $this->payments->contains('method', PaymentMethod::Cod);
    }

    /**
     * The latest delivery note of a completed receipt that is still on its way (draft or shipped): the one to finish, with
     * what came back and, for COD, the money. Null when there is none. Needs `deliveryNotes` loaded.
     */
    public function openDeliveryNote(): ?DeliveryNote
    {
        if ($this->status !== SaleStatus::Completed) {
            return null;
        }

        return $this->deliveryNotes
            ->filter(fn (DeliveryNote $note): bool => $note->status->isUnfinished())
            ->sortByDesc('id')
            ->first();
    }

    /**
     * The same test as {@see self::scopePendingDelivery()}, for a receipt already in hand. Needs `deliveryNotes` loaded.
     */
    public function isDeliveryPending(): bool
    {
        return $this->status === SaleStatus::Completed
            && $this->fulfillment === SaleFulfillment::Delivery
            && $this->return_status !== SaleReturnProgress::Full
            && ! $this->deliveryNotes->contains(fn (DeliveryNote $note): bool => $note->status->hasDeliveredGoods());
    }

    /**
     * @return BelongsTo<Register, $this>
     */
    public function register(): BelongsTo
    {
        return $this->belongsTo(Register::class);
    }

    /**
     * @return BelongsTo<CashShift, $this>
     */
    public function cashShift(): BelongsTo
    {
        return $this->belongsTo(CashShift::class);
    }
}
