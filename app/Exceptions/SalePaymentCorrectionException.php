<?php

namespace App\Exceptions;

use Exception;

/**
 * Changing the payment method of a receipt that is not allowed right now. The message is safe to show to the person
 * using the tool.
 */
class SalePaymentCorrectionException extends Exception
{
    public static function notCompleted(string $statusLabel): self
    {
        return new self("Nota ini berstatus {$statusLabel}, jadi metode bayarnya tidak bisa diubah.");
    }

    /**
     * COD, return credit and an order deposit each have their own flow (settlement, exchange, order), which a change of
     * method here would leave out of step.
     */
    public static function notOnlyMoneyPayments(): self
    {
        return new self('Nota ini memakai COD, kredit retur, atau uang muka inden. Metode bayarnya tidak bisa diubah di sini.');
    }

    public static function dayClosed(string $date): self
    {
        return new self("Hari {$date} sudah ditutup, jadi angkanya tidak boleh berubah. Buka kembali tutup hari lebih dulu.");
    }

    public static function shiftNotOpen(): self
    {
        return new self('Shift kasir nota ini sudah dihitung uangnya. Mengubah dari atau ke tunai membuat hitungan kas shift itu salah.');
    }

    public static function paidWithChange(): self
    {
        return new self('Pembayaran tunai nota ini ada kembaliannya, jadi tidak bisa dipindah ke metode lain.');
    }

    public static function sameMethod(): self
    {
        return new self('Metode barunya sama dengan metode sekarang.');
    }

    public static function methodNotAllowed(): self
    {
        return new self('Metode bayar baru harus salah satu dari Tunai, Transfer, QRIS, atau EDC.');
    }

    public static function paymentNotFound(): self
    {
        return new self('Pembayaran itu tidak ada di nota ini. Muat ulang halaman lalu coba lagi.');
    }
}
