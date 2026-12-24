<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A new delivery note for one receipt: who it goes to and how much of which receipt lines. A line left at zero is
 * simply not on the note. `taken_quantity` is what the customer already took at the store, so it is not left to deliver.
 */
class SaveDeliveryNoteRequest extends FormRequest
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
            'sale_id' => ['required', 'integer', Rule::exists('sales', 'id')],
            'recipient_name' => ['required', 'string', 'max:255'],
            'recipient_phone' => ['nullable', 'string', 'max:255'],
            'recipient_address' => ['required', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.sale_item_id' => ['required', 'integer', Rule::exists('sale_items', 'id')],
            'items.*.quantity' => ['required', 'numeric', 'min:0', 'max:'.self::MAX_QUANTITY, 'decimal:0,3'],
            'items.*.taken_quantity' => ['nullable', 'numeric', 'min:0', 'max:'.self::MAX_QUANTITY, 'decimal:0,3'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'client_uuid.required' => 'Pengajuan surat jalan tidak punya penanda. Muat ulang layar lalu coba lagi.',
            'client_uuid.uuid' => 'Penanda pengajuan surat jalan tidak valid. Muat ulang layar lalu coba lagi.',
            'sale_id.required' => 'Pilih nota.',
            'sale_id.exists' => 'Nota tidak ditemukan.',
            'recipient_name.required' => 'Nama penerima wajib diisi.',
            'recipient_address.required' => 'Alamat pengantaran wajib diisi.',
            'items.required' => 'Pilih minimal satu barang yang diantar.',
            'items.min' => 'Pilih minimal satu barang yang diantar.',
            'items.*.quantity.min' => 'Jumlah tidak boleh negatif.',
            'items.*.quantity.decimal' => 'Jumlah maksimal 3 angka desimal.',
            'items.*.taken_quantity.min' => 'Jumlah diambil tidak boleh negatif.',
            'items.*.taken_quantity.decimal' => 'Jumlah diambil maksimal 3 angka desimal.',
        ];
    }
}
