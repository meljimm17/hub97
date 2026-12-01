<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'reservation_id',
    'billiard_table_id',
    'shift_date',
    'slot_hour',
    'rate',
    'released_at',
])]
class ReservationSlot extends Model
{
    protected function casts(): array
    {
        return [
            'shift_date' => 'date',
            'slot_hour' => 'integer',
            'rate' => 'decimal:2',
            'released_at' => 'datetime',
        ];
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(BilliardTable::class, 'billiard_table_id');
    }
}
