<?php

namespace App\Console\Commands;

use App\Models\Store;
use App\Services\LegacySalesStockService;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Takes what the old system sold after each product's opname off the store's stock; see {@see LegacySalesStockService}
 * for the rules. Without `--apply` it only writes the two report files, so it can be run as often as needed before the
 * final run.
 *
 * @phpstan-import-type Plan from LegacySalesStockService
 */
#[Signature('stock:apply-legacy-sales {file : CSV penjualan sistem lama (dibuat dari query stock:legacy-sales-export-sql)} {--store= : Kode toko} {--until= : Tanggal penjualan terakhir yang dikurangkan, Y-m-d (termasuk)} {--apply : Tulis ke stok; tanpa ini hanya laporan}')]
#[Description('Kurangi stok toko dengan penjualan sistem lama setelah opname tiap barang')]
class ApplyLegacySalesToStock extends Command
{
    public const REPORT_FILE = 'app/legacy-sales-report.csv';

    public const REVIEW_FILE = 'app/legacy-sales-review.csv';

    public function handle(LegacySalesStockService $service): int
    {
        $store = Store::query()->where('code', (string) $this->option('store'))->first();
        $until = $this->untilDate();

        if ($store === null || $until === null) {
            $this->error($store === null ? 'Toko tidak ditemukan: isi --store dengan kode toko.' : '--until harus berupa tanggal Y-m-d, misalnya 2026-11-29.');

            return self::FAILURE;
        }

        try {
            $plan = $store->run(fn (): array => $service->plan((string) $this->argument('file'), $until));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->writeReports($plan);
        $this->summarize($plan);

        if (! $this->option('apply')) {
            $this->info('Hanya laporan, stok belum diubah. Tambahkan --apply untuk menulis.');

            return self::SUCCESS;
        }

        $applicableCount = count(array_filter($plan['products'], fn (array $row): bool => ! $row['is_applied']));

        if (! $this->confirm("Kurangi stok {$applicableCount} barang di toko {$store->code}? Ini tidak bisa diulang untuk barang yang sama.", false)) {
            $this->warn('Dibatalkan, stok tidak diubah.');

            return self::FAILURE;
        }

        $this->info('Stok dikurangi untuk '.$store->run(fn (): int => $service->apply($plan)).' barang.');

        return self::SUCCESS;
    }

    private function untilDate(): ?CarbonImmutable
    {
        try {
            return CarbonImmutable::createFromFormat('!Y-m-d', (string) $this->option('until')) ?: null;
        } catch (InvalidFormatException) {
            return null;
        }
    }

    /**
     * @param  Plan  $plan
     */
    private function summarize(array $plan): void
    {
        $products = $plan['products'];
        $isNegative = fn (array $row): bool => str_starts_with($row['final_quantity'], '-');

        $this->table(['Hasil', 'Jumlah'], [
            ['Barang yang dikurangi', count(array_filter($products, fn (array $row): bool => ! $row['is_applied']))],
            ['Barang yang sudah pernah dikurangi (dilewati)', count(array_filter($products, fn (array $row): bool => $row['is_applied']))],
            ['Barang dengan stok akhir negatif', count(array_filter($products, $isNegative))],
            ['Baris penjualan perlu ditinjau', count($plan['review'])],
            ['Barang terjual tapi belum di-opname (stok tidak diubah)', count($plan['uncounted_skus'])],
            ['Baris di luar rentang waktu opname s/d '.$plan['until']->toDateString().' (diabaikan)', $plan['ignored_line_count']],
        ]);
        $this->line('Laporan: '.storage_path(self::REPORT_FILE));
        $this->line('Perlu ditinjau: '.storage_path(self::REVIEW_FILE));
    }

    /**
     * @param  Plan  $plan
     */
    private function writeReports(array $plan): void
    {
        $this->writeCsv(storage_path(self::REPORT_FILE), ['SKU', 'Nama', 'Opname', 'Mulai hitung', 'Qty opname', 'Terjual (sistem lama)', 'Stok sekarang', 'Stok akhir', 'Catatan'], array_map(fn (array $row): array => [
            $row['sku'], $row['name'], $row['opname_number'], $row['started_at'], $row['counted_quantity'], $row['sold_quantity'], $row['current_quantity'], $row['final_quantity'],
            match (true) {
                $row['is_applied'] => 'Sudah dikurangi sebelumnya',
                str_starts_with($row['final_quantity'], '-') => 'Stok akhir negatif',
                default => '',
            },
        ], $plan['products']));

        $uncountedRows = array_map(fn (string $sku, int $lineCount): array => [$sku, '', '', '', $lineCount, 'Terjual tapi belum di-opname, stok tidak diubah'], array_keys($plan['uncounted_skus']), $plan['uncounted_skus']);

        $this->writeCsv(storage_path(self::REVIEW_FILE), ['Barang', 'Nota', 'Tanggal', 'Satuan', 'Jumlah', 'Alasan'], [
            ...array_map(fn (array $row): array => array_values($row), $plan['review']),
            ...$uncountedRows,
        ]);
    }

    /**
     * @param  list<string>  $header
     * @param  list<list<mixed>>  $rows
     */
    private function writeCsv(string $path, array $header, array $rows): void
    {
        $file = fopen($path, 'w');

        fputcsv($file, $header, escape: '');

        foreach ($rows as $row) {
            fputcsv($file, $row, escape: '');
        }

        fclose($file);
    }
}
