<?php

namespace App\Enums;

enum SessionStatus: string
{
    case Active = 'active';
    case Stopped = 'stopped';
    case Billed = 'billed';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Playing',
            self::Stopped => 'Stopped · Unbilled',
            self::Billed => 'Billed',
        };
    }
}
