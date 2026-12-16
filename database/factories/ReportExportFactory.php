<?php

namespace Database\Factories;

use App\Enums\ReportExportStatus;
use App\Models\ReportExport;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A file that waits to be made.
 *
 * @extends Factory<ReportExport>
 */
class ReportExportFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => fake()->unique()->numberBetween(1000000, 9999999),
            'title' => 'Daftar Barang',
            'file_name' => 'Daftar Barang Toko 2026-12-16.xlsx',
            'status' => ReportExportStatus::Pending,
            'rows_written' => 0,
        ];
    }
}
