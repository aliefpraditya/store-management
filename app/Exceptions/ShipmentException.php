<?php

namespace App\Exceptions;

use Exception;

/**
 * A shipment step that is not allowed right now. The message is safe to show to an admin.
 */
class ShipmentException extends Exception
{
    public static function notEditable(): self
    {
        return new self('Pengiriman ini sudah berangkat atau dibatalkan, jadi tidak bisa diubah lagi.');
    }

    public static function carrierInactive(): self
    {
        return new self('Ekspedisi ini sudah dinonaktifkan. Pilih ekspedisi lain.');
    }

    public static function purchaseNotAvailable(string $purchaseNumber): self
    {
        return new self("Nota {$purchaseNumber} tidak bisa dimuat: notanya harus sudah dikonfirmasi (berstatus Dipesan, boleh belum dibayar) dan belum masuk pengiriman lain.");
    }

    public static function itemNotInShipment(): self
    {
        return new self('Ada baris packing list yang barangnya bukan dari nota di pengiriman ini. Muat ulang layar lalu coba lagi.');
    }

    public static function overAllocated(string $productName, string $ordered): self
    {
        return new self("Jumlah {$productName} di packing list melebihi jumlah di nota ({$ordered}).");
    }

    public static function freightOverContainerTotal(string $container): self
    {
        return new self('Ongkir barang di '.self::containerName($container).' melebihi total ongkirnya. Betulkan ongkir barangnya atau total ongkirnya.');
    }

    public static function freightTotalMissing(string $container): self
    {
        return new self('Isi total ongkir '.self::containerName($container).'.');
    }

    private static function containerName(string $container): string
    {
        return $container === '' ? 'kontainer tanpa nomor' : "kontainer {$container}";
    }

    public static function purchaseWithoutGoods(string $purchaseNumber): self
    {
        return new self("Nota {$purchaseNumber} belum punya barang di packing list. Isi dulu, atau keluarkan nota ini dari pengiriman.");
    }

    public static function withoutContainers(): self
    {
        return new self('Isi packing list dulu: belum ada barang yang dimuat.');
    }

    public static function shipmentIdInUse(): self
    {
        return new self('Pengiriman ini sudah dibuat oleh orang lain. Muat ulang layar lalu coba lagi.');
    }

    public static function tooManyAttachments(int $maximum): self
    {
        return new self("Satu pengiriman paling banyak punya {$maximum} file.");
    }

    public static function attachmentsLocked(): self
    {
        return new self('Pengiriman yang dibatalkan tidak bisa diubah file-nya.');
    }

    public static function notCancellable(): self
    {
        return new self('Hanya pengiriman yang belum berangkat yang bisa dibatalkan.');
    }
}
