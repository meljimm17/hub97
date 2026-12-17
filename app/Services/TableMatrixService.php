<?php

namespace App\Services;

use App\Enums\ReservationSource;
use App\Enums\ReservationStatus;
use App\Models\BilliardTable;
use App\Models\Reservation;
use App\Models\ReservationSlot;
use App\Models\SessionSegment;
use App\Models\User;
use App\Support\Shift;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TableMatrixService
{
    /**
     * Release expired 15-minute holds (AGENTS.md §7.4).
     */
    public function releaseExpiredHolds(?DateTimeInterface $now = null): int
    {
        $now = CarbonImmutable::instance($now ?? Carbon::now());

        $expiredIds = Reservation::query()
            ->where('status', ReservationStatus::Held->value)
            ->whereNotNull('hold_expires_at')
            ->where('hold_expires_at', '<=', $now)
            ->pluck('id');

        if ($expiredIds->isEmpty()) {
            return 0;
        }

        return DB::transaction(function () use ($expiredIds, $now): int {
            Reservation::query()
                ->whereIn('id', $expiredIds)
                ->where('status', ReservationStatus::Held->value)
                ->update([
                    'status' => ReservationStatus::Expired->value,
                    'updated_at' => $now,
                ]);

            ReservationSlot::query()
                ->whereIn('reservation_id', $expiredIds)
                ->whereNull('released_at')
                ->update([
                    'released_at' => $now,
                    'updated_at' => $now,
                ]);

            return $expiredIds->count();
        });
    }

    /**
     * Throttled hold sweep for UI reads (runs at most once per 15s unless a custom timestamp is passed).
     */
    public function releaseExpiredHoldsThrottled(?DateTimeInterface $now = null): void
    {
        if ($now !== null) {
            $this->releaseExpiredHolds($now);

            return;
        }

        Cache::remember('hub97:holds_swept', 15, fn () => $this->releaseExpiredHolds());
    }

    /**
     * Build the 5-table × 10-hour live availability matrix for a shift date (AGENTS.md §7.1–7.3).
     *
     * @return array{
     *     shift_date: CarbonImmutable,
     *     tables: Collection<int, BilliardTable>,
     *     slot_hours: list<int>,
     *     cells: array<int, array<int, array<string, mixed>>>
     * }
     */
    public function buildMatrix(DateTimeInterface|string $shiftDate, ?DateTimeInterface $now = null, bool $forOnlinePublic = false): array
    {
        $this->releaseExpiredHoldsThrottled($now);
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));

        $date = CarbonImmutable::parse($shiftDate, config('app.timezone'))->startOfDay();
        $dateString = $date->toDateString();

        $tables = BilliardTable::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $reservedSlots = ReservationSlot::query()
            ->with(['reservation'])
            ->whereDate('shift_date', $dateString)
            ->whereNull('released_at')
            ->get()
            ->keyBy(fn (ReservationSlot $slot) => $slot->slot_hour.':'.$slot->billiard_table_id);

        $shiftOpen = Shift::opensAt($date);
        $shiftClose = Shift::closesAt($date);

        $segments = SessionSegment::query()
            ->with(['session'])
            ->where('started_at', '<', $shiftClose)
            ->where(function ($query) use ($shiftOpen) {
                $query->whereNull('ended_at')
                    ->orWhere('ended_at', '>', $shiftOpen);
            })
            ->get()
            ->groupBy('billiard_table_id');

        $slotHours = Shift::slotHours();
        $cells = [];

        foreach ($slotHours as $hour) {
            $slotStart = Shift::slotStart($date, $hour);
            $slotEnd = $slotStart->addHour();
            $isPastSlot = $slotEnd->lte($now);

            foreach ($tables as $table) {
                $key = $hour.':'.$table->id;
                /** @var ReservationSlot|null $reserved */
                $reserved = $reservedSlots->get($key);

                $tableSegments = $segments->get($table->id, collect());
                $activeSegment = $tableSegments->first(function (SessionSegment $seg) use ($slotStart, $slotEnd, $now): bool {
                    if ($seg->ended_at !== null) {
                        return false;
                    }

                    $segStart = CarbonImmutable::instance($seg->started_at)->setTimezone(config('app.timezone'));
                    $scheduledEnd = $seg->session?->scheduled_end_at
                        ? CarbonImmutable::instance($seg->session->scheduled_end_at)->setTimezone(config('app.timezone'))
                        : null;
                    $segEnd = $scheduledEnd !== null
                        ? max($scheduledEnd, $now->addMinute(), $segStart->addMinute())
                        : max($now->addMinute(), $segStart->addMinute());

                    return $segStart->lt($slotEnd) && $segEnd->gt($slotStart);
                });

                if ($activeSegment !== null) {
                    $cells[$hour][$table->id] = [
                        'state' => 'playing',
                        'label' => 'Playing',
                        'rate' => (float) $table->hourly_rate,
                        'customer' => $activeSegment->session?->customer_name,
                        'session_id' => $activeSegment->table_session_id,
                        'reservation' => $reserved?->reservation,
                    ];

                    continue;
                }

                if ($reserved !== null && $reserved->reservation !== null) {
                    $res = $reserved->reservation;
                    $cells[$hour][$table->id] = [
                        'state' => 'booked',
                        'label' => 'Booked',
                        'rate' => (float) $reserved->rate,
                        'customer' => $res->customer_name,
                        'reservation_id' => $res->id,
                        'reservation_code' => $res->code,
                        'reservation_status' => $res->status->value,
                        'reservation_status_label' => $res->status->label(),
                        'can_check_in' => $res->status === ReservationStatus::Confirmed
                            && $date->equalTo(Shift::dateFor($now))
                            && $res->session === null,
                    ];

                    continue;
                }

                if ($isPastSlot) {
                    $cells[$hour][$table->id] = [
                        'state' => 'closed',
                        'label' => 'Closed',
                        'rate' => $table->rateForHour($hour),
                    ];

                    continue;
                }

                if ($forOnlinePublic && $slotStart->lt($now->addHour())) {
                    $cells[$hour][$table->id] = [
                        'state' => 'walk_in_only',
                        'label' => 'Walk-In Only',
                        'rate' => $table->rateForHour($hour),
                    ];

                    continue;
                }

                $cells[$hour][$table->id] = [
                    'state' => 'available',
                    'label' => 'Available',
                    'rate' => $table->rateForHour($hour),
                ];
            }
        }

        return [
            'shift_date' => $date,
            'tables' => $tables,
            'slot_hours' => $slotHours,
            'cells' => $cells,
        ];
    }

    /**
     * Create a reservation and lock its slots atomically.
     *
     * @param  list<array{billiard_table_id: int, shift_date: string, slot_hour: int}>  $slots
     */
    public function createReservation(
        array $slots,
        string $customerName,
        string $customerMobile,
        ?string $customerEmail,
        ReservationSource $source,
        ReservationStatus $status,
        ?User $actor = null,
        ?string $notes = null,
        float $prepaidAmount = 0.0,
        ?DateTimeInterface $now = null,
    ): Reservation {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));
        $this->releaseExpiredHolds($now);

        if ($slots === []) {
            throw ValidationException::withMessages([
                'slots' => 'Select at least one available time slot.',
            ]);
        }

        try {
            return DB::transaction(function () use (
                $slots,
                $customerName,
                $customerMobile,
                $customerEmail,
                $source,
                $status,
                $actor,
                $notes,
                $prepaidAmount,
                $now,
            ): Reservation {
                $tables = BilliardTable::query()
                    ->where('is_active', true)
                    ->whereIn('id', collect($slots)->pluck('billiard_table_id')->unique())
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $normalized = [];
                $total = 0.0;

                foreach ($slots as $slot) {
                    $tableId = (int) $slot['billiard_table_id'];
                    $hour = (int) $slot['slot_hour'];
                    $shiftDate = CarbonImmutable::parse($slot['shift_date'], config('app.timezone'))->toDateString();

                    if (! in_array($hour, Shift::slotHours(), true)) {
                        throw ValidationException::withMessages(['slots' => 'Invalid shift hour selected.']);
                    }

                    $table = $tables->get($tableId);
                    if ($table === null) {
                        throw ValidationException::withMessages(['slots' => 'Selected billiard table is unavailable.']);
                    }

                    $slotStart = Shift::slotStart($shiftDate, $hour);
                    $slotEnd = $slotStart->addHour();
                    if ($slotEnd->lte($now)) {
                        throw ValidationException::withMessages([
                            'slots' => "{$table->name} ({$shiftDate} ".Shift::slotLabel($hour).') has already passed.',
                        ]);
                    }

                    if ($source === ReservationSource::Online && $slotStart->lt($now->addHour())) {
                        throw ValidationException::withMessages([
                            'slots' => "{$table->name} ({$shiftDate} ".Shift::slotLabel($hour).') requires at least 1 hour advance notice for online reservations. Please visit the counter for walk-in play.',
                        ]);
                    }

                    $alreadyLocked = ReservationSlot::query()
                        ->where('billiard_table_id', $tableId)
                        ->whereDate('shift_date', $shiftDate)
                        ->where('slot_hour', $hour)
                        ->whereNull('released_at')
                        ->exists();

                    if ($alreadyLocked) {
                        throw ValidationException::withMessages([
                            'slots' => "{$table->name} is already reserved for ".Shift::slotLabel($hour)." on {$shiftDate}.",
                        ]);
                    }

                    $openSegments = SessionSegment::query()
                        ->with('session')
                        ->where('billiard_table_id', $tableId)
                        ->whereNull('ended_at')
                        ->get();

                    $openSegmentConflict = $openSegments->contains(function (SessionSegment $seg) use ($slotStart, $slotEnd, $now): bool {
                        $segStart = CarbonImmutable::instance($seg->started_at)->setTimezone(config('app.timezone'));
                        $scheduledEnd = $seg->session?->scheduled_end_at
                            ? CarbonImmutable::instance($seg->session->scheduled_end_at)->setTimezone(config('app.timezone'))
                            : null;
                        $segEnd = $scheduledEnd !== null
                            ? max($scheduledEnd, $now->addMinute(), $segStart->addMinute())
                            : max($now->addMinute(), $segStart->addMinute());

                        return $segStart->lt($slotEnd) && $segEnd->gt($slotStart);
                    });

                    if ($openSegmentConflict) {
                        throw ValidationException::withMessages([
                            'slots' => "{$table->name} currently has an active game during ".Shift::slotLabel($hour).'.',
                        ]);
                    }

                    $rate = $table->rateForHour($hour);
                    $total += $rate;
                    $normalized[] = [
                        'billiard_table_id' => $tableId,
                        'shift_date' => $shiftDate,
                        'slot_hour' => $hour,
                        'rate' => $rate,
                    ];
                }

                $reservation = Reservation::query()->create([
                    'code' => Reservation::generateCode(),
                    'source' => $source,
                    'status' => $status,
                    'customer_name' => trim($customerName),
                    'customer_mobile' => trim($customerMobile),
                    'customer_email' => $customerEmail ? trim($customerEmail) : null,
                    'total_amount' => round($total, 2),
                    'prepaid_amount' => round($prepaidAmount, 2),
                    'hold_expires_at' => $status === ReservationStatus::Held ? $now->addMinutes(15) : null,
                    'verified_by' => $status === ReservationStatus::Confirmed ? $actor?->id : null,
                    'verified_at' => $status === ReservationStatus::Confirmed ? $now : null,
                    'created_by' => $actor?->id,
                    'notes' => $notes,
                ]);

                foreach ($normalized as $item) {
                    $reservation->slots()->create($item);
                }

                return $reservation->load('slots.table');
            });
        } catch (QueryException $e) {
            throw ValidationException::withMessages([
                'slots' => 'One of the selected slots was just taken by another reservation. Please refresh and choose another slot.',
            ]);
        }
    }

    public function releaseReservation(
        Reservation $reservation,
        ReservationStatus $status,
        ?string $reason = null,
        ?DateTimeInterface $now = null,
    ): Reservation {
        $now = CarbonImmutable::instance($now ?? Carbon::now());

        return DB::transaction(function () use ($reservation, $status, $reason, $now): Reservation {
            $reservation->update([
                'status' => $status,
                'hold_expires_at' => null,
                'rejection_reason' => $reason ?? $reservation->rejection_reason,
            ]);

            $reservation->slots()
                ->whereNull('released_at')
                ->update(['released_at' => $now]);

            return $reservation->fresh(['slots.table']);
        });
    }

    /**
     * Current shift slot hour (15..24) if timestamp falls within 3:00 PM – 1:00 AM, else null.
     */
    public function currentSlotHour(?DateTimeInterface $now = null): ?int
    {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));
        $shiftDate = Shift::dateFor($now);
        $diffMinutes = $shiftDate->diffInMinutes($now, false);
        $hourFromShiftMidnight = (int) floor($diffMinutes / 60);

        return in_array($hourFromShiftMidnight, Shift::slotHours(), true)
            ? $hourFromShiftMidnight
            : null;
    }
}
