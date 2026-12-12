<?php

namespace App\Models;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'tab_id',
    'round_no',
    'bucket_count',
    'bucket_discount',
    'status',
    'is_paid',
    'paid_at',
    'paid_method',
    'confirmed_at',
    'confirmed_by',
    'voided_at',
    'voided_by',
    'void_reason',
])]
class Order extends Model
{
    protected function casts(): array
    {
        return [
            'round_no' => 'integer',
            'bucket_count' => 'integer',
            'bucket_discount' => 'decimal:2',
            'status' => OrderStatus::class,
            'is_paid' => 'boolean',
            'paid_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    public function tab(): BelongsTo
    {
        return $this->belongsTo(Tab::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function subtotal(): float
    {
        $items = $this->relationLoaded('items') ? $this->items : $this->items()->get();

        return max(0.0, round((float) $items->sum('line_total') - (float) ($this->bucket_discount ?? 0), 2));
    }
}
