<?php

namespace App\Services;

use App\Models\ProductUnit;
use App\Models\TintingTemplate;
use App\Models\TintingTemplateComponent;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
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
                ->where('color_code', 'like', '%'.TintingTemplate::normalizeColorCode($term).'%')
                ->orWhere('color_name', 'like', "%{$term}%")))
            ->orderByDesc('updated_at')
            ->limit(self::RESULT_LIMIT)
            ->get()
            ->map(fn (TintingTemplate $template): array => $this->viewOf($template))
            ->all();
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
                    'base_quantity' => (string) BigDecimal::of((string) $input['base_quantity'])->toScale(3, RoundingMode::HalfUp),
                ],
                [
                    'color_name' => trim($input['color_name']),
                    'last_price' => filled($input['last_price'] ?? null) ? (string) BigDecimal::of((string) $input['last_price'])->toScale(2, RoundingMode::HalfUp) : null,
                ],
            );

            $template->components()->delete();

            foreach ($input['components'] ?? [] as $component) {
                $template->components()->create([
                    'product_unit_id' => $component['product_unit_id'],
                    'quantity' => $component['quantity'],
                ]);
            }

            // updateOrCreate leaves updated_at alone when only the colorants changed, but "most recent" must follow them.
            $template->touch();

            return $template;
        });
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
