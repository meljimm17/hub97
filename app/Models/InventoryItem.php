<?php

namespace App\Models;

use App\Enums\Station;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

#[Fillable(['name', 'station', 'item_type', 'category_tags', 'unit', 'stock_qty', 'min_qty', 'unit_cost', 'addon_price', 'addon_qty', 'expires_at', 'is_archived'])]
class InventoryItem extends Model
{
    protected function casts(): array
    {
        return [
            'station' => Station::class,
            'category_tags' => 'array',
            'stock_qty' => 'decimal:3',
            'min_qty' => 'decimal:3',
            'unit_cost' => 'decimal:2',
            'addon_price' => 'decimal:2',
            'addon_qty' => 'decimal:3',
            'expires_at' => 'date',
            'is_archived' => 'boolean',
        ];
    }

    public function belongsToMenuCategory(MenuCategory $category): bool
    {
        if ($this->station !== $category->station) {
            return false;
        }

        $tags = $this->category_tags;
        if (! is_array($tags) || $tags === []) {
            return true;
        }

        return in_array($category->name, $tags, true);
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

    public function isOutOfStock(): bool
    {
        return (float) $this->stock_qty <= 0;
    }

    public function isExpired(): bool
    {
        if (! $this->expires_at) {
            return false;
        }

        $today = Carbon::now(config('app.timezone'))->startOfDay();

        return $this->expires_at->copy()->startOfDay()->lt($today);
    }

    public function isExpiringSoon(int $days = 3): bool
    {
        if (! $this->expires_at || $this->isExpired()) {
            return false;
        }

        $cutoff = Carbon::now(config('app.timezone'))->startOfDay()->addDays($days);

        return $this->expires_at->copy()->startOfDay()->lte($cutoff);
    }

    /**
     * @return array{label: string, badgeClass: string}
     */
    public function statusMeta(): array
    {
        if ($this->isExpired()) {
            return ['label' => 'Expired', 'badgeClass' => 'border-red-300 bg-red-100 text-red-800'];
        }
        if ($this->isExpiringSoon()) {
            return ['label' => 'Expiring Soon', 'badgeClass' => 'border-amber bg-amber/30 text-charcoal'];
        }
        if ($this->isOutOfStock()) {
            return ['label' => 'Out of Stock', 'badgeClass' => 'border-red-300 bg-red-50 text-red-700'];
        }
        if ($this->isLowStock()) {
            return ['label' => 'Low Stock', 'badgeClass' => 'border-amber bg-amber/25 text-charcoal'];
        }

        return ['label' => 'In Stock', 'badgeClass' => 'border-selected/30 bg-selected/10 text-selected'];
    }

    public function formattedQty(?string $qty = null): string
    {
        $val = (float) ($qty ?? $this->stock_qty);

        return rtrim(rtrim(number_format($val, 3, '.', ','), '0'), '.');
    }
}
