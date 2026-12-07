<?php

namespace App\Models;

use App\Enums\StockTransferStatus;
use App\Enums\StockTransferStep;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * Lives in the central database, because a transfer involves two stores while each store's stock lives in its own database.
 * Not audited: an audit row would land in the database of whichever store happens to be open, away from this document.
 *
 * The store that needs goods asks for them: `to_store_id` is the requester, which also receives, and `from_store_id` is the
 * giver, which prepares and sends. `pending_action` is the step that is running or stopped halfway; the step is run again to
 * finish it.
 */
#[Fillable(['number', 'client_uuid', 'from_store_id', 'to_store_id', 'status', 'pending_action', 'has_variance', 'requested_at', 'requested_by', 'prepared_at', 'prepared_by', 'sent_at', 'sent_by', 'received_at', 'received_by', 'cancelled_at', 'cancelled_by', 'cancel_reason', 'rejected_at', 'rejected_by', 'reject_reason', 'notes'])]
class StockTransfer extends Model
{
    use CentralConnection;

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'status' => StockTransferStatus::class,
            'pending_action' => StockTransferStep::class,
            'has_variance' => 'boolean',
            'requested_at' => 'datetime',
            'prepared_at' => 'datetime',
            'sent_at' => 'datetime',
            'received_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function fromStore(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'from_store_id');
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function toStore(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'to_store_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function preparedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    /**
     * @return HasMany<StockTransferItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(StockTransferItem::class)->orderBy('id');
    }

    public function isSentBy(Store $store): bool
    {
        return $this->from_store_id === $store->id;
    }

    public function isReceivedBy(Store $store): bool
    {
        return $this->to_store_id === $store->id;
    }

    public function involves(Store $store): bool
    {
        return $this->isSentBy($store) || $this->isReceivedBy($store);
    }
}
