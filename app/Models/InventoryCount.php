<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'shift_date',
    'inventory_item_id',
    'expected_qty',
    'counted_qty',
    'variance',
    'counted_by',
])]
class InventoryCount extends Model
{
    protected function casts(): array
    {
        return [
            'shift_date' => 'date',
            'expected_qty' => 'decimal:3',
            'counted_qty' => 'decimal:3',
            'variance' => 'decimal:3',
        ];
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }

    public function counter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counted_by');
    }
}
