<?php

namespace App\Enums;

enum WaitingListStatus: string
{
    case Waiting = 'waiting';
    case Seated = 'seated';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'Waiting',
            self::Seated => 'Seated',
            self::Cancelled => 'Cancelled',
        };
    }
}
