<?php

namespace App\Models;

use App\Enums\Station;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'station', 'unit', 'stock_qty', 'min_qty', 'unit_cost'])]
class InventoryItem extends Model
{
    protected function casts(): array
    {
        return [
            'station' => Station::class,
            'stock_qty' => 'decimal:3',
            'min_qty' => 'decimal:3',
            'unit_cost' => 'decimal:2',
        ];
    }

    public function menuIngredients(): HasMany
    {
        return $this->hasMany(MenuIngredient::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class)->latest('id');
    }

    public function isLowStock(): bool
    {
        return (float) $this->stock_qty <= (float) $this->min_qty;
    }

    public function formattedQty(?string $qty = null): string
    {
        $val = (float) ($qty ?? $this->stock_qty);

        return rtrim(rtrim(number_format($val, 3, '.', ','), '0'), '.');
    }
}
