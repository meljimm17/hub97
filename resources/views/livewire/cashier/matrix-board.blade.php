<?php

use App\Enums\ReservationSource;
use App\Enums\ReservationStatus;
use App\Enums\WaitingListStatus;
use App\Models\BilliardTable;
use App\Models\Reservation;
use App\Models\WaitingListEntry;
use App\Services\TableMatrixService;
use App\Services\TableSessionService;
use App\Support\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

new class extends Component
{
    public string $selectedDate = '';

    /**
     * Keyed by "YYYY-MM-DD|tableId|slotHour" => ['shift_date' => ..., 'billiard_table_id' => ..., 'slot_hour' => ..., 'table_name' => ..., 'rate' => ...]
     *
     * @var array<string, array{shift_date: string, billiard_table_id: int, slot_hour: int, table_name: string, rate: float}>
     */
    public array $selectedSlots = [];

    // Walk-in / phone reservation form
    public string $resCustomerName = '';

    public string $resCustomerMobile = '';

    public string $resNotes = '';

    // Waiting list form
    public string $waitCustomerName = '';

    public string $waitCustomerMobile = '';

    public int $waitPartySize = 2;

    public string $waitPreferredType = '';

    public string $waitNotes = '';

    /** @var array<int, int|string> */
    public array $seatTableChoice = [];

    public ?string $flashBanner = null;

    public function mount(): void
    {
        $this->selectedDate = Shift::today()->toDateString();
    }

    public function previousDay(): void
    {
        $today = Shift::today();
        $current = CarbonImmutable::parse($this->selectedDate, config('app.timezone'))->startOfDay();
        if ($current->gt($today)) {
            $this->selectedDate = $current->subDay()->toDateString();
        }
    }

    public function nextDay(): void
    {
        $current = CarbonImmutable::parse($this->selectedDate, config('app.timezone'))->startOfDay();
        $this->selectedDate = $current->addDay()->toDateString();
    }

    public function jumpToToday(): void
    {
        $this->selectedDate = Shift::today()->toDateString();
    }

    public function updatedSelectedDate(string $value): void
    {
        $today = Shift::today();
        $parsed = CarbonImmutable::parse($value ?: $today->toDateString(), config('app.timezone'))->startOfDay();
        if ($parsed->lt($today)) {
            $this->selectedDate = $today->toDateString();
        }
    }

    public function toggleSlot(int $tableId, int $slotHour): void
    {
        $key = "{$this->selectedDate}|{$tableId}|{$slotHour}";

        if (isset($this->selectedSlots[$key])) {
            unset($this->selectedSlots[$key]);

            return;
        }

        $table = BilliardTable::query()->findOrFail($tableId);
        $this->selectedSlots[$key] = [
            'shift_date' => $this->selectedDate,
            'billiard_table_id' => $table->id,
            'slot_hour' => $slotHour,
            'table_name' => $table->name,
            'rate' => (float) $table->hourly_rate,
        ];
    }

    public function removeSelectedSlot(string $key): void
    {
        unset($this->selectedSlots[$key]);
    }

    public function clearSelection(): void
    {
        $this->selectedSlots = [];
    }

    public function createWalkInReservation(TableMatrixService $matrixService): void
    {
        $validated = $this->validate([
            'resCustomerName' => ['required', 'string', 'max:120'],
            'resCustomerMobile' => ['required', 'string', 'max:30'],
            'resNotes' => ['nullable', 'string', 'max:255'],
        ]);

        $slotsPayload = array_values(array_map(fn (array $s) => [
            'billiard_table_id' => $s['billiard_table_id'],
            'shift_date' => $s['shift_date'],
            'slot_hour' => $s['slot_hour'],
        ], $this->selectedSlots));

        $reservation = $matrixService->createReservation(
            slots: $slotsPayload,
            customerName: $validated['resCustomerName'],
            customerMobile: $validated['resCustomerMobile'],
            customerEmail: null,
            source: ReservationSource::WalkIn,
            status: ReservationStatus::Confirmed,
            actor: auth()->user(),
            notes: $validated['resNotes'] ?: null,
        );

        $this->selectedSlots = [];
        $this->resCustomerName = '';
        $this->resCustomerMobile = '';
        $this->resNotes = '';
        $this->flashBanner = "Reserved {$reservation->code} for {$reservation->customer_name}.";
    }

    public function checkInFromMatrix(int $reservationId, int $tableId, TableSessionService $sessionService): void
    {
        $reservation = Reservation::query()->findOrFail($reservationId);
        $table = BilliardTable::query()->findOrFail($tableId);

        $sessionService->startSession(
            table: $table,
            staff: auth()->user(),
            customerName: $reservation->customer_name,
            reservation: $reservation,
        );

        $this->redirect(route('cashier.pos'), navigate: true);
    }

    public function cancelReservation(int $reservationId, TableMatrixService $matrixService): void
    {
        $reservation = Reservation::query()->findOrFail($reservationId);
        $matrixService->releaseReservation($reservation, ReservationStatus::Cancelled, 'Cancelled at cashier desk');
        $this->flashBanner = "Cancelled reservation {$reservation->code} and released its slot(s).";
    }

    public function addToWaitingList(): void
    {
        $validated = $this->validate([
            'waitCustomerName' => ['required', 'string', 'max:120'],
            'waitCustomerMobile' => ['nullable', 'string', 'max:30'],
            'waitPartySize' => ['required', 'integer', 'min:1', 'max:20'],
            'waitPreferredType' => ['nullable', 'in:,standard,vip'],
            'waitNotes' => ['nullable', 'string', 'max:255'],
        ]);

        WaitingListEntry::query()->create([
            'shift_date' => Shift::today()->toDateString(),
            'customer_name' => trim($validated['waitCustomerName']),
            'customer_mobile' => $validated['waitCustomerMobile'] ? trim($validated['waitCustomerMobile']) : null,
            'party_size' => $validated['waitPartySize'],
            'preferred_type' => $validated['waitPreferredType'] !== '' ? $validated['waitPreferredType'] : null,
            'status' => WaitingListStatus::Waiting,
            'created_by' => auth()->id(),
            'notes' => $validated['waitNotes'] ? trim($validated['waitNotes']) : null,
        ]);

        $name = $validated['waitCustomerName'];
        $this->waitCustomerName = '';
        $this->waitCustomerMobile = '';
        $this->waitPartySize = 2;
        $this->waitPreferredType = '';
        $this->waitNotes = '';
        $this->flashBanner = "Added {$name} to today's waiting list.";
    }

    public function seatWaitingEntry(int $entryId, TableSessionService $sessionService): void
    {
        $chosenTableId = (int) ($this->seatTableChoice[$entryId] ?? 0);
        if ($chosenTableId <= 0) {
            throw ValidationException::withMessages([
                "seat_{$entryId}" => 'Choose a vacant table first.',
            ]);
        }

        $entry = WaitingListEntry::query()->findOrFail($entryId);
        $table = BilliardTable::query()->findOrFail($chosenTableId);

        $sessionService->seatWaitingParty($entry, $table, auth()->user());
        $this->redirect(route('cashier.pos'), navigate: true);
    }

    public function cancelWaitingEntry(int $entryId): void
    {
        $entry = WaitingListEntry::query()->findOrFail($entryId);
        $entry->update(['status' => WaitingListStatus::Cancelled]);
        $this->flashBanner = "Removed {$entry->customer_name} from the waiting list.";
    }

    /**
     * @return array<string, mixed>
     */
    public function with(TableMatrixService $matrixService): array
    {
        $todayShift = Shift::today();
        $matrix = $matrixService->buildMatrix($this->selectedDate);

        $waitingEntries = WaitingListEntry::query()
            ->whereDate('shift_date', $todayShift->toDateString())
            ->where('status', WaitingListStatus::Waiting->value)
            ->orderBy('id')
            ->get();

        $vacantTables = BilliardTable::query()
            ->where('is_active', true)
            ->whereDoesntHave('activeSegment')
            ->orderBy('sort_order')
            ->get();

        $selectionTotal = round(array_sum(array_column($this->selectedSlots, 'rate')), 2);

        return [
            'todayShift' => $todayShift,
            'dateObj' => $matrix['shift_date'],
            'isToday' => $matrix['shift_date']->equalTo($todayShift),
            'tables' => $matrix['tables'],
            'slotHours' => $matrix['slot_hours'],
            'cells' => $matrix['cells'],
            'waitingEntries' => $waitingEntries,
            'vacantTables' => $vacantTables,
            'selectionTotal' => $selectionTotal,
        ];
    }
}; ?>

<div wire:poll.5s class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
    @if ($flashBanner)
        <div class="mb-5 flex items-center justify-between gap-4 rounded-lg border border-pine/30 bg-white px-4 py-3 text-sm text-forest shadow-sm">
            <span class="font-medium">{{ $flashBanner }}</span>
            <button type="button" wire:click="$set('flashBanner', null)" class="text-xs text-charcoal/50 hover:text-charcoal">Dismiss</button>
        </div>
    @endif

    <div class="grid items-start gap-6 lg:grid-cols-12">
        <!-- LEFT 8 COLS: LIVE MULTI-TABLE TIME MATRIX -->
        <div class="lg:col-span-8">
            <div class="rounded-lg border border-sage bg-surface p-4 sm:p-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 class="text-lg font-semibold tracking-tight text-forest">Live Multi-Table Availability Matrix</h1>
                        <p class="text-xs text-charcoal/60">Shared live across Online Reservations, Owner & Cashier Walk-Ins</p>
                    </div>

                    <!-- Date Controls -->
                    <div class="flex items-center gap-1.5">
                        <button
                            type="button"
                            wire:click="previousDay"
                            @disabled($isToday)
                            class="rounded-lg border border-sage bg-white px-2.5 py-1.5 text-xs font-semibold text-charcoal shadow-sm transition hover:border-pine disabled:cursor-not-allowed disabled:opacity-40"
                        >
                            &lt;
                        </button>

                        <label class="relative inline-flex cursor-pointer items-center gap-2 rounded-lg border border-sage bg-white px-3 py-1.5 text-xs font-semibold text-forest shadow-sm hover:border-pine">
                            <span>{{ $dateObj->format('D, M j, Y') }}</span>
                            <input
                                type="date"
                                wire:model.live="selectedDate"
                                min="{{ $todayShift->toDateString() }}"
                                class="absolute inset-0 cursor-pointer opacity-0"
                            >
                        </label>

                        <button
                            type="button"
                            wire:click="nextDay"
                            class="rounded-lg border border-sage bg-white px-2.5 py-1.5 text-xs font-semibold text-charcoal shadow-sm transition hover:border-pine"
                        >
                            &gt;
                        </button>

                        @if (! $isToday)
                            <button
                                type="button"
                                wire:click="jumpToToday"
                                class="rounded-lg bg-forest px-2.5 py-1.5 text-xs font-medium text-white hover:bg-pine"
                            >
                                Today
                            </button>
                        @endif
                    </div>
                </div>

                <!-- Status Legend -->
                <div class="mt-3.5 flex flex-wrap items-center gap-4 rounded-lg border border-sage bg-white px-3.5 py-2 text-xs text-charcoal/80">
                    <span class="inline-flex items-center gap-1.5">
                        <span class="h-2.5 w-2.5 rounded-full bg-lime"></span> Available
                    </span>
                    <span class="inline-flex items-center gap-1.5">
                        <span class="h-2.5 w-2.5 rounded-full bg-selected"></span> Selected
                    </span>
                    <span class="inline-flex items-center gap-1.5">
                        <span class="h-2.5 w-2.5 rounded-full bg-forest"></span> Playing Now
                    </span>
                    <span class="inline-flex items-center gap-1.5">
                        <span class="h-2.5 w-2.5 rounded-full bg-charcoal/40"></span> Booked
                    </span>
                    <span class="inline-flex items-center gap-1.5">
                        <span class="h-2.5 w-2.5 rounded-full border border-charcoal/40 bg-transparent"></span> Closed
                    </span>
                </div>

                @error('slots')
                    <div class="mt-3 rounded-lg border border-red-300 bg-red-50 px-3.5 py-2 text-xs font-medium text-red-800">{{ $message }}</div>
                @enderror

                <!-- Matrix Table -->
                <div class="mt-4 overflow-x-auto rounded-lg border border-sage bg-white">
                    <table class="min-w-full border-collapse text-xs">
                        <thead>
                            <tr class="border-b border-sage bg-surface/80">
                                <th class="sticky left-0 z-10 border-r border-sage bg-surface px-3 py-2.5 text-left font-semibold text-charcoal">
                                    Shift Slot
                                </th>
                                @foreach ($tables as $table)
                                    <th class="min-w-[125px] border-r border-sage px-2.5 py-2.5 text-left last:border-r-0">
                                        <div class="font-semibold text-forest">{{ $table->name }}</div>
                                        <div class="text-[11px] font-normal tabular-nums text-charcoal/60">
                                            {{ $table->type->label() }} · ₱{{ number_format((float) $table->hourly_rate, 0) }}/hr
                                        </div>
                                    </th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-sage">
                            @foreach ($slotHours as $hour)
                                <tr>
                                    <td class="sticky left-0 z-10 whitespace-nowrap border-r border-sage bg-canvas px-3 py-2.5 font-medium tabular-nums text-charcoal">
                                        {{ \App\Support\Shift::slotLabel($hour) }}
                                    </td>

                                    @foreach ($tables as $table)
                                        @php
                                            $cell = $cells[$hour][$table->id];
                                            $slotKey = "{$dateObj->toDateString()}|{$table->id}|{$hour}";
                                            $isSelected = isset($selectedSlots[$slotKey]);
                                        @endphp

                                        <td class="border-r border-sage p-1.5 align-top last:border-r-0">
                                            @if ($cell['state'] === 'available')
                                                <button
                                                    type="button"
                                                    wire:click="toggleSlot({{ $table->id }}, {{ $hour }})"
                                                    @class([
                                                        'flex w-full flex-col items-start rounded-md border px-2.5 py-2 text-left transition',
                                                        'border-selected bg-lime text-white shadow-sm' => $isSelected,
                                                        'border-sage bg-canvas/50 hover:border-pine hover:bg-white' => ! $isSelected,
                                                    ])
                                                >
                                                    <span class="font-semibold tabular-nums">₱{{ number_format($cell['rate'], 0) }}/hr</span>
                                                    <span @class([
                                                        'mt-0.5 text-[11px] font-medium',
                                                        'text-white' => $isSelected,
                                                        'text-selected' => ! $isSelected,
                                                    ])>{{ $isSelected ? 'Selected ✓' : 'Available' }}</span>
                                                </button>
                                            @elseif ($cell['state'] === 'playing')
                                                <div class="rounded-md bg-forest px-2.5 py-2 text-white">
                                                    <div class="flex items-center gap-1 font-semibold">
                                                        <span class="h-1.5 w-1.5 rounded-full bg-lime"></span>
                                                        Playing
                                                    </div>
                                                    <div class="mt-0.5 truncate text-[11px] text-white/85">{{ $cell['customer'] }}</div>
                                                </div>
                                            @elseif ($cell['state'] === 'booked')
                                                <div class="rounded-md border border-sage bg-surface px-2.5 py-2">
                                                    <div class="flex items-center justify-between gap-1">
                                                        <span class="font-semibold text-charcoal">{{ $cell['reservation_code'] }}</span>
                                                        <span class="text-[10px] text-charcoal/60">Booked</span>
                                                    </div>
                                                    <div class="truncate text-[11px] text-charcoal/80">{{ $cell['customer'] }}</div>
                                                    <div class="text-[10px] text-pine">{{ $cell['reservation_status_label'] }}</div>

                                                    <div class="mt-1.5 flex items-center gap-1">
                                                        @if (! empty($cell['can_check_in']))
                                                            <button
                                                                type="button"
                                                                wire:click="checkInFromMatrix({{ $cell['reservation_id'] }}, {{ $table->id }})"
                                                                class="rounded bg-forest px-1.5 py-0.5 text-[10px] font-medium text-white hover:bg-pine"
                                                            >
                                                                Check In
                                                            </button>
                                                        @endif
                                                        <button
                                                            type="button"
                                                            wire:click="cancelReservation({{ $cell['reservation_id'] }})"
                                                            class="rounded border border-sage bg-white px-1.5 py-0.5 text-[10px] text-red-700 hover:bg-red-50"
                                                        >
                                                            Release
                                                        </button>
                                                    </div>
                                                </div>
                                            @else
                                                <div class="rounded-md border border-sage/60 bg-surface/40 px-2.5 py-2 text-charcoal/40">
                                                    <div class="font-medium">Closed</div>
                                                    <div class="text-[10px]">Past slot</div>
                                                </div>
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- RIGHT 4 COLS: WALK-IN RESERVATION SUMMARY + WAITING LIST QUEUE -->
        <div class="space-y-6 lg:col-span-4">
            <!-- Walk-In / Phone Reservation Summary -->
            <div class="rounded-lg border border-sage bg-surface p-4 sm:p-5">
                <div class="flex items-center justify-between">
                    <h2 class="text-base font-semibold text-forest">Desk / Phone Reservation</h2>
                    @if ($selectedSlots !== [])
                        <button type="button" wire:click="clearSelection" class="text-xs text-charcoal/55 hover:text-red-700">Clear</button>
                    @endif
                </div>
                <p class="mt-0.5 text-xs text-charcoal/60">Click available cells on the matrix to lock slots for walk-in or phone callers.</p>

                @if ($selectedSlots === [])
                    <div class="mt-3 rounded-lg border border-sage bg-white p-4 text-center text-xs text-charcoal/50">
                        No time slots selected yet.
                    </div>
                @else
                    <div class="mt-3 space-y-1.5 rounded-lg border border-sage bg-white p-3 text-xs">
                        @foreach ($selectedSlots as $key => $s)
                            <div class="flex items-center justify-between gap-2">
                                <div>
                                    <span class="font-semibold text-charcoal">{{ $s['table_name'] }}</span>
                                    <span class="text-charcoal/65">· {{ $s['shift_date'] }} · {{ \App\Support\Shift::slotLabel($s['slot_hour']) }}</span>
                                </div>
                                <div class="flex items-center gap-2">
                                    <span class="font-medium tabular-nums">₱{{ number_format($s['rate'], 2) }}</span>
                                    <button type="button" wire:click="removeSelectedSlot('{{ $key }}')" class="text-charcoal/40 hover:text-red-700">✕</button>
                                </div>
                            </div>
                        @endforeach

                        <div class="flex justify-between border-t border-sage pt-2 font-semibold tabular-nums text-forest">
                            <span>Total ({{ count($selectedSlots) }} slot{{ count($selectedSlots) > 1 ? 's' : '' }})</span>
                            <span>₱{{ number_format($selectionTotal, 2) }}</span>
                        </div>
                    </div>

                    <form wire:submit="createWalkInReservation" class="mt-3 space-y-3">
                        <div>
                            <x-input-label for="res_name" value="Customer Full Name" />
                            <x-text-input id="res_name" wire:model="resCustomerName" type="text" class="mt-1 block w-full text-xs" required />
                            <x-input-error :messages="$errors->get('resCustomerName')" class="mt-1" />
                        </div>

                        <div>
                            <x-input-label for="res_mobile" value="Mobile Number" />
                            <x-text-input id="res_mobile" wire:model="resCustomerMobile" type="text" class="mt-1 block w-full text-xs" placeholder="09XX XXX XXXX" required />
                            <x-input-error :messages="$errors->get('resCustomerMobile')" class="mt-1" />
                        </div>

                        <div>
                            <x-input-label for="res_notes" value="Notes (optional)" />
                            <x-text-input id="res_notes" wire:model="resNotes" type="text" class="mt-1 block w-full text-xs" />
                        </div>

                        <x-primary-button class="w-full text-xs">Lock & Confirm Reservation</x-primary-button>
                    </form>
                @endif
            </div>

            <!-- WAITING LIST QUEUE -->
            <div class="rounded-lg border border-sage bg-surface p-4 sm:p-5">
                <div class="flex items-center justify-between">
                    <div>
                        <h2 class="text-base font-semibold text-forest">Waiting List Queue</h2>
                        <p class="text-xs text-charcoal/60">Queue guests when tables are full</p>
                    </div>
                    <span class="rounded-full bg-forest px-2.5 py-0.5 text-xs font-semibold tabular-nums text-white">
                        {{ $waitingEntries->count() }} waiting
                    </span>
                </div>

                <!-- Waiting List Entries -->
                @if ($waitingEntries->isNotEmpty())
                    <div class="mt-3 space-y-2.5">
                        @foreach ($waitingEntries as $idx => $entry)
                            <div class="rounded-lg border border-sage bg-white p-3 text-xs shadow-sm">
                                <div class="flex items-start justify-between gap-2">
                                    <div>
                                        <span class="font-semibold text-forest">#{{ $idx + 1 }} · {{ $entry->customer_name }}</span>
                                        <div class="mt-0.5 text-[11px] text-charcoal/65">
                                            {{ $entry->party_size }} pax
                                            · {{ $entry->preferred_type ? $entry->preferred_type->label() : 'Any Table' }}
                                            @if ($entry->customer_mobile)
                                                · {{ $entry->customer_mobile }}
                                            @endif
                                        </div>
                                        @if ($entry->notes)
                                            <div class="mt-0.5 text-[11px] text-charcoal/55">{{ $entry->notes }}</div>
                                        @endif
                                    </div>
                                    <button
                                        type="button"
                                        wire:click="cancelWaitingEntry({{ $entry->id }})"
                                        class="text-[11px] text-charcoal/45 hover:text-red-700"
                                    >
                                        Remove
                                    </button>
                                </div>

                                @if ($vacantTables->isNotEmpty())
                                    <div class="mt-2.5 flex items-center gap-1.5 border-t border-sage pt-2">
                                        <select
                                            wire:model="seatTableChoice.{{ $entry->id }}"
                                            class="block w-full rounded-md border-sage bg-canvas py-1 pl-2 pr-6 text-xs text-charcoal focus:border-pine focus:ring-pine"
                                        >
                                            <option value="">Choose vacant table...</option>
                                            @foreach ($vacantTables as $vt)
                                                <option value="{{ $vt->id }}">{{ $vt->name }} ({{ $vt->type->label() }})</option>
                                            @endforeach
                                        </select>
                                        <button
                                            type="button"
                                            wire:click="seatWaitingEntry({{ $entry->id }})"
                                            class="shrink-0 rounded-md bg-forest px-2.5 py-1 text-xs font-medium text-white hover:bg-pine"
                                        >
                                            Seat Now
                                        </button>
                                    </div>
                                    @error("seat_{$entry->id}")
                                        <div class="mt-1 text-[11px] text-red-700">{{ $message }}</div>
                                    @enderror
                                @else
                                    <div class="mt-2 text-[11px] text-amber-700">All 5 tables currently occupied</div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @else
                    <div class="mt-3 rounded-lg border border-sage bg-white p-3.5 text-center text-xs text-charcoal/50">
                        Queue is currently empty.
                    </div>
                @endif

                <!-- Add to Waiting List Form -->
                <form wire:submit="addToWaitingList" class="mt-4 space-y-2.5 border-t border-sage pt-4">
                    <div class="text-xs font-semibold uppercase tracking-wide text-charcoal/70">Add Party to Queue</div>

                    <div class="grid grid-cols-3 gap-2">
                        <div class="col-span-2">
                            <x-text-input wire:model="waitCustomerName" type="text" placeholder="Guest name" class="block w-full text-xs" required />
                        </div>
                        <div>
                            <x-text-input wire:model="waitPartySize" type="number" min="1" max="20" placeholder="Pax" class="block w-full text-xs tabular-nums" required />
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-2">
                        <x-text-input wire:model="waitCustomerMobile" type="text" placeholder="Mobile (optional)" class="block w-full text-xs" />
                        <select wire:model="waitPreferredType" class="rounded-lg border-sage bg-white text-xs text-charcoal focus:border-pine focus:ring-pine">
                            <option value="">Any Table</option>
                            <option value="standard">Standard</option>
                            <option value="vip">VIP Room</option>
                        </select>
                    </div>

                    <x-text-input wire:model="waitNotes" type="text" placeholder="Notes (optional)" class="block w-full text-xs" />

                    <x-secondary-button type="submit" class="w-full text-xs">+ Join Waiting List</x-secondary-button>
                </form>
            </div>
        </div>
    </div>
</div>
