<?php

namespace App\Http\Requests\Tenant;

use App\Services\RestockReportService;
use App\Services\StockReportService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The turnover screen (the restock report): how many days of sales set the pace, how many days the stock should last, whether
 * the table lists the products to buy or all of them, the category the table is narrowed to, and the order, page and size of
 * the table (and the page of the short list of products that are out and not selling). Like the other report screens, a value that is not one of the
 * options is left out as if it was not sent: the address is typed by hand now and then, and it must not end in an error
 * page.
 */
class RestockRequest extends FormRequest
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

    public function window(): int
    {
        return $this->optionOrFirst('window', RestockReportService::WINDOW_OPTIONS);
    }

    public function cover(): int
    {
        return $this->optionOrFirst('cover', RestockReportService::COVER_OPTIONS);
    }

    public function categoryId(): ?int
    {
        return $this->positiveIntegerOrNull('category');
    }

    /**
     * Whether the table lists all the products (`show=all`) and not only the ones to buy.
     */
    public function isListingAllProducts(): bool
    {
        return $this->query('show') === 'all';
    }

    /**
     * The column the table is ordered by: the one asked for, or the one the view starts in (the most urgent to buy, or what
     * sold the most when all the products are listed).
     */
    public function sort(): string
    {
        $firstSort = $this->isListingAllProducts() ? RestockReportService::ALL_PRODUCTS_FIRST_SORT : RestockReportService::sorts()[0];

        return $this->optionOrFirst('sort', [$firstSort, ...array_diff(RestockReportService::sorts(), [$firstSort])]);
    }

    /**
     * The order the table is in: the most urgent first and names A to Z, the figures biggest first, unless the address
     * says so.
     *
     * @return 'asc'|'desc'
     */
    public function direction(): string
    {
        $direction = $this->query('direction');

        if (in_array($direction, ['asc', 'desc'], true)) {
            return $direction;
        }

        return RestockReportService::startsAscending($this->sort()) ? 'asc' : 'desc';
    }

    public function page(): int
    {
        return $this->positiveInteger('page');
    }

    public function idleOutOfStockPage(): int
    {
        return $this->positiveInteger('idle_page');
    }

    public function perPage(): int
    {
        return $this->optionOrFirst('per_page', StockReportService::PER_PAGE_OPTIONS);
    }
}
