<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * What the giver works out for a requested transfer, saved or sent: for each requested line the giver's own product, unit and
 * quantity (0 when it cannot give that line), plus the substitutes it adds.
 */
class PrepareStockTransferRequest extends FormRequest
{
    private const MAX_QUANTITY = 999999;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.item_id' => ['required', 'integer', 'distinct'],
            'lines.*.product_id' => ['nullable', 'integer', Rule::exists('products', 'id')],
            'lines.*.product_unit_id' => ['nullable', 'integer', Rule::exists('product_units', 'id')],
            'lines.*.quantity' => ['required', 'numeric', 'min:0', 'max:'.self::MAX_QUANTITY, 'decimal:0,3'],
            'added_lines' => ['nullable', 'array'],
            'added_lines.*.product_id' => ['required', 'integer', Rule::exists('products', 'id')],
            'added_lines.*.product_unit_id' => ['required', 'integer', Rule::exists('product_units', 'id')],
            'added_lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:'.self::MAX_QUANTITY, 'decimal:0,3'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'lines.required' => 'Isi setiap baris permintaan. Beri jumlah 0 untuk barang yang tidak bisa dikirim.',
            'lines.*.quantity.required' => 'Isi jumlah yang dikirim, atau 0 bila tidak bisa dikirim.',
            'lines.*.quantity.min' => 'Jumlah tidak boleh negatif.',
            'lines.*.quantity.decimal' => 'Jumlah maksimal 3 angka desimal.',
            'added_lines.*.quantity.gt' => 'Jumlah harus lebih dari nol.',
            'added_lines.*.quantity.decimal' => 'Jumlah maksimal 3 angka desimal.',
        ];
    }
}
