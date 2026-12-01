<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case Cash = 'cash';
    case Gcash = 'gcash';
    case BankTransfer = 'bank_transfer';
    case Qr = 'qr';

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'Cash',
            self::Gcash => 'GCash',
            self::BankTransfer => 'Bank Transfer',
            self::Qr => 'QR Payment',
        };
    }

    public function requiresReference(): bool
    {
        return $this !== self::Cash;
    }
}
