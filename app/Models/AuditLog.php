<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Auth;

#[Fillable([
    'user_id',
    'action',
    'module',
    'description',
    'subject_type',
    'subject_id',
    'meta',
])]
class AuditLog extends Model
{
    protected function casts(): array
    {
        return [
            'meta' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Record an operational or administrative audit event.
     *
     * @param  array<string, mixed>|null  $meta
     */
    public static function record(
        string $module,
        string $action,
        string $description,
        ?Model $subject = null,
        ?array $meta = null,
        ?User $actor = null,
    ): self {
        return self::query()->create([
            'user_id' => $actor?->id ?? Auth::id(),
            'module' => $module,
            'action' => $action,
            'description' => $description,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'meta' => $meta,
        ]);
    }
}
