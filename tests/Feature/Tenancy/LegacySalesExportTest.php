<?php

namespace Tests\Feature\Tenancy;

use App\Services\LegacyProductImporter;
use App\Services\LegacySalesExport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Runs the export query against a small copy of the old database layout, since it is the one piece that runs there.
 */
class LegacySalesExportTest extends TestCase
{
    private const LEGACY_DATABASE = 'legacy_test_sales_export';

    protected function setUp(): void
    {
        parent::setUp();

        DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `'.self::LEGACY_DATABASE.'`');
        DB::connection('mysql')->statement('CREATE DATABASE `'.self::LEGACY_DATABASE.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

        config(['database.connections.'.LegacyProductImporter::CONNECTION.'.database' => self::LEGACY_DATABASE]);
        DB::purge(LegacyProductImporter::CONNECTION);

        $legacy = DB::connection(LegacyProductImporter::CONNECTION);

        $legacy->statement('CREATE TABLE satuans (id INT PRIMARY KEY, nama VARCHAR(45))');
        $legacy->statement('CREATE TABLE barangs (id VARCHAR(45) PRIMARY KEY, owners_id INT)');
        $legacy->statement('CREATE TABLE transaksis (id VARCHAR(45) PRIMARY KEY, tanggal DATETIME, status_pembayaran VARCHAR(10))');
        $legacy->statement('CREATE TABLE detail_transaksi (barangs_id VARCHAR(45), transaksi_id VARCHAR(45), jumlah VARCHAR(45), idsatuan INT)');

        $legacy->table('satuans')->insert([['id' => 1, 'nama' => 'PCS'], ['id' => 2, 'nama' => 'DUS']]);
        $legacy->table('barangs')->insert([['id' => 'MU0001', 'owners_id' => 1], ['id' => 'CB0001', 'owners_id' => 2]]);
        $legacy->table('transaksis')->insert([
            ['id' => 'N1', 'tanggal' => '2026-11-16 10:00:00', 'status_pembayaran' => 'lunas'],
            ['id' => 'N2', 'tanggal' => '2026-11-18 10:00:00', 'status_pembayaran' => 'lunas'],
            ['id' => 'N3', 'tanggal' => '2026-11-19 10:00:00', 'status_pembayaran' => 'hutang'],
        ]);
        $legacy->table('detail_transaksi')->insert([
            ['barangs_id' => 'MU0001', 'transaksi_id' => 'N1', 'jumlah' => '9', 'idsatuan' => 1],
            ['barangs_id' => 'MU0001', 'transaksi_id' => 'N2', 'jumlah' => '2,5', 'idsatuan' => 1],
            ['barangs_id' => 'MU0001', 'transaksi_id' => 'N2', 'jumlah' => '2,5', 'idsatuan' => 1],
            ['barangs_id' => 'CB0001', 'transaksi_id' => 'N2', 'jumlah' => '4', 'idsatuan' => 1],
            ['barangs_id' => 'MU0001', 'transaksi_id' => 'N3', 'jumlah' => '1', 'idsatuan' => 2],
        ]);
    }

    protected function tearDown(): void
    {
        DB::purge(LegacyProductImporter::CONNECTION);
        DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `'.self::LEGACY_DATABASE.'`');

        parent::tearDown();
    }

    public function test_the_query_keeps_one_row_per_line_of_mitra_utama_items_since_the_given_moment(): void
    {
        $sql = (new LegacySalesExport)->sql(CarbonImmutable::parse('2026-11-17 00:00:00'));

        $rows = DB::connection(LegacyProductImporter::CONNECTION)->select($sql);

        $this->assertSame(
            [['N2', 'lunas', 'MU0001', 'PCS', '2.5'], ['N3', 'hutang', 'MU0001', 'DUS', '1']],
            array_map(fn (object $row): array => [$row->transaksi_id, $row->status_pembayaran, $row->barang_id, $row->nama_satuan, $row->jumlah], $rows),
        );
    }
}
