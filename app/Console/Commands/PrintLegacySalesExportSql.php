<?php

namespace App\Console\Commands;

use App\Models\Store;
use App\Services\LegacyOpnameBaselines;
use App\Services\LegacySalesExport;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Prints the query that exports the old system's sales, starting the day before the earliest opname so no sale after
 * a count is missed. Run it here, paste the query on the old system's server and export the result as CSV with a header row.
 */
#[Signature('stock:legacy-sales-export-sql {--store= : Kode toko}')]
#[Description('Cetak query ekspor penjualan sistem lama untuk dijalankan di server lama')]
class PrintLegacySalesExportSql extends Command
{
    public function handle(LegacyOpnameBaselines $baselines, LegacySalesExport $export): int
    {
        $store = Store::query()->where('code', (string) $this->option('store'))->first();

        if ($store === null) {
            $this->error('Toko tidak ditemukan: isi --store dengan kode toko.');

            return self::FAILURE;
        }

        $earliestStart = $store->run(fn () => $baselines->earliestStart());

        if ($earliestStart === null) {
            $this->error('Belum ada opname yang diposting di toko ini, tidak ada yang perlu dikurangi.');

            return self::FAILURE;
        }

        $this->line($export->sql($earliestStart->subDay()->startOfDay()));

        return self::SUCCESS;
    }
}
