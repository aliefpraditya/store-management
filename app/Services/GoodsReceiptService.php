<?php

namespace App\Services;

use App\Enums\GoodsReceiptStatus;
use App\Enums\ShipmentStatus;
use App\Enums\WarehouseType;
use App\Exceptions\GoodsReceiptException;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\ShipmentContainer;
use App\Models\ShipmentLine;
use App\Models\User;
use App\Models\Warehouse;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The warehouse's check of one container: what arrived good and what arrived damaged on each line of the container's packing
 * list. A receipt starts as a draft that the clerk fills in, is submitted when the check is done, and is then approved by
 * whoever may (see {@see GoodsReceiptPostingService}), which is what puts the goods on the shelf. This service holds everything
 * that happens before that, and the lists the screens show.
 *
 * A container has at most one receipt that is not cancelled. `client_uuid` makes a double submit return the first receipt
 * instead of making a second.
 *
 * @phpstan-type CountedRow array{shipment_line_id: int, received_quantity: numeric-string|float|int, damaged_quantity: numeric-string|float|int}
 * @phpstan-type ReceiptInput array{client_uuid?: string, shipment_container_id?: int, warehouse_id: int, arrival_date: string, notes?: string|null, lines?: list<CountedRow>}
 * @phpstan-type ReceiptFilters array{search: string|null, status: string|null}
 */
class GoodsReceiptService
{
    private const NUMBER_TYPE = 'PN';

    public function __construct(private readonly DocumentNumberGenerator $documentNumbers) {}

    /**
     * Newest first, narrowed by a search on the number, the container number or the shipment number, and by status.
     *
     * @param  ReceiptFilters  $filters
     * @return LengthAwarePaginator<int, GoodsReceipt>
     */
    public function paginate(array $filters, int $perPage): LengthAwarePaginator
    {
        return GoodsReceipt::query()
            ->with(['container.shipment.carrier', 'warehouse'])
            ->when(filled($filters['search']), fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('number', 'like', LikePattern::contains($filters['search']))
                ->orWhereHas('container', fn (Builder $container) => $container
                    ->where('number', 'like', LikePattern::contains($filters['search']))
                    ->orWhereHas('shipment', fn (Builder $shipment) => $shipment->where('number', 'like', LikePattern::contains($filters['search']))))))
            ->when(GoodsReceiptStatus::tryFrom((string) $filters['status']), fn (Builder $query, GoodsReceiptStatus $status) => $query->where('status', $status))
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * The containers waiting at the warehouse: on a shipment that has departed and not yet checked, oldest departure first.
     *
     * @return Collection<int, ShipmentContainer>
     */
    public function waitingContainers(): Collection
    {
        return ShipmentContainer::query()
            ->with(['shipment.carrier', 'lines.purchaseItem.product'])
            ->whereHas('shipment', fn (Builder $shipment) => $shipment->where('status', ShipmentStatus::Shipped))
            ->whereDoesntHave('receipts', fn (Builder $receipt) => $receipt->where('status', '!=', GoodsReceiptStatus::Cancelled))
            ->orderBy('shipment_id')
            ->orderBy('id')
            ->get();
    }

    /**
     * The waiting containers whose shipment should have arrived before the given day, the longest overdue first.
     *
     * @return Collection<int, ShipmentContainer>
     */
    public function overdueContainers(CarbonInterface $today): Collection
    {
        return $this->waitingContainers()
            ->filter(fn (ShipmentContainer $container): bool => $container->shipment->isOverdueAt($today))
            ->sortBy(fn (ShipmentContainer $container): string => $container->shipment->expectedArrivalDate()->toDateString())
            ->values();
    }

    /**
     * The warehouses a container can be received into: the active selling warehouses.
     *
     * @return Collection<int, Warehouse>
     */
    public function receivingWarehouses(): Collection
    {
        return Warehouse::query()->where('type', WarehouseType::Sellable)->where('is_active', true)->orderByDesc('is_default')->orderBy('name')->get();
    }

    /**
     * Starts the check of a container as a draft. Every line of its packing list gets a row; one the input does not mention
     * is taken as fully received and undamaged, so the clerk only types what differs.
     *
     * @param  ReceiptInput  $receiptInput
     *
     * @throws GoodsReceiptException
     */
    public function create(User $creator, array $receiptInput): GoodsReceipt
    {
        $alreadyCreated = $this->alreadyCreated($receiptInput['client_uuid'] ?? '', $creator);

        if ($alreadyCreated !== null) {
            return $alreadyCreated;
        }

        try {
            return DB::transaction(function () use ($creator, $receiptInput): GoodsReceipt {
                $container = ShipmentContainer::query()->with(['shipment', 'lines.purchaseItem.product'])->lockForUpdate()->findOrFail($receiptInput['shipment_container_id']);

                $this->assertReceivable($container);
                $this->assertHeader($container, $receiptInput);

                $receipt = GoodsReceipt::query()->create([
                    'client_uuid' => $receiptInput['client_uuid'],
                    'number' => $this->documentNumbers->next(self::NUMBER_TYPE, now()),
                    'shipment_container_id' => $container->id,
                    'warehouse_id' => $receiptInput['warehouse_id'],
                    'arrival_date' => $receiptInput['arrival_date'],
                    'status' => GoodsReceiptStatus::Draft,
                    'notes' => filled($receiptInput['notes'] ?? null) ? trim($receiptInput['notes']) : null,
                    'created_by' => $creator->id,
                    'created_by_name' => $creator->name,
                ]);

                $this->writeLines($receipt, $container, $receiptInput['lines'] ?? [], isNew: true);

                return $receipt;
            });
        } catch (UniqueConstraintViolationException $exception) {
            return $this->alreadyCreated($receiptInput['client_uuid'] ?? '', $creator) ?? throw $exception;
        }
    }

    /**
     * Changes a draft: its header and what was counted on its lines. A line the input does not mention stays as it was.
     *
     * @param  ReceiptInput  $receiptInput
     *
     * @throws GoodsReceiptException
     */
    public function update(GoodsReceipt $receipt, array $receiptInput): GoodsReceipt
    {
        return DB::transaction(function () use ($receipt, $receiptInput): GoodsReceipt {
            $lockedReceipt = GoodsReceipt::query()->lockForUpdate()->findOrFail($receipt->id);

            if (! $lockedReceipt->status->isEditable()) {
                throw GoodsReceiptException::notEditable();
            }

            $container = ShipmentContainer::query()->with(['shipment', 'lines.purchaseItem.product'])->findOrFail($lockedReceipt->shipment_container_id);

            $this->assertHeader($container, $receiptInput);

            $lockedReceipt->forceFill([
                'warehouse_id' => $receiptInput['warehouse_id'],
                'arrival_date' => $receiptInput['arrival_date'],
                'notes' => filled($receiptInput['notes'] ?? null) ? trim($receiptInput['notes']) : null,
            ])->save();

            $this->writeLines($lockedReceipt, $container, $receiptInput['lines'] ?? [], isNew: false);

            return $lockedReceipt;
        });
    }

    /**
     * The clerk is done checking: the draft goes to whoever approves. Something must have been counted, since an empty
     * check says nothing (a container that never came is cancelled instead).
     *
     * @throws GoodsReceiptException
     */
    public function submit(GoodsReceipt $receipt, User $submitter): GoodsReceipt
    {
        return DB::transaction(function () use ($receipt, $submitter): GoodsReceipt {
            $lockedReceipt = GoodsReceipt::query()->lockForUpdate()->findOrFail($receipt->id);

            if ($lockedReceipt->status !== GoodsReceiptStatus::Draft) {
                throw GoodsReceiptException::notSubmittable();
            }

            $this->assertWarehouseUsable($lockedReceipt->warehouse_id);

            $hasCountedGoods = $lockedReceipt->lines()->get()->contains(fn (GoodsReceiptLine $line): bool => BigDecimal::of((string) $line->received_quantity)->plus((string) $line->damaged_quantity)->isPositive());

            if (! $hasCountedGoods) {
                throw GoodsReceiptException::nothingCounted();
            }

            $lockedReceipt->forceFill([
                'status' => GoodsReceiptStatus::Submitted,
                'submitted_by' => $submitter->id,
                'submitted_by_name' => $submitter->name,
                'submitted_at' => now(),
            ])->save();

            return $lockedReceipt;
        });
    }

    /**
     * The approver sends a submitted receipt back to the clerk to be corrected.
     *
     * @throws GoodsReceiptException
     */
    public function reopen(GoodsReceipt $receipt): GoodsReceipt
    {
        return DB::transaction(function () use ($receipt): GoodsReceipt {
            $lockedReceipt = GoodsReceipt::query()->lockForUpdate()->findOrFail($receipt->id);

            if ($lockedReceipt->status !== GoodsReceiptStatus::Submitted) {
                throw GoodsReceiptException::notReopenable();
            }

            $lockedReceipt->forceFill(['status' => GoodsReceiptStatus::Draft, 'submitted_by' => null, 'submitted_by_name' => null, 'submitted_at' => null])->save();

            return $lockedReceipt;
        });
    }

    /**
     * Drops a receipt that was not approved (a draft or a submitted one) with the reason, which frees its container to be checked
     * again. One that was approved is taken back by {@see GoodsReceiptPostingService::reverse()}.
     *
     * @throws GoodsReceiptException
     */
    public function cancel(GoodsReceipt $receipt, string $reason): GoodsReceipt
    {
        return DB::transaction(function () use ($receipt, $reason): GoodsReceipt {
            $lockedReceipt = GoodsReceipt::query()->lockForUpdate()->findOrFail($receipt->id);

            if (! in_array($lockedReceipt->status, [GoodsReceiptStatus::Draft, GoodsReceiptStatus::Submitted], true)) {
                throw GoodsReceiptException::notCancellable();
            }

            $lockedReceipt->forceFill(['status' => GoodsReceiptStatus::Cancelled, 'cancel_reason' => trim($reason), 'cancelled_at' => now()])->save();

            return $lockedReceipt;
        });
    }

    /**
     * @throws GoodsReceiptException
     */
    private function assertReceivable(ShipmentContainer $container): void
    {
        if ($container->shipment->status !== ShipmentStatus::Shipped) {
            throw GoodsReceiptException::containerNotReceivable();
        }

        $holdingReceipt = $container->receipts()->where('status', '!=', GoodsReceiptStatus::Cancelled)->first();

        if ($holdingReceipt !== null) {
            throw GoodsReceiptException::containerAlreadyReceived($holdingReceipt->number);
        }
    }

    /**
     * @param  ReceiptInput  $receiptInput
     *
     * @throws GoodsReceiptException
     */
    private function assertHeader(ShipmentContainer $container, array $receiptInput): void
    {
        $this->assertWarehouseUsable($receiptInput['warehouse_id']);

        $departureDate = $container->shipment->departure_date;

        if ($departureDate !== null && $receiptInput['arrival_date'] < $departureDate->toDateString()) {
            throw GoodsReceiptException::arrivalBeforeDeparture($departureDate->toDateString());
        }
    }

    /**
     * @throws GoodsReceiptException
     */
    private function assertWarehouseUsable(int $warehouseId): void
    {
        $isUsable = Warehouse::query()->whereKey($warehouseId)->where('type', WarehouseType::Sellable)->where('is_active', true)->exists();

        if (! $isUsable) {
            throw GoodsReceiptException::warehouseNotUsable();
        }
    }

    /**
     * Writes what was counted on the container's packing list lines. A new receipt gets a row for every line (untouched ones
     * fully received); an existing one only changes the rows the input names.
     *
     * @param  list<CountedRow>  $countedRows
     *
     * @throws GoodsReceiptException
     */
    private function writeLines(GoodsReceipt $receipt, ShipmentContainer $container, array $countedRows, bool $isNew): void
    {
        $shipmentLines = $container->lines->keyBy('id');
        $counted = [];

        foreach ($countedRows as $row) {
            $counted[(int) $row['shipment_line_id']] = $row;
        }

        if (array_diff_key($counted, $shipmentLines->all()) !== []) {
            throw GoodsReceiptException::lineNotInContainer();
        }

        $existingLines = $receipt->lines()->get()->keyBy('shipment_line_id');

        foreach ($shipmentLines as $shipmentLine) {
            $row = $counted[$shipmentLine->id] ?? null;

            if ($row === null && ! $isNew) {
                continue;
            }

            $receivedQuantity = $row === null ? BigDecimal::of((string) $shipmentLine->quantity) : $this->quantityOf($row['received_quantity']);
            $damagedQuantity = $row === null ? BigDecimal::zero()->toScale(3) : $this->quantityOf($row['damaged_quantity']);

            $this->assertWithinShipped($shipmentLine, $receivedQuantity->plus($damagedQuantity));

            $attributes = ['received_quantity' => (string) $receivedQuantity, 'damaged_quantity' => (string) $damagedQuantity];
            $existingLine = $existingLines->get($shipmentLine->id);

            $existingLine === null
                ? $receipt->lines()->create(['shipment_line_id' => $shipmentLine->id, ...$attributes])
                : $existingLine->forceFill($attributes)->save();
        }
    }

    private function quantityOf(string|float|int $quantity): BigDecimal
    {
        return BigDecimal::of((string) $quantity)->toScale(3, RoundingMode::HalfUp);
    }

    /**
     * @throws GoodsReceiptException
     */
    private function assertWithinShipped(ShipmentLine $shipmentLine, BigDecimal $countedQuantity): void
    {
        if ($countedQuantity->isGreaterThan((string) $shipmentLine->quantity)) {
            throw GoodsReceiptException::overCounted($shipmentLine->purchaseItem->product->name, (string) $shipmentLine->quantity);
        }
    }

    /**
     * The receipt a retried request made the first time, so a double tap cannot make it twice. A marker that belongs to
     * someone else's receipt is refused: it is not a retry.
     *
     * @throws GoodsReceiptException
     */
    private function alreadyCreated(string $clientUuid, User $creator): ?GoodsReceipt
    {
        if ($clientUuid === '') {
            return null;
        }

        $createdReceipt = GoodsReceipt::query()->where('client_uuid', $clientUuid)->first();

        if ($createdReceipt === null) {
            return null;
        }

        return $createdReceipt->created_by === $creator->id ? $createdReceipt : throw GoodsReceiptException::receiptIdInUse();
    }
}
