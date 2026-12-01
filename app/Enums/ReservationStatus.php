<?php

namespace App\Enums;

enum ReservationStatus: string
{
    case Held = 'held';
    case PendingVerification = 'pending_verification';
    case Confirmed = 'confirmed';
    case Rejected = 'rejected';
    case Expired = 'expired';
    case Cancelled = 'cancelled';
    case Completed = 'completed';

    public function label(): string
    {
        return match ($this) {
            self::Held => 'Held (15m)',
            self::PendingVerification => 'Pending Verification',
            self::Confirmed => 'Confirmed',
            self::Rejected => 'Rejected',
            self::Expired => 'Expired',
            self::Cancelled => 'Cancelled',
            self::Completed => 'Completed',
        };
    }

    public function locksSlots(): bool
    {
        return match ($this) {
            self::Held, self::PendingVerification, self::Confirmed => true,
            default => false,
        };
    }
}
