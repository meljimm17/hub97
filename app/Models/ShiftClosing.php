<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'shift_date',
    'table_sales',
    'fnb_sales',
    'cash_total',
    'gcash_total',
    'bank_transfer_total',
    'qr_total',
    'prepayments_applied',
    'closed_by',
    'closed_at',
    'notes',
])]
class ShiftClosing extends Model
{
    protected function casts(): array
    {
        return [
            'shift_date' => 'date',
            'table_sales' => 'decimal:2',
            'fnb_sales' => 'decimal:2',
            'cash_total' => 'decimal:2',
            'gcash_total' => 'decimal:2',
            'bank_transfer_total' => 'decimal:2',
            'qr_total' => 'decimal:2',
            'prepayments_applied' => 'decimal:2',
            'closed_at' => 'datetime',
        ];
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
