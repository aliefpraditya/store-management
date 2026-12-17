<?php

namespace App\Services;

use App\Enums\SaleStatus;
use App\Models\ProductUnit;
use App\Models\SaleItem;
use App\Models\TintingTemplate;
use App\Models\TintingTemplateComponent;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The mixes a store keeps so the cashier does not retype the colorants: found by colour code or name for the till, and
 * saved from the tinting window. A mix is one colour in one base and size, so saving the same colour, base and size again
 * replaces its colorants (and its suggested price) instead of adding a second template.
 *
 * @phpstan-type TemplatePart array{product_unit_id: int, product_id: int, name: string, unit: string, quantity: string}
 * @phpstan-type TemplateView array{id: int, color_code: string, color_name: string, last_price: string|null, base: TemplatePart, components: list<TemplatePart>}
 * @phpstan-type TemplateInput array{color_code: string, color_name: string, base_product_unit_id: int, base_quantity: numeric-string|float|int, last_price?: numeric-string|float|int|null, components?: list<array{product_unit_id: int, quantity: numeric-string|float|int}>}
 */
class TintingTemplateService
{
    private const RESULT_LIMIT = 20;

    /**
     * The templates matching the term, most recently used first; without a term, the most recent ones.
     *
     * @return list<TemplateView>
     */
    public function search(string $term): array
    {
        $term = trim($term);

        return TintingTemplate::query()
            ->with(['baseProductUnit.product', 'components.productUnit.product'])
            ->when($term !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('color_code', 'like', LikePattern::contains(TintingTemplate::normalizeColorCode($term)))
                ->orWhere('color_name', 'like', LikePattern::contains($term))))
            ->orderByDesc('updated_at')
            ->limit(self::RESULT_LIMIT)
            ->get()
            ->map(fn (TintingTemplate $template): array => $this->viewOf($template))
            ->all();
    }

    /**
     * Every saved mix with how many cans of it were sold and when last, for the page that tidies the templates up. The sales are
     * matched by what makes a mix (its colour, base unit and what one can holds of the base), since a receipt does not point at
     * a template; a mix that was sold with other colorants still counts, because it was that colour in that size. Mixes never
     * sold come first, then the longest unsold: those are the ones to delete.
     *
     * @return list<TemplateView&array{sold_count: int, last_sold_at: string|null}>
     */
    public function overview(): array
    {
        $soldByMix = SaleItem::query()
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.status', SaleStatus::Completed)
            ->whereNotNull('sale_items.color_code')
            ->groupBy('sale_items.color_code', 'sale_items.product_unit_id', 'sale_items.conversion_snapshot')
            ->selectRaw('sale_items.color_code as color_code, sale_items.product_unit_id as product_unit_id, sale_items.conversion_snapshot as base_units_of_can, sum(sale_items.quantity) as sold_count, max(sales.sold_at) as last_sold_at')
            ->get()
            ->keyBy(fn ($row): string => $this->mixKey($row->color_code, $row->product_unit_id, $row->base_units_of_can));

        return TintingTemplate::query()
            ->with(['baseProductUnit.product', 'components.productUnit.product'])
            ->get()
            ->map(function (TintingTemplate $template) use ($soldByMix): array {
                $baseUnitsOfCan = BigDecimal::of($template->base_quantity)->multipliedBy($template->baseProductUnit->conversion_factor);
                $sold = $soldByMix->get($this->mixKey($template->color_code, $template->base_product_unit_id, (string) $baseUnitsOfCan));

                return [
                    ...$this->viewOf($template),
                    'sold_count' => (int) ($sold->sold_count ?? 0),
                    'last_sold_at' => $sold === null ? null : CarbonImmutable::parse($sold->last_sold_at)->toIso8601String(),
                ];
            })
            ->sort(fn (array $first, array $second): int => [$first['last_sold_at'] ?? '', $first['color_code']] <=> [$second['last_sold_at'] ?? '', $second['color_code']])
            ->values()
            ->all();
    }

    public function delete(TintingTemplate $template): void
    {
        $template->delete();
    }

    private function mixKey(string $colorCode, int|string $productUnitId, string $baseUnitsOfCan): string
    {
        return $colorCode.'|'.$productUnitId.'|'.BigDecimal::of($baseUnitsOfCan)->toScale(3, RoundingMode::HalfUp);
    }

    /**
     * @param  TemplateInput  $input
     */
    public function save(array $input): TintingTemplate
    {
        return DB::transaction(function () use ($input): TintingTemplate {
            $template = TintingTemplate::query()->updateOrCreate(
                [
                    'color_code' => TintingTemplate::normalizeColorCode($input['color_code']),
                    'base_product_unit_id' => $input['base_product_unit_id'],
                    'base_quantity' => $this->baseQuantityOf($input),
                ],
                [
                    'color_name' => trim($input['color_name']),
                    'last_price' => $this->lastPriceOf($input),
                ],
            );

            $this->replaceComponents($template, $input);

            return $template;
        });
    }

    /**
     * Changes a saved mix as a whole: its colour, base and size, suggested price and colorants. The caller has checked that no
     * other template is already that colour in that base and size. Receipts keep what was sold, so none of them changes.
     *
     * @param  TemplateInput  $input
     */
    public function update(TintingTemplate $template, array $input): TintingTemplate
    {
        return DB::transaction(function () use ($template, $input): TintingTemplate {
            $template->update([
                'color_code' => TintingTemplate::normalizeColorCode($input['color_code']),
                'color_name' => trim($input['color_name']),
                'base_product_unit_id' => $input['base_product_unit_id'],
                'base_quantity' => $this->baseQuantityOf($input),
                'last_price' => $this->lastPriceOf($input),
            ]);

            $this->replaceComponents($template, $input);

            return $template;
        });
    }

    /**
     * @param  TemplateInput  $input
     */
    private function baseQuantityOf(array $input): string
    {
        return (string) BigDecimal::of((string) $input['base_quantity'])->toScale(3, RoundingMode::HalfUp);
    }

    /**
     * @param  TemplateInput  $input
     */
    private function lastPriceOf(array $input): ?string
    {
        return filled($input['last_price'] ?? null) ? (string) BigDecimal::of((string) $input['last_price'])->toScale(2, RoundingMode::HalfUp) : null;
    }

    /**
     * @param  TemplateInput  $input
     */
    private function replaceComponents(TintingTemplate $template, array $input): void
    {
        $template->components()->delete();

        foreach ($input['components'] ?? [] as $component) {
            $template->components()->create([
                'product_unit_id' => $component['product_unit_id'],
                'quantity' => $component['quantity'],
            ]);
        }

        // Saving leaves updated_at alone when only the colorants changed, but "most recent" must follow them.
        $template->touch();
    }

    /**
     * @return TemplateView
     */
    private function viewOf(TintingTemplate $template): array
    {
        return [
            'id' => $template->id,
            'color_code' => $template->color_code,
            'color_name' => $template->color_name,
            'last_price' => $template->last_price,
            'base' => $this->partOf($template->baseProductUnit, $template->base_quantity),
            'components' => $template->components->map(fn (TintingTemplateComponent $component): array => $this->partOf($component->productUnit, $component->quantity))->values()->all(),
        ];
    }

    /**
     * @return TemplatePart
     */
    private function partOf(ProductUnit $productUnit, string $quantity): array
    {
        return [
            'product_unit_id' => $productUnit->id,
            'product_id' => $productUnit->product_id,
            'name' => $productUnit->product->name,
            'unit' => $productUnit->unit_code,
            'quantity' => $quantity,
        ];
    }
}
