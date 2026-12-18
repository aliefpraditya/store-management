<?php

namespace App\Console\Commands;

use App\Services\StockLayerConsistencyService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

/**
 * Checks, in every active store, that the stock of each product in each warehouse equals what its FIFO layers hold (see
 * {@see StockLayerConsistencyService}).
 *
 * @phpstan-import-type Mismatch from StockLayerConsistencyService
 */
#[Signature('stock:check-layers')]
#[Description('Periksa semua toko aktif: stok tiap barang per gudang harus sama dengan jumlah sisa layer FIFO-nya (hanya melaporkan)')]
class CheckStockLayers extends ChecksEveryStore
{
    public function __construct(private readonly StockLayerConsistencyService $consistency)
    {
        parent::__construct();
    }

    protected function mismatches(): array
    {
        return $this->consistency->mismatches();
    }

    protected function tableHeaders(): array
    {
        return ['SKU', 'Barang', 'Gudang', 'Stok', 'Layer', 'Selisih (layer - stok)'];
    }

    /**
     * @param  Mismatch  $mismatch
     */
    protected function tableRow(array $mismatch): array
    {
        return [$mismatch['product_sku'], $mismatch['product_name'], $mismatch['warehouse_name'], $mismatch['stock_quantity'], $mismatch['layer_quantity'], $mismatch['difference']];
    }

    protected function howToFix(): string
    {
        return 'samakan lewat stok opname.';
    }
}
