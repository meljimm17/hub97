<?php

namespace App\Models;

use App\Enums\SessionStatus;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

#[Fillable([
    'reservation_id',
    'customer_name',
    'shift_date',
    'status',
    'is_open_time',
    'started_at',
    'ended_at',
    'scheduled_end_at',
    'opened_by',
    'closed_by',
    'notes',
])]
class TableSession extends Model
{
    protected function casts(): array
    {
        return [
            'shift_date' => 'date',
            'status' => SessionStatus::class,
            'is_open_time' => 'boolean',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'scheduled_end_at' => 'datetime',
        ];
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function segments(): HasMany
    {
        return $this->hasMany(SessionSegment::class)->orderBy('started_at')->orderBy('id');
    }

    public function activeSegment(): HasOne
    {
        return $this->hasOne(SessionSegment::class)->whereNull('ended_at')->latestOfMany('started_at');
    }

    public function tab(): HasOne
    {
        return $this->hasOne(Tab::class);
    }

    public function receipt(): HasOne
    {
        return $this->hasOne(Receipt::class);
    }

    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /**
     * Live or finalized table charges across all segments (AGENTS.md §7.7).
     */
    public function runningTableSubtotal(?DateTimeInterface $asOf = null): float
    {
        $asOf ??= Carbon::now();
        $segments = $this->relationLoaded('segments') ? $this->segments : $this->segments()->get();

        $total = 0.0;
        foreach ($segments as $segment) {
            $total += $segment->liveAmount($asOf);
        }

        return round($total, 2);
    }
}
