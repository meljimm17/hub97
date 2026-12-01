<?php

namespace App\Models;

use App\Enums\ReceiptLineType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'receipt_id',
    'line_type',
    'description',
    'quantity',
    'unit_price',
    'amount',
])]
class ReceiptLine extends Model
{
    protected function casts(): array
    {
        return [
            'line_type' => ReceiptLineType::class,
            'quantity' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'amount' => 'decimal:2',
        ];
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Receipt::class);
    }
}
