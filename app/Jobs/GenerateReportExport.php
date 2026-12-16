<?php

namespace App\Jobs;

use App\Models\ReportExport;
use App\Services\ReportExportService;
use Generator;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Writes the file of one {@see ReportExport}. It is run with `->afterResponse()`, i.e. inside the web process
 * once the response is out, and never put on a queue: it holds the sheets as generators, which cannot be serialized.
 */
class GenerateReportExport
{
    use Dispatchable;

    /**
     * @param  array<string, Generator<int, list<string|float|null>, mixed, list<string|float|null>|null>>  $sheets
     */
    public function __construct(private readonly int $exportId, private readonly array $sheets) {}

    public function handle(ReportExportService $exports): void
    {
        $exports->generate($this->exportId, $this->sheets);
    }
}
