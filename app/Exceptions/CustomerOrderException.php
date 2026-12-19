<?php

namespace App\Exceptions;

use Exception;

/**
 * A step on a customer order that is not allowed right now. The message is safe to show to a cashier or admin.
 */
class CustomerOrderException extends Exception
{
    public static function shiftNotOpen(): self
    {
        return new self('Buka shift dulu sebelum mencatat pesanan. '.ShiftException::AWAITING_REVIEW_HINT);
    }

    public static function orderIdInUse(): self
    {
        return new self('Kode pesanan ini sudah dipakai transaksi lain. Muat ulang halaman lalu coba lagi.');
    }

    public static function depositMoreThanTotal(): self
    {
        return new self('Uang muka tidak boleh lebih besar dari total pesanan.');
    }

    public static function alreadyFinished(string $statusLabel): self
    {
        return new self("Pesanan ini berstatus {$statusLabel}, jadi tidak bisa diproses lagi. Muat ulang daftar pesanan.");
    }

    public static function notReadyToCollect(string $statusLabel): self
    {
        return new self("Pesanan ini berstatus {$statusLabel}, jadi barangnya tidak bisa diambil lagi. Muat ulang daftar pesanan.");
    }

    public static function nothingReadyYet(): self
    {
        return new self('Belum ada barang pesanan ini yang siap diambil.');
    }

    public static function pickupMoreThanReady(string $productName, string $readyText): self
    {
        return new self("Barang {$productName} yang siap diambil hanya {$readyText}. Muat ulang daftar pesanan lalu pilih lagi.");
    }

    public static function pickupLineUnknown(): self
    {
        return new self('Ada barang yang dipilih bukan bagian dari pesanan ini. Muat ulang daftar pesanan lalu coba lagi.');
    }

    public static function shiftNeededForRefund(): self
    {
        return new self('Pesanan ini sudah menerima uang muka. Buka shift dulu untuk mengembalikannya. '.ShiftException::AWAITING_REVIEW_HINT);
    }

    public static function refundAccountNeeded(): self
    {
        return new self('Uang muka dibayar non tunai. Isi rekening penerima pengembaliannya.');
    }

    public static function dayClosed(string $dateText): self
    {
        return new self("Hari {$dateText} sudah ditutup, jadi uang muka belum bisa dikembalikan hari ini. Minta Super Admin membuka kembali hari itu.");
    }
}
