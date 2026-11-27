<?php

namespace App\Http\Requests\Tenant;

use App\Models\GoodsReceipt;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A goods receipt as the form sends it: a new one (POST, which carries a `client_uuid` and the container being received) or the
 * changes to a draft (PUT; the receipt is the `goodsReceipt` route parameter). `lines` is what the warehouse counted, one row
 * per packing list line, in the unit the nota was bought in.
 */
class SaveGoodsReceiptRequest extends FormRequest
{
    private const DATE_FORMAT = 'Y-m-d';

    private const MAX_ROWS = 1000;

    private const MAX_QUANTITY = 999999999;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $isNew = ! $this->route('goodsReceipt') instanceof GoodsReceipt;

        return [
            'client_uuid' => [$isNew ? 'required' : 'prohibited', 'uuid'],
            'shipment_container_id' => [$isNew ? 'required' : 'prohibited', 'integer', Rule::exists('shipment_containers', 'id')],
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')],
            'arrival_date' => ['required', 'date_format:'.self::DATE_FORMAT, 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['nullable', 'array', 'max:'.self::MAX_ROWS],
            'lines.*.shipment_line_id' => ['required', 'integer', 'distinct', Rule::exists('shipment_lines', 'id')],
            'lines.*.received_quantity' => ['required', 'numeric', 'min:0', 'max:'.self::MAX_QUANTITY, 'decimal:0,3'],
            'lines.*.damaged_quantity' => ['required', 'numeric', 'min:0', 'max:'.self::MAX_QUANTITY, 'decimal:0,3'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'client_uuid.required' => 'Penerimaan tidak punya penanda. Muat ulang layar lalu coba lagi.',
            'client_uuid.uuid' => 'Penanda penerimaan tidak valid. Muat ulang layar lalu coba lagi.',
            'shipment_container_id.required' => 'Pilih container yang diterima.',
            'shipment_container_id.exists' => 'Container tidak ditemukan.',
            'warehouse_id.required' => 'Pilih gudang tujuan.',
            'warehouse_id.exists' => 'Gudang tidak ditemukan.',
            'arrival_date.required' => 'Isi tanggal sampai.',
            'arrival_date.date_format' => 'Tanggal sampai tidak valid.',
            'arrival_date.before_or_equal' => 'Tanggal sampai tidak boleh di masa depan.',
            'lines.*.shipment_line_id.exists' => 'Ada baris yang tidak ditemukan.',
            'lines.*.shipment_line_id.distinct' => 'Ada baris yang diisi dua kali.',
            'lines.*.received_quantity.required' => 'Isi jumlah diterima tiap baris (boleh 0).',
            'lines.*.received_quantity.numeric' => 'Jumlah diterima harus berupa angka.',
            'lines.*.received_quantity.min' => 'Jumlah diterima tidak boleh negatif.',
            'lines.*.received_quantity.decimal' => 'Jumlah diterima maksimal 3 angka desimal.',
            'lines.*.damaged_quantity.required' => 'Isi jumlah rusak tiap baris (boleh 0).',
            'lines.*.damaged_quantity.numeric' => 'Jumlah rusak harus berupa angka.',
            'lines.*.damaged_quantity.min' => 'Jumlah rusak tidak boleh negatif.',
            'lines.*.damaged_quantity.decimal' => 'Jumlah rusak maksimal 3 angka desimal.',
        ];
    }
}
