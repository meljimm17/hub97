<?php

namespace App\Enums;

enum ReservationSource: string
{
    case Online = 'online';
    case Owner = 'owner';
    case WalkIn = 'walk_in';

    public function label(): string
    {
        return match ($this) {
            self::Online => 'Online',
            self::Owner => 'Owner',
            self::WalkIn => 'Walk-In',
        };
    }
}
