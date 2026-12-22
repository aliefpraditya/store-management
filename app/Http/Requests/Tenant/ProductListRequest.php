<?php

namespace App\Http\Requests\Tenant;

use App\Enums\ProductConditionFilter;
use App\Enums\ProductSortColumn;
use App\Enums\ProductStatusFilter;
use Illuminate\Foundation\Http\FormRequest;

/**
 * What the item list is narrowed to and ordered by, read the same way for the screen and for its Excel file so the two
 * cannot list different items. A value that is not one of the options is left out as if it was not sent: the address is
 * typed by hand now and then, and it must not end in an error page.
 */
class ProductListRequest extends FormRequest
{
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

    public function search(): string
    {
        return $this->string('search')->toString();
    }

    public function categoryId(): ?int
    {
        return $this->integer('category') ?: null;
    }

    public function brandId(): ?int
    {
        return $this->integer('brand') ?: null;
    }

    public function status(): ?ProductStatusFilter
    {
        return ProductStatusFilter::tryFrom($this->string('status')->toString());
    }

    public function condition(): ?ProductConditionFilter
    {
        return ProductConditionFilter::tryFrom($this->string('condition')->toString());
    }

    /**
     * Without a choice the list shows the active items first, each group by name: the status order always falls back to the
     * name, and a deactivated duplicate must not sit between the items the shop still sells.
     */
    public function sort(): ProductSortColumn
    {
        return ProductSortColumn::tryFrom($this->string('sort')->toString()) ?? ProductSortColumn::Status;
    }

    /**
     * @return 'asc'|'desc'
     */
    public function direction(): string
    {
        return $this->sort()->directionOrDefault($this->string('direction')->toString());
    }
}
