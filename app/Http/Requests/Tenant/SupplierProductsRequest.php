<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The supplier whose earlier orders the purchase form lists.
 */
class SupplierProductsRequest extends FormRequest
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
        return ['supplier' => ['required', 'integer', Rule::exists('suppliers', 'id')]];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'supplier.required' => 'Pilih supplier.',
            'supplier.exists' => 'Supplier tidak ditemukan.',
        ];
    }
}
