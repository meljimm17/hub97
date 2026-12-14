<?php

namespace App\Services;

use App\Enums\ReservationStatus;
use App\Enums\SessionStatus;
use App\Enums\TabStatus;
use App\Enums\TabType;
use App\Enums\WaitingListStatus;
use App\Models\BilliardTable;
use App\Models\Reservation;
use App\Models\ReservationSlot;
use App\Models\SessionSegment;
use App\Models\Tab;
use App\Models\TableSession;
use App\Models\User;
use App\Models\WaitingListEntry;
use App\Support\Shift;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TableSessionService
{
    public function __construct(
        private readonly TableMatrixService $matrixService,
    ) {}

    /**
     * Start a live play timer on a vacant billiard table and open a unified Table Tab.
     */
    public function startSession(
        BilliardTable $table,
        User $staff,
        ?string $customerName = null,
        ?Reservation $reservation = null,
        ?string $notes = null,
        ?DateTimeInterface $now = null,
        int $fixedHours = 1,
        bool $isOpenTime = false,
    ): TableSession {
        $this->matrixService->releaseExpiredHoldsThrottled($now);
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));

        return DB::transaction(function () use ($table, $staff, $customerName, $reservation, $notes, $now, $fixedHours, $isOpenTime): TableSession {
            /** @var BilliardTable $lockedTable */
            $lockedTable = BilliardTable::query()->lockForUpdate()->findOrFail($table->id);

            if (! $lockedTable->is_active) {
                throw ValidationException::withMessages(['table' => "{$lockedTable->name} is currently inactive."]);
            }

            $hasOpenSegment = SessionSegment::query()
                ->where('billiard_table_id', $lockedTable->id)
                ->whereNull('ended_at')
                ->exists();

            if ($hasOpenSegment) {
                throw ValidationException::withMessages(['table' => "{$lockedTable->name} already has an active session running."]);
            }

            if ($reservation !== null) {
                if ($reservation->status !== ReservationStatus::Confirmed) {
                    throw ValidationException::withMessages(['reservation' => 'Only confirmed reservations can be checked in.']);
                }
                if ($reservation->session()->exists()) {
                    throw ValidationException::withMessages(['reservation' => "Reservation {$reservation->code} is already checked in."]);
                }
            }

            $this->assertNoConflictingReservation($lockedTable, $reservation, $now);

            $shiftDate = Shift::dateFor($now)->toDateString();
            $guestName = trim((string) ($customerName ?: ($reservation?->customer_name ?: "{$lockedTable->name} Guest")));

            $session = TableSession::query()->create([
                'reservation_id' => $reservation?->id,
                'customer_name' => $guestName,
                'shift_date' => $shiftDate,
                'status' => SessionStatus::Active,
                'is_open_time' => $isOpenTime,
                'started_at' => $now,
                'scheduled_end_at' => $isOpenTime ? null : $now->addHours(max(1, $fixedHours)),
                'opened_by' => $staff->id,
                'notes' => $notes,
            ]);

            $session->segments()->create([
                'billiard_table_id' => $lockedTable->id,
                'hourly_rate' => $lockedTable->rateForTime($now),
                'started_at' => $now,
            ]);

            Tab::query()->create([
                'code' => Tab::generateCode($shiftDate),
                'type' => TabType::Table,
                'table_session_id' => $session->id,
                'customer_name' => $guestName,
                'shift_date' => $shiftDate,
                'status' => TabStatus::Open,
                'opened_by' => $staff->id,
            ]);

            return $session->load(['segments.table', 'tab', 'reservation']);
        });
    }

    /**
     * Transfer an active session to another vacant table: closes current segment and opens a new segment (zero erasures).
     */
    public function transferTable(
        TableSession $session,
        BilliardTable $destinationTable,
        User $staff,
        ?DateTimeInterface $now = null,
    ): TableSession {
        $this->matrixService->releaseExpiredHoldsThrottled($now);
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));

        return DB::transaction(function () use ($session, $destinationTable, $now): TableSession {
            /** @var TableSession $lockedSession */
            $lockedSession = TableSession::query()->lockForUpdate()->findOrFail($session->id);

            if ($lockedSession->status !== SessionStatus::Active) {
                throw ValidationException::withMessages(['session' => 'Only active sessions can be transferred.']);
            }

            /** @var SessionSegment|null $currentSegment */
            $currentSegment = $lockedSession->segments()->whereNull('ended_at')->lockForUpdate()->first();

            if ($currentSegment === null) {
                throw ValidationException::withMessages(['session' => 'No open segment found for this session.']);
            }

            if ($currentSegment->billiard_table_id === $destinationTable->id) {
                throw ValidationException::withMessages(['destination_table_id' => 'Choose a different destination table.']);
            }

            /** @var BilliardTable $lockedDestination */
            $lockedDestination = BilliardTable::query()->lockForUpdate()->findOrFail($destinationTable->id);

            if (! $lockedDestination->is_active) {
                throw ValidationException::withMessages(['destination_table_id' => "{$lockedDestination->name} is inactive."]);
            }

            $destinationBusy = SessionSegment::query()
                ->where('billiard_table_id', $lockedDestination->id)
                ->whereNull('ended_at')
                ->exists();

            if ($destinationBusy) {
                throw ValidationException::withMessages([
                    'destination_table_id' => "{$lockedDestination->name} already has an active game.",
                ]);
            }

            // Close Segment N (zero erasures — snapshotted rate prorated per minute)
            $minutes = SessionSegment::calculateMinutes($currentSegment->started_at, $now);
            $amount = SessionSegment::calculateAmount($minutes, $currentSegment->hourly_rate);

            $currentSegment->update([
                'ended_at' => $now,
                'minutes' => $minutes,
                'amount' => $amount,
            ]);

            // Open Segment N+1 on destination table with its snapshotted time-based hourly_rate
            $lockedSession->segments()->create([
                'billiard_table_id' => $lockedDestination->id,
                'hourly_rate' => $lockedDestination->rateForTime($now),
                'started_at' => $now,
            ]);

            return $lockedSession->fresh(['segments.table', 'tab', 'reservation']);
        });
    }

    /**
     * Stop the running timer on an active session without erasing any segment history.
     */
    public function stopSession(
        TableSession $session,
        User $staff,
        ?DateTimeInterface $now = null,
    ): TableSession {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));

        return DB::transaction(function () use ($session, $staff, $now): TableSession {
            /** @var TableSession $lockedSession */
            $lockedSession = TableSession::query()->lockForUpdate()->findOrFail($session->id);

            if ($lockedSession->status === SessionStatus::Billed) {
                throw ValidationException::withMessages(['session' => 'This session has already been billed.']);
            }

            $openSegments = $lockedSession->segments()->whereNull('ended_at')->lockForUpdate()->get();

            foreach ($openSegments as $segment) {
                $minutes = SessionSegment::calculateMinutes($segment->started_at, $now);
                $amount = SessionSegment::calculateAmount($minutes, $segment->hourly_rate);

                $segment->update([
                    'ended_at' => $now,
                    'minutes' => $minutes,
                    'amount' => $amount,
                ]);
            }

            if ($lockedSession->status === SessionStatus::Active) {
                $lockedSession->update([
                    'status' => SessionStatus::Stopped,
                    'ended_at' => $now,
                    'closed_by' => $staff->id,
                ]);
            }

            return $lockedSession->fresh(['segments.table', 'tab', 'reservation']);
        });
    }

    /**
     * Switch a fixed-time session to Open Time so the live timer & prorated fee display from started_at.
     * Blocked if the current table already has an upcoming reservation on this shift.
     */
    public function switchToOpenTime(TableSession $session, ?DateTimeInterface $now = null): TableSession
    {
        $this->matrixService->releaseExpiredHoldsThrottled($now);
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));

        return DB::transaction(function () use ($session, $now): TableSession {
            /** @var TableSession $locked */
            $locked = TableSession::query()->lockForUpdate()->findOrFail($session->id);

            if ($locked->status !== SessionStatus::Active) {
                throw ValidationException::withMessages(['session' => 'Only active sessions can switch to Open Time.']);
            }

            /** @var SessionSegment|null $currentSegment */
            $currentSegment = $locked->segments()->with('table')->whereNull('ended_at')->lockForUpdate()->first();
            if ($currentSegment !== null && $currentSegment->table !== null) {
                $shiftDate = Shift::dateFor($now);
                $conflict = $this->findConflictingReservationSlot(
                    table: $currentSegment->table,
                    excludedReservationId: $locked->reservation_id,
                    windowStart: $now,
                    windowEnd: Shift::closesAt($shiftDate),
                );

                if ($conflict !== null && $conflict->reservation !== null) {
                    $label = Shift::slotLabel((int) $conflict->slot_hour);
                    throw ValidationException::withMessages([
                        'session' => "Cannot switch to Open Time — {$currentSegment->table->name} is already reserved for {$label} ({$conflict->reservation->code} · {$conflict->reservation->customer_name}).",
                    ]);
                }
            }

            $locked->update([
                'is_open_time' => true,
                'scheduled_end_at' => null,
            ]);

            return $locked->fresh(['segments.table', 'tab', 'reservation']);
        });
    }

    /**
     * Extend a fixed-time session by N hour(s), blocked if the table is already reserved during the extended window.
     */
    public function extendSession(TableSession $session, int $hours = 1, ?DateTimeInterface $now = null): TableSession
    {
        $this->matrixService->releaseExpiredHoldsThrottled($now);
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));
        $addHours = max(1, $hours);

        return DB::transaction(function () use ($session, $addHours): TableSession {
            /** @var TableSession $locked */
            $locked = TableSession::query()->lockForUpdate()->findOrFail($session->id);

            if ($locked->status !== SessionStatus::Active) {
                throw ValidationException::withMessages(['session' => 'Only active sessions can be extended.']);
            }

            if ($locked->is_open_time) {
                throw ValidationException::withMessages(['session' => 'This session is already on Open Time.']);
            }

            /** @var SessionSegment|null $currentSegment */
            $currentSegment = $locked->segments()->with('table')->whereNull('ended_at')->lockForUpdate()->first();
            if ($currentSegment === null || $currentSegment->table === null) {
                throw ValidationException::withMessages(['session' => 'No active table segment found for this session.']);
            }

            $currentEnd = CarbonImmutable::instance(
                $locked->scheduled_end_at ?? $currentSegment->started_at->addHour()
            )->setTimezone(config('app.timezone'));
            $newEnd = $currentEnd->addHours($addHours);

            $conflict = $this->findConflictingReservationSlot(
                table: $currentSegment->table,
                excludedReservationId: $locked->reservation_id,
                windowStart: $currentEnd,
                windowEnd: $newEnd,
            );

            if ($conflict !== null && $conflict->reservation !== null) {
                $label = Shift::slotLabel((int) $conflict->slot_hour);
                throw ValidationException::withMessages([
                    'session' => "Cannot extend — {$currentSegment->table->name} is already reserved for {$label} ({$conflict->reservation->code} · {$conflict->reservation->customer_name}).",
                ]);
            }

            $locked->update([
                'scheduled_end_at' => $newEnd,
            ]);

            return $locked->fresh(['segments.table', 'tab', 'reservation']);
        });
    }

    /**
     * Automatically activate Confirmed reservations whose scheduled slot has started so they appear on Live Timers without manual check-in.
     */
    public function activateDueReservations(?DateTimeInterface $now = null, ?User $actor = null): int
    {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));
        $currentSlotHour = $this->matrixService->currentSlotHour($now);

        if ($currentSlotHour === null) {
            return 0;
        }

        $shiftDate = Shift::dateFor($now)->toDateString();

        $dueSlots = ReservationSlot::query()
            ->with(['reservation.slots', 'table'])
            ->whereDate('shift_date', $shiftDate)
            ->where('slot_hour', $currentSlotHour)
            ->whereNull('released_at')
            ->whereHas('reservation', function ($q): void {
                $q->where('status', ReservationStatus::Confirmed->value)
                    ->whereDoesntHave('session');
            })
            ->get();

        if ($dueSlots->isEmpty()) {
            return 0;
        }

        $activated = 0;

        foreach ($dueSlots as $slot) {
            if ($slot->reservation === null || $slot->table === null) {
                continue;
            }

            DB::transaction(function () use ($slot, $shiftDate, $currentSlotHour, $actor, &$activated): void {
                /** @var BilliardTable|null $lockedTable */
                $lockedTable = BilliardTable::query()->lockForUpdate()->find($slot->billiard_table_id);
                if ($lockedTable === null || ! $lockedTable->is_active) {
                    return;
                }

                $hasOpenSegment = SessionSegment::query()
                    ->where('billiard_table_id', $lockedTable->id)
                    ->whereNull('ended_at')
                    ->exists();

                if ($hasOpenSegment) {
                    return;
                }

                /** @var Reservation|null $lockedRes */
                $lockedRes = Reservation::query()->lockForUpdate()->find($slot->reservation_id);
                if ($lockedRes === null || $lockedRes->status !== ReservationStatus::Confirmed || $lockedRes->session()->exists()) {
                    return;
                }

                // Calculate contiguous reserved hours on this table starting from currentSlotHour
                $reservedHours = ReservationSlot::query()
                    ->where('reservation_id', $lockedRes->id)
                    ->where('billiard_table_id', $lockedTable->id)
                    ->whereDate('shift_date', $shiftDate)
                    ->whereNull('released_at')
                    ->orderBy('slot_hour')
                    ->pluck('slot_hour')
                    ->map(fn ($h) => (int) $h)
                    ->all();

                $lastContiguousHour = $currentSlotHour;
                while (in_array($lastContiguousHour + 1, $reservedHours, true)) {
                    $lastContiguousHour++;
                }

                $slotStart = Shift::slotStart($shiftDate, $currentSlotHour);
                $scheduledEnd = Shift::slotStart($shiftDate, $lastContiguousHour)->addHour();

                $openedBy = $actor?->id
                    ?? $lockedRes->verified_by
                    ?? $lockedRes->created_by
                    ?? User::query()->value('id');

                $session = TableSession::query()->create([
                    'reservation_id' => $lockedRes->id,
                    'customer_name' => $lockedRes->customer_name,
                    'shift_date' => $shiftDate,
                    'status' => SessionStatus::Active,
                    'is_open_time' => false,
                    'started_at' => $slotStart,
                    'scheduled_end_at' => $scheduledEnd,
                    'opened_by' => $openedBy,
                    'notes' => $lockedRes->notes,
                ]);

                $session->segments()->create([
                    'billiard_table_id' => $lockedTable->id,
                    'hourly_rate' => $lockedTable->rateForHour($currentSlotHour),
                    'started_at' => $slotStart,
                ]);

                Tab::query()->create([
                    'code' => Tab::generateCode($shiftDate),
                    'type' => TabType::Table,
                    'table_session_id' => $session->id,
                    'customer_name' => $lockedRes->customer_name,
                    'shift_date' => $shiftDate,
                    'status' => TabStatus::Open,
                    'opened_by' => $openedBy,
                ]);

                $activated++;
            });
        }

        return $activated;
    }

    /**
     * Find the earliest active reservation slot on a table that overlaps [windowStart, windowEnd).
     */
    public function findConflictingReservationSlot(
        BilliardTable $table,
        ?int $excludedReservationId,
        CarbonImmutable $windowStart,
        CarbonImmutable $windowEnd,
    ): ?ReservationSlot {
        $shiftDate = Shift::dateFor($windowStart)->toDateString();

        $slots = ReservationSlot::query()
            ->with('reservation')
            ->where('billiard_table_id', $table->id)
            ->whereDate('shift_date', $shiftDate)
            ->whereNull('released_at')
            ->when($excludedReservationId !== null, fn ($q) => $q->where('reservation_id', '!=', $excludedReservationId))
            ->orderBy('slot_hour')
            ->get();

        foreach ($slots as $slot) {
            if ($slot->reservation === null) {
                continue;
            }
            $slotStart = Shift::slotStart($shiftDate, (int) $slot->slot_hour);
            $slotEnd = $slotStart->addHour();

            if ($slotStart->lt($windowEnd) && $slotEnd->gt($windowStart)) {
                return $slot;
            }
        }

        return null;
    }

    /**
     * Automatically end fixed-time walk-in sessions once scheduled_end_at is reached so the table becomes available.
     */
    public function autoCompleteExpiredFixedSessions(?DateTimeInterface $now = null): int
    {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));

        $expired = TableSession::query()
            ->where('status', SessionStatus::Active->value)
            ->where('is_open_time', false)
            ->whereNotNull('scheduled_end_at')
            ->where('scheduled_end_at', '<=', $now)
            ->get();

        if ($expired->isEmpty()) {
            return 0;
        }

        $count = 0;

        foreach ($expired as $session) {
            DB::transaction(function () use ($session, &$count): void {
                /** @var TableSession $locked */
                $locked = TableSession::query()->lockForUpdate()->findOrFail($session->id);

                if ($locked->status !== SessionStatus::Active || $locked->is_open_time || $locked->scheduled_end_at === null) {
                    return;
                }

                $endAt = CarbonImmutable::instance($locked->scheduled_end_at)->setTimezone(config('app.timezone'));
                $sessionStart = CarbonImmutable::instance($locked->started_at)->setTimezone(config('app.timezone'));
                $totalFixedMinutes = max(60, (int) round($sessionStart->diffInSeconds($endAt) / 60));
                $closedMinutes = (int) $locked->segments()->whereNotNull('ended_at')->sum('minutes');
                $remainingMinutes = max(0, $totalFixedMinutes - $closedMinutes);
                $openSegments = $locked->segments()->whereNull('ended_at')->lockForUpdate()->get();

                foreach ($openSegments as $segment) {
                    $minutes = $openSegments->count() === 1
                        ? $remainingMinutes
                        : SessionSegment::calculateMinutes($segment->started_at, $endAt);
                    $amount = SessionSegment::calculateAmount($minutes, $segment->hourly_rate);

                    $segment->update([
                        'ended_at' => $endAt,
                        'minutes' => $minutes,
                        'amount' => $amount,
                    ]);
                }

                $locked->update([
                    'status' => SessionStatus::Stopped,
                    'ended_at' => $endAt,
                ]);

                $count++;
            });
        }

        return $count;
    }

    /**
     * Seat a waiting-list party onto a vacant billiard table.
     */
    public function seatWaitingParty(
        WaitingListEntry $entry,
        BilliardTable $table,
        User $staff,
        ?DateTimeInterface $now = null,
    ): TableSession {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));

        return DB::transaction(function () use ($entry, $table, $staff, $now): TableSession {
            /** @var WaitingListEntry $lockedEntry */
            $lockedEntry = WaitingListEntry::query()->lockForUpdate()->findOrFail($entry->id);

            if ($lockedEntry->status !== WaitingListStatus::Waiting) {
                throw ValidationException::withMessages(['waiting_list' => 'This party is no longer waiting.']);
            }

            $session = $this->startSession(
                table: $table,
                staff: $staff,
                customerName: $lockedEntry->customer_name,
                notes: $lockedEntry->notes,
                now: $now,
            );

            $lockedEntry->update([
                'status' => WaitingListStatus::Seated,
                'table_session_id' => $session->id,
                'seated_at' => $now,
            ]);

            return $session;
        });
    }

    private function assertNoConflictingReservation(
        BilliardTable $table,
        ?Reservation $allowedReservation,
        CarbonImmutable $now,
    ): void {
        $currentSlotHour = $this->matrixService->currentSlotHour($now);

        if ($currentSlotHour === null) {
            return;
        }

        $shiftDate = Shift::dateFor($now)->toDateString();

        $conflict = ReservationSlot::query()
            ->with('reservation')
            ->where('billiard_table_id', $table->id)
            ->whereDate('shift_date', $shiftDate)
            ->where('slot_hour', $currentSlotHour)
            ->whereNull('released_at')
            ->when($allowedReservation !== null, fn ($q) => $q->where('reservation_id', '!=', $allowedReservation->id))
            ->first();

        if ($conflict !== null && $conflict->reservation !== null) {
            throw ValidationException::withMessages([
                'table' => "{$table->name} is locked by reservation {$conflict->reservation->code} ({$conflict->reservation->customer_name}) for ".Shift::slotLabel($currentSlotHour).'.',
            ]);
        }
    }
}
