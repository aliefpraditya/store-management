<?php

namespace App\Http\Requests\Tenant;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A new item made while receiving a transfer, for a substitute the store has no item for yet: a name, a SKU, a category
 * (existing, or a new one typed by name), the base unit the goods came in, and its two prices. Other units, a barcode and a
 * brand are added later in the item list.
 */
class NewTransferProductRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:255'],
            'sku' => ['required', 'string', 'max:64', Rule::unique('products', 'sku')],
            'category' => ['required', 'array'],
            'category.id' => ['nullable', 'integer', Rule::exists('categories', 'id')],
            'category.name' => ['nullable', 'string', 'max:255'],
            'unit_code' => ['required', 'string', Rule::exists('units', 'code')],
            'cost_price' => ['required', 'numeric', 'min:0', 'max:9999999999999', 'decimal:0,2'],
            'selling_price' => ['required', 'numeric', 'min:0', 'max:9999999999999', 'decimal:0,2'],
        ];
    }

    /**
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $this->validateCategory($validator);
                $this->validateSkuIsNotABarcode($validator);
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Isi nama barang.',
            'sku.required' => 'Isi SKU.',
            'sku.unique' => 'SKU ini sudah dipakai barang lain.',
            'unit_code.exists' => 'Satuan :input belum ada di toko ini. Tambahkan dulu lewat Daftar Barang.',
            'cost_price.required' => 'Isi harga beli.',
            'selling_price.required' => 'Isi harga jual.',
        ];
    }

    /**
     * Category is picked or typed; an item of the mixed paint category is never sold on its own, which this window does not set up.
     */
    private function validateCategory(Validator $validator): void
    {
        if (blank($this->input('category.id')) && blank($this->input('category.name'))) {
            $validator->errors()->add('category.name', 'Pilih atau ketik kategori.');

            return;
        }

        $categoryName = filled($this->input('category.id')) ? Category::query()->whereKey($this->input('category.id'))->value('name') : $this->input('category.name');

        if (is_string($categoryName) && Category::isMixedPaintName($categoryName)) {
            $validator->errors()->add('category.name', 'Kategori ini untuk barang yang tidak dijual langsung. Tambahkan barangnya lewat Daftar Barang.');
        }
    }

    /**
     * The till finds an item by barcode or SKU, so a SKU may not be another item's barcode.
     */
    private function validateSkuIsNotABarcode(Validator $validator): void
    {
        if (Product::withTrashed()->where('barcode', $this->input('sku'))->exists()) {
            $validator->errors()->add('sku', 'SKU ini sudah dipakai sebagai barcode barang lain.');
        }
    }
}
