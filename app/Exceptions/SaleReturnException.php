<?php

namespace App\Exceptions;

use Exception;

/**
 * A return step that is not allowed right now. The message is safe to show to a cashier or admin.
 */
class SaleReturnException extends Exception
{
    public static function saleNotCompleted(): self
    {
        return new self('Retur hanya bisa dibuat dari nota yang selesai, bukan nota void.');
    }

    public static function noItems(): self
    {
        return new self('Pilih minimal satu barang yang diretur.');
    }

    public static function lineNotOnSale(): self
    {
        return new self('Ada barang yang tidak ada di nota ini.');
    }

    /**
     * Paint that was mixed to a colour cannot be sold again, so it is not taken back.
     */
    public static function tintedPaintCannotBeReturned(string $productName): self
    {
        return new self("{$productName} adalah cat tinting yang sudah dicampur, jadi tidak bisa diretur.");
    }

    public static function exceedsReturnable(string $productName, string $remainingText): self
    {
        return new self("{$productName} melebihi yang masih bisa diretur, sisa {$remainingText}.");
    }

    public static function refundAccountMissing(): self
    {
        return new self('Isi rekening penerima untuk pengembalian uang non tunai.');
    }

    public static function refundAccountMissingAfterRepricing(): self
    {
        return new self('Harga barang pengganti berubah sehingga ada uang yang harus dikembalikan, tetapi rekening penerima belum diisi. Tolak retur ini, lalu minta kasir mengajukannya lagi.');
    }

    public static function exchangePaymentsNoLongerNeeded(): self
    {
        return new self('Harga barang pengganti berubah sehingga pembayaran tambahan pelanggan tidak diperlukan lagi. Tolak retur ini, lalu minta kasir mengajukannya lagi.');
    }

    public static function returnIdInUse(): self
    {
        return new self('Pengajuan retur ini sudah tercatat untuk orang atau nota lain. Muat ulang layar lalu coba lagi.');
    }

    public static function shiftNotOpen(): self
    {
        return new self('Buka shift dulu untuk membuat retur. '.ShiftException::AWAITING_REVIEW_HINT);
    }

    /**
     * @param  list<string>  $productNames
     */
    public static function goodsBeingInspected(array $productNames): self
    {
        return new self('Retur belum bisa disetujui: '.implode(', ', $productNames).' sedang diperiksa di opname gudang retur. Selesaikan atau batalkan pemeriksaannya dulu, supaya barang yang baru masuk tidak ikut terbaca sebagai selisih.');
    }

    public static function noReturnsWarehouse(): self
    {
        return new self('Gudang retur untuk gudang nota ini belum ada di toko. Hubungi Admin.');
    }

    /**
     * A problem with the replacement goods or their payment, in the words of the sale.
     */
    public static function fromSale(SaleException $exception): self
    {
        return new self($exception->getMessage(), previous: $exception);
    }

    public static function wrongStatus(string $action, string $statusLabel): self
    {
        return new self("Retur berstatus {$statusLabel}, jadi tidak bisa {$action}.");
    }
}
