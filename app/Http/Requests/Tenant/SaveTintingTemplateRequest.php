<?php

namespace App\Http\Requests\Tenant;

use App\Models\TintingTemplate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A mix saved from the tinting window, or a saved mix changed on the templates page: the colour, the base and its size, and the
 * colorants it took. Saved again from the till for the same colour, base and size, it replaces the earlier one.
 */
class SaveTintingTemplateRequest extends FormRequest
{
    private const MAX_QUANTITY = 999999;

    private const MAX_AMOUNT = 999999999999;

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
            'color_code' => ['required', 'string', 'max:30'],
            'color_name' => ['required', 'string', 'max:100'],
            'base_product_unit_id' => ['required', 'integer', Rule::exists('product_units', 'id')],
            'base_quantity' => $this->quantityRules(),
            'last_price' => ['nullable', 'numeric', 'gt:0', 'max:'.self::MAX_AMOUNT, 'decimal:0,2'],
            'components' => ['nullable', 'array', 'max:12'],
            'components.*.product_unit_id' => ['required', 'integer', Rule::exists('product_units', 'id')],
            'components.*.quantity' => $this->quantityRules(),
        ];
    }

    /**
     * When a saved mix is changed (the `template` route parameter), it must not become the colour, base and size of another one:
     * a store keeps one template per mix.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $template = $this->route('template');

            if (! $template instanceof TintingTemplate || $validator->errors()->isNotEmpty()) {
                return;
            }

            $isTaken = TintingTemplate::query()
                ->whereKeyNot($template->getKey())
                ->where('color_code', TintingTemplate::normalizeColorCode($this->string('color_code')->toString()))
                ->where('base_product_unit_id', $this->integer('base_product_unit_id'))
                ->where('base_quantity', $this->input('base_quantity'))
                ->exists();

            if ($isTaken) {
                $validator->errors()->add('color_code', 'Sudah ada template dengan kode warna, base, dan ukuran yang sama.');
            }
        }];
    }

    /**
     * @return list<mixed>
     */
    private function quantityRules(): array
    {
        return ['required', 'numeric', 'gt:0', 'max:'.self::MAX_QUANTITY, 'decimal:0,3'];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'color_code.required' => 'Kode warna wajib diisi.',
            'color_name.required' => 'Nama warna wajib diisi.',
            'base_quantity.gt' => 'Jumlah base harus lebih dari 0.',
            'base_quantity.decimal' => 'Jumlah base maksimal 3 angka desimal.',
            'components.max' => 'Pewarna satu campuran maksimal 12.',
            'components.*.quantity.gt' => 'Jumlah pewarna harus lebih dari 0.',
            'components.*.quantity.decimal' => 'Jumlah pewarna maksimal 3 angka desimal.',
        ];
    }
}
