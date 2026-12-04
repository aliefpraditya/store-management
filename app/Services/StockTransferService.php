<?php

namespace App\Services;

use App\Enums\StockTransferStatus;
use App\Enums\StockTransferStep;
use App\Enums\StoreStatus;
use App\Exceptions\StockTransferException;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\StockTransfer;
use App\Models\Store;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Transfers of stock between two stores. The document lives in the central database and the stock in each store's own, and
 * two databases cannot share a transaction, so every step goes: (1) the central document claims the step, (2) the open
 * store writes its stock movements, (3) the central document closes the step. A step that stopped halfway is run again
 * ({@see self::resume()}): the claim lets the same step in again, and the stock movements are written only once.
 *
 * The sender sends from its own store and the receiver receives from its own, so a request never writes to two stores.
 * Must run while the tenancy of the acting store is initialized.
 *
 * @phpstan-type SendLine array{product_id: int, product_unit_id: int, quantity: string}
 * @phpstan-type ReceiveLine array{item_id: int, product_id: int, product_unit_id: int, quantity: string, note?: string|null}
 */
class StockTransferService
{
    public function __construct(
        private readonly StockTransferStockPoster $poster,
        private readonly StockTransferNumberGenerator $numbers,
    ) {}

    /**
     * Sends goods from the acting store: makes the document and takes the goods off the shelf. Sending the same
     * `client_uuid` again (a double click) gives the document that is already there.
     *
     * @param  array{to_store_id: int, client_uuid: string, notes?: string|null, lines: list<SendLine>}  $input
     *
     * @throws StockTransferException
     */
    public function send(User $sender, Store $from, array $input): StockTransfer
    {
        $existing = StockTransfer::query()->where('client_uuid', $input['client_uuid'])->first();

        if ($existing !== null) {
            return $existing;
        }

        $destination = $this->activeDestination($from, (int) $input['to_store_id']);
        $itemRows = $this->itemRowsToSend($input['lines']);

        $this->poster->assertStockCovers(array_map(fn (array $row): array => [
            'product_id' => $row['from_product_id'],
            'product_name' => $row['from_name'],
            'base_unit_code' => $row['base_unit_code'],
            'sent_quantity' => $row['sent_quantity'],
        ], $itemRows));

        $transfer = $this->createDraft($sender, $from, $destination, $input, $itemRows);

        try {
            return $this->completeSend($transfer);
        } catch (StockTransferException $exception) {
            // The shelf said no under its lock, so nothing was written: the half-made document must not stay.
            $transfer->delete();

            throw $exception;
        }
    }

    /**
     * Receives a sent transfer into the acting store: the receiver names, per line, the product of this store that the
     * goods are and how many arrived. The goods go on the shelf in those products. A receive that stopped halfway
     * is finished with what was picked the first time, whatever `$lines` says.
     *
     * @param  list<ReceiveLine>  $lines
     *
     * @throws StockTransferException
     */
    public function receive(User $receiver, Store $store, StockTransfer $transfer, array $lines): StockTransfer
    {
        $this->assertReceivedBy($transfer, $store);

        if ($transfer->pending_action === StockTransferStep::Receive) {
            return $this->completeReceive($transfer, $receiver);
        }

        $this->assertStatus($transfer, StockTransferStatus::Sent);
        $selections = $this->selectionsToReceive($transfer, $lines);

        $isClaimed = $this->inCentral(function () use ($transfer, $selections): bool {
            if (! $this->claim($transfer, StockTransferStep::Receive, StockTransferStatus::Sent)) {
                return false;
            }

            foreach ($transfer->items as $item) {
                $item->update($selections[$item->id]);
            }

            $transfer->update(['has_variance' => collect($selections)->contains(fn (array $selection): bool => $selection['variance_note'] !== null)]);

            return true;
        });

        if (! $isClaimed) {
            throw $this->claimRefusal($transfer, StockTransferStatus::Sent);
        }

        return $this->completeReceive($transfer->refresh(), $receiver);
    }

    /**
     * Cancels a transfer that was sent and not yet received: the goods go back on the sender's shelf.
     *
     * @throws StockTransferException
     */
    public function cancel(User $user, Store $store, StockTransfer $transfer, string $reason): StockTransfer
    {
        $this->assertSentBy($transfer, $store);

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
            throw $this->claimRefusal($transfer, StockTransferStatus::Sent);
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

                return $this->completeSend($transfer);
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
     * What the store sent, newest first. `$status` is a {@see StockTransferStatus} value or empty for all.
     *
     * @return LengthAwarePaginator<int, StockTransfer>
     */
    public function paginateOutgoing(Store $store, string $status, string $search, ?CarbonImmutable $from, ?CarbonImmutable $to, int $perPage): LengthAwarePaginator
    {
        return $this->filtered(StockTransfer::query()->where('from_store_id', $store->id)->with('toStore'), $status, $search, $from, $to)->paginate($perPage)->withQueryString();
    }

    /**
     * What was sent to the store, newest first. A transfer that stopped before it was sent is not yet the receiver's
     * business, so those are left out.
     *
     * @return LengthAwarePaginator<int, StockTransfer>
     */
    public function paginateIncoming(Store $store, string $status, string $search, ?CarbonImmutable $from, ?CarbonImmutable $to, int $perPage): LengthAwarePaginator
    {
        $incoming = StockTransfer::query()->where('to_store_id', $store->id)->where('status', '!=', StockTransferStatus::Draft->value)->with('fromStore');

        return $this->filtered($incoming, $status, $search, $from, $to)->paginate($perPage)->withQueryString();
    }

    /**
     * How many transfers sent to the store wait to be received: the number on the menu.
     */
    public function waitingCount(Store $store): int
    {
        return StockTransfer::query()->where('to_store_id', $store->id)->where('status', StockTransferStatus::Sent->value)->count();
    }

    /**
     * @param  array{to_store_id: int, client_uuid: string, notes?: string|null, lines: list<SendLine>}  $input
     * @param  list<array<string, mixed>>  $itemRows
     */
    private function createDraft(User $sender, Store $from, Store $destination, array $input, array $itemRows): StockTransfer
    {
        return $this->inCentral(function () use ($sender, $from, $destination, $input, $itemRows): StockTransfer {
            $transfer = StockTransfer::query()->create([
                'number' => $this->numbers->next($from, now()),
                'client_uuid' => $input['client_uuid'],
                'from_store_id' => $from->id,
                'to_store_id' => $destination->id,
                'status' => StockTransferStatus::Draft,
                'pending_action' => StockTransferStep::Send,
                'sent_by' => $sender->id,
                'notes' => $input['notes'] ?? null,
            ]);

            $transfer->items()->createMany($itemRows);

            return $transfer;
        });
    }

    private function completeSend(StockTransfer $transfer): StockTransfer
    {
        $packsByItem = $this->poster->sendOut($transfer, $transfer->sent_by);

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
        $packsByItem = $this->poster->receiveIn($transfer, $receiver->id);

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
     * Why a step could not be taken: another one is running, or the transfer is no longer in the status it needs.
     */
    private function claimRefusal(StockTransfer $transfer, StockTransferStatus $requiredStatus): StockTransferException
    {
        $current = StockTransfer::query()->findOrFail($transfer->id);

        return $current->status === $requiredStatus ? StockTransferException::stepInProgress() : StockTransferException::wrongStatus($current->status->label());
    }

    /**
     * @param  list<SendLine>  $lines
     * @return list<array<string, mixed>> the rows of `stock_transfer_items`, one per product
     *
     * @throws StockTransferException
     */
    private function itemRowsToSend(array $lines): array
    {
        if ($lines === []) {
            throw StockTransferException::noItems();
        }

        $products = Product::query()->with('productUnits')->where('is_active', true)->whereKey(array_column($lines, 'product_id'))->get()->keyBy('id');
        $rows = [];

        foreach ($lines as $line) {
            $product = $products[(int) $line['product_id']] ?? throw StockTransferException::productUnavailable('Barang yang dipilih');

            if (isset($rows[$product->id])) {
                throw StockTransferException::duplicateProduct($product->name);
            }

            $unit = $this->unitOf($product, (int) $line['product_unit_id']);
            $quantity = BigDecimal::of($line['quantity']);
            $defaultSaleUnit = $product->productUnits->firstWhere('is_default_sale', true);

            $rows[$product->id] = [
                'from_product_id' => $product->id,
                'from_sku' => $product->sku,
                'from_name' => $product->name,
                'base_unit_code' => $product->base_unit_code,
                'entered_unit_code' => $unit->unit_code,
                'entered_quantity' => (string) $quantity,
                'conversion_snapshot' => $unit->conversion_factor,
                'sent_quantity' => (string) $this->toBaseQuantity($product, $unit, $quantity),
                'selling_price' => $defaultSaleUnit?->selling_price,
                'selling_price_unit_code' => $defaultSaleUnit?->unit_code,
            ];
        }

        return array_values($rows);
    }

    /**
     * What the receiver picked for each line of the transfer, ready to be saved on the item.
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

        foreach ($transfer->items as $item) {
            $line = $linesByItem[$item->id] ?? throw StockTransferException::pickProductForEveryLine();
            $product = $products[(int) $line['product_id']] ?? throw StockTransferException::productUnavailable("Barang yang dipilih untuk {$item->from_name}");

            if (isset($pickedProductIds[$product->id])) {
                throw StockTransferException::duplicateProduct($product->name);
            }

            $pickedProductIds[$product->id] = true;

            if ($product->base_unit_code !== $item->base_unit_code) {
                throw StockTransferException::differentBaseUnit($item->from_name, $product->name, $item->base_unit_code, $product->base_unit_code);
            }

            $received = $this->toBaseQuantity($product, $this->unitOf($product, (int) $line['product_unit_id']), BigDecimal::of($line['quantity']));
            $isVariance = ! $received->isEqualTo($item->sent_quantity);
            $note = trim((string) ($line['note'] ?? ''));

            if ($isVariance && $note === '') {
                throw StockTransferException::varianceNeedsNote($item->from_name);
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
    private function activeDestination(Store $from, int $destinationId): Store
    {
        if ($destinationId === $from->id) {
            throw StockTransferException::sameStore();
        }

        $destination = Store::query()->findOrFail($destinationId);

        if ($destination->status !== StoreStatus::Active) {
            throw StockTransferException::destinationNotActive($destination->name);
        }

        return $destination;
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
            ->when($search !== '', fn (Builder $query) => $query->where('number', 'like', '%'.addcslashes($search, '%_\\').'%'))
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
