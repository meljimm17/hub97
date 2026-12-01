<?php

namespace App\Models;

use App\Enums\TableType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['name', 'type', 'hourly_rate', 'photo_path', 'sort_order', 'is_active'])]
class BilliardTable extends Model
{
    protected function casts(): array
    {
        return [
            'type' => TableType::class,
            'hourly_rate' => 'decimal:2',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function segments(): HasMany
    {
        return $this->hasMany(SessionSegment::class);
    }

    public function activeSegment(): HasOne
    {
        return $this->hasOne(SessionSegment::class)->whereNull('ended_at')->latestOfMany('started_at');
    }

    public function reservationSlots(): HasMany
    {
        return $this->hasMany(ReservationSlot::class);
    }
}
