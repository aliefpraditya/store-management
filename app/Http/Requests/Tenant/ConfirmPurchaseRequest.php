<?php

namespace App\Http\Requests\Tenant;

use App\Enums\Permission;
use App\Http\Middleware\EnsureUserCanAccessStore;

/**
 * Confirming a draft purchase, optionally paid on the spot ("Konfirmasi & Bayar"): the payment fields are the same as when
 * marking a nota paid, and are only asked for when `is_paid` is ticked. Paying here needs the same permission as paying later.
 */
class ConfirmPurchaseRequest extends PayPurchaseRequest
{
    public function authorize(): bool
    {
        return ! $this->boolean('is_paid') || EnsureUserCanAccessStore::grants($this, Permission::PurchasesPay);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        if (! $this->boolean('is_paid')) {
            return ['is_paid' => ['nullable', 'boolean']];
        }

        return ['is_paid' => ['boolean'], ...parent::rules()];
    }

    /**
     * What is paid with the confirmation, or null when the nota is only confirmed.
     *
     * @return array{payment_method: string, paid_date: string, payment_notes?: string|null}|null
     */
    public function paymentInput(): ?array
    {
        return $this->boolean('is_paid') ? $this->safe()->only(['payment_method', 'paid_date', 'payment_notes']) : null;
    }
}
