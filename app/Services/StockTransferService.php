<?php

namespace App\Services;

use App\Enums\StockTransferStatus;
use App\Enums\StockTransferStep;
use App\Enums\StoreStatus;
use App\Exceptions\StockTransferException;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\Store;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Transfers of stock between two stores, started by the store that needs the goods (the requester, `to_store_id`) and
 * answered by the store that has them (the giver, `from_store_id`): requested, prepared, sent, received. Only sending and
 * receiving touch stock, the giver's and the requester's own.
 *
 * The document lives in the central database and the stock in each store's own, and two databases cannot share a
 * transaction, so every step that touches stock goes: (1) the central document claims the step, (2) the open store writes its
 * stock movements, (3) the central document closes the step. A step that stopped halfway is run again
 * ({@see self::resume()}): the claim lets the same step in again, and the stock movements are written only once.
 *
 * The requester names the goods by picking items from the giver's own item list ({@see StoreCatalogReader}, the only read of
 * another store's database), so the giver prepares exactly what is written and only the requester has to pair a line with an
 * item of its own, when the goods arrive. Each store acts from its own side, so a request never writes to two stores. Must
 * run while the tenancy of the acting store is initialized.
 *
 * @phpstan-type RequestLine array{product_id: int, product_unit_id: int, quantity: string}
 * @phpstan-type PrepareLine array{item_id: int, product_unit_id?: int|null, quantity: string}
 * @phpstan-type AddedLine array{product_id: int, product_unit_id: int, quantity: string}
 * @phpstan-type ReceiveLine array{item_id: int, product_id: int, product_unit_id: int, quantity: string, note?: string|null}
 * @phpstan-type PreparationRows array{requested: array<int, array<string, mixed>>, added: list<array<string, mixed>>}
 */
class StockTransferService
{
    public function __construct(
        private readonly StockTransferStockPoster $poster,
        private readonly StockTransferNumberGenerator $numbers,
        private readonly StoreCatalogReader $catalog,
    ) {}

    /**
     * Asks another store for goods: the requester picks the other store's items (by their id there) and how many it needs.
     * Nothing moves yet. Asking with the same `client_uuid` again (a double click) gives the request that is already there.
     *
     * @param  array{from_store_id: int, client_uuid: string, notes?: string|null, lines: list<RequestLine>}  $input
     *
     * @throws StockTransferException
     */
    public function request(User $requester, Store $store, array $input): StockTransfer
    {
        $existing = StockTransfer::query()->where('client_uuid', $input['client_uuid'])->first();

        if ($existing !== null) {
            return $existing;
        }

        $giver = $this->activeOtherStore($store, (int) $input['from_store_id']);
        $itemRows = $this->itemRowsToRequest($giver, $input['lines']);

        return $this->inCentral(function () use ($requester, $store, $giver, $input, $itemRows): StockTransfer {
            $transfer = StockTransfer::query()->create([
                'number' => $this->numbers->next($store, now()),
                'client_uuid' => $input['client_uuid'],
                'from_store_id' => $giver->id,
                'to_store_id' => $store->id,
                'status' => StockTransferStatus::Requested,
                'requested_at' => now(),
                'requested_by' => $requester->id,
                'notes' => $input['notes'] ?? null,
            ]);

            $transfer->items()->createMany($itemRows);

            return $transfer;
        });
    }

    /**
     * The giver takes the request on: it will check what it can give. The lines are worked out in this state, see
     * {@see self::savePreparation()}.
     *
     * @throws StockTransferException
     */
    public function prepare(User $user, Store $giver, StockTransfer $transfer): StockTransfer
    {
        $this->assertSentBy($transfer, $giver);

        $this->transition($transfer, [StockTransferStatus::Requested], [
            'status' => StockTransferStatus::Prepared->value,
            'prepared_at' => now(),
            'prepared_by' => $user->id,
        ]);

        return $transfer->refresh();
    }

    /**
     * Saves what the giver works out for a prepared request: for each requested line the unit and quantity it can give (0 when
     * it cannot give that line), and the substitutes it adds. Saved as often as needed until it is sent.
     *
     * @param  list<PrepareLine>  $lines
     * @param  list<AddedLine>  $addedLines
     *
     * @throws StockTransferException
     */
    public function savePreparation(Store $giver, StockTransfer $transfer, array $lines, array $addedLines): StockTransfer
    {
        $this->assertSentBy($transfer, $giver);
        $this->assertStatus($transfer, StockTransferStatus::Prepared);

        $rows = $this->preparationRows($transfer, $lines, $addedLines);

        $isSaved = $this->inCentral(function () use ($transfer, $rows): bool {
            if (! $this->isOpenForPreparation($transfer)) {
                return false;
            }

            $this->writePreparation($transfer, $rows);

            return true;
        });

        if (! $isSaved) {
            throw $this->claimRefusal($transfer);
        }

        return $transfer->refresh();
    }

    /**
     * The giver sends what it prepared: saves the lines, then takes the goods off its shelf. A send that stopped halfway
     * is finished with what was saved the first time, whatever `$lines` says.
     *
     * @param  list<PrepareLine>  $lines
     * @param  list<AddedLine>  $addedLines
     *
     * @throws StockTransferException
     */
    public function send(User $sender, Store $giver, StockTransfer $transfer, array $lines, array $addedLines): StockTransfer
    {
        $this->assertSentBy($transfer, $giver);

        if ($transfer->pending_action === StockTransferStep::Send) {
            return $this->finishSend($transfer);
        }

        $this->assertStatus($transfer, StockTransferStatus::Prepared);

        $rows = $this->preparationRows($transfer, $lines, $addedLines);

        $this->poster->assertStockCovers($this->shelfDemands($rows));

        $isClaimed = $this->inCentral(function () use ($transfer, $sender, $rows): bool {
            if (! $this->claim($transfer, StockTransferStep::Send, StockTransferStatus::Prepared)) {
                return false;
            }

            $this->writePreparation($transfer, $rows);
            $transfer->update(['sent_by' => $sender->id]);

            return true;
        });

        if (! $isClaimed) {
            throw $this->claimRefusal($transfer);
        }

        return $this->finishSend($transfer->refresh());
    }

    /**
     * Receives a sent transfer into the requester's store. The receiver pairs each line with the product of its own the goods
     * go in (see {@see self::suggestedReceivingProducts()} for where the form starts) and says how many arrived. The goods go
     * on the shelf in those products. A receive that stopped halfway is finished with what was picked the first time, whatever
     * `$lines` says.
     *
     * A line with `is_cost_synced` takes over the sending store's modal, only when the receiver may see it (`$isCostSyncAllowed`).
     *
     * @param  list<ReceiveLine>  $lines
     *
     * @throws StockTransferException
     */
    public function receive(User $receiver, Store $store, StockTransfer $transfer, array $lines, bool $isCostSyncAllowed = false): StockTransfer
    {
        $this->assertReceivedBy($transfer, $store);

        if ($transfer->pending_action === StockTransferStep::Receive) {
            return $this->completeReceive($transfer, $receiver);
        }

        $this->assertStatus($transfer, StockTransferStatus::Sent);
        $selections = $this->selectionsToReceive($transfer, $lines);

        if ($isCostSyncAllowed) {
            $selections = $this->withSenderCosts($transfer, $lines, $selections);
        }

        $isClaimed = $this->inCentral(function () use ($transfer, $selections): bool {
            if (! $this->claim($transfer, StockTransferStep::Receive, StockTransferStatus::Sent)) {
                return false;
            }

            foreach ($transfer->items as $item) {
                if (isset($selections[$item->id])) {
                    $item->update($selections[$item->id]);
                }
            }

            $transfer->update(['has_variance' => collect($selections)->contains(fn (array $selection): bool => $selection['variance_note'] !== null)]);

            return true;
        });

        if (! $isClaimed) {
            throw $this->claimRefusal($transfer);
        }

        return $this->completeReceive($transfer->refresh(), $receiver);
    }

    /**
     * The sending store's current modal per base unit of each line, for the lines where it has one. Read from that store's
     * item data, which is taken to be the more up to date of the two.
     *
     * @return array<int, string> modal by transfer item id
     *
     * @throws StockTransferException when the sending store's items cannot be read
     */
    public function senderCosts(StockTransfer $transfer): array
    {
        $items = $transfer->items->filter(fn (StockTransferItem $item): bool => $item->isShipped());
        $products = $this->catalog->find($transfer->fromStore, $items->pluck('from_product_id')->all());

        return $items
            ->mapWithKeys(fn (StockTransferItem $item): array => [$item->id => (string) ($products->get($item->from_product_id)?->cost_price ?? '0')])
            ->filter(fn (string $cost): bool => BigDecimal::of($cost)->isPositive())
            ->all();
    }

    /**
     * @param  list<ReceiveLine>  $lines
     * @param  array<int, array<string, mixed>>  $selections
     * @return array<int, array<string, mixed>>
     */
    private function withSenderCosts(StockTransfer $transfer, array $lines, array $selections): array
    {
        $syncedItemIds = collect($lines)->filter(fn (array $line): bool => (bool) ($line['is_cost_synced'] ?? false))->pluck('item_id');

        if ($syncedItemIds->isEmpty()) {
            return $selections;
        }

        $costs = $this->senderCosts($transfer);

        foreach ($syncedItemIds as $itemId) {
            if (isset($selections[(int) $itemId], $costs[(int) $itemId])) {
                $selections[(int) $itemId]['applied_cost'] = $costs[(int) $itemId];
            }
        }

        return $selections;
    }

    /**
     * The giver turns the request down, before it has sent anything.
     *
     * @throws StockTransferException
     */
    public function reject(User $user, Store $giver, StockTransfer $transfer, string $reason): StockTransfer
    {
        $this->assertSentBy($transfer, $giver);

        $reason = trim($reason);

        if ($reason === '') {
            throw StockTransferException::rejectNeedsReason();
        }

        $this->transition($transfer, [StockTransferStatus::Requested, StockTransferStatus::Prepared], [
            'status' => StockTransferStatus::Rejected->value,
            'rejected_at' => now(),
            'rejected_by' => $user->id,
            'reject_reason' => $reason,
        ]);

        return $transfer->refresh();
    }

    /**
     * The requester withdraws its own request, as long as the giver has not taken it on.
     *
     * @throws StockTransferException
     */
    public function cancelRequest(User $user, Store $requester, StockTransfer $transfer, string $reason): StockTransfer
    {
        $this->assertReceivedBy($transfer, $requester);

        $reason = trim($reason);

        if ($reason === '') {
            throw StockTransferException::cancelNeedsReason();
        }

        $this->transition($transfer, [StockTransferStatus::Requested], [
            'status' => StockTransferStatus::Cancelled->value,
            'cancelled_at' => now(),
            'cancelled_by' => $user->id,
            'cancel_reason' => $reason,
        ]);

        return $transfer->refresh();
    }

    /**
     * Cancels a transfer that was sent and not yet received: the goods go back on the giver's shelf.
     *
     * @throws StockTransferException
     */
    public function cancel(User $user, Store $giver, StockTransfer $transfer, string $reason): StockTransfer
    {
        $this->assertSentBy($transfer, $giver);

        if ($transfer->pending_action === StockTransferStep::Cancel) {
            return $this->completeCancel($transfer, $user);
        }

        $this->assertStatus($transfer, StockTransferStatus::Sent);

        $reason = trim($reason);

        if ($reason === '') {
            throw StockTransferException::cancelNeedsReason();
        }

        $isClaimed = $this->inCentral(function () use ($transfer, $reason): bool {
            if (! $this->claim($transfer, StockTransferStep::Cancel, StockTransferStatus::Sent)) {
                return false;
            }

            $transfer->update(['cancel_reason' => $reason]);

            return true;
        });

        if (! $isClaimed) {
            throw $this->claimRefusal($transfer);
        }

        return $this->completeCancel($transfer->refresh(), $user);
    }

    /**
     * Finishes the step of a transfer that stopped halfway.
     *
     * @throws StockTransferException
     */
    public function resume(User $user, Store $store, StockTransfer $transfer): StockTransfer
    {
        switch ($transfer->pending_action) {
            case StockTransferStep::Send:
                $this->assertSentBy($transfer, $store);

                return $this->finishSend($transfer);
            case StockTransferStep::Receive:
                $this->assertReceivedBy($transfer, $store);

                return $this->completeReceive($transfer, $user);
            case StockTransferStep::Cancel:
                $this->assertSentBy($transfer, $store);

                return $this->completeCancel($transfer, $user);
            default:
                throw StockTransferException::nothingToContinue();
        }
    }

    /**
     * What the store asked of other stores, newest first. `$status` is a {@see StockTransferStatus} value or empty for all.
     *
     * @return LengthAwarePaginator<int, StockTransfer>
     */
    public function paginateRequestedBy(Store $store, string $status, string $search, ?CarbonImmutable $from, ?CarbonImmutable $to, int $perPage): LengthAwarePaginator
    {
        return $this->filtered(StockTransfer::query()->where('to_store_id', $store->id)->with(['fromStore', 'toStore']), $status, $search, $from, $to)->paginate($perPage)->withQueryString();
    }

    /**
     * What other stores asked of the store, newest first.
     *
     * @return LengthAwarePaginator<int, StockTransfer>
     */
    public function paginateRequestedFrom(Store $store, string $status, string $search, ?CarbonImmutable $from, ?CarbonImmutable $to, int $perPage): LengthAwarePaginator
    {
        return $this->filtered(StockTransfer::query()->where('from_store_id', $store->id)->with(['fromStore', 'toStore']), $status, $search, $from, $to)->paginate($perPage)->withQueryString();
    }

    /**
     * How many transfers wait for the store to act, by the tab they are on: `asked_of_us` are requests it still has to
     * prepare or send, `asked_by_us` are transfers sent to it that it still has to receive.
     *
     * @return array{asked_of_us: int, asked_by_us: int}
     */
    public function waitingCounts(Store $store): array
    {
        return [
            'asked_of_us' => StockTransfer::query()->where('from_store_id', $store->id)->whereIn('status', [StockTransferStatus::Requested->value, StockTransferStatus::Prepared->value])->count(),
            'asked_by_us' => StockTransfer::query()->where('to_store_id', $store->id)->where('status', StockTransferStatus::Sent->value)->count(),
        ];
    }

    /**
     * How many transfers wait for the store to act: the number on the menu.
     */
    public function waitingCount(Store $store): int
    {
        return array_sum($this->waitingCounts($store));
    }

    /**
     * The items of another active store that the open store can pick on a request, matching the typed text.
     *
     * @return Collection<int, Product>
     *
     * @throws StockTransferException when the store is this one, not active, or its items cannot be read
     */
    public function searchGiverCatalog(Store $store, int $giverStoreId, string $term, bool $isWithStock = false): Collection
    {
        return $this->catalog->search($this->activeOtherStore($store, $giverStoreId), $term, $isWithStock);
    }

    /**
     * Where the receiving form starts for each line that still needs an item of the requester's own: the active item that
     * has exactly the line's name, else the one with its barcode, else none. The SKU is never compared, the two stores number
     * their items differently. Only an item with the line's base unit counts, as receiving would refuse any other, and one item
     * is suggested for one line only. It is a starting point: the receiver can pick another or none.
     *
     * @return array<int, int> product id by transfer item id
     */
    public function suggestedReceivingProducts(StockTransfer $transfer): array
    {
        $items = $transfer->items->filter(fn (StockTransferItem $item): bool => $item->isShipped() && $item->to_product_id === null);

        if ($items->isEmpty()) {
            return [];
        }

        $candidates = Product::query()
            ->where('is_active', true)
            ->where(fn (Builder $query) => $query->whereIn('name', $items->pluck('from_name')->unique()->all())->orWhereIn('barcode', $items->pluck('from_barcode')->filter()->unique()->all()))
            ->orderBy('id')
            ->get(['id', 'name', 'barcode', 'base_unit_code']);

        $suggestions = [];

        foreach ($items as $item) {
            $isOfItsUnit = fn (Product $candidate): bool => $candidate->base_unit_code === $item->base_unit_code && ! in_array($candidate->id, $suggestions, true);
            $match = $candidates->first(fn (Product $candidate): bool => $isOfItsUnit($candidate) && mb_strtolower($candidate->name) === mb_strtolower($item->from_name))
                ?? ($item->from_barcode === null ? null : $candidates->first(fn (Product $candidate): bool => $isOfItsUnit($candidate) && $candidate->barcode === $item->from_barcode));

            if ($match !== null) {
                $suggestions[$item->id] = $match->id;
            }
        }

        return $suggestions;
    }

    /**
     * Takes the goods off the giver's shelf and closes the send step. When the shelf no longer covers a line, nothing was
     * written, so the step is let go: the giver can change the lines and send again.
     *
     * @throws StockTransferException
     */
    private function finishSend(StockTransfer $transfer): StockTransfer
    {
        try {
            $packsByItem = $this->poster->sendOut($transfer, (int) $transfer->sent_by);
        } catch (StockTransferException $exception) {
            StockTransfer::query()->whereKey($transfer->id)->update(['pending_action' => null]);

            throw $exception;
        }

        return $this->inCentral(function () use ($transfer, $packsByItem): StockTransfer {
            foreach ($transfer->items as $item) {
                $item->update(['sent_packs' => $packsByItem[$item->id] ?? 0]);
            }

            $transfer->update(['status' => StockTransferStatus::Sent, 'pending_action' => null, 'sent_at' => now()]);

            return $transfer;
        });
    }

    private function completeReceive(StockTransfer $transfer, User $receiver): StockTransfer
    {
        $packsByItem = $this->poster->receiveIn($transfer, $receiver);

        return $this->inCentral(function () use ($transfer, $receiver, $packsByItem): StockTransfer {
            foreach ($transfer->items as $item) {
                $item->update(['received_packs' => $packsByItem[$item->id] ?? 0]);
            }

            $transfer->update(['status' => StockTransferStatus::Received, 'pending_action' => null, 'received_at' => now(), 'received_by' => $receiver->id]);

            return $transfer;
        });
    }

    private function completeCancel(StockTransfer $transfer, User $user): StockTransfer
    {
        $this->poster->cancelOut($transfer, $user->id);

        return $this->inCentral(function () use ($transfer, $user): StockTransfer {
            $transfer->update(['status' => StockTransferStatus::Cancelled, 'pending_action' => null, 'cancelled_at' => now(), 'cancelled_by' => $user->id]);

            return $transfer;
        });
    }

    /**
     * Takes the step for this transfer: only one step runs at a time, and only from the status it belongs to. A plain
     * `UPDATE ... WHERE pending_action IS NULL` decides between two requests that arrive together.
     *
     * Answers whether the step was taken instead of throwing, so a refusal never has to roll back the transaction it is
     * asked in; the caller throws {@see self::claimRefusal()} once that transaction is over.
     */
    private function claim(StockTransfer $transfer, StockTransferStep $step, StockTransferStatus $requiredStatus): bool
    {
        return StockTransfer::query()
            ->whereKey($transfer->id)
            ->where('status', $requiredStatus->value)
            ->whereNull('pending_action')
            ->update(['pending_action' => $step->value]) === 1;
    }

    /**
     * Moves a transfer that touches no stock from one of the given statuses to the next, in one conditional write, and only
     * while no step is running on it.
     *
     * @param  list<StockTransferStatus>  $fromStatuses
     * @param  array<string, mixed>  $changes  raw column values, the new `status` among them
     *
     * @throws StockTransferException when the transfer is not in one of those statuses any more, or a step is running
     */
    private function transition(StockTransfer $transfer, array $fromStatuses, array $changes): void
    {
        $isMoved = StockTransfer::query()
            ->whereKey($transfer->id)
            ->whereIn('status', array_map(fn (StockTransferStatus $status): string => $status->value, $fromStatuses))
            ->whereNull('pending_action')
            ->update($changes) === 1;

        if (! $isMoved) {
            throw $this->claimRefusal($transfer);
        }
    }

    /**
     * Why a step could not be taken: another one is running, or the transfer is no longer in the status it needs.
     */
    private function claimRefusal(StockTransfer $transfer): StockTransferException
    {
        $current = StockTransfer::query()->findOrFail($transfer->id);

        return $current->pending_action !== null ? StockTransferException::stepInProgress() : StockTransferException::wrongStatus($current->status->label());
    }

    /**
     * Locks the document and answers whether the giver may still change its lines: prepared, and no step running.
     */
    private function isOpenForPreparation(StockTransfer $transfer): bool
    {
        return StockTransfer::query()
            ->whereKey($transfer->id)
            ->where('status', StockTransferStatus::Prepared->value)
            ->whereNull('pending_action')
            ->lockForUpdate()
            ->exists();
    }

    /**
     * @param  list<RequestLine>  $lines  items of the giver
     * @return list<array<string, mixed>> the rows of `stock_transfer_items`, one per item of the giver
     *
     * @throws StockTransferException
     */
    private function itemRowsToRequest(Store $giver, array $lines): array
    {
        if ($lines === []) {
            throw StockTransferException::noItems();
        }

        $products = $this->catalog->find($giver, array_map(fn (array $line): int => (int) $line['product_id'], $lines));
        $rows = [];

        foreach ($lines as $line) {
            $product = $products[(int) $line['product_id']] ?? throw StockTransferException::productUnavailable('Barang yang dipilih');

            if (isset($rows[$product->id])) {
                throw StockTransferException::duplicateProduct($product->name);
            }

            $unit = $this->unitOf($product, (int) $line['product_unit_id']);
            $quantity = BigDecimal::of($line['quantity']);

            $rows[$product->id] = [
                'from_product_id' => $product->id,
                'from_sku' => $product->sku,
                'from_name' => $product->name,
                'from_barcode' => $product->barcode,
                'base_unit_code' => $product->base_unit_code,
                'requested_unit_code' => $unit->unit_code,
                'requested_quantity' => (string) $quantity,
                'requested_base_quantity' => (string) $this->toBaseQuantity($product, $unit, $quantity),
            ];
        }

        return array_values($rows);
    }

    /**
     * What the giver typed for a prepared request, ready to be saved: a row per requested line (by item id), which is always
     * the item the requester picked, and a row per substitute it added.
     *
     * @param  list<PrepareLine>  $lines
     * @param  list<AddedLine>  $addedLines
     * @return PreparationRows
     *
     * @throws StockTransferException
     */
    private function preparationRows(StockTransfer $transfer, array $lines, array $addedLines): array
    {
        $linesByItem = collect($lines)->keyBy(fn (array $line): int => (int) $line['item_id']);
        $requestedItems = $transfer->items->where('is_added', false);
        $productIds = [...$requestedItems->pluck('from_product_id')->all(), ...array_column($addedLines, 'product_id')];
        $products = Product::query()->with('productUnits')->where('is_active', true)->whereKey($productIds)->get()->keyBy('id');
        $requestedRows = [];

        foreach ($requestedItems as $item) {
            $line = $linesByItem[$item->id] ?? throw StockTransferException::fillEveryRequestedLine();
            $quantity = BigDecimal::of($line['quantity']);

            if ($quantity->isZero()) {
                $requestedRows[$item->id] = $this->unfilledRow();

                continue;
            }

            $product = $products[$item->from_product_id] ?? throw StockTransferException::productUnavailable($item->from_name);

            $requestedRows[$item->id] = $this->filledRow($product, (int) ($line['product_unit_id'] ?? 0), $quantity);
        }

        $addedRows = [];

        foreach ($addedLines as $line) {
            $product = $products[(int) $line['product_id']] ?? throw StockTransferException::productUnavailable('Barang yang ditambahkan');

            $addedRows[] = [
                ...$this->filledRow($product, (int) $line['product_unit_id'], BigDecimal::of($line['quantity'])),
                'is_added' => true,
            ];
        }

        $this->assertNoDuplicateProducts([...$requestedRows, ...$addedRows]);

        return ['requested' => $requestedRows, 'added' => $addedRows];
    }

    /**
     * A line the giver sends: its own product, in the unit and quantity it typed, with the price it sells that product for.
     *
     * @return array<string, mixed>
     *
     * @throws StockTransferException
     */
    private function filledRow(Product $product, int $productUnitId, BigDecimal $quantity): array
    {
        $unit = $this->unitOf($product, $productUnitId);
        $defaultSaleUnit = $product->productUnits->firstWhere('is_default_sale', true);

        return [
            'from_product_id' => $product->id,
            'from_sku' => $product->sku,
            'from_name' => $product->name,
            'from_barcode' => $product->barcode,
            'base_unit_code' => $product->base_unit_code,
            'entered_unit_code' => $unit->unit_code,
            'entered_quantity' => (string) $quantity,
            'conversion_snapshot' => $unit->conversion_factor,
            'sent_quantity' => (string) $this->toBaseQuantity($product, $unit, $quantity),
            'selling_price' => $defaultSaleUnit?->selling_price,
            'selling_price_unit_code' => $defaultSaleUnit?->unit_code,
        ];
    }

    /**
     * A requested line the giver cannot fill: nothing is sent for it, and the item stays on the line as asked. The 0 typed is
     * kept in `entered_quantity`, which is how a line that was saved as "none" differs from one not yet looked at.
     *
     * @return array<string, mixed>
     */
    private function unfilledRow(): array
    {
        return [
            'entered_unit_code' => null,
            'entered_quantity' => '0',
            'conversion_snapshot' => null,
            'sent_quantity' => '0',
            'selling_price' => null,
            'selling_price_unit_code' => null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     *
     * @throws StockTransferException
     */
    private function assertNoDuplicateProducts(array $rows): void
    {
        $seen = [];

        foreach ($rows as $row) {
            if (! isset($row['from_product_id'])) {
                continue;
            }

            if (isset($seen[$row['from_product_id']])) {
                throw StockTransferException::duplicateProduct($row['from_name']);
            }

            $seen[$row['from_product_id']] = true;
        }
    }

    /**
     * What the giver's shelf has to cover, from the rows it is about to send.
     *
     * @param  PreparationRows  $rows
     * @return list<array{product_id: int, product_name: string, base_unit_code: string, sent_quantity: string}>
     *
     * @throws StockTransferException when no line is sent
     */
    private function shelfDemands(array $rows): array
    {
        $demands = [];

        foreach ([...$rows['requested'], ...$rows['added']] as $row) {
            if (! isset($row['from_product_id'])) {
                continue;
            }

            $demands[] = [
                'product_id' => $row['from_product_id'],
                'product_name' => $row['from_name'],
                'base_unit_code' => $row['base_unit_code'],
                'sent_quantity' => $row['sent_quantity'],
            ];
        }

        if ($demands === []) {
            throw StockTransferException::nothingToSend();
        }

        return $demands;
    }

    /**
     * Saves the prepared rows on the document: each requested line takes its giver's side, and the substitutes of an earlier
     * save are replaced by the current ones. Runs inside the caller's central transaction.
     *
     * @param  PreparationRows  $rows
     */
    private function writePreparation(StockTransfer $transfer, array $rows): void
    {
        foreach ($transfer->items->where('is_added', false) as $item) {
            $item->update($rows['requested'][$item->id]);
        }

        $transfer->items()->where('is_added', true)->delete();
        $transfer->items()->createMany($rows['added']);
    }

    /**
     * What the receiver picked for each line that was sent, ready to be saved on the item.
     *
     * @param  list<ReceiveLine>  $lines
     * @return array<int, array{to_product_id: int, to_sku: string, to_name: string, received_quantity: string, variance_note: string|null}> by item id
     *
     * @throws StockTransferException
     */
    private function selectionsToReceive(StockTransfer $transfer, array $lines): array
    {
        $linesByItem = collect($lines)->keyBy(fn (array $line): int => (int) $line['item_id']);
        $products = Product::query()->with('productUnits')->where('is_active', true)->whereKey($linesByItem->pluck('product_id')->all())->get()->keyBy('id');
        $selections = [];
        $pickedProductIds = [];

        foreach ($transfer->items->filter(fn (StockTransferItem $item): bool => $item->isShipped()) as $item) {
            $itemName = $item->to_name ?? $item->from_name;
            $line = $linesByItem[$item->id] ?? throw StockTransferException::pickProductForEveryLine();
            $product = $products[(int) $line['product_id']] ?? throw StockTransferException::productUnavailable("Barang yang dipilih untuk {$itemName}");

            if ($item->to_product_id !== null && $item->to_product_id !== $product->id) {
                throw StockTransferException::requestedProductIsFixed($itemName);
            }

            if (isset($pickedProductIds[$product->id])) {
                throw StockTransferException::duplicateProduct($product->name);
            }

            $pickedProductIds[$product->id] = true;

            if ($product->base_unit_code !== $item->base_unit_code) {
                throw StockTransferException::differentBaseUnit($itemName, $product->name, $item->base_unit_code, $product->base_unit_code);
            }

            $received = $this->toBaseQuantity($product, $this->unitOf($product, (int) $line['product_unit_id']), BigDecimal::of($line['quantity']));
            $isVariance = ! $received->isEqualTo($item->sent_quantity);
            $note = trim((string) ($line['note'] ?? ''));

            if ($isVariance && $note === '') {
                throw StockTransferException::varianceNeedsNote($itemName);
            }

            $selections[$item->id] = [
                'to_product_id' => $product->id,
                'to_sku' => $product->sku,
                'to_name' => $product->name,
                'received_quantity' => (string) $received,
                'variance_note' => $isVariance ? $note : null,
            ];
        }

        return $selections;
    }

    /**
     * @throws StockTransferException
     */
    private function unitOf(Product $product, int $productUnitId): ProductUnit
    {
        $unit = $product->productUnits->firstWhere('id', $productUnitId) ?? throw StockTransferException::unitNotOfProduct($product->name);

        if (! $unit->is_conversion_confirmed) {
            throw StockTransferException::unitNotConfirmed($product->name, $unit->unit_code);
        }

        return $unit;
    }

    /**
     * @throws StockTransferException a sealed pack is counted in whole packs
     */
    private function toBaseQuantity(Product $product, ProductUnit $unit, BigDecimal $quantity): BigDecimal
    {
        if ($unit->is_sealed_pack && ! $quantity->isEqualTo($quantity->toScale(0, RoundingMode::Down))) {
            throw StockTransferException::wholePacksOnly($product->name, $unit->unit_code);
        }

        return $quantity->multipliedBy($unit->conversion_factor)->toScale(3, RoundingMode::HalfUp);
    }

    /**
     * @throws StockTransferException
     */
    private function activeOtherStore(Store $store, int $otherStoreId): Store
    {
        if ($otherStoreId === $store->id) {
            throw StockTransferException::sameStore();
        }

        $other = Store::query()->findOrFail($otherStoreId);

        if ($other->status !== StoreStatus::Active) {
            throw StockTransferException::storeNotActive($other->name);
        }

        return $other;
    }

    /**
     * @throws StockTransferException
     */
    private function assertStatus(StockTransfer $transfer, StockTransferStatus $required): void
    {
        if ($transfer->status !== $required) {
            throw StockTransferException::wrongStatus($transfer->status->label());
        }
    }

    /**
     * @throws StockTransferException
     */
    private function assertSentBy(StockTransfer $transfer, Store $store): void
    {
        if (! $transfer->isSentBy($store)) {
            throw StockTransferException::notYourTransfer();
        }
    }

    /**
     * @throws StockTransferException
     */
    private function assertReceivedBy(StockTransfer $transfer, Store $store): void
    {
        if (! $transfer->isReceivedBy($store)) {
            throw StockTransferException::notYourTransfer();
        }
    }

    /**
     * @param  Builder<StockTransfer>  $query
     * @return Builder<StockTransfer>
     */
    private function filtered(Builder $query, string $status, string $search, ?CarbonImmutable $from, ?CarbonImmutable $to): Builder
    {
        return $query
            ->when(StockTransferStatus::tryFrom($status), fn (Builder $query, StockTransferStatus $status) => $query->where('status', $status->value))
            ->when($search !== '', fn (Builder $query) => $query->where('number', 'like', LikePattern::contains($search)))
            ->when($from, fn (Builder $query, CarbonImmutable $from) => $query->where('created_at', '>=', $from->startOfDay()))
            ->when($to, fn (Builder $query, CarbonImmutable $to) => $query->where('created_at', '<=', $to->endOfDay()))
            ->orderByDesc('id');
    }

    /**
     * Runs the writes to the central database as one transaction: the default connection is the open store's database, so
     * `DB::transaction()` would not cover them.
     *
     * @template T
     *
     * @param  Closure(): T  $writes
     * @return T
     */
    private function inCentral(Closure $writes): mixed
    {
        return (new StockTransfer)->getConnection()->transaction($writes);
    }
}
