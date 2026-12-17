<?php

namespace App\Http\Requests\Tenant;

use App\Enums\PaymentMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Which payment of a receipt moves to which method, and why. The service says whether the change is allowed.
 */
class CorrectSalePaymentRequest extends FormRequest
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
            'payment_id' => ['required', 'integer'],
            'method' => ['required', Rule::enum(PaymentMethod::class)->only(PaymentMethod::forCashier())],
            'reason' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'method.required' => 'Pilih metode bayar yang benar.',
            'method.enum' => 'Metode bayar baru harus salah satu dari Tunai, Transfer, QRIS, atau EDC.',
            'reason.required' => 'Isi alasan perubahan.',
        ];
    }

    public function newMethod(): PaymentMethod
    {
        return PaymentMethod::from($this->validated('method'));
    }
}
