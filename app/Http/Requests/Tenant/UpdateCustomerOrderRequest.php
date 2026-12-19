<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

/**
 * What can still be corrected on an order that is not finished: where to deliver, when the goods are expected and the note.
 * What was ordered and paid stays as agreed; a change of goods is a new order.
 */
class UpdateCustomerOrderRequest extends FormRequest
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
        return [
            'customer_address' => ['nullable', 'string', 'max:1000'],
            'expected_date' => ['nullable', 'date', 'after_or_equal:today'],
            'source_note' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'expected_date.after_or_equal' => 'Perkiraan barang datang tidak boleh sebelum hari ini.',
        ];
    }
}
