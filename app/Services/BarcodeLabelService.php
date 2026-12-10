<?php

namespace App\Services;

use App\Models\Product;

/**
 * Prepares barcode stickers for the items picked on the item list. The sticker carries the item's scan code (the barcode of
 * its packaging, or the SKU when it has none) as a Code 39 barcode, which is what the till finds the item by when it is
 * scanned, and the SKU as its caption. Code 39 holds digits, letters and a few signs, so an item whose scan code has any
 * other character cannot be printed.
 *
 * @phpstan-type PickableProduct array{id: int, sku: string, barcode: string, name: string, is_printable: bool}
 * @phpstan-type Label array{name: string, sku: string, barcode: string, copies: int}
 */
class BarcodeLabelService
{
    public const MAX_PRODUCTS = 200;

    public const MAX_COPIES_PER_PRODUCT = 500;

    /** Every sticker is a drawn barcode on the sheet, so this keeps the print window light. */
    public const MAX_LABELS = 500;

    /** The item whose sticker the test button of the label printer prints. */
    public const TEST_SKU = 'MU3839';

    private const CODE_39_PATTERN = '/^[0-9A-Za-z\-. $\/+%]+$/';

    public static function isPrintable(string $code): bool
    {
        return preg_match(self::CODE_39_PATTERN, $code) === 1;
    }

    /**
     * The sticker the test button of the label printer prints: a real item, so the test shows what an item looks like on the
     * label. The first item by name with a 13-digit barcode comes first, as that is the longest barcode a sticker carries and
     * so the hardest to print; then {@see self::TEST_SKU}, then the first item by name. Null when there is no item to print.
     *
     * @return array{name: string, sku: string, barcode: string}|null
     */
    public function testSticker(): ?array
    {
        $product = Product::query()->whereRaw('barcode REGEXP ?', ['^[0-9]{13}$'])->orderBy('name')->orderBy('id')->first()
            ?? Product::query()->where('sku', self::TEST_SKU)->first()
            ?? Product::query()->orderBy('name')->orderBy('id')->first();

        if ($product === null || ! self::isPrintable($product->scanCode())) {
            return null;
        }

        return ['name' => $product->name, 'sku' => $product->sku, 'barcode' => $product->scanCode()];
    }

    /**
     * The picked items, for the window where the admin sets how many stickers each gets.
     *
     * @param  list<int>  $productIds
     * @return list<PickableProduct>
     */
    public function pickableProducts(array $productIds): array
    {
        return Product::query()
            ->whereIn('id', $productIds)
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'sku', 'barcode', 'name'])
            ->map(fn (Product $product): array => [
                'id' => $product->id,
                'sku' => $product->sku,
                'barcode' => $product->scanCode(),
                'name' => $product->name,
                'is_printable' => self::isPrintable($product->scanCode()),
            ])
            ->all();
    }

    /**
     * What to print: one entry per item asked for, with how many stickers of it. Items that cannot be printed are left out.
     *
     * @param  array<int, int>  $copiesByProductId  stickers wanted, by product id
     * @return list<Label>
     */
    public function labels(array $copiesByProductId): array
    {
        return Product::query()
            ->whereIn('id', array_keys($copiesByProductId))
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'sku', 'barcode', 'name'])
            ->filter(fn (Product $product): bool => self::isPrintable($product->scanCode()))
            ->map(fn (Product $product): array => [
                'name' => $product->name,
                'sku' => $product->sku,
                'barcode' => $product->scanCode(),
                'copies' => $copiesByProductId[$product->id],
            ])
            ->values()
            ->all();
    }
}
