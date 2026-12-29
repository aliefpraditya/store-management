<?php

namespace App\Enums;

use Illuminate\Support\Str;

/**
 * The columns of the item import sheet, in the order the template has them. The template, the reader and the
 * instructions sheet all go by this list, so a column is renamed or added in one place.
 *
 * One row is one unit of an item. The item columns (see {@see self::isItemLevel()}) are filled on the first row of a
 * SKU, which is the base unit; further rows of the same SKU only add a unit.
 */
enum ProductImportColumn: string
{
    case Sku = 'sku';
    case Name = 'name';
    case Category = 'category';
    case Brand = 'brand';
    case Barcode = 'barcode';
    case MinStock = 'min_stock';
    case Status = 'status';
    case Unit = 'unit';
    case ConversionFactor = 'conversion_factor';
    case CostPrice = 'cost_price';
    case SellingPrice = 'selling_price';
    case IsSellable = 'is_sellable';

    public function label(): string
    {
        return match ($this) {
            self::Sku => 'SKU',
            self::Name => 'Nama',
            self::Category => 'Kategori',
            self::Brand => 'Merek',
            self::Barcode => 'Barcode',
            self::MinStock => 'Stok Min',
            self::Status => 'Status',
            self::Unit => 'Satuan',
            self::ConversionFactor => 'Konversi',
            self::CostPrice => 'Modal',
            self::SellingPrice => 'Harga Jual',
            self::IsSellable => 'Dijual',
        };
    }

    /**
     * The heading as the template shows it: a required column carries an asterisk.
     */
    public function heading(): string
    {
        return $this->isRequired() ? "{$this->label()} *" : $this->label();
    }

    /**
     * Required columns must exist in the file and be filled (an item column only on the first row of its SKU).
     */
    public function isRequired(): bool
    {
        return match ($this) {
            self::Sku, self::Name, self::Category, self::Unit => true,
            default => false,
        };
    }

    /**
     * An item column describes the item as a whole, so it is read from the first row of a SKU only.
     */
    public function isItemLevel(): bool
    {
        return match ($this) {
            self::Name, self::Category, self::Brand, self::Barcode, self::MinStock, self::Status => true,
            default => false,
        };
    }

    public function width(): int
    {
        return match ($this) {
            self::Name => 40,
            self::Category, self::Brand => 22,
            self::Sku, self::Barcode, self::ConversionFactor => 20,
            default => 16,
        };
    }

    /**
     * What the instructions sheet says about the column.
     */
    public function description(): string
    {
        return match ($this) {
            self::Sku => 'Kode unik barang di toko ini (maks. 64 karakter). Barang yang SKU-nya sudah ada dilewati, kecuali Mass Insert diminta memperbarui barang yang sudah ada.',
            self::Name => 'Nama barang (maks. 255 karakter). Isi di baris pertama tiap SKU.',
            self::Category => 'Nama kategori. Kategori yang belum ada dibuat otomatis, jadi periksa ejaannya. Isi di baris pertama tiap SKU.',
            self::Brand => 'Nama merek, boleh kosong. Merek yang belum ada dibuat otomatis. Isi di baris pertama tiap SKU.',
            self::Barcode => 'Barcode kemasan, boleh kosong (kasir lalu memindai SKU). Format kolom sebagai Teks bila barcode diawali angka 0.',
            self::MinStock => 'Batas stok minimum dalam satuan dasar. Kosong = 0.',
            self::Status => 'Aktif atau Nonaktif. Kosong = Aktif.',
            self::Unit => 'Kode satuan yang sudah terdaftar (lihat sheet Referensi). Baris pertama tiap SKU adalah satuan dasar.',
            self::ConversionFactor => 'Isi 1 satuan ini dalam satuan dasar. Kosong di satuan dasar; wajib di satuan tambahan, mis. 12 untuk DUS isi 12 PCS.',
            self::CostPrice => 'Modal per satuan ini. Kosong = 0; di satuan tambahan kosong berarti modal satuan dasar × isi.',
            self::SellingPrice => 'Harga jual per satuan ini. Wajib untuk satuan yang dijual. Angka biasa tanpa titik ribuan dan tanpa Rp.',
            self::IsSellable => 'Ya atau Tidak. Kosong = Ya. Satuan "Tidak" hanya untuk beli/hitung stok, tidak muncul di kasir.',
        };
    }

    /**
     * The column a heading of the uploaded file stands for, whatever its letter case, spacing or asterisk, or null for a heading
     * that is not one of the template's. Files filled in from an older template head the modal column "Harga Beli".
     */
    public static function fromHeading(string $heading): ?self
    {
        $normalized = self::normalizeHeading($heading);

        if ($normalized === 'harga beli') {
            return self::CostPrice;
        }

        foreach (self::cases() as $column) {
            if (self::normalizeHeading($column->label()) === $normalized) {
                return $column;
            }
        }

        return null;
    }

    private static function normalizeHeading(string $heading): string
    {
        return Str::lower(trim(preg_replace('/\s+/', ' ', str_replace('*', '', $heading))));
    }
}
