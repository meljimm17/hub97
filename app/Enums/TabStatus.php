<?php

namespace App\Enums;

enum TabStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
    case Void = 'void';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Closed => 'Paid & Closed',
            self::Void => 'Void',
        };
    }
}
