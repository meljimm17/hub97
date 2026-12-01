<?php

namespace App\Enums;

enum ReceiptLineType: string
{
    case TableSegment = 'table_segment';
    case Fnb = 'fnb';
    case Prepayment = 'prepayment';

    public function label(): string
    {
        return match ($this) {
            self::TableSegment => 'Billiard Table',
            self::Fnb => 'Food & Beverage',
            self::Prepayment => 'Reservation Prepayment',
        };
    }
}
