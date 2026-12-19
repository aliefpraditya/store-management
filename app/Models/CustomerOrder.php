<?php

namespace App\Models;

use App\Enums\OrderPaymentKind;
use App\Enums\OrderStatus;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Lives in the store database. Goods the customer ordered that the store does not have yet (a PO). It moves no stock
 * and is no revenue: a sale is made each time the customer collects goods (`sales.customer_order_id`), once for each
 * pickup. `origin_sale_id` is the receipt made together with the order when part of the cart was in stock. `created_by`
 * is a central user id.
 */
#[Fillable(['client_uuid', 'number', 'register_id', 'cash_shift_id', 'warehouse_id', 'status', 'customer_name', 'customer_phone', 'customer_address', 'source_note', 'expected_date', 'total', 'deposit_used', 'ordered_at', 'business_date', 'ready_at', 'origin_sale_id', 'cancel_reason', 'cancelled_at', 'created_by', 'created_by_name'])]
class CustomerOrder extends Model implements AuditableContract
{
    use Auditable;

    /**
     * What the database fills in is missing on an order that was just created, so the deposit used reads as nothing.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['deposit_used' => '0.00'];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'expected_date' => 'date',
            'total' => 'decimal:2',
            'deposit_used' => 'decimal:2',
            'ordered_at' => 'datetime',
            'business_date' => 'date',
            'ready_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<CustomerOrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(CustomerOrderItem::class);
    }

    /**
     * @return HasMany<CustomerOrderPayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(CustomerOrderPayment::class);
    }

    /**
     * @return BelongsTo<Sale, $this>
     */
    public function originSale(): BelongsTo
    {
        return $this->belongsTo(Sale::class, 'origin_sale_id');
    }

    /**
     * The receipts that handed the goods over, one for every pickup.
     *
     * @return HasMany<Sale, $this>
     */
    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    /**
     * @return BelongsTo<Register, $this>
     */
    public function register(): BelongsTo
    {
        return $this->belongsTo(Register::class);
    }

    /**
     * What the customer put down and still has with the store: deposits minus refunds. Needs `payments` loaded.
     */
    public function depositBalance(): BigDecimal
    {
        return $this->payments->reduce(
            fn (BigDecimal $sum, CustomerOrderPayment $payment): BigDecimal => $payment->kind === OrderPaymentKind::Deposit ? $sum->plus((string) $payment->amount) : $sum->minus((string) $payment->amount),
            BigDecimal::zero(),
        );
    }

    /**
     * What the customer still has to pay for the goods they have not taken: their price less the deposit not yet used.
     * Nothing for an order that is finished. Needs `items` and `payments` loaded.
     */
    public function remainingToPay(): BigDecimal
    {
        if (! $this->status->isUnfinished()) {
            return BigDecimal::zero();
        }

        $untakenValue = $this->items->reduce(
            fn (BigDecimal $sum, CustomerOrderItem $item): BigDecimal => $sum->minus($item->collectedValue()),
            BigDecimal::of((string) $this->total),
        );

        return BigDecimal::max($untakenValue->minus($this->depositLeft()), '0');
    }

    /**
     * The part of each deposit that no pickup used, newest deposit first: pickups spend the deposit in order, so what is
     * left over is the end of the latest deposits. That is what is given back when the order is cancelled. Needs `payments`
     * loaded.
     *
     * @return Collection<int, array{deposit: CustomerOrderPayment, amount: BigDecimal}>
     */
    public function depositsLeftOver(): Collection
    {
        $toGiveBack = $this->depositLeft();
        $leftOver = collect();

        foreach ($this->payments->where('kind', OrderPaymentKind::Deposit)->sortByDesc('id') as $deposit) {
            $amount = BigDecimal::min((string) $deposit->amount, $toGiveBack);

            if ($amount->isPositive()) {
                $leftOver->push(['deposit' => $deposit, 'amount' => $amount]);
                $toGiveBack = $toGiveBack->minus($amount);
            }
        }

        return $leftOver;
    }

    /**
     * What is left of the deposit for the next pickup, or to give back when the order is cancelled. Needs `payments` loaded.
     */
    public function depositLeft(): BigDecimal
    {
        return BigDecimal::max($this->depositBalance()->minus((string) $this->deposit_used), '0');
    }
}
