<?php

namespace App\Enums;

enum TabType: string
{
    case Table = 'table';
    case Counter = 'counter';

    public function label(): string
    {
        return match ($this) {
            self::Table => 'Table Tab',
            self::Counter => 'Counter Tab',
        };
    }
}
