<?php

namespace App\Enums;

enum StockMovementType: string
{
    case OpeningBalance = 'opening_balance';
    case Sale = 'sale';
    case SaleVoid = 'sale_void';
    case SaleReturn = 'sale_return';
    case OpnameAdjustment = 'opname_adjustment';
    case LegacySale = 'legacy_sale';
    case TransferOut = 'transfer_out';
    case TransferIn = 'transfer_in';
    case TransferCancel = 'transfer_cancel';

    public function label(): string
    {
        return match ($this) {
            self::OpeningBalance => 'Stok awal',
            self::Sale => 'Penjualan',
            self::SaleVoid => 'Void nota',
            self::SaleReturn => 'Retur',
            self::OpnameAdjustment => 'Opname',
            self::LegacySale => 'Penjualan sistem lama',
            self::TransferOut => 'Transfer keluar',
            self::TransferIn => 'Transfer masuk',
            self::TransferCancel => 'Transfer dibatalkan',
        };
    }
}
