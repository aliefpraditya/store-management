<?php

namespace App\Http\Requests\Tenant;

use App\Services\StockReportService;
use App\Services\StockTurnoverService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The stock turnover screen: how many days of sales the turnover is read from, the category the table is narrowed to, and the
 * order, page and size of the table. Like the other report screens, a value that is not one of the options is left out as if it
 * was not sent: the address is typed by hand now and then, and it must not end in an error page.
 */
class StockTurnoverRequest extends FormRequest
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

    public function period(): int
    {
        return $this->optionOrFirst('period', StockTurnoverService::PERIOD_OPTIONS);
    }

    public function categoryId(): ?int
    {
        return $this->positiveIntegerOrNull('category');
    }

    public function sort(): string
    {
        return $this->optionOrFirst('sort', StockTurnoverService::sorts());
    }

    /**
     * The order the table is in: names A to Z and the soonest to run out first, the figures biggest first, unless the address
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

        return StockTurnoverService::startsAscending($this->sort()) ? 'asc' : 'desc';
    }

    public function page(): int
    {
        return $this->positiveInteger('page');
    }

    public function perPage(): int
    {
        return $this->optionOrFirst('per_page', StockReportService::PER_PAGE_OPTIONS);
    }
}
