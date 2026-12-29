<?php

namespace App\Services;

use App\Enums\ProductImportColumn;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Unit;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Writes the item import template: the sheet `Barang` to fill in (headings only, so nothing left over is imported by
 * mistake), `Petunjuk` with what each column means and examples, and `Referensi` with the units, categories and brands the
 * store has now, since a unit must exist before an item can use it.
 */
class ProductImportTemplate
{
    public const FILE_NAME = 'Template Mass Insert Barang.xlsx';

    private const ITEM_SHEET = 'Barang';

    /**
     * What `Petunjuk` shows as examples, in the order of the columns: a one-unit item, and an item with a second unit (its
     * purchase price left empty, so the DUS costs 12 × 4.000).
     *
     * @var list<array<string, string>>
     */
    private const EXAMPLE_ROWS = [
        ['sku' => 'MU0001', 'name' => 'Kuas Cat 2 Inci', 'category' => 'Alat Cat', 'brand' => 'Kuas Pro', 'barcode' => '', 'min_stock' => '5', 'status' => 'Aktif', 'unit' => 'PCS', 'conversion_factor' => '', 'cost_price' => '6000', 'selling_price' => '10000', 'is_sellable' => 'Ya'],
        ['sku' => 'MU0002', 'name' => 'Lakban Bening', 'category' => 'Perekat', 'brand' => '', 'barcode' => '8991234567890', 'min_stock' => '', 'status' => '', 'unit' => 'PCS', 'conversion_factor' => '', 'cost_price' => '4000', 'selling_price' => '6500', 'is_sellable' => ''],
        ['sku' => 'MU0002', 'name' => '', 'category' => '', 'brand' => '', 'barcode' => '', 'min_stock' => '', 'status' => '', 'unit' => 'DUS', 'conversion_factor' => '12', 'cost_price' => '', 'selling_price' => '72000', 'is_sellable' => ''],
    ];

    private const RULES = [
        'Isi sheet Barang mulai baris 2. Baris pertama (judul kolom) jangan diubah atau dihapus. Satu file paling banyak %s baris.',
        'Satu baris = satu satuan sebuah barang. Barang dengan satu satuan cukup satu baris.',
        'Barang yang punya beberapa satuan memakai beberapa baris dengan SKU yang sama. Baris pertama adalah satuan dasar dan memuat data barang; baris berikutnya cukup SKU, Satuan, Konversi, harga dan Dijual.',
        'SKU yang sudah ada di toko ini dilewati dan tidak diubah. Mengirim file yang sama dua kali aman.',
        'Satuan harus sudah terdaftar (sheet Referensi). Kategori dan merek yang belum ada dibuat otomatis.',
        'Angka ditulis biasa: 12500 atau 12,5. Jangan pakai titik ribuan atau tulisan Rp.',
        'Barang yang ada masalah di salah satu barisnya tidak dimasukkan sama sekali; barang lain tetap masuk. Perbaiki barisnya lalu kirim file lagi.',
        'Stok tidak ikut Mass Insert. Stok awal diisi lewat Stok Opname.',
    ];

    /**
     * @param  string  $path  Where the file is written, such as `php://output`.
     */
    public function write(string $path): void
    {
        $writer = new Writer;
        $writer->openToFile($path);

        $headingStyle = (new Style)->withFontBold(true)->withBackgroundColor(Color::rgb(229, 229, 229));
        $boldStyle = (new Style)->withFontBold(true);

        $this->writeItemSheet($writer, $headingStyle);
        $this->writeInstructionsSheet($writer, $headingStyle, $boldStyle);
        $this->writeReferenceSheet($writer, $headingStyle);

        $writer->close();
    }

    private function writeItemSheet(Writer $writer, Style $headingStyle): void
    {
        $sheet = $writer->getCurrentSheet();
        $sheet->setName(self::ITEM_SHEET);
        $sheet->setSheetView((new SheetView)->withFreezeRow(2));

        foreach (ProductImportColumn::cases() as $index => $column) {
            $sheet->setColumnWidth((float) $column->width(), $index + 1);
        }

        $writer->addRow(Row::fromValuesWithStyle(array_map(fn (ProductImportColumn $column): string => $column->heading(), ProductImportColumn::cases()), $headingStyle));
    }

    private function writeInstructionsSheet(Writer $writer, Style $headingStyle, Style $boldStyle): void
    {
        $sheet = $writer->addNewSheetAndMakeItCurrent();
        $sheet->setName('Petunjuk');
        $sheet->setColumnWidth(24, 1);
        $sheet->setColumnWidth(12, 2);
        $sheet->setColumnWidth(110, 3);

        $writer->addRow(Row::fromValuesWithStyle(['Cara mengisi'], $boldStyle));

        $rowLimit = number_format(ProductImportReader::MAX_ROWS, 0, ',', '.');

        foreach (self::RULES as $number => $rule) {
            $writer->addRow(Row::fromValues([$number + 1, '', sprintf($rule, $rowLimit)]));
        }

        $writer->addRow(Row::fromValues(['']));
        $writer->addRow(Row::fromValuesWithStyle(['Kolom', 'Wajib', 'Isi'], $headingStyle));

        foreach (ProductImportColumn::cases() as $column) {
            $writer->addRow(Row::fromValues([$column->label(), $column->isRequired() ? 'Ya' : '', $column->description()]));
        }

        $writer->addRow(Row::fromValues(['']));
        $writer->addRow(Row::fromValuesWithStyle(['Contoh (tulis di sheet Barang)'], $boldStyle));
        $writer->addRow(Row::fromValuesWithStyle(array_map(fn (ProductImportColumn $column): string => $column->label(), ProductImportColumn::cases()), $headingStyle));

        foreach (self::EXAMPLE_ROWS as $example) {
            $writer->addRow(Row::fromValues(array_map(fn (ProductImportColumn $column): string => $example[$column->value], ProductImportColumn::cases())));
        }
    }

    private function writeReferenceSheet(Writer $writer, Style $headingStyle): void
    {
        $sheet = $writer->addNewSheetAndMakeItCurrent();
        $sheet->setName('Referensi');

        foreach ([16, 24, 28, 28] as $index => $width) {
            $sheet->setColumnWidth((float) $width, $index + 1);
        }

        $units = Unit::query()->orderBy('code')->get(['code', 'name']);
        $categories = Category::query()->orderBy('name')->pluck('name');
        $brands = Brand::query()->orderBy('name')->pluck('name');

        $writer->addRow(Row::fromValuesWithStyle(['Kode Satuan', 'Nama Satuan', 'Kategori yang ada', 'Merek yang ada'], $headingStyle));

        $rowCount = max($units->count(), $categories->count(), $brands->count());

        for ($index = 0; $index < $rowCount; $index++) {
            $writer->addRow(Row::fromValues([
                $units->get($index)?->code ?? '',
                $units->get($index)?->name ?? '',
                $categories->get($index, ''),
                $brands->get($index, ''),
            ]));
        }
    }
}
