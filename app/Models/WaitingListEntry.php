<?php

namespace App\Models;

use App\Enums\TableType;
use App\Enums\WaitingListStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'shift_date',
    'customer_name',
    'customer_mobile',
    'party_size',
    'preferred_type',
    'status',
    'table_session_id',
    'created_by',
    'notes',
    'seated_at',
])]
class WaitingListEntry extends Model
{
    protected function casts(): array
    {
        return [
            'shift_date' => 'date',
            'party_size' => 'integer',
            'preferred_type' => TableType::class,
            'status' => WaitingListStatus::class,
            'seated_at' => 'datetime',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(TableSession::class, 'table_session_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
