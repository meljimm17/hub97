<?php

namespace App\Enums;

enum KitchenStatus: string
{
    case Preparing = 'preparing';
    case Served = 'served';

    public function label(): string
    {
        return match ($this) {
            self::Preparing => 'Preparing',
            self::Served => 'Served',
        };
    }
}
