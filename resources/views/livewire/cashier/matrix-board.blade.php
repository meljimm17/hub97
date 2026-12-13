<?php

use App\Enums\ReservationSource;
use App\Enums\ReservationStatus;
use App\Enums\WaitingListStatus;
use App\Models\BilliardTable;
use App\Models\Reservation;
use App\Models\WaitingListEntry;
use App\Services\TableMatrixService;
use App\Services\TableSessionService;
use App\Support\InputRules;
use App\Support\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

new class extends Component
{
    public function boot(): void
    {
        abort_unless(auth()->user()?->hasRole('cashier', 'owner'), 403);
    }

    public string $selectedDate = '';

    /**
     * Fallback server-side slot map (used by Volt tests); UI uses instant 0ms Alpine slot selection + submitWalkInReservation().
     *
     * @var array<string, array{shift_date: string, billiard_table_id: int, slot_hour: int, table_name: string, rate: float}>
     */
    public array $selectedSlots = [];

    public string $resCustomerName = '';

    public string $resCustomerMobile = '';

    public string $resNotes = '';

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

    /**
     * Instant Alpine submit entrypoint: receives selected slots + guest details in 1 round-trip.
     *
     * @param  list<array{billiard_table_id: int, shift_date: string, slot_hour: int}>  $slots
     */
    public function submitWalkInReservation(
        array $slots,
        string $customerName,
        string $customerMobile,
        string $notes,
        TableMatrixService $matrixService,
    ): void {
        if (trim($customerName) === '' || trim($customerMobile) === '') {
            throw ValidationException::withMessages([
                'resCustomerName' => 'Enter customer name and mobile number.',
            ]);
        }

        $mobileCheck = validator(
            ['resCustomerMobile' => $customerMobile],
            ['resCustomerMobile' => ['required', 'string', 'max:30', InputRules::phMobile()]],
        );
        if ($mobileCheck->fails()) {
            throw ValidationException::withMessages([
                'resCustomerMobile' => $mobileCheck->errors()->first('resCustomerMobile'),
            ]);
        }

        $reservation = $matrixService->createReservation(
            slots: $slots,
            customerName: $customerName,
            customerMobile: $customerMobile,
            customerEmail: null,
            source: ReservationSource::WalkIn,
            status: ReservationStatus::Confirmed,
            actor: auth()->user(),
            notes: trim($notes) !== '' ? trim($notes) : null,
        );

        $this->selectedSlots = [];
        $this->dispatch('reservation-created');
        $this->flashBanner = "Reserved {$reservation->code} for {$reservation->customer_name}.";
    }

    // Backwards-compatible methods for Volt tests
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

    public function createWalkInReservation(TableMatrixService $matrixService): void
    {
        $validated = $this->validate([
            'resCustomerName' => ['required', 'string', 'max:120', InputRules::personName()],
            'resCustomerMobile' => ['required', 'string', 'max:30', InputRules::phMobile()],
            'resNotes' => ['nullable', 'string', 'max:255'],
        ]);

        $slotsPayload = array_values(array_map(fn (array $s) => [
            'billiard_table_id' => $s['billiard_table_id'],
            'shift_date' => $s['shift_date'],
            'slot_hour' => $s['slot_hour'],
        ], $this->selectedSlots));

        $this->submitWalkInReservation(
            $slotsPayload,
            $validated['resCustomerName'],
            $validated['resCustomerMobile'],
            (string) ($validated['resNotes'] ?? ''),
            $matrixService,
        );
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
            'waitCustomerName' => ['required', 'string', 'max:120', InputRules::personName()],
            'waitCustomerMobile' => ['nullable', 'string', 'max:30', InputRules::phMobile()],
            'waitPartySize' => ['required', 'integer', 'min:1', 'max:20'],
            'waitPreferredType' => ['nullable', 'in:,standard,vip'],
            'waitNotes' => ['nullable', 'string', 'max:255'],
        ]);

        $shiftDate = Shift::today()->toDateString();
        $waitName = trim($validated['waitCustomerName']);

        // Temporarily disabled for TC-N06 screenshot — restore on user request
        // $duplicateWaiting = WaitingListEntry::query()
        //     ->whereDate('shift_date', $shiftDate)
        //     ->where('status', WaitingListStatus::Waiting->value)
        //     ->whereRaw('LOWER(TRIM(customer_name)) = ?', [strtolower($waitName)])
        //     ->exists();
        //
        // if ($duplicateWaiting) {
        //     throw ValidationException::withMessages([
        //         'waitCustomerName' => "\"{$waitName}\" is already on the waiting list.",
        //     ]);
        // }

        WaitingListEntry::query()->create([
            'shift_date' => $shiftDate,
            'customer_name' => $waitName,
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

        $tableRows = Cache::remember('hub97:active_tables_v2', 30, fn () => BilliardTable::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get()
            ->map(fn (BilliardTable $t) => $t->getAttributes())
            ->all()
        );
        $allTables = BilliardTable::hydrate($tableRows);

        $busyIds = \App\Models\SessionSegment::query()->whereNull('ended_at')->pluck('billiard_table_id')->all();
        $vacantTables = $allTables->reject(fn (BilliardTable $t) => in_array($t->id, $busyIds, true))->values();

        $slotLabels = [];
        foreach ($matrix['slot_hours'] as $h) {
            $slotLabels[$h] = Shift::slotLabel($h);
        }

        return [
            'todayShift' => $todayShift,
            'dateObj' => $matrix['shift_date'],
            'isToday' => $matrix['shift_date']->equalTo($todayShift),
            'tables' => $matrix['tables'],
            'slotHours' => $matrix['slot_hours'],
            'slotLabels' => $slotLabels,
            'cells' => $matrix['cells'],
            'waitingEntries' => $waitingEntries,
            'vacantTables' => $vacantTables,
        ];
    }
}; ?>

<div
    wire:poll.5s.visible
    x-on:reservation-created.window="picked = {}; guestName = ''; guestMobile = ''; guestNotes = ''"
    x-data="{
        picked: {},
        slotLabels: @js($slotLabels),
        guestName: '',
        guestMobile: '',
        guestNotes: '',

        togglePick(dateStr, tableId, tableName, hour, rate) {
            const key = `${dateStr}|${tableId}|${hour}`;
            if (this.picked[key]) {
                delete this.picked[key];
            } else {
                this.picked[key] = {
                    key,
                    shift_date: dateStr,
                    billiard_table_id: tableId,
                    table_name: tableName,
                    slot_hour: hour,
                    label: this.slotLabels[hour] || '',
                    rate: Number(rate),
                };
            }
        },
        isPicked(dateStr, tableId, hour) {
            return Boolean(this.picked[`${dateStr}|${tableId}|${hour}`]);
        },
        pickedList() {
            return Object.values(this.picked);
        },
        pickedTotal() {
            return this.pickedList().reduce((s, x) => s + x.rate, 0);
        },
        formatPeso(val) {
            return '₱' + Number(val || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }
    }"
    class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8"
>
    <x-flash-banner :message="$flashBanner" type="success" />

    <div class="grid items-start gap-6 lg:grid-cols-12">
        <!-- LEFT 8 COLS: LIVE MULTI-TABLE TIME MATRIX -->
        <div class="lg:col-span-8">
            <div class="rounded-lg border border-sage bg-surface p-4 sm:p-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 class="text-lg font-semibold tracking-tight text-forest">Live Multi-Table Availability Matrix</h1>
                        <p class="text-xs text-charcoal/60">Shared live across Online Reservations, Owner & Cashier Walk-Ins</p>
                    </div>

                    <div class="flex items-center gap-1.5">
                        <button
                            type="button"
                            wire:click="previousDay"
                            wire:loading.attr="disabled"
                            @disabled($isToday)
                            class="rounded-lg border border-sage bg-white px-2.5 py-1.5 text-xs font-semibold text-charcoal shadow-sm transition hover:border-pine disabled:cursor-not-allowed disabled:opacity-40"
                        >
                            &lt;
                        </button>

                        <label class="relative inline-flex cursor-pointer items-center gap-2 rounded-lg border border-sage bg-white px-3 py-1.5 text-xs font-semibold text-forest shadow-sm hover:border-pine">
                            <span wire:loading.remove wire:target="previousDay,nextDay,jumpToToday,selectedDate">{{ $dateObj->format('D, M j, Y') }}</span>
                            <span wire:loading wire:target="previousDay,nextDay,jumpToToday,selectedDate">Loading…</span>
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
                            wire:loading.attr="disabled"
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

                <!-- Matrix Table (0ms instant slot toggle) -->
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
                                        {{ $slotLabels[$hour] }}
                                    </td>

                                    @foreach ($tables as $table)
                                        @php
                                            $cell = $cells[$hour][$table->id];
                                            $dateStr = $dateObj->toDateString();
                                        @endphp

                                        <td class="border-r border-sage p-1.5 align-top last:border-r-0">
                                            @if ($cell['state'] === 'available')
                                                <button
                                                    type="button"
                                                    @click="togglePick('{{ $dateStr }}', {{ $table->id }}, '{{ addslashes($table->name) }}', {{ $hour }}, {{ $cell['rate'] }})"
                                                    :class="isPicked('{{ $dateStr }}', {{ $table->id }}, {{ $hour }})
                                                        ? 'border-selected bg-selected text-white shadow-sm'
                                                        : 'border-sage bg-canvas/50 hover:border-pine hover:bg-white'"
                                                    class="touch-manipulation flex w-full flex-col items-start rounded-md border px-2.5 py-2.5 text-left transition focus:outline-none focus-visible:ring-2 focus-visible:ring-pine"
                                                >
                                                    <span class="font-semibold tabular-nums">₱{{ number_format($cell['rate'], 0) }}/hr</span>
                                                    <span
                                                        :class="isPicked('{{ $dateStr }}', {{ $table->id }}, {{ $hour }}) ? 'text-white' : 'text-selected'"
                                                        class="mt-0.5 text-[11px] font-medium"
                                                        x-text="isPicked('{{ $dateStr }}', {{ $table->id }}, {{ $hour }}) ? 'Selected ✓' : 'Available'"
                                                    >Available</span>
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

        <!-- RIGHT 4 COLS: INSTANT WALK-IN RESERVATION SUMMARY + WAITING LIST -->
        <div class="space-y-6 lg:col-span-4">
            <div class="rounded-lg border border-sage bg-surface p-4 sm:p-5">
                <div class="flex items-center justify-between">
                    <h2 class="text-base font-semibold text-forest">Desk / Phone Reservation</h2>
                    <button
                        type="button"
                        x-cloak
                        x-show="pickedList().length > 0"
                        @click="picked = {}"
                        class="text-xs text-charcoal/55 hover:text-red-700"
                    >Clear</button>
                </div>
                <p class="mt-0.5 text-xs text-charcoal/60">Click available cells on the matrix to select slots instantaneously.</p>

                <div x-show="pickedList().length === 0" class="mt-3 rounded-lg border border-sage bg-white p-4 text-center text-xs text-charcoal/50">
                    No time slots selected yet.
                </div>

                <div x-cloak x-show="pickedList().length > 0">
                    <div class="mt-3 space-y-1.5 rounded-lg border border-sage bg-white p-3 text-xs">
                        <template x-for="s in pickedList()" :key="s.key">
                            <div class="flex items-center justify-between gap-2">
                                <div>
                                    <span class="font-semibold text-charcoal" x-text="s.table_name"></span>
                                    <span class="text-charcoal/65" x-text="`· ${s.shift_date} · ${s.label}`"></span>
                                </div>
                                <div class="flex items-center gap-2">
                                    <span class="font-medium tabular-nums" x-text="formatPeso(s.rate)"></span>
                                    <button type="button" @click="delete picked[s.key]" class="text-charcoal/40 hover:text-red-700">✕</button>
                                </div>
                            </div>
                        </template>

                        <div class="flex justify-between border-t border-sage pt-2 font-semibold tabular-nums text-forest">
                            <span x-text="`Total (${pickedList().length} slot${pickedList().length > 1 ? 's' : ''})`"></span>
                            <span x-text="formatPeso(pickedTotal())"></span>
                        </div>
                    </div>

                    <form
                        novalidate
                        @submit.prevent="$wire.submitWalkInReservation(pickedList().map(x => ({ billiard_table_id: x.billiard_table_id, shift_date: x.shift_date, slot_hour: x.slot_hour })), guestName, guestMobile, guestNotes)"
                        class="mt-3 space-y-3"
                    >
                        <div>
                            <x-input-label value="Customer Full Name" />
                            <x-text-input x-model="guestName" name="resCustomerName" type="text" class="mt-1 block w-full text-xs" />
                            <x-input-error :messages="$errors->get('resCustomerName')" class="mt-1" />
                        </div>

                        <div>
                            <x-input-label value="Mobile Number (PH)" />
                            <x-text-input x-model="guestMobile" name="resCustomerMobile" type="tel" inputmode="tel" maxlength="13" class="mt-1 block w-full text-xs" placeholder="0917 123 4567" />
                            <x-input-error :messages="$errors->get('resCustomerMobile')" class="mt-1" />
                        </div>

                        <div>
                            <x-input-label value="Notes (optional)" />
                            <x-text-input x-model="guestNotes" type="text" class="mt-1 block w-full text-xs" />
                        </div>

                        <x-primary-button class="w-full text-xs" wire:loading.attr="disabled" wire:target="submitWalkInReservation">
                            <span wire:loading.remove wire:target="submitWalkInReservation">Lock & Confirm Reservation</span>
                            <span wire:loading wire:target="submitWalkInReservation">Locking Slots…</span>
                        </x-primary-button>
                    </form>
                </div>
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
                                            wire:loading.attr="disabled"
                                            class="shrink-0 rounded-md bg-forest px-2.5 py-1 text-xs font-medium text-white hover:bg-pine disabled:opacity-50"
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

                <form wire:submit="addToWaitingList" novalidate class="mt-4 space-y-2.5 border-t border-sage pt-4">
                    <div class="text-xs font-semibold uppercase tracking-wide text-charcoal/70">Add Party to Queue</div>

                    <div class="grid grid-cols-3 gap-2">
                        <div class="col-span-2">
                            <x-text-input wire:model="waitCustomerName" type="text" placeholder="Guest name" class="block w-full text-xs" />
                            <x-input-error :messages="$errors->get('waitCustomerName')" class="mt-1" />
                        </div>
                        <div>
                            <x-text-input wire:model="waitPartySize" type="number" placeholder="Pax" class="block w-full text-xs tabular-nums" />
                            <x-input-error :messages="$errors->get('waitPartySize')" class="mt-1" />
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-2">
                        <div>
                            <x-text-input wire:model="waitCustomerMobile" type="tel" inputmode="tel" maxlength="13" placeholder="09XX (optional)" class="block w-full text-xs" />
                            <x-input-error :messages="$errors->get('waitCustomerMobile')" class="mt-1" />
                        </div>
                        <select wire:model="waitPreferredType" class="rounded-lg border-sage bg-white text-xs text-charcoal focus:border-pine focus:ring-pine">
                            <option value="">Any Table</option>
                            <option value="standard">Standard</option>
                            <option value="vip">VIP Room</option>
                        </select>
                    </div>

                    <x-text-input wire:model="waitNotes" type="text" placeholder="Notes (optional)" class="block w-full text-xs" />

                    <x-secondary-button type="submit" class="w-full text-xs" wire:loading.attr="disabled" wire:target="addToWaitingList">
                        <span wire:loading.remove wire:target="addToWaitingList">+ Join Waiting List</span>
                        <span wire:loading wire:target="addToWaitingList">Adding…</span>
                    </x-secondary-button>
                </form>
            </div>
        </div>
    </div>
</div>
