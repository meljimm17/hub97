<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\ReservationStatus;
use App\Enums\TabStatus;
use App\Enums\TabType;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

#[Fillable([
    'code',
    'type',
    'table_session_id',
    'customer_name',
    'shift_date',
    'status',
    'opened_by',
    'closed_at',
])]
class Tab extends Model
{
    protected function casts(): array
    {
        return [
            'type' => TabType::class,
            'shift_date' => 'date',
            'status' => TabStatus::class,
            'closed_at' => 'datetime',
        ];
    }

    public static function generateCode(DateTimeInterface|string $shiftDate): string
    {
        $datePart = Carbon::parse($shiftDate)->format('Ymd');
        $prefix = 'TAB-'.$datePart.'-';

        $latest = self::query()
            ->where('code', 'like', $prefix.'%')
            ->orderByDesc('id')
            ->value('code');

        $next = $latest ? ((int) substr($latest, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    public function tableSession(): BelongsTo
    {
        return $this->belongsTo(TableSession::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class)->orderBy('round_no')->orderBy('id');
    }

    public function confirmedOrders(): HasMany
    {
        return $this->hasMany(Order::class)->where('status', OrderStatus::Confirmed->value)->orderBy('round_no');
    }

    public function receipt(): HasOne
    {
        return $this->hasOne(Receipt::class);
    }

    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function fnbSubtotal(): float
    {
        $orders = $this->relationLoaded('orders')
            ? $this->orders->where('status', OrderStatus::Confirmed)
            : $this->confirmedOrders()->with('items')->get();

        $total = 0.0;
        foreach ($orders as $order) {
            foreach ($order->items as $item) {
                $total += (float) $item->line_total;
            }
        }

        return round($total, 2);
    }

    public function verifiedPrepayment(): float
    {
        $session = $this->relationLoaded('tableSession') ? $this->tableSession : $this->tableSession()->with('reservation')->first();
        $reservation = $session?->reservation;

        if ($reservation === null) {
            return 0.0;
        }

        if (! in_array($reservation->status, [ReservationStatus::Confirmed, ReservationStatus::Completed], true)) {
            return 0.0;
        }

        return round((float) $reservation->prepaid_amount, 2);
    }
}
