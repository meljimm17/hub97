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

            $this->assertNoConflictingReservation($lockedDestination, $lockedSession->reservation, $now);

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
     */
    public function switchToOpenTime(TableSession $session): TableSession
    {
        return DB::transaction(function () use ($session): TableSession {
            /** @var TableSession $locked */
            $locked = TableSession::query()->lockForUpdate()->findOrFail($session->id);

            if ($locked->status !== SessionStatus::Active) {
                throw ValidationException::withMessages(['session' => 'Only active sessions can switch to Open Time.']);
            }

            $locked->update([
                'is_open_time' => true,
                'scheduled_end_at' => null,
            ]);

            return $locked->fresh(['segments.table', 'tab', 'reservation']);
        });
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
                $openSegments = $locked->segments()->whereNull('ended_at')->lockForUpdate()->get();

                foreach ($openSegments as $segment) {
                    $minutes = SessionSegment::calculateMinutes($segment->started_at, $endAt);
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
