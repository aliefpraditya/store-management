<?php

namespace App\Services;

use App\Enums\PurchaseStatus;
use App\Enums\ShipmentStatus;
use App\Exceptions\ShipmentException;
use App\Models\Carrier;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Shipment;
use App\Models\ShipmentContainer;
use App\Models\ShipmentLine;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Shipments: whole purchases sent with one carrier, and the carrier's packing list written down as containers and lines. A
 * line says how much of a purchase line is in which container and what the carrier charged for it, so one purchase line can be
 * split over several containers. A shipment is a draft while the packing list is being written; filling in the departure date
 * (the one on the carrier's packing list, which may still be ahead) ships it, which turns every purchase in it into shipped. A
 * purchase is in at most one shipment.
 *
 * The carrier bills each container as a whole (`freight_total`, required). The freight on the lines is optional and goes into the
 * cost of their goods; what the bill holds beyond that is not shared over the goods (a thin-margin item would look dear) but
 * booked as an expense of the store when the shipment departs.
 *
 * `client_uuid` makes a double submit return the first shipment instead of making a second.
 *
 * @phpstan-type PackingListRow array{purchase_item_id: int, container_number?: string|null, quantity: numeric-string|float|int, freight_cost?: numeric-string|float|int|null}
 * @phpstan-type ShipmentInput array{client_uuid?: string, carrier_id: int, vessel_name?: string|null, departure_date?: string|null, estimated_arrival_date?: string|null, notes?: string|null, purchase_ids: list<int>, allocations?: list<PackingListRow>, containers?: list<array{number?: string|null, freight_total?: numeric-string|float|int|null}>}
 * @phpstan-type ShipmentFilters array{search: string|null, carrier: int|null, status: string|null}
 * @phpstan-type Allocation array{container: string, item: PurchaseItem, quantity: BigDecimal, freight_cost: BigDecimal}
 */
class ShipmentService
{
    private const NUMBER_TYPE = 'PG';

    public function __construct(
        private readonly DocumentNumberGenerator $documentNumbers,
        private readonly ShipmentAttachmentService $attachments,
        private readonly ExpenseService $expenses,
    ) {}

    /**
     * Newest first, narrowed by a search on the number, the vessel or a container number, by carrier and by status. Each row
     * carries what the carrier billed in all (`total_freight_cost`: the bill of each container, or its lines' freight for a shipment
     * made before containers had a bill).
     *
     * @param  ShipmentFilters  $filters
     * @return LengthAwarePaginator<int, Shipment>
     */
    public function paginate(array $filters, int $perPage): LengthAwarePaginator
    {
        return Shipment::query()
            ->with('carrier')
            ->withCount(['purchases', 'containers'])
            ->addSelect(['total_freight_cost' => ShipmentContainer::query()
                ->selectRaw('coalesce(sum(coalesce(shipment_containers.freight_total, (select coalesce(sum(shipment_lines.freight_cost), 0) from shipment_lines where shipment_lines.shipment_container_id = shipment_containers.id))), 0)')
                ->whereColumn('shipment_containers.shipment_id', 'shipments.id')])
            ->when(filled($filters['search']), fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('number', 'like', LikePattern::contains($filters['search']))
                ->orWhere('vessel_name', 'like', LikePattern::contains($filters['search']))
                ->orWhereHas('containers', fn (Builder $container) => $container->where('number', 'like', LikePattern::contains($filters['search'])))))
            ->when($filters['carrier'], fn (Builder $query, int $carrierId) => $query->where('carrier_id', $carrierId))
            ->when(ShipmentStatus::tryFrom((string) $filters['status']), fn (Builder $query, ShipmentStatus $status) => $query->where('status', $status))
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * The purchases that can go into a shipment: ordered (confirmed; paid or not) and not in another shipment, plus the ones this shipment
     * already holds when it is being changed.
     *
     * @return Collection<int, Purchase>
     */
    public function availablePurchases(?Shipment $shipment = null): Collection
    {
        return Purchase::query()
            ->with(['supplier', 'items.product'])
            ->where('status', PurchaseStatus::Ordered)
            ->where(fn (Builder $query) => $query->whereNull('shipment_id')->when($shipment, fn (Builder $query, Shipment $shipment) => $query->orWhere('shipment_id', $shipment->id)))
            ->orderBy('id')
            ->get();
    }

    /**
     * Makes a draft shipment with its purchases and packing list, keeps the packing list files that came with it, and ships it
     * when it has a departure date.
     *
     * @param  ShipmentInput  $shipmentInput
     * @param  list<UploadedFile>  $files
     *
     * @throws ShipmentException
     */
    public function create(User $creator, array $shipmentInput, array $files = []): Shipment
    {
        $alreadyCreated = $this->alreadyCreated($shipmentInput['client_uuid'] ?? '', $creator);

        if ($alreadyCreated !== null) {
            return $alreadyCreated;
        }

        try {
            $shipment = DB::transaction(function () use ($creator, $shipmentInput): Shipment {
                $shipment = Shipment::query()->create([
                    'client_uuid' => $shipmentInput['client_uuid'],
                    'number' => $this->documentNumbers->next(self::NUMBER_TYPE, now()),
                    'carrier_id' => $shipmentInput['carrier_id'],
                    'status' => ShipmentStatus::Draft,
                    'created_by' => $creator->id,
                    'created_by_name' => $creator->name,
                ]);

                return $this->fill($shipment, $creator, $shipmentInput, currentCarrierId: null);
            });
        } catch (UniqueConstraintViolationException $exception) {
            return $this->alreadyCreated($shipmentInput['client_uuid'] ?? '', $creator) ?? throw $exception;
        }

        $this->attachments->storeMany($shipment, $files, $creator);

        return $shipment;
    }

    /**
     * Changes a draft: its header, its purchases and its whole packing list, which is replaced by the one sent, and keeps any
     * new packing list files. A shipment that has departed is locked.
     *
     * @param  ShipmentInput  $shipmentInput
     * @param  list<UploadedFile>  $files
     *
     * @throws ShipmentException
     */
    public function update(Shipment $shipment, User $editor, array $shipmentInput, array $files = []): Shipment
    {
        $updatedShipment = DB::transaction(function () use ($shipment, $editor, $shipmentInput): Shipment {
            $lockedShipment = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);

            if (! $lockedShipment->status->isEditable()) {
                throw ShipmentException::notEditable();
            }

            return $this->fill($lockedShipment, $editor, $shipmentInput, currentCarrierId: $lockedShipment->carrier_id);
        });

        $this->attachments->storeMany($updatedShipment, $files, $editor);

        return $updatedShipment;
    }

    /**
     * Ships a purchase the store delivers itself: a shipment without a carrier that has already departed today, holding every
     * line of the purchase in one load without a number and with no freight. It is what puts the purchase in the warehouse's
     * queue, so receiving, costing and refunds work the same as for any other shipment.
     */
    public function shipByStore(Purchase $purchase, User $shipper): Shipment
    {
        return DB::transaction(function () use ($purchase, $shipper): Shipment {
            $shipment = Shipment::query()->create([
                'client_uuid' => (string) Str::uuid(),
                'number' => $this->documentNumbers->next(self::NUMBER_TYPE, now()),
                'carrier_id' => null,
                'departure_date' => today(),
                'status' => ShipmentStatus::Shipped,
                'shipped_at' => now(),
                'created_by' => $shipper->id,
                'created_by_name' => $shipper->name,
            ]);

            $load = $shipment->containers()->create(['number' => null]);

            $purchase->items()->get()->each(fn (PurchaseItem $item) => $load->lines()->create([
                'purchase_item_id' => $item->id,
                'quantity' => $item->quantity,
                'base_quantity' => $item->base_quantity,
                'freight_cost' => 0,
            ]));

            $purchase->forceFill(['shipment_id' => $shipment->id, 'status' => PurchaseStatus::Shipped])->save();

            return $shipment;
        });
    }

    /**
     * Cancels a draft shipment, which frees its purchases for another one; it stays on the list as cancelled, with the reason.
     *
     * @throws ShipmentException
     */
    public function cancel(Shipment $shipment, string $reason): Shipment
    {
        return DB::transaction(function () use ($shipment, $reason): Shipment {
            $lockedShipment = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);

            if (! $lockedShipment->status->isEditable()) {
                throw ShipmentException::notCancellable();
            }

            $this->releasePurchases($lockedShipment, keeping: []);
            $lockedShipment->forceFill(['status' => ShipmentStatus::Cancelled, 'cancel_reason' => trim($reason), 'cancelled_at' => now()])->save();

            return $lockedShipment;
        });
    }

    /**
     * Writes the header, the purchases and the packing list of a locked shipment, and ships it when it has a departure date, which
     * is also when the freight the goods do not carry is booked as an expense. A switched-off carrier is refused unless it is the
     * one the shipment already has.
     *
     * @param  ShipmentInput  $shipmentInput
     * @param  int|null  $currentCarrierId  the carrier the shipment had before, none for a new one
     *
     * @throws ShipmentException
     */
    private function fill(Shipment $shipment, User $user, array $shipmentInput, ?int $currentCarrierId): Shipment
    {
        $carrier = Carrier::query()->findOrFail($shipmentInput['carrier_id']);

        if (! $carrier->is_active && $carrier->id !== $currentCarrierId) {
            throw ShipmentException::carrierInactive();
        }

        $purchases = $this->lockedPurchases($shipment, $shipmentInput['purchase_ids']);

        $shipment->forceFill([
            'carrier_id' => $carrier->id,
            'vessel_name' => $carrier->type->hasVessel() && filled($shipmentInput['vessel_name'] ?? null) ? trim($shipmentInput['vessel_name']) : null,
            'departure_date' => filled($shipmentInput['departure_date'] ?? null) ? $shipmentInput['departure_date'] : null,
            'estimated_arrival_date' => filled($shipmentInput['estimated_arrival_date'] ?? null) ? $shipmentInput['estimated_arrival_date'] : null,
            'notes' => filled($shipmentInput['notes'] ?? null) ? trim($shipmentInput['notes']) : null,
        ])->save();

        $this->releasePurchases($shipment, keeping: $purchases->modelKeys());
        $purchases->each(fn (Purchase $purchase) => $purchase->forceFill(['shipment_id' => $shipment->id])->save());

        $containerTotals = $this->containerTotalsOf($shipmentInput['containers'] ?? []);
        $allocations = $this->allocationsOf($purchases, $shipmentInput['allocations'] ?? []);
        $unallocatedFreights = $this->unallocatedFreightsOf($allocations, $containerTotals);
        $this->writePackingList($shipment, $allocations, $containerTotals);

        if ($shipment->departure_date !== null) {
            $this->ship($shipment, $purchases, $allocations);
            $this->bookUnallocatedFreights($shipment, $carrier, $user, $unallocatedFreights);
        }

        return $shipment;
    }

    /**
     * The purchases to put in the shipment, locked, each ordered and either free or already in this shipment.
     *
     * @param  list<int>  $purchaseIds
     * @return Collection<int, Purchase>
     *
     * @throws ShipmentException
     */
    private function lockedPurchases(Shipment $shipment, array $purchaseIds): Collection
    {
        $purchases = Purchase::query()
            ->with('items.product')
            ->whereIn('id', array_values(array_unique($purchaseIds)))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($purchases as $purchase) {
            $isFree = $purchase->shipment_id === null || $purchase->shipment_id === $shipment->id;

            if ($purchase->status !== PurchaseStatus::Ordered || ! $isFree) {
                throw ShipmentException::purchaseNotAvailable($purchase->number);
            }
        }

        return $purchases;
    }

    /**
     * Takes the purchases that are no longer in the shipment out of it.
     *
     * @param  list<int>  $keeping  ids of the purchases that stay
     */
    private function releasePurchases(Shipment $shipment, array $keeping): void
    {
        Purchase::query()
            ->where('shipment_id', $shipment->id)
            ->whereNotIn('id', $keeping)
            ->get()
            ->each(fn (Purchase $purchase) => $purchase->forceFill(['shipment_id' => null])->save());
    }

    /**
     * The packing list rows as they are kept: rows for the same container and line are added together (rows without a container
     * number count as one container), every line must be one of the shipment's purchases, and a line cannot have more in its
     * containers than the nota says. A row that left its freight blank costs nothing.
     *
     * @param  Collection<int, Purchase>  $purchases
     * @param  list<PackingListRow>  $rows
     * @return list<Allocation>
     *
     * @throws ShipmentException
     */
    private function allocationsOf(Collection $purchases, array $rows): array
    {
        $items = $purchases->flatMap(fn (Purchase $purchase) => $purchase->items)->keyBy('id');
        $merged = [];

        foreach ($rows as $row) {
            $item = $items[(int) $row['purchase_item_id']] ?? throw ShipmentException::itemNotInShipment();
            $container = $this->normalizedContainer($row['container_number'] ?? null);
            $quantity = BigDecimal::of((string) $row['quantity'])->toScale(3, RoundingMode::HalfUp);
            $freightCost = filled($row['freight_cost'] ?? null) ? BigDecimal::of((string) $row['freight_cost'])->toScale(2, RoundingMode::HalfUp) : BigDecimal::zero()->toScale(2);
            $key = "{$container}|{$item->id}";

            $merged[$key] = isset($merged[$key])
                ? [...$merged[$key], 'quantity' => $merged[$key]['quantity']->plus($quantity), 'freight_cost' => $merged[$key]['freight_cost']->plus($freightCost)]
                : ['container' => $container, 'item' => $item, 'quantity' => $quantity, 'freight_cost' => $freightCost];
        }

        $allocations = array_values($merged);

        foreach ($this->allocatedQuantities($allocations) as $itemId => $allocatedQuantity) {
            $item = $items[$itemId];

            if ($allocatedQuantity->isGreaterThan(BigDecimal::of((string) $item->quantity))) {
                throw ShipmentException::overAllocated($item->product->name, (string) $item->quantity);
            }
        }

        return $allocations;
    }

    private function normalizedContainer(?string $number): string
    {
        return Str::upper((string) preg_replace('/\s+/', ' ', trim($number ?? '')));
    }

    /**
     * What the carrier billed per container, by normalized container number; containers left without a total are not in it.
     *
     * @param  list<array{number?: string|null, freight_total?: numeric-string|float|int|null}>  $containers
     * @return array<string, BigDecimal>
     */
    private function containerTotalsOf(array $containers): array
    {
        $totals = [];

        foreach ($containers as $container) {
            if (filled($container['freight_total'] ?? null)) {
                $totals[$this->normalizedContainer($container['number'] ?? null)] = BigDecimal::of((string) $container['freight_total'])->toScale(2, RoundingMode::HalfUp);
            }
        }

        return $totals;
    }

    /**
     * What each container's bill holds beyond the freight its lines carry, by normalized container number; a container whose lines
     * carry all of it is not in the result. Every container must have its bill, and the bill may not be smaller than the freight
     * of its lines.
     *
     * @param  list<Allocation>  $allocations
     * @param  array<string, BigDecimal>  $containerTotals
     * @return array<string, BigDecimal>
     *
     * @throws ShipmentException
     */
    private function unallocatedFreightsOf(array $allocations, array $containerTotals): array
    {
        $allocatedFreights = [];

        foreach ($allocations as $allocation) {
            $allocatedFreights[$allocation['container']] = ($allocatedFreights[$allocation['container']] ?? BigDecimal::zero())->plus($allocation['freight_cost']);
        }

        $unallocatedFreights = [];

        foreach ($allocatedFreights as $container => $allocatedFreight) {
            $container = (string) $container;

            $unallocatedFreight = ($containerTotals[$container] ?? throw ShipmentException::freightTotalMissing($container))->minus($allocatedFreight);

            if ($unallocatedFreight->isNegative()) {
                throw ShipmentException::freightOverContainerTotal($container);
            }

            if ($unallocatedFreight->isPositive()) {
                $unallocatedFreights[$container] = $unallocatedFreight;
            }
        }

        return $unallocatedFreights;
    }

    /**
     * Books each container's unallocated freight as an expense paid to the carrier. A shipment departs once, so this runs once.
     *
     * @param  array<string, BigDecimal>  $unallocatedFreights  see {@see self::unallocatedFreightsOf()}
     */
    private function bookUnallocatedFreights(Shipment $shipment, Carrier $carrier, User $user, array $unallocatedFreights): void
    {
        foreach ($unallocatedFreights as $container => $amount) {
            $loadDescription = (string) $container === '' ? '' : ", {$carrier->type->loadName()} {$container}";

            $this->expenses->recordFreightRemainder($user, "Sisa ongkir {$shipment->number}{$loadDescription}", $carrier->name, $amount);
        }
    }

    /**
     * How much of each purchase line the containers hold in all.
     *
     * @param  list<Allocation>  $allocations
     * @return array<int, BigDecimal> by purchase item id
     */
    private function allocatedQuantities(array $allocations): array
    {
        $quantities = [];

        foreach ($allocations as $allocation) {
            $quantities[$allocation['item']->id] = ($quantities[$allocation['item']->id] ?? BigDecimal::zero())->plus($allocation['quantity']);
        }

        return $quantities;
    }

    /**
     * Replaces the shipment's containers and lines with the given ones.
     *
     * @param  list<Allocation>  $allocations
     * @param  array<string, BigDecimal>  $containerTotals
     */
    private function writePackingList(Shipment $shipment, array $allocations, array $containerTotals): void
    {
        $containerIds = $shipment->containers()->pluck('id');
        ShipmentLine::query()->whereIn('shipment_container_id', $containerIds)->delete();
        ShipmentContainer::query()->whereIn('id', $containerIds)->delete();

        collect($allocations)->groupBy(fn (array $allocation): string => $allocation['container'])->each(function (Collection $containerAllocations, string $number) use ($shipment, $containerTotals): void {
            $container = $shipment->containers()->create([
                'number' => $number ?: null,
                'freight_total' => isset($containerTotals[$number]) ? (string) $containerTotals[$number] : null,
            ]);

            $containerAllocations->each(fn (array $allocation) => $container->lines()->create([
                'purchase_item_id' => $allocation['item']->id,
                'quantity' => (string) $allocation['quantity'],
                'base_quantity' => (string) $allocation['quantity']->multipliedBy($allocation['item']->conversion_factor)->toScale(3, RoundingMode::HalfUp),
                'freight_cost' => (string) $allocation['freight_cost'],
            ]));
        });
    }

    /**
     * Departs: the packing list must hold goods of every purchase, then the shipment and its purchases become shipped, and the
     * purchases carry the shipment's carrier. A line may hold less than the nota says: what never reached the carrier is a
     * shortage on the supplier's side, refunded later, so it is not an error here.
     *
     * @param  Collection<int, Purchase>  $purchases
     * @param  list<Allocation>  $allocations
     *
     * @throws ShipmentException
     */
    private function ship(Shipment $shipment, Collection $purchases, array $allocations): void
    {
        if ($allocations === []) {
            throw ShipmentException::withoutContainers();
        }

        $allocatedQuantities = $this->allocatedQuantities($allocations);

        foreach ($purchases as $purchase) {
            if (! $purchase->items->contains(fn (PurchaseItem $item): bool => isset($allocatedQuantities[$item->id]))) {
                throw ShipmentException::purchaseWithoutGoods($purchase->number);
            }
        }

        $shipment->forceFill(['status' => ShipmentStatus::Shipped, 'shipped_at' => now()])->save();
        $purchases->each(fn (Purchase $purchase) => $purchase->forceFill(['status' => PurchaseStatus::Shipped, 'carrier_id' => $shipment->carrier_id])->save());
    }

    /**
     * The shipment a retried request made the first time, so a double tap cannot make it twice. A marker that belongs to
     * someone else's shipment is refused: it is not a retry.
     *
     * @throws ShipmentException
     */
    private function alreadyCreated(string $clientUuid, User $creator): ?Shipment
    {
        if ($clientUuid === '') {
            return null;
        }

        $createdShipment = Shipment::query()->where('client_uuid', $clientUuid)->first();

        if ($createdShipment === null) {
            return null;
        }

        return $createdShipment->created_by === $creator->id ? $createdShipment : throw ShipmentException::shipmentIdInUse();
    }
}
