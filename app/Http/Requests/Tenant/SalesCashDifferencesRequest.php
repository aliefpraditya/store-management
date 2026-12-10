<?php

namespace App\Http\Requests\Tenant;

/**
 * The cash differences tab of the sales report: a period and the page of the list of shifts that were off. Anything that is
 * not a positive whole number is the first page.
 */
class SalesCashDifferencesRequest extends DateRangeRequest
{
    use ReadsTableQuery;

    public function shiftsPage(): int
    {
        return $this->positiveInteger('shifts_page');
    }
}
