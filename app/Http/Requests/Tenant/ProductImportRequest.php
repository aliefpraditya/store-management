<?php

namespace App\Http\Requests\Tenant;

use App\Services\ProductImportPlanner;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The Excel file of an item import, for the preview and for the import itself. Whether its rows are acceptable is the
 * business of {@see ProductImportPlanner}; this only checks that a spreadsheet of a sane size came.
 */
class ProductImportRequest extends FormRequest
{
    private const MAX_FILE_KILOBYTES = 2048;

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
            'file' => ['required', 'file', 'extensions:xlsx', 'max:'.self::MAX_FILE_KILOBYTES],
            'update_existing' => ['sometimes', 'boolean'],
        ];
    }

    /** Whether the items the store already has are updated from the file instead of left alone. */
    public function isUpdatingExisting(): bool
    {
        return $this->boolean('update_existing');
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required' => 'Pilih file Excel (.xlsx) dulu.',
            'file.file' => 'Pilih file Excel (.xlsx) dulu.',
            'file.extensions' => 'File harus berformat .xlsx (Excel). Pakai template Mass Insert barang.',
            'file.max' => 'File terlalu besar (maksimal 2 MB).',
        ];
    }

    public function filePath(): string
    {
        return $this->file('file')->getRealPath();
    }
}
