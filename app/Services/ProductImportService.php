<?php

namespace App\Services;

use App\Exceptions\ProductImportException;
use App\Models\Brand;
use App\Models\Category;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

/**
 * Brings the items of an Excel file into the store: {@see self::preview()} says what the file would do, {@see self::import()}
 * does it. Only new SKUs are created; an item whose SKU the store already has is left as it is (prices and units are changed
 * on the item form or by the bulk price change), which also makes sending the same file twice harmless.
 *
 * Every item is saved on its own, so a problem with one never undoes the others, and a file that stopped halfway (a timeout)
 * is finished by sending it again.
 *
 * @phpstan-import-type ImportProblem from ProductImportPlanner
 * @phpstan-import-type ReadyItem from ProductImportPlanner
 *
 * @phpstan-type ImportPreview array{ready_count: int, existing_count: int, invalid_count: int, problems_count: int, problems: list<ImportProblem>, new_categories: list<string>, new_brands: list<string>, sample: list<array{sku: string, name: string, category: string, units: string}>}
 * @phpstan-type ImportResult array{created_count: int, existing_count: int, invalid_count: int, problems: list<ImportProblem>}
 */
class ProductImportService
{
    /** How many problems and sample items the preview carries: enough to see the shape of the file without sending thousands of lines. */
    private const PREVIEW_LIST_LIMIT = 100;

    private const PREVIEW_SAMPLE_LIMIT = 8;

    public function __construct(
        private readonly ProductImportReader $reader,
        private readonly ProductImportPlanner $planner,
        private readonly ProductService $products,
    ) {}

    /**
     * @return ImportPreview
     *
     * @throws ProductImportException
     */
    public function preview(string $path): array
    {
        $plan = $this->planner->plan($this->reader->read($path));

        return [
            'ready_count' => count($plan['ready']),
            'existing_count' => count($plan['existing_skus']),
            'invalid_count' => $plan['invalid_count'],
            'problems_count' => count($plan['problems']),
            'problems' => array_slice($plan['problems'], 0, self::PREVIEW_LIST_LIMIT),
            'new_categories' => $this->newNames($plan['ready'], 'category', Category::query()->pluck('name')->all()),
            'new_brands' => $this->newNames($plan['ready'], 'brand', Brand::query()->pluck('name')->all()),
            'sample' => array_map(fn (array $item): array => [
                'sku' => $item['sku'],
                'name' => $item['name'],
                'category' => $item['category'],
                'units' => implode(' · ', $item['unit_codes']),
            ], array_slice($plan['ready'], 0, self::PREVIEW_SAMPLE_LIMIT)),
        ];
    }

    /**
     * @return ImportResult
     *
     * @throws ProductImportException
     */
    public function import(string $path): array
    {
        $plan = $this->planner->plan($this->reader->read($path));
        $result = ['created_count' => 0, 'existing_count' => count($plan['existing_skus']), 'invalid_count' => $plan['invalid_count'], 'problems' => $plan['problems']];

        foreach ($plan['ready'] as $item) {
            try {
                $this->products->create($item['input']);
                $result['created_count']++;
            } catch (QueryException|ModelNotFoundException) {
                $result['invalid_count']++;
                $result['problems'][] = ['row' => 0, 'sku' => $item['sku'], 'message' => 'Gagal disimpan: SKU, barcode atau satuannya berubah saat diimpor. Kirim file ini lagi.'];
            }
        }

        return $result;
    }

    /**
     * The names the ready items bring that the store does not have yet, each once, in the spelling it first appears in.
     * They are created on the way, so showing them lets a typo ("Cat Tembook") be caught before it becomes a category.
     *
     * @param  list<ReadyItem>  $items
     * @param  list<string>  $existingNames
     * @return list<string>
     */
    private function newNames(array $items, string $field, array $existingNames): array
    {
        $knownNames = array_fill_keys(array_map(Str::lower(...), $existingNames), true);
        $newNames = [];

        foreach ($items as $item) {
            $name = $item[$field];

            if ($name !== null && ! isset($knownNames[Str::lower($name)])) {
                $knownNames[Str::lower($name)] = true;
                $newNames[] = $name;
            }
        }

        return $newNames;
    }
}
