<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'menu_category_id',
    'name',
    'price',
    'description',
    'drink_temp',
    'image_path',
    'is_active',
    'is_bucket_eligible',
    'bucket_discount',
    'is_archived',
    'sort_order',
])]
class MenuItem extends Model
{
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'is_active' => 'boolean',
            'is_bucket_eligible' => 'boolean',
            'bucket_discount' => 'decimal:2',
            'is_archived' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(MenuCategory::class, 'menu_category_id');
    }

    public function menuIngredients(): HasMany
    {
        return $this->hasMany(MenuIngredient::class);
    }

    /**
     * Computed max servings available from current ingredient stock (AGENTS.md §7.9–7.10).
     * Returns null only when no recipe rows exist.
     */
    public function availableServings(): ?int
    {
        $ingredients = $this->relationLoaded('menuIngredients')
            ? $this->menuIngredients
            : $this->menuIngredients()->with('inventoryItem')->get();

        if ($ingredients->isEmpty()) {
            return null;
        }

        $minServings = null;

        foreach ($ingredients as $recipe) {
            $item = $recipe->inventoryItem;
            $required = (float) $recipe->quantity;

            if ($item === null || $required <= 0) {
                continue;
            }

            $servings = max(0, (int) floor(((float) $item->stock_qty + 1e-9) / $required));
            $minServings = $minServings === null ? $servings : min($minServings, $servings);
        }

        return $minServings;
    }

    /**
     * Auto-detected Sold Out: true whenever any required ingredient stock < recipe quantity.
     * Never stored as a manual toggle (AGENTS.md §7.9).
     */
    public function isSoldOut(): bool
    {
        if (! $this->is_active || $this->is_archived) {
            return true;
        }

        $servings = $this->availableServings();

        return $servings !== null && $servings <= 0;
    }

    /**
     * @return list<string>
     */
    public function depletedIngredientNames(): array
    {
        $ingredients = $this->relationLoaded('menuIngredients')
            ? $this->menuIngredients
            : $this->menuIngredients()->with('inventoryItem')->get();

        $depleted = [];

        foreach ($ingredients as $recipe) {
            $item = $recipe->inventoryItem;
            if ($item !== null && (float) $item->stock_qty + 1e-9 < (float) $recipe->quantity) {
                $depleted[] = $item->name;
            }
        }

        return $depleted;
    }
}
