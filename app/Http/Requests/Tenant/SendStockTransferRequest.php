<?php

namespace App\Http\Requests\Tenant;

use App\Models\Store;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Goods sent to another store: which store, and which of this store's products in which unit and quantity.
 */
class SendStockTransferRequest extends FormRequest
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
            'client_uuid' => ['required', 'uuid'],
            'to_store_id' => ['required', 'integer', Rule::exists(Store::class, 'id')],
            'notes' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')],
            'lines.*.product_unit_id' => ['required', 'integer', Rule::exists('product_units', 'id')],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:'.self::MAX_QUANTITY, 'decimal:0,3'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'client_uuid.required' => 'Pengiriman tidak punya penanda. Muat ulang halaman lalu coba lagi.',
            'client_uuid.uuid' => 'Penanda pengiriman tidak valid. Muat ulang halaman lalu coba lagi.',
            'to_store_id.required' => 'Pilih toko tujuan.',
            'to_store_id.exists' => 'Toko tujuan tidak ditemukan.',
            'lines.required' => 'Pilih minimal satu barang yang dikirim.',
            'lines.min' => 'Pilih minimal satu barang yang dikirim.',
            'lines.*.product_id.distinct' => 'Ada barang yang dipilih lebih dari sekali. Gabungkan jadi satu baris.',
            'lines.*.quantity.gt' => 'Jumlah harus lebih dari nol.',
            'lines.*.quantity.decimal' => 'Jumlah maksimal 3 angka desimal.',
        ];
    }
}
