<?php

namespace App\Services;

use Carbon\CarbonInterface;

/**
 * The query to run on the old system's server to hand its sales to {@see LegacySalesStockService}: the server of the old
 * system and the one of this app cannot be reached at the same time, so the sales travel as a CSV file.
 *
 * The old `detail_transaksi` holds every line at least twice, hence the DISTINCT; only items of owner 1 (Mitra Utama)
 * are taken, and the quantity's decimal comma becomes a point. A line holds only the id of its unit, so the unit's name is
 * read from `satuans`.
 */
class LegacySalesExport
{
    private const MITRA_UTAMA_OWNER_ID = 1;

    public function sql(CarbonInterface $since): string
    {
        $owner = self::MITRA_UTAMA_OWNER_ID;
        $sinceText = $since->format('Y-m-d H:i:s');

        return <<<SQL
        SELECT t.tanggal, t.id AS transaksi_id, t.status_pembayaran,
               d.barangs_id AS barang_id, s.nama AS nama_satuan,
               REPLACE(d.jumlah, ',', '.') AS jumlah
        FROM (
            SELECT DISTINCT d0.transaksi_id, d0.barangs_id, d0.jumlah, d0.idsatuan
            FROM detail_transaksi d0
            JOIN transaksis t0 ON t0.id = d0.transaksi_id
            WHERE t0.tanggal >= '{$sinceText}'
        ) d
        JOIN transaksis t ON t.id = d.transaksi_id
        JOIN barangs b ON b.id = d.barangs_id AND b.owners_id = {$owner}
        LEFT JOIN satuans s ON s.id = d.idsatuan
        ORDER BY t.tanggal, t.id
        SQL;
    }
}
