<?php

namespace App\Enums;

enum StockMovementType: string
{
    case InitialSeed = 'initial_seed';
    case OrderDeduction = 'order_deduction';
    case VoidRestore = 'void_restore';
    case Receiving = 'receiving';
    case Adjustment = 'adjustment';
    case SpotCheck = 'spot_check';

    public function label(): string
    {
        return match ($this) {
            self::InitialSeed => 'Opening Stock',
            self::OrderDeduction => 'POS Order Deduction',
            self::VoidRestore => 'Void Restock',
            self::Receiving => 'Supply Receiving',
            self::Adjustment => 'Owner Adjustment',
            self::SpotCheck => '1:00 AM Spot Check',
        };
    }
}
