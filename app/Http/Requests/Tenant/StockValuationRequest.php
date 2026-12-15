<?php

namespace App\Http\Requests\Tenant;

use App\Enums\StockValuationFilter;
use App\Services\StockValuationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The stock valuation screen: what its table is narrowed to, and its page, size and order. Like the other report screens, a
 * value that is not one of the options is left out as if it was not sent, so a hand-typed address never ends in an error page.
 */
class StockValuationRequest extends FormRequest
{
    use ReadsTableQuery;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [];
    }

    public function categoryId(): ?int
    {
        return $this->positiveIntegerOrNull('category');
    }

    public function filter(): ?StockValuationFilter
    {
        $filter = $this->query('filter');

        return is_string($filter) ? StockValuationFilter::tryFrom($filter) : null;
    }

    /**
     * The day the stock is wanted valued as it stood on, or `null` for now (see {@see self::pastDayOrNull()}).
     */
    public function asOf(): ?CarbonImmutable
    {
        return $this->pastDayOrNull('as_of');
    }

    public function productsPage(): int
    {
        return $this->positiveInteger('products_page');
    }

    public function productsPerPage(): int
    {
        return $this->optionOrFirst('products_per_page', StockValuationService::PER_PAGE_OPTIONS);
    }

    public function productsSort(): string
    {
        return $this->optionOrFirst('products_sort', StockValuationService::productSorts());
    }

    /**
     * The order the table is in: names and the oldest layer run first to last and the figures biggest first, unless the address says so.
     *
     * @return 'asc'|'desc'
     */
    public function productsDirection(): string
    {
        return $this->directionOf('products_direction', $this->productsSort(), ['name', 'oldest_entered_at']);
    }
}
