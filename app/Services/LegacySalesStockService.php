<?php

namespace App\Services;

use App\Enums\StockMovementType;
use App\Exceptions\SaleException;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Stock;
use App\Models\StockMovement;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Brings the shelf up to date for the days between a product's opname and the go-live, when the old system was still
 * selling: the opname counted what stood on the shelf then, so everything the old system sold after it is taken off.
 *
 * The sales come from a CSV made by {@see LegacySalesExport} (the two servers cannot be reached at once). A line counts for
 * a product when it was sold from the start of the product's last shelf count ({@see LegacyOpnameBaselines}) up to and
 * including the `until` day, on a receipt that is paid or on credit. Its quantity is turned into the base unit with the
 * conversion of the store's own unit: the old factor was left at 1 almost everywhere and cannot be trusted. A line that
 * cannot be turned (unknown or unconfirmed unit, unknown item, unreadable quantity, unfinished receipt) is left out and
 * listed for a person; so are the items sold without ever being counted.
 *
 * {@see self::apply()} takes the amount off the current stock instead of overwriting it, one `legacy_sale` movement per
 * product, so anything else that moved the stock since the count is kept. A product that already has such a movement is
 * skipped, which makes a second run harmless.
 *
 * @phpstan-type SaleLine array{sold_at: CarbonImmutable, receipt: string, status: string, legacy_id: string, unit_name: string, quantity: string}
 * @phpstan-type ReviewRow array{subject: string, receipt: string, sold_at: string, unit: string, quantity: string, reason: string}
 * @phpstan-type ProductRow array{product_id: int, sku: string, name: string, warehouse_id: int, opname_number: string, started_at: string, counted_quantity: string, sold_quantity: string, whole_packs: int, current_quantity: string, final_quantity: string, is_applied: bool}
 * @phpstan-type Plan array{until: CarbonImmutable, products: list<ProductRow>, review: list<ReviewRow>, uncounted_skus: array<string, int>, ignored_line_count: int}
 */
class LegacySalesStockService
{
    private const REQUIRED_COLUMNS = ['tanggal', 'transaksi_id', 'status_pembayaran', 'barang_id', 'nama_satuan', 'jumlah'];

    /** Receipts whose goods have left the shop; a pending one is a cart that was never finished. */
    private const SOLD_STATUSES = ['lunas', 'hutang'];

    /** @var array<string, string|null> store unit code (or null) by old unit name */
    private array $unitCodes = [];

    public function __construct(
        private readonly LegacyOpnameBaselines $baselines,
        private readonly StockService $stockLedger,
    ) {}

    /**
     * Works out what each counted product sold, without writing anything.
     *
     * @return Plan
     *
     * @throws InvalidArgumentException when the file cannot be read or lacks a column
     */
    public function plan(string $csvPath, CarbonImmutable $until): array
    {
        $baselines = $this->baselines->all();
        $windowEnd = $until->addDay()->startOfDay();
        $file = $this->readLines($csvPath);
        $productsByLegacyId = $this->productsByLegacyId($file['lines']);

        $review = $file['review'];
        $soldByProduct = [];
        $uncountedSkus = [];
        $ignoredLineCount = 0;

        foreach ($file['lines'] as $line) {
            $product = $productsByLegacyId[$line['legacy_id']] ?? null;

            if ($product === null) {
                $review[] = $this->reviewRow($line['legacy_id'], $line, 'Barang tidak ditemukan di toko');

                continue;
            }

            $baseline = $baselines->get($product->id);

            if ($baseline === null) {
                $uncountedSkus[$product->sku] = ($uncountedSkus[$product->sku] ?? 0) + 1;

                continue;
            }

            if ($line['sold_at'] < $baseline['started_at'] || $line['sold_at'] >= $windowEnd) {
                $ignoredLineCount++;

                continue;
            }

            $unit = $this->productUnitOf($product, $line['unit_name']);
            $problem = match (true) {
                ! in_array($line['status'], self::SOLD_STATUSES, true) => 'Nota belum lunas atau belum selesai, tidak dikurangkan',
                $unit === null => 'Satuan tidak dikenal pada barang ini',
                ! $unit->is_conversion_confirmed => 'Konversi satuan belum dikonfirmasi',
                default => null,
            };

            if ($problem !== null) {
                $review[] = $this->reviewRow($product->sku, $line, $problem);

                continue;
            }

            $soldByProduct[$product->id] = $this->withLine($soldByProduct[$product->id] ?? ['product' => $product, 'baseline' => $baseline, 'quantity' => BigDecimal::zero(), 'whole_packs' => 0], $line, $unit);
        }

        return [
            'until' => $until,
            'products' => $this->productRows($soldByProduct),
            'review' => $review,
            'uncounted_skus' => $uncountedSkus,
            'ignored_line_count' => $ignoredLineCount,
        ];
    }

    /**
     * Writes one `legacy_sale` movement for every product of the plan that has none yet, all or nothing.
     *
     * @param  Plan  $plan
     * @return int how many products were taken off
     */
    public function apply(array $plan): int
    {
        $rowsByWarehouse = collect($plan['products'])->reject(fn (array $row): bool => $row['is_applied'])->groupBy('warehouse_id');

        DB::transaction(function () use ($rowsByWarehouse, $plan): void {
            foreach ($rowsByWarehouse as $warehouseId => $rows) {
                $productIds = $rows->pluck('product_id')->all();
                $lockedStocks = $this->stockLedger->lockedStocks($productIds, (int) $warehouseId);
                $products = Product::query()->with('productUnits')->whereIn('id', $productIds)->get()->keyBy('id');

                foreach ($rows as $row) {
                    $lockedStock = $lockedStocks[$row['product_id']];

                    $this->stockLedger->record(
                        $row['product_id'],
                        (int) $warehouseId,
                        StockMovementType::LegacySale,
                        '-'.$row['sold_quantity'],
                        note: "Penjualan sistem lama setelah {$row['opname_number']} ({$row['started_at']}) s/d {$plan['until']->toDateString()}",
                        lockedQuantity: $lockedStock['quantity'],
                        packChange: $this->packChangeOf($products[$row['product_id']], $row, $lockedStock),
                    );
                }
            }
        }, StockService::DEADLOCK_ATTEMPTS);

        return $rowsByWarehouse->sum(fn ($rows): int => $rows->count());
    }

    /**
     * @return array{lines: list<SaleLine>, review: list<ReviewRow>}
     *
     * @throws InvalidArgumentException
     */
    private function readLines(string $path): array
    {
        $handle = is_readable($path) ? fopen($path, 'r') : false;

        if ($handle === false) {
            throw new InvalidArgumentException("File tidak bisa dibaca: {$path}");
        }

        try {
            $headerLine = ltrim((string) fgets($handle), "\xEF\xBB\xBF");
            $delimiter = substr_count($headerLine, ';') > substr_count($headerLine, ',') ? ';' : ',';
            $columns = array_flip(array_map(fn (?string $name): string => Str::lower(trim((string) $name)), str_getcsv($headerLine, $delimiter, '"', '')));
            $missingColumns = array_diff(self::REQUIRED_COLUMNS, array_keys($columns));

            if ($missingColumns !== []) {
                throw new InvalidArgumentException('Kolom tidak ada di file: '.implode(', ', $missingColumns));
            }

            $lines = [];
            $review = [];

            while (($cells = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
                if ($cells === [null]) {
                    continue;
                }

                $cell = fn (string $column): string => trim((string) ($cells[$columns[$column]] ?? ''));
                $quantity = str_replace(',', '.', $cell('jumlah'));
                $rawLine = ['receipt' => $cell('transaksi_id'), 'sold_at' => $cell('tanggal'), 'unit_name' => $cell('nama_satuan'), 'quantity' => $cell('jumlah')];
                $soldAt = $this->parseDate($cell('tanggal'));

                if ($soldAt === null || ! is_numeric($quantity) || (float) $quantity <= 0) {
                    $review[] = $this->reviewRow($cell('barang_id'), $rawLine, 'Tanggal atau jumlah tidak terbaca');

                    continue;
                }

                $lines[] = [
                    'sold_at' => $soldAt,
                    'receipt' => $cell('transaksi_id'),
                    'status' => Str::lower($cell('status_pembayaran')),
                    'legacy_id' => $cell('barang_id'),
                    'unit_name' => $cell('nama_satuan'),
                    'quantity' => $quantity,
                ];
            }
        } finally {
            fclose($handle);
        }

        return ['lines' => $lines, 'review' => $review];
    }

    private function parseDate(string $text): ?CarbonImmutable
    {
        try {
            return $text === '' ? null : CarbonImmutable::parse($text);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  list<SaleLine>  $lines
     * @return array<string, Product> the store's product by old item code, for the codes that have one
     */
    private function productsByLegacyId(array $lines): array
    {
        $legacyIds = array_values(array_unique(array_column($lines, 'legacy_id')));
        $candidatesByLegacyId = array_combine($legacyIds, array_map(LegacyProductImporter::skuCandidatesOf(...), $legacyIds));

        $productsBySku = Product::query()->with('productUnits')
            ->whereIn('sku', array_merge(...array_values($candidatesByLegacyId)))
            ->get()
            ->keyBy(fn (Product $product): string => Str::lower($product->sku));

        $products = [];

        foreach ($candidatesByLegacyId as $legacyId => $candidates) {
            foreach ($candidates as $sku) {
                if ($productsBySku->has(Str::lower($sku))) {
                    $products[$legacyId] = $productsBySku->get(Str::lower($sku));

                    break;
                }
            }
        }

        return $products;
    }

    private function productUnitOf(Product $product, string $legacyUnitName): ?ProductUnit
    {
        if ($legacyUnitName === '') {
            return null;
        }

        if (! array_key_exists($legacyUnitName, $this->unitCodes)) {
            $this->unitCodes[$legacyUnitName] = LegacyProductImporter::existingUnitCodeOf($legacyUnitName);
        }

        $unitCode = $this->unitCodes[$legacyUnitName];

        return $unitCode === null ? null : $product->productUnits->firstWhere('unit_code', $unitCode);
    }

    /**
     * @param  array{product: Product, baseline: array<string, mixed>, quantity: BigDecimal, whole_packs: int}  $sold
     * @param  SaleLine  $line
     * @return array{product: Product, baseline: array<string, mixed>, quantity: BigDecimal, whole_packs: int}
     */
    private function withLine(array $sold, array $line, ProductUnit $unit): array
    {
        $quantity = BigDecimal::of($line['quantity']);
        $sold['quantity'] = $sold['quantity']->plus($quantity->multipliedBy($unit->conversion_factor));

        if ($unit->is_sealed_pack && $quantity->isEqualTo($quantity->toScale(0, RoundingMode::Down))) {
            $sold['whole_packs'] += $quantity->toInt();
        }

        return $sold;
    }

    /**
     * @param  array<int, array{product: Product, baseline: array<string, mixed>, quantity: BigDecimal, whole_packs: int}>  $soldByProduct
     * @return list<ProductRow>
     */
    private function productRows(array $soldByProduct): array
    {
        $productIds = array_keys($soldByProduct);
        $currentQuantities = Stock::query()->whereIn('product_id', $productIds)->get(['product_id', 'warehouse_id', 'quantity'])
            ->mapWithKeys(fn (Stock $stock): array => ["{$stock->product_id}|{$stock->warehouse_id}" => (string) $stock->quantity]);
        $appliedProductIds = StockMovement::query()->where('type', StockMovementType::LegacySale)->whereIn('product_id', $productIds)->pluck('product_id')->flip();

        $rows = array_map(function (array $sold) use ($currentQuantities, $appliedProductIds): array {
            $product = $sold['product'];
            $baseline = $sold['baseline'];
            $currentQuantity = $currentQuantities->get("{$product->id}|{$baseline['warehouse_id']}", '0');

            return [
                'product_id' => $product->id,
                'sku' => $product->sku,
                'name' => $product->name,
                'warehouse_id' => $baseline['warehouse_id'],
                'opname_number' => $baseline['opname_number'],
                'started_at' => $baseline['started_at']->format('Y-m-d H:i'),
                'counted_quantity' => $baseline['counted_quantity'],
                'sold_quantity' => (string) $sold['quantity'],
                'whole_packs' => $sold['whole_packs'],
                'current_quantity' => $currentQuantity,
                'final_quantity' => (string) BigDecimal::of($currentQuantity)->minus($sold['quantity']),
                'is_applied' => $appliedProductIds->has($product->id),
            ];
        }, array_values($soldByProduct));

        usort($rows, fn (array $first, array $second): int => strcmp($first['sku'], $second['sku']));

        return $rows;
    }

    /**
     * The change in whole sealed packs the sale causes: the packs sold as packs first, then the loose pieces, which open
     * a pack only when the loose ones run out. Old sales are history and cannot be refused, so when the shelf holds fewer
     * packs than the old system sold, every pack left is counted as opened.
     *
     * @param  ProductRow  $row
     * @param  array{quantity: string, intact_packs: int}  $lockedStock
     */
    private function packChangeOf(Product $product, array $row, array $lockedStock): int
    {
        $packUnit = $product->sealedPackUnit();

        if ($packUnit === null) {
            return 0;
        }

        $shelf = new SealedPackStock(
            BigDecimal::of($lockedStock['quantity']),
            $lockedStock['intact_packs'],
            BigDecimal::of($packUnit->conversion_factor),
            $product->name,
            $packUnit->unit_code,
            $product->base_unit_code,
        );
        $wholePacks = min($row['whole_packs'], $shelf->freePacks());
        $packChange = $shelf->takeSealedPacks($wholePacks);
        $looseQuantity = BigDecimal::of($row['sold_quantity'])->minus(BigDecimal::of($packUnit->conversion_factor)->multipliedBy($wholePacks));

        if (! $looseQuantity->isPositive()) {
            return $packChange;
        }

        try {
            return $packChange + $shelf->takeLoose($looseQuantity);
        } catch (SaleException) {
            return $packChange - $shelf->freePacks();
        }
    }

    /**
     * @param  array{receipt: string, sold_at: CarbonImmutable|string, unit_name: string, quantity: string}  $line
     * @return ReviewRow
     */
    private function reviewRow(string $subject, array $line, string $reason): array
    {
        return [
            'subject' => $subject,
            'receipt' => $line['receipt'],
            'sold_at' => $line['sold_at'] instanceof CarbonImmutable ? $line['sold_at']->format('Y-m-d H:i:s') : $line['sold_at'],
            'unit' => $line['unit_name'],
            'quantity' => $line['quantity'],
            'reason' => $reason,
        ];
    }
}
