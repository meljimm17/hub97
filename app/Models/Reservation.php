<?php

namespace App\Models;

use App\Enums\ReservationSource;
use App\Enums\ReservationStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'code',
    'source',
    'status',
    'customer_name',
    'customer_mobile',
    'customer_email',
    'total_amount',
    'prepaid_amount',
    'hold_expires_at',
    'gcash_reference',
    'payment_proof_path',
    'verified_by',
    'verified_at',
    'rejection_reason',
    'created_by',
    'notes',
])]
class Reservation extends Model
{
    private const CODE_ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    protected function casts(): array
    {
        return [
            'source' => ReservationSource::class,
            'status' => ReservationStatus::class,
            'total_amount' => 'decimal:2',
            'prepaid_amount' => 'decimal:2',
            'hold_expires_at' => 'datetime',
            'verified_at' => 'datetime',
        ];
    }

    public static function generateCode(): string
    {
        $alphabet = self::CODE_ALPHABET;
        $max = strlen($alphabet) - 1;

        do {
            $suffix = '';
            for ($i = 0; $i < 6; $i++) {
                $suffix .= $alphabet[random_int(0, $max)];
            }
            $code = 'H97-'.$suffix;
        } while (self::query()->where('code', $code)->exists());

        return $code;
    }

    public function slots(): HasMany
    {
        return $this->hasMany(ReservationSlot::class);
    }

    public function activeSlots(): HasMany
    {
        return $this->hasMany(ReservationSlot::class)->whereNull('released_at');
    }

    public function session(): HasOne
    {
        return $this->hasOne(TableSession::class);
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
