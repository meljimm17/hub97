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
    'prepared_at',
    'served_at',
    'picked_up_at',
    'notes',
    'customizations',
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
            'prepared_at' => 'datetime',
            'served_at' => 'datetime',
            'picked_up_at' => 'datetime',
            'customizations' => 'array',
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
