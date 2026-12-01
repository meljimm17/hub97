<?php

namespace App\Enums;

enum UserRole: string
{
    case Owner = 'owner';
    case Cashier = 'cashier';
    case KitchenChief = 'kitchen_chief';

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Owner',
            self::Cashier => 'Cashier / Barista',
            self::KitchenChief => 'Kitchen Chief',
        };
    }

    /**
     * Named route of the role's home screen after login.
     */
    public function homeRoute(): string
    {
        return match ($this) {
            self::Owner => 'owner.dashboard',
            self::Cashier => 'cashier.pos',
            self::KitchenChief => 'kitchen.display',
        };
    }
}
