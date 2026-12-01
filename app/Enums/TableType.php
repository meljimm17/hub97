<?php

namespace App\Enums;

enum TableType: string
{
    case Standard = 'standard';
    case Vip = 'vip';

    public function label(): string
    {
        return match ($this) {
            self::Standard => 'Standard',
            self::Vip => 'VIP Room',
        };
    }

    public function defaultHourlyRate(): string
    {
        return match ($this) {
            self::Standard => '150.00',
            self::Vip => '250.00',
        };
    }
}
