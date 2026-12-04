<?php

namespace App\Exceptions;

use Exception;

/**
 * A transfer step that is not allowed right now. The message is safe to show to an admin or a warehouse clerk.
 */
class StockTransferException extends Exception
{
    public static function noItems(): self
    {
        return new self('Pilih minimal satu barang yang dikirim.');
    }

    public static function sameStore(): self
    {
        return new self('Toko tujuan harus toko lain.');
    }

    public static function destinationNotActive(string $storeName): self
    {
        return new self("{$storeName} sedang tidak aktif, jadi belum bisa menerima transfer.");
    }

    public static function productUnavailable(string $productName): self
    {
        return new self("{$productName} tidak tersedia (nonaktif atau sudah dihapus).");
    }

    public static function unitNotOfProduct(string $productName): self
    {
        return new self("Satuan yang dipilih bukan satuan {$productName}.");
    }

    public static function unitNotConfirmed(string $productName, string $unitCode): self
    {
        return new self("Satuan {$unitCode} untuk {$productName} belum dikonfirmasi isinya, jadi belum bisa dipakai. Minta admin memperbaikinya di data barang.");
    }

    public static function wholePacksOnly(string $productName, string $unitCode): self
    {
        return new self("{$productName} dalam satuan {$unitCode} harus bilangan bulat, karena kemasannya tidak bisa dipotong.");
    }

    public static function duplicateProduct(string $productName): self
    {
        return new self("{$productName} dipilih lebih dari sekali. Gabungkan jadi satu baris.");
    }

    public static function insufficientStock(string $productName, string $availableText): self
    {
        return new self("Stok {$productName} tidak cukup untuk dikirim, tersedia {$availableText}.");
    }

    public static function noWarehouse(): self
    {
        return new self('Toko ini belum punya gudang jual yang aktif.');
    }

    public static function notYourTransfer(): self
    {
        return new self('Transfer ini bukan milik toko ini.');
    }

    public static function wrongStatus(string $statusLabel): self
    {
        return new self("Transfer ini sudah berstatus {$statusLabel}, jadi langkah itu tidak bisa dilakukan.");
    }

    public static function stepInProgress(): self
    {
        return new self('Transfer ini sedang diproses oleh langkah lain. Muat ulang halaman, lalu lanjutkan bila masih tertahan.');
    }

    public static function nothingToContinue(): self
    {
        return new self('Transfer ini tidak punya langkah yang tertahan.');
    }

    public static function pickProductForEveryLine(): self
    {
        return new self('Pilih barang di toko ini untuk setiap baris sebelum menerima.');
    }

    public static function differentBaseUnit(string $sentName, string $pickedName, string $sentUnitCode, string $pickedUnitCode): self
    {
        return new self("{$pickedName} memakai satuan dasar {$pickedUnitCode}, sedangkan {$sentName} dikirim dalam satuan dasar {$sentUnitCode}. Pilih barang dengan satuan dasar yang sama.");
    }

    public static function varianceNeedsNote(string $productName): self
    {
        return new self("Jumlah {$productName} berbeda dari yang dikirim. Isi catatan selisihnya.");
    }

    public static function cancelNeedsReason(): self
    {
        return new self('Isi alasan pembatalan.');
    }
}
