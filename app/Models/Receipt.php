<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

#[Fillable([
    'receipt_no',
    'tab_id',
    'table_session_id',
    'reservation_id',
    'customer_name',
    'shift_date',
    'table_subtotal',
    'fnb_subtotal',
    'prepayment_deduction',
    'total_due',
    'amount_tendered',
    'change_due',
    'payment_method',
    'payment_reference',
    'split_payments',
    'cashier_id',
    'paid_at',
])]
class Receipt extends Model
{
    protected function casts(): array
    {
        return [
            'shift_date' => 'date',
            'table_subtotal' => 'decimal:2',
            'fnb_subtotal' => 'decimal:2',
            'prepayment_deduction' => 'decimal:2',
            'total_due' => 'decimal:2',
            'amount_tendered' => 'decimal:2',
            'change_due' => 'decimal:2',
            'payment_method' => PaymentMethod::class,
            'split_payments' => 'array',
            'paid_at' => 'datetime',
        ];
    }

    public static function generateNumber(DateTimeInterface|string $shiftDate): string
    {
        $datePart = Carbon::parse($shiftDate)->format('Ymd');
        $prefix = 'OR-'.$datePart.'-';

        $latest = self::query()
            ->where('receipt_no', 'like', $prefix.'%')
            ->orderByDesc('id')
            ->value('receipt_no');

        $next = $latest ? ((int) substr($latest, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    public function tab(): BelongsTo
    {
        return $this->belongsTo(Tab::class);
    }

    public function tableSession(): BelongsTo
    {
        return $this->belongsTo(TableSession::class);
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ReceiptLine::class)->orderBy('id');
    }
}
