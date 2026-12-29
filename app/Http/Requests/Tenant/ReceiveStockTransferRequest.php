<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * What arrived: for each line of the transfer, the product of this store it is and how many came.
 */
class ReceiveStockTransferRequest extends FormRequest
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
            'lines.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')],
            'lines.*.product_unit_id' => ['required', 'integer', Rule::exists('product_units', 'id')],
            'lines.*.quantity' => ['required', 'numeric', 'min:0', 'max:'.self::MAX_QUANTITY, 'decimal:0,3'],
            'lines.*.note' => ['nullable', 'string', 'max:255'],
            'lines.*.is_cost_synced' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'lines.required' => 'Pilih barang di toko ini untuk setiap baris sebelum menerima.',
            'lines.*.product_id.required' => 'Pilih barang di toko ini untuk setiap baris.',
            'lines.*.product_id.distinct' => 'Ada barang yang dipilih untuk lebih dari satu baris.',
            'lines.*.product_id.exists' => 'Barang yang dipilih tidak ditemukan di toko ini.',
            'lines.*.quantity.required' => 'Isi jumlah yang diterima.',
            'lines.*.quantity.min' => 'Jumlah tidak boleh negatif.',
            'lines.*.quantity.decimal' => 'Jumlah maksimal 3 angka desimal.',
        ];
    }
}
