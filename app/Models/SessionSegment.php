<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

#[Fillable([
    'table_session_id',
    'billiard_table_id',
    'hourly_rate',
    'started_at',
    'ended_at',
    'minutes',
    'amount',
])]
class SessionSegment extends Model
{
    protected function casts(): array
    {
        return [
            'hourly_rate' => 'decimal:2',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'minutes' => 'integer',
            'amount' => 'decimal:2',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(TableSession::class, 'table_session_id');
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(BilliardTable::class, 'billiard_table_id');
    }

    public static function calculateMinutes(DateTimeInterface $startedAt, DateTimeInterface $endedAt): int
    {
        $start = CarbonImmutable::instance($startedAt);
        $end = CarbonImmutable::instance($endedAt);
        $seconds = max(0, (int) $start->diffInSeconds($end, false));

        return $seconds === 0 ? 0 : (int) ceil($seconds / 60);
    }

    public static function calculateAmount(int $minutes, float|string $hourlyRate): float
    {
        return round($minutes * ((float) $hourlyRate / 60), 2);
    }

    public function liveMinutes(?DateTimeInterface $asOf = null): int
    {
        if ($this->ended_at !== null && $this->minutes !== null) {
            return $this->minutes;
        }

        return self::calculateMinutes($this->started_at, $this->ended_at ?? ($asOf ?? Carbon::now()));
    }

    public function liveAmount(?DateTimeInterface $asOf = null): float
    {
        if ($this->ended_at !== null && $this->amount !== null) {
            return (float) $this->amount;
        }

        return self::calculateAmount($this->liveMinutes($asOf), $this->hourly_rate);
    }
}
