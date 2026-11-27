<?php

namespace App\Services\StockLayers;

/**
 * What a caller of the stock ledger knows about the cost of a movement, passed along when the default is not good enough: the
 * cost of goods that come in, the earlier movement they are coming back from (a void or a return), or the cost per base unit to
 * use for goods that go out when no layer holds them, or the movement that brought goods in that are now being taken out again
 * (a cancelled receipt). Without it, goods coming in are costed at the product's cost price.
 */
final readonly class StockLayerHint
{
    private function __construct(
        public ?LayerCost $incomingCost = null,
        public ?int $restoresMovementId = null,
        public ?string $fallbackUnitCost = null,
        public ?int $reversesMovementId = null,
    ) {}

    /** Goods that come in at a known cost, such as a received purchase. */
    public static function cost(LayerCost $cost): self
    {
        return new self(incomingCost: $cost);
    }

    /** Goods that come back from an earlier movement; without that movement they are costed like any goods coming in. */
    public static function restoring(?int $movementId): self
    {
        return new self(restoresMovementId: $movementId);
    }

    /** Goods that go out, costed per base unit at this when no layer holds them. */
    public static function fallbackCost(string $unitCost): self
    {
        return new self(fallbackUnitCost: $unitCost);
    }

    /** Goods that go out are the ones an earlier movement brought in: they leave the layer that movement made, not the oldest one. */
    public static function reversing(int $movementId): self
    {
        return new self(reversesMovementId: $movementId);
    }
}
