<?php

namespace App\Console\Commands;

use App\Services\StockLedgerConsistencyService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

/**
 * Checks, in every active store, that the stock of each product in each warehouse equals what its ledger of movements adds up to
 * (see {@see StockLedgerConsistencyService}).
 *
 * @phpstan-import-type Mismatch from StockLedgerConsistencyService
 */
#[Signature('stock:check-ledger')]
#[Description('Periksa semua toko aktif: stok dan jumlah kemasan utuh tiap barang per gudang harus sama dengan jumlah buku stoknya (hanya melaporkan)')]
class CheckStockLedger extends ChecksEveryStore
{
    public function __construct(private readonly StockLedgerConsistencyService $consistency)
    {
        parent::__construct();
    }

    protected function mismatches(): array
    {
        return $this->consistency->mismatches();
    }

    protected function tableHeaders(): array
    {
        return ['SKU', 'Barang', 'Gudang', 'Stok', 'Buku stok', 'Selisih (buku - stok)', 'Kemasan utuh (stok)', 'Kemasan utuh (buku)'];
    }

    /**
     * @param  Mismatch  $mismatch
     */
    protected function tableRow(array $mismatch): array
    {
        return [$mismatch['product_sku'], $mismatch['product_name'], $mismatch['warehouse_name'], $mismatch['stock_quantity'], $mismatch['ledger_quantity'], $mismatch['difference'], (string) $mismatch['stock_packs'], (string) $mismatch['ledger_packs']];
    }

    protected function howToFix(): string
    {
        return 'cari tahu penyebabnya dulu, lalu samakan lewat stok opname.';
    }
}
