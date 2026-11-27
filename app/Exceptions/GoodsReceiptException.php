<?php

namespace App\Exceptions;

use Exception;

/**
 * A goods receipt step that is not allowed right now. The message is safe to show to a warehouse clerk or an admin.
 */
class GoodsReceiptException extends Exception
{
    public static function containerNotReceivable(): self
    {
        return new self('Container ini belum berangkat atau pengirimannya sudah dibatalkan, jadi belum bisa diterima.');
    }

    public static function containerAlreadyReceived(string $receiptNumber): self
    {
        return new self("Container ini sudah punya penerimaan {$receiptNumber}. Batalkan penerimaan itu dulu bila perlu diulang.");
    }

    public static function warehouseNotUsable(): self
    {
        return new self('Pilih gudang jual yang aktif sebagai gudang tujuan.');
    }

    public static function arrivalBeforeDeparture(string $departureDate): self
    {
        return new self("Tanggal sampai tidak boleh sebelum tanggal berangkat pengiriman ({$departureDate}).");
    }

    public static function lineNotInContainer(): self
    {
        return new self('Ada baris yang bukan dari packing list container ini. Muat ulang layar lalu coba lagi.');
    }

    public static function overCounted(string $productName, string $shippedQuantity): self
    {
        return new self("Diterima ditambah rusak untuk {$productName} melebihi jumlah di packing list ({$shippedQuantity}).");
    }

    public static function notEditable(): self
    {
        return new self('Penerimaan ini sudah diajukan atau selesai, jadi jumlahnya tidak bisa diubah lagi.');
    }

    public static function notSubmittable(): self
    {
        return new self('Hanya penerimaan draft yang bisa diajukan.');
    }

    public static function nothingCounted(): self
    {
        return new self('Belum ada barang yang diterima atau rusak. Isi hasil pengecekan dulu, atau batalkan penerimaan ini bila container tidak datang.');
    }

    public static function notReceivable(): self
    {
        return new self('Hanya penerimaan yang sudah diajukan yang bisa disetujui.');
    }

    public static function notReopenable(): self
    {
        return new self('Hanya penerimaan yang sudah diajukan yang bisa dikembalikan ke draft.');
    }

    public static function notCancellable(): self
    {
        return new self('Penerimaan ini sudah dibatalkan.');
    }

    public static function stockAlreadyUsed(string $productName): self
    {
        return new self("Penerimaan tidak bisa dibatalkan: sebagian {$productName} dari penerimaan ini sudah terjual atau berpindah. Koreksi lewat opname.");
    }

    public static function receiptIdInUse(): self
    {
        return new self('Penerimaan ini sudah dibuat oleh orang lain. Muat ulang layar lalu coba lagi.');
    }
}
