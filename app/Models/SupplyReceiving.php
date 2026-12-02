<?php

namespace App\Models;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

#[Fillable([
    'receiving_no',
    'shift_date',
    'received_by',
    'supplier',
    'notes',
    'received_at',
])]
class SupplyReceiving extends Model
{
    protected function casts(): array
    {
        return [
            'shift_date' => 'date',
            'received_at' => 'datetime',
        ];
    }

    public static function generateNumber(DateTimeInterface|string $shiftDate): string
    {
        $datePart = Carbon::parse($shiftDate)->format('Ymd');
        $prefix = 'RCV-'.$datePart.'-';

        $latest = self::query()
            ->where('receiving_no', 'like', $prefix.'%')
            ->orderByDesc('id')
            ->value('receiving_no');

        $next = $latest ? ((int) substr($latest, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SupplyReceivingItem::class);
    }
}
