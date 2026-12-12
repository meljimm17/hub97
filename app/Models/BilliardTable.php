<?php

namespace App\Models;

use App\Enums\TableType;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['name', 'type', 'hourly_rate', 'peak_hourly_rate', 'photo_path', 'sort_order', 'is_active'])]
class BilliardTable extends Model
{
    protected function casts(): array
    {
        return [
            'type' => TableType::class,
            'hourly_rate' => 'decimal:2',
            'peak_hourly_rate' => 'decimal:2',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Time-based rate for a shift slot hour (15..18 = 3-7 PM base rate; 19..24 = 7 PM-1 AM peak rate).
     */
    public function rateForHour(int $slotHour): float
    {
        if ($slotHour >= 19 && $this->peak_hourly_rate !== null) {
            return (float) $this->peak_hourly_rate;
        }

        return (float) $this->hourly_rate;
    }

    /**
     * Time-based rate for a timestamp (7:00 PM - 5:59 AM uses peak_hourly_rate if configured).
     */
    public function rateForTime(?DateTimeInterface $ts = null): float
    {
        $dt = $ts
            ? CarbonImmutable::instance($ts)->setTimezone(config('app.timezone'))
            : CarbonImmutable::now(config('app.timezone'));

        $hour = (int) $dt->format('G');
        $slotHour = $hour < 6 ? $hour + 24 : $hour;

        return $this->rateForHour($slotHour);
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
