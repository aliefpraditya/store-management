<?php

namespace App\Services;

use Generator;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Writes sheets of rows (see {@see SalesDetailSheetRows}, {@see StockReportSheetRows} and the other `*SheetRows`) as an xlsx file, one sheet each:
 * bold heading row held in place while scrolling, a bold row of totals at the end, columns of a width that suits their
 * heading, and amounts shown with thousands separators and two decimals, since a price is not rounded in this app. Rows
 * are written as they are read, so the rows of a year are never held at once.
 *
 * The widths go by the heading, not by what the column holds, because the rows are not known when the width has to be
 * set (it must come before the first row).
 */
class ReportWorkbook
{
    /** Widths by heading; a column with another heading (an amount) gets {@see self::AMOUNT_WIDTH}. */
    private const COLUMN_WIDTHS = [
        'Tanggal' => 12, 'Jam' => 8, 'No. nota' => 26, 'Pelanggan' => 22, 'Pengambilan' => 16, 'Barang' => 42, 'Satuan' => 10, 'Alasan' => 30,
        'Referensi pembayaran' => 36, 'No. retur' => 26, 'Nota asal' => 26, 'Penyelesaian' => 16, 'Metode pengembalian' => 20, 'Tanggal void' => 14, 'Tanggal nota' => 14,
        'SKU' => 16, 'Kategori' => 20, 'Merek' => 20, 'Terakhir terjual' => 18,
        'Supplier' => 30, 'Toko' => 30, 'No. pengeluaran' => 24, 'Sumber' => 16, 'Dibayar ke' => 24, 'Keterangan' => 40,
    ];

    private const AMOUNT_WIDTH = 16;

    private const NUMBER_FORMAT = '#,##0.00';

    /**
     * The file as a download. The rows are read and written one at a time inside the response, so a whole year costs
     * little memory; what it costs is time, which is why the limit of the script is lifted for it.
     *
     * @param  array<string, Generator<int, list<string|float|null>, mixed, list<string|float|null>|null>>  $sheets  See {@see self::write()}.
     */
    public function download(array $sheets, string $fileName): StreamedResponse
    {
        return response()->streamDownload(function () use ($sheets): void {
            if (function_exists('set_time_limit')) {
                set_time_limit(300);
            }

            $this->write($sheets, 'php://output');
        }, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * `<report> <store> <subject>.xlsx`. Characters a file name cannot hold (a store may well be named with a slash) are
     * dropped; a period is written with a dash, since "s/d" could not be written with its slash.
     */
    public function fileName(string $reportName, string $storeName, string $subject): string
    {
        $safeStoreName = trim(preg_replace('/\s+/', ' ', preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]+/', ' ', $storeName)));

        return "{$reportName} {$safeStoreName} {$subject}.xlsx";
    }

    /**
     * @param  array<string, Generator<int, list<string|float|null>, mixed, list<string|float|null>|null>>  $sheets  Sheet name => its rows: the heading row first, then the rows, and, returned, the row of totals that closes it (`null` for none).
     * @param  string  $path  Where the file is written, such as `php://output`.
     * @param  (callable(string, int): void)|null  $onRowWritten  Called after each row with the sheet's name and how many rows were written in all so far, for showing progress.
     */
    public function write(array $sheets, string $path, ?callable $onRowWritten = null): void
    {
        $rowsWritten = 0;
        $writer = new Writer;
        $writer->openToFile($path);

        $headingStyle = (new Style)->withFontBold(true)->withBackgroundColor(Color::rgb(229, 229, 229));
        $numberStyle = (new Style)->withFormat(self::NUMBER_FORMAT);
        $totalNumberStyle = $headingStyle->withFormat(self::NUMBER_FORMAT);
        $isFirstSheet = true;

        foreach ($sheets as $name => $rows) {
            $sheet = $isFirstSheet ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $isFirstSheet = false;

            $headings = $rows->current();

            $sheet->setName($name);
            $sheet->setSheetView((new SheetView)->withFreezeRow(2));

            foreach ($headings as $column => $heading) {
                $sheet->setColumnWidth((float) (self::COLUMN_WIDTHS[$heading] ?? self::AMOUNT_WIDTH), $column + 1);
            }

            $writer->addRow(Row::fromValuesWithStyle($headings, $headingStyle));
            $rows->next();
            $rowsWritten++;
            if ($onRowWritten !== null) {
                $onRowWritten($name, $rowsWritten);
            }

            while ($rows->valid()) {
                $writer->addRow(new Row(array_map(
                    fn (string|float|null $value): Cell => Cell::fromValue($value, is_float($value) ? $numberStyle : null),
                    $rows->current(),
                )));
                $rows->next();
                $rowsWritten++;
                if ($onRowWritten !== null) {
                    $onRowWritten($name, $rowsWritten);
                }
            }

            $totals = $rows->getReturn();

            if ($totals !== null) {
                $writer->addRow(new Row(array_map(
                    fn (string|float|null $value): Cell => Cell::fromValue($value, is_float($value) ? $totalNumberStyle : $headingStyle),
                    $totals,
                )));
            }
        }

        $writer->close();
    }
}
