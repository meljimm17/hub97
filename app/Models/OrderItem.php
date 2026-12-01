<?php

namespace App\Models;

use App\Enums\KitchenStatus;
use App\Enums\Station;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'order_id',
    'menu_item_id',
    'name',
    'station',
    'unit_price',
    'quantity',
    'line_total',
    'kitchen_status',
    'served_at',
    'notes',
])]
class OrderItem extends Model
{
    protected function casts(): array
    {
        return [
            'station' => Station::class,
            'unit_price' => 'decimal:2',
            'quantity' => 'integer',
            'line_total' => 'decimal:2',
            'kitchen_status' => KitchenStatus::class,
            'served_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }
}
