<?php

use App\Enums\ReservationStatus;
use App\Models\BilliardTable;
use App\Models\Reservation;
use App\Models\Setting;
use App\Services\ReservationFlowService;
use App\Services\TableMatrixService;
use App\Support\InputRules;
use App\Support\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Validate;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

new class extends Component
{
    use WithFileUploads;

    #[Locked]
    public int $step = 1;

    public string $selectedDate = '';

    #[Locked]
    public ?int $reservationId = null;

    // Step 2 fields
    public string $customerName = '';

    public string $customerMobile = '';

    public string $customerEmail = '';

    // Step 3 fields
    public string $gcashReference = '';

    public bool $isDownpayment = false;

    public string $downpaymentAmount = '';

    #[Validate('nullable|image|max:5120')]
    public $paymentScreenshot = null;

    public string $paymentScreenshotData = '';

    public function mount(TableMatrixService $matrixService): void
    {
        $this->selectedDate = Shift::today()->toDateString();

        $matrixService->releaseExpiredHoldsThrottled();

        $savedId = session('hub97_public_reservation_id');
        if ($savedId) {
            $reservation = Reservation::query()->find($savedId);
            if ($reservation !== null && $reservation->status === ReservationStatus::Held && ($reservation->hold_expires_at === null || $reservation->hold_expires_at->isFuture())) {
                $this->reservationId = $reservation->id;
                $this->customerName = $reservation->customer_name ?? '';
                $this->customerMobile = $reservation->customer_mobile ?? '';
                $this->customerEmail = $reservation->customer_email ?? '';

                $savedStep = (int) session('hub97_public_reservation_step', 2);
                $hasDetails = $this->customerName !== '' && $this->customerMobile !== '';
                $this->step = ($savedStep === 3 && $hasDetails) ? 3 : 2;

                return;
            }

            if ($reservation !== null && in_array($reservation->status, [ReservationStatus::PendingVerification, ReservationStatus::Confirmed], true)) {
                $this->reservationId = $reservation->id;
                $this->step = 4;

                return;
            }

            session()->forget(['hub97_public_reservation_id', 'hub97_public_reservation_step']);
        }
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

    public function selectDate(string $date): void
    {
        $today = Shift::today();
        $parsed = CarbonImmutable::parse($date ?: $today->toDateString(), config('app.timezone'))->startOfDay();
        $this->selectedDate = $parsed->lt($today) ? $today->toDateString() : $parsed->toDateString();
    }

    public function updatedSelectedDate(string $value): void
    {
        $this->selectDate($value);
    }

    /**
     * Step 1 -> Step 2: Hold selected slots for 15 minutes.
     *
     * @param  list<array{billiard_table_id: int, shift_date: string, slot_hour: int}>  $slots
     */
    public function continueToDetails(array $slots, ReservationFlowService $flowService): void
    {
        $reservation = $flowService->holdSlots($slots);
        $this->reservationId = $reservation->id;
        $this->step = 2;
        session([
            'hub97_public_reservation_id' => $reservation->id,
            'hub97_public_reservation_step' => 2,
        ]);
        $this->resetErrorBag();
    }

    /**
     * Step 2 -> Step 3: Save customer contact details.
     */
    public function submitDetails(ReservationFlowService $flowService): void
    {
        $validated = $this->validate([
            'customerName' => ['required', 'string', 'max:120', InputRules::personName()],
            'customerMobile' => ['required', 'string', 'max:30', InputRules::phMobile()],
            'customerEmail' => ['required', 'email', 'max:160', InputRules::gmail()],
        ]);

        $reservation = Reservation::query()->findOrFail($this->reservationId);
        $flowService->saveCustomerDetails(
            $reservation,
            $validated['customerName'],
            $validated['customerMobile'],
            $validated['customerEmail'],
        );

        $this->step = 3;
        session(['hub97_public_reservation_step' => 3]);
        $this->resetErrorBag();
    }

    public function goToStep(int $targetStep): void
    {
        if (in_array($targetStep, [2, 3], true) && $this->reservationId !== null) {
            $this->step = $targetStep;
            session(['hub97_public_reservation_step' => $targetStep]);
        }
    }

    /**
     * Step 3 -> Step 4: Upload GCash receipt & submit for Owner verification.
     */
    public function submitPayment(ReservationFlowService $flowService): void
    {
        $this->validate([
            'gcashReference' => ['required', 'string', 'max:80', InputRules::paymentReference()],
            'paymentScreenshot' => ['nullable', 'image', 'max:5120'],
            'downpaymentAmount' => $this->isDownpayment ? ['required', 'numeric', 'gt:0'] : ['nullable'],
        ]);

        if (! $this->paymentScreenshot && $this->paymentScreenshotData === '') {
            throw ValidationException::withMessages(['paymentScreenshot' => 'Please upload your payment receipt screenshot.']);
        }

        $reservation = Reservation::query()->findOrFail($this->reservationId);
        $flowService->submitPaymentProof(
            $reservation,
            $this->gcashReference,
            $this->paymentScreenshot ?: $this->paymentScreenshotData,
            downpaymentAmount: $this->isDownpayment ? (float) $this->downpaymentAmount : null,
        );

        $this->paymentScreenshotData = '';
        $this->step = 4;
        session(['hub97_public_reservation_step' => 4]);
        $this->dispatch('reservation-submitted');
        $this->resetErrorBag();
    }

    public function cancelHoldAndRestart(TableMatrixService $matrixService): void
    {
        if ($this->reservationId !== null) {
            $res = Reservation::query()->find($this->reservationId);
            if ($res !== null && $res->status === ReservationStatus::Held) {
                $matrixService->releaseReservation($res, ReservationStatus::Cancelled, 'Released by customer');
            }
        }

        session()->forget(['hub97_public_reservation_id', 'hub97_public_reservation_step']);
        $this->reservationId = null;
        $this->step = 1;
        $this->customerName = '';
        $this->customerMobile = '';
        $this->customerEmail = '';
        $this->gcashReference = '';
        $this->paymentScreenshot = null;
    }

    /**
     * @return array<string, mixed>
     */
    public function with(TableMatrixService $matrixService): array
    {
        $todayShift = Shift::today();
        $matrix = $matrixService->buildMatrix($this->selectedDate, forOnlinePublic: true);

        $mobileDays = [];
        for ($i = 0; $i < 14; $i++) {
            $d = $todayShift->addDays($i);
            $mobileDays[] = [
                'date' => $d->toDateString(),
                'day' => $d->format('D'),
                'num' => $d->format('j'),
                'month' => $d->format('M'),
            ];
        }

        $slotLabels = [];
        foreach ($matrix['slot_hours'] as $h) {
            $slotLabels[$h] = Shift::slotLabel($h);
        }

        $tablePhotos = [];
        foreach ($matrix['tables'] as $t) {
            /** @var BilliardTable $t */
            $tablePhotos[$t->id] = [
                'name' => $t->name,
                'type' => $t->type->label(),
                'rate' => (float) $t->hourly_rate,
                'url' => $t->photo_path ? Storage::disk('public')->url($t->photo_path) : null,
            ];
        }

        $activeReservation = $this->reservationId
            ? Reservation::query()->with('slots.table')->find($this->reservationId)
            : null;

        return [
            'todayShift' => $todayShift,
            'dateObj' => $matrix['shift_date'],
            'isToday' => $matrix['shift_date']->equalTo($todayShift),
            'mobileDays' => $mobileDays,
            'tables' => $matrix['tables'],
            'tablePhotos' => $tablePhotos,
            'slotHours' => $matrix['slot_hours'],
            'slotLabels' => $slotLabels,
            'cells' => $matrix['cells'],
            'activeReservation' => $activeReservation,
            'paymentChannels' => array_values(array_filter(
                Setting::paymentChannels(),
                fn (array $ch): bool => (bool) ($ch['is_active'] ?? true),
            )) ?: Setting::paymentChannels(),
            'gcashAccountName' => Setting::getValue('gcash_account_name', 'Hub 97 Billiards & Restobar'),
            'gcashAccountNumber' => Setting::getValue('gcash_account_number', '0917 555 0097'),
            'gcashInstructions' => Setting::getValue('gcash_instructions', 'Send exact amount and upload your GCash receipt screenshot.'),
        ];
    }
}; ?>

<div
    x-on:reservation-submitted.window="picked = {}"
    x-data="{
        picked: {},
        slotLabels: @js($slotLabels),
        tablePhotos: @js($tablePhotos),
        lightboxTableId: null,
        nowUnix: Math.floor(Date.now() / 1000),

        init() {
            setInterval(() => { this.nowUnix = Math.floor(Date.now() / 1000) }, 1000);
        },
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
        },
        holdCountdown(expiresUnix) {
            const rem = Math.max(0, expiresUnix - this.nowUnix);
            const m = String(Math.floor(rem / 60)).padStart(2, '0');
            const s = String(rem % 60).padStart(2, '0');
            return `${m}:${s}`;
        }
    }"
    x-effect="tablePhotos = @js($tablePhotos)"
    class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8"
>
    <!-- GUIDED 4-STEP PROGRESS TRACKER -->
    <div class="mb-8">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight text-forest">Reserve Table</h1>
                <p class="mt-1 text-sm text-charcoal/65">Open daily 3:00 PM – 1:00 AM · Select one or more hours across any available tables.</p>
            </div>
            <div class="text-xs font-medium text-charcoal/65">
                Step <span class="font-semibold text-forest">{{ $step }}</span> of 4
            </div>
        </div>

        @php
            $stepsMeta = [
                1 => 'Date & Table Selection',
                2 => 'Reservation Details',
                3 => 'Payment',
                4 => 'Confirmation',
            ];
        @endphp

        <!-- Desktop Connected Horizontal Stepper -->
        <div class="mt-6 hidden items-center md:flex">
            @foreach ($stepsMeta as $sNum => $sTitle)
                @php
                    $isDone = $step > $sNum;
                    $isActive = $step === $sNum;
                @endphp
                <div class="flex items-center {{ $sNum < 4 ? 'flex-1' : '' }}">
                    <div class="flex items-center gap-2.5">
                        <div @class([
                            'flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-xs font-semibold transition',
                            'bg-forest text-white shadow-sm' => $isActive,
                            'bg-selected text-white' => $isDone,
                            'border border-sage bg-white text-charcoal/50' => ! $isActive && ! $isDone,
                        ])>
                            @if ($isDone)
                                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
                            @else
                                {{ $sNum }}
                            @endif
                        </div>
                        <span @class([
                            'whitespace-nowrap text-xs font-semibold',
                            'text-forest' => $isActive,
                            'text-selected' => $isDone,
                            'text-charcoal/50' => ! $isActive && ! $isDone,
                        ])>{{ $sTitle }}</span>
                    </div>

                    @if ($sNum < 4)
                        <div @class([
                            'mx-3 h-0.5 flex-1 rounded-full transition',
                            'bg-selected' => $step > $sNum,
                            'bg-sage' => $step <= $sNum,
                        ])></div>
                    @endif
                </div>
            @endforeach
        </div>

        <!-- Mobile Compact Stepper -->
        <div class="mt-4 rounded-lg border border-sage bg-surface p-3.5 md:hidden">
            <div class="flex items-center justify-between text-xs">
                <span class="font-semibold text-forest">{{ $step }}. {{ $stepsMeta[$step] }}</span>
                <span class="tabular-nums text-charcoal/60">{{ (int) (($step / 4) * 100) }}%</span>
            </div>
            <div class="mt-2 h-1.5 w-full overflow-hidden rounded-full bg-sage">
                <div class="h-full rounded-full bg-forest transition-all" style="width: {{ ($step / 4) * 100 }}%"></div>
            </div>
        </div>
    </div>

    @error('hold')
        <div class="mb-5 rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>
    @enderror

    <!-- STEP 1: MULTI-TABLE TIME MATRIX -->
    @if ($step === 1)
        <div class="grid items-start gap-6 lg:grid-cols-12">
            <div class="min-w-0 lg:col-span-8">
                <div class="min-w-0 rounded-lg border border-sage bg-surface p-4 sm:p-5">
                    <!-- DESKTOP DATE SELECTION BAR + INTERACTIVE CALENDAR POPOVER -->
                    <div
                        x-data="{
                            calOpen: false,
                            minDate: '{{ $todayShift->toDateString() }}',
                            activeDate: '{{ $selectedDate }}',
                            viewYear: {{ (int) $dateObj->format('Y') }},
                            viewMonth: {{ (int) $dateObj->format('n') - 1 }},
                            init() {
                                this.$watch('activeDate', (val) => {
                                    if (!val) return;
                                    const [y, m] = val.split('-').map(Number);
                                    this.viewYear = y;
                                    this.viewMonth = m - 1;
                                });
                            },
                            syncFromServer(val) {
                                this.activeDate = val;
                            },
                            formattedActive() {
                                if (!this.activeDate) return '';
                                const [y, m, d] = this.activeDate.split('-').map(Number);
                                const dt = new Date(y, m - 1, d);
                                return dt.toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' });
                            },
                            shiftDays(delta) {
                                const [y, m, d] = this.activeDate.split('-').map(Number);
                                const dt = new Date(y, m - 1, d + delta);
                                const iso = dt.getFullYear() + '-' + String(dt.getMonth() + 1).padStart(2, '0') + '-' + String(dt.getDate()).padStart(2, '0');
                                if (iso < this.minDate) return;
                                this.activeDate = iso;
                            },
                            monthTitle() {
                                return new Date(this.viewYear, this.viewMonth, 1).toLocaleDateString('en-US', { month: 'long', year: 'numeric' });
                            },
                            prevMonth() {
                                if (this.viewMonth === 0) { this.viewMonth = 11; this.viewYear--; }
                                else { this.viewMonth--; }
                            },
                            nextMonth() {
                                if (this.viewMonth === 11) { this.viewMonth = 0; this.viewYear++; }
                                else { this.viewMonth++; }
                            },
                            calendarCells() {
                                const firstDay = new Date(this.viewYear, this.viewMonth, 1).getDay();
                                const daysInMonth = new Date(this.viewYear, this.viewMonth + 1, 0).getDate();
                                const cells = [];
                                for (let i = 0; i < firstDay; i++) cells.push(null);
                                for (let d = 1; d <= daysInMonth; d++) {
                                    const iso = this.viewYear + '-' + String(this.viewMonth + 1).padStart(2, '0') + '-' + String(d).padStart(2, '0');
                                    cells.push({ day: d, iso, disabled: iso < this.minDate });
                                }
                                return cells;
                            },
                            pickDate(iso) {
                                if (iso < this.minDate) return;
                                this.activeDate = iso;
                                this.calOpen = false;
                                $wire.selectDate(iso);
                            }
                        }"
                        x-effect="syncFromServer(@js($selectedDate))"
                        class="relative hidden items-center justify-between gap-3 md:flex"
                    >
                        <div class="flex items-center gap-2">
                            <button
                                type="button"
                                @click="shiftDays(-1)"
                                wire:click="previousDay"
                                :disabled="activeDate <= minDate"
                                class="rounded-lg border border-sage bg-white px-3 py-2 text-xs font-semibold text-charcoal shadow-sm transition hover:border-pine disabled:cursor-not-allowed disabled:opacity-40"
                            >&lt;</button>

                            <button
                                type="button"
                                @click="calOpen = !calOpen"
                                class="inline-flex cursor-pointer items-center gap-2.5 rounded-lg border border-sage bg-white px-4 py-2 text-sm font-semibold text-forest shadow-sm transition hover:border-pine"
                            >
                                <svg class="h-4 w-4 text-pine" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                </svg>
                                <span x-text="formattedActive()">{{ $dateObj->format('l, F j, Y') }}</span>
                                <span wire:loading wire:target="previousDay,nextDay,jumpToToday,selectDate" class="ml-1 inline-block h-3 w-3 animate-spin rounded-full border-2 border-pine border-t-transparent"></span>
                            </button>

                            <button
                                type="button"
                                @click="shiftDays(1)"
                                wire:click="nextDay"
                                class="rounded-lg border border-sage bg-white px-3 py-2 text-xs font-semibold text-charcoal shadow-sm transition hover:border-pine"
                            >&gt;</button>
                        </div>

                        <!-- Calendar Popover -->
                        <div
                            x-cloak
                            x-show="calOpen"
                            @click.away="calOpen = false"
                            class="absolute left-0 top-full z-40 mt-2 w-72 rounded-xl border border-sage bg-white p-3.5 shadow-lg"
                        >
                            <div class="flex items-center justify-between pb-2.5">
                                <button type="button" @click="prevMonth()" class="rounded-lg border border-sage px-2 py-1 text-xs font-semibold text-charcoal hover:border-pine">&lt;</button>
                                <span class="text-xs font-semibold text-forest" x-text="monthTitle()"></span>
                                <button type="button" @click="nextMonth()" class="rounded-lg border border-sage px-2 py-1 text-xs font-semibold text-charcoal hover:border-pine">&gt;</button>
                            </div>
                            <div class="grid grid-cols-7 gap-1 text-center text-[10px] font-semibold uppercase text-charcoal/50">
                                <span>Su</span><span>Mo</span><span>Tu</span><span>We</span><span>Th</span><span>Fr</span><span>Sa</span>
                            </div>
                            <div class="mt-1.5 grid grid-cols-7 gap-1 text-center text-xs tabular-nums">
                                <template x-for="(cell, idx) in calendarCells()" :key="idx">
                                    <div>
                                        <template x-if="cell">
                                            <button
                                                type="button"
                                                @click="pickDate(cell.iso)"
                                                :disabled="cell.disabled"
                                                :class="{
                                                    'bg-forest text-white font-semibold': cell.iso === activeDate,
                                                    'ring-1 ring-lime bg-surface font-semibold text-forest': cell.iso === minDate && cell.iso !== activeDate,
                                                    'text-charcoal hover:bg-surface': !cell.disabled && cell.iso !== activeDate,
                                                    'text-charcoal/25 cursor-not-allowed': cell.disabled
                                                }"
                                                class="h-8 w-8 rounded-lg transition"
                                                x-text="cell.day"
                                            ></button>
                                        </template>
                                    </div>
                                </template>
                            </div>
                        </div>

                        <button
                            type="button"
                            x-show="activeDate !== minDate"
                            @click="activeDate = minDate"
                            wire:click="jumpToToday"
                            class="rounded-lg bg-forest px-3.5 py-2 text-xs font-semibold text-white hover:bg-pine"
                        >Today</button>
                    </div>

                    <!-- MOBILE DATE SELECTION BAR (14-Day Horizontal Strip + Amber Selected Card) -->
                    <div class="min-w-0 md:hidden">
                        <div class="flex items-center justify-between">
                            <span class="text-sm font-semibold text-forest">{{ $dateObj->format('F Y') }}</span>
                            <label class="relative inline-flex cursor-pointer items-center gap-1.5 rounded-lg border border-sage bg-white px-3 py-1.5 text-xs font-medium text-charcoal">
                                <span>Calendar</span>
                                <input
                                    type="date"
                                    wire:model.live="selectedDate"
                                    min="{{ $todayShift->toDateString() }}"
                                    class="absolute inset-0 cursor-pointer opacity-0"
                                >
                            </label>
                        </div>

                        <div class="mt-3 flex w-full gap-2 overflow-x-auto pb-1">
                            @foreach ($mobileDays as $md)
                                @php $isSel = $md['date'] === $dateObj->toDateString(); @endphp
                                <button
                                    type="button"
                                    wire:click="selectDate('{{ $md['date'] }}')"
                                    @class([
                                        'touch-manipulation flex min-w-[56px] shrink-0 flex-col items-center rounded-lg border px-2.5 py-2 text-xs transition',
                                        'border-amber bg-amber font-bold text-charcoal shadow-sm' => $isSel,
                                        'border-sage bg-white text-charcoal/80' => ! $isSel,
                                    ])
                                >
                                    <span class="text-[10px] uppercase">{{ $md['day'] }}</span>
                                    <span class="mt-0.5 text-base font-semibold tabular-nums">{{ $md['num'] }}</span>
                                </button>
                            @endforeach
                        </div>
                    </div>

                    <!-- STATUS LEGEND -->
                    <div class="mt-4 flex flex-wrap items-center gap-4 rounded-lg border border-sage bg-white px-3.5 py-2.5 text-xs text-charcoal/80">
                        <span class="inline-flex items-center gap-1.5">
                            <span class="h-2.5 w-2.5 rounded-full bg-lime"></span> Available
                        </span>
                        <span class="inline-flex items-center gap-1.5">
                            <span class="h-2.5 w-2.5 rounded-full bg-selected"></span> Selected
                        </span>
                        <span class="inline-flex items-center gap-1.5">
                            <span class="h-2.5 w-2.5 rounded-full bg-charcoal/40"></span> Booked
                        </span>
                        <span class="inline-flex items-center gap-1.5">
                            <span class="h-2.5 w-2.5 rounded-full bg-amber"></span> Walk-In Only (&lt;1 hr)
                        </span>
                        <span class="inline-flex items-center gap-1.5">
                            <span class="h-2.5 w-2.5 rounded-full border border-charcoal/40 bg-transparent"></span> Closed
                        </span>
                    </div>
                    <p class="mt-2 text-[11px] text-charcoal/65">
                        Online reservations require at least 1 hour advance notice. Slots starting within 1 hour are available for walk-in at the counter.
                    </p>

                    @error('slots')
                        <div class="mt-3 rounded-lg border border-red-300 bg-red-50 px-3.5 py-2 text-xs font-medium text-red-800">{{ $message }}</div>
                    @enderror

                    <!-- MULTI-TABLE TIME MATRIX -->
                    <div class="mt-4 w-full overflow-x-auto rounded-lg border border-sage bg-white">
                        <table class="min-w-full border-collapse text-xs">
                            <thead>
                                <tr class="border-b border-sage bg-surface/80">
                                    <th class="sticky left-0 z-10 whitespace-nowrap border-r border-sage bg-surface px-3 py-3 text-left font-semibold text-charcoal">
                                        Time Slot
                                    </th>
                                    @foreach ($tables as $table)
                                        <th class="min-w-[130px] border-r border-sage px-2.5 py-3 text-left last:border-r-0">
                                            <div class="flex items-center justify-between gap-1">
                                                <div>
                                                    <div class="font-semibold text-forest">{{ $table->name }}</div>
                                                    <div class="text-[11px] font-normal text-charcoal/60">{{ $table->type->label() }}</div>
                                                </div>
                                                <button
                                                    type="button"
                                                    @click="lightboxTableId = {{ $table->id }}"
                                                    title="Preview {{ $table->name }} photo"
                                                    class="touch-manipulation rounded-md border border-sage bg-white p-1.5 text-charcoal/65 transition hover:border-pine hover:text-forest"
                                                >
                                                    <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="1.75" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M6.827 6.175A2.31 2.31 0 015.186 7.23c-.38.054-.757.112-1.134.175C2.999 7.58 2.25 8.507 2.25 9.574V18a2.25 2.25 0 002.25 2.25h15A2.25 2.25 0 0021.75 18V9.574c0-1.067-.75-1.994-1.802-2.169a47.865 47.865 0 00-1.134-.175 2.31 2.31 0 01-1.64-1.055l-.822-1.316a2.192 2.192 0 00-1.736-1.039 48.774 48.774 0 00-5.232 0 2.192 2.192 0 00-1.736 1.039l-.821 1.316z" />
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 12.75a4.5 4.5 0 11-9 0 4.5 4.5 0 019 0z" />
                                                    </svg>
                                                </button>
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
                                                            : 'border-sage bg-canvas/70 hover:border-pine hover:bg-white'"
                                                        class="touch-manipulation flex w-full flex-col items-start rounded-md border px-2.5 py-2.5 text-left transition focus:outline-none focus-visible:ring-2 focus-visible:ring-pine"
                                                    >
                                                        <span class="font-semibold tabular-nums">₱{{ number_format($cell['rate'], 0) }}/hour</span>
                                                        <span
                                                            :class="isPicked('{{ $dateStr }}', {{ $table->id }}, {{ $hour }}) ? 'text-white' : 'text-selected'"
                                                            class="mt-0.5 text-[11px] font-medium"
                                                            x-text="isPicked('{{ $dateStr }}', {{ $table->id }}, {{ $hour }}) ? 'Selected ✓' : 'Available'"
                                                        >Available</span>
                                                    </button>
                                                @elseif ($cell['state'] === 'booked' || $cell['state'] === 'playing')
                                                    <div class="rounded-md border border-sage/70 bg-charcoal/10 px-2.5 py-2.5 text-charcoal/50">
                                                        <div class="font-medium">Booked</div>
                                                        <div class="text-[10px] tabular-nums">Unavailable</div>
                                                    </div>
                                                @elseif ($cell['state'] === 'walk_in_only')
                                                    <div class="rounded-md border border-amber/60 bg-amber/10 px-2.5 py-2.5 text-charcoal/70">
                                                        <div class="font-medium text-charcoal/85">Walk-In Only</div>
                                                        <div class="text-[10px]">Within 1 hr · Counter</div>
                                                    </div>
                                                @else
                                                    <div class="rounded-md border border-sage/60 bg-surface/40 px-2.5 py-2.5 text-charcoal/40">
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

            <!-- RESERVATION SUMMARY SIDEBAR -->
            <div class="lg:sticky lg:top-20 lg:col-span-4">
                <div class="rounded-lg border border-sage bg-surface p-5">
                    <div class="flex items-center justify-between">
                        <h2 class="text-base font-semibold text-forest">Reservation Summary</h2>
                        <button type="button" x-cloak x-show="pickedList().length > 0" @click="picked = {}" class="text-xs text-charcoal/55 hover:text-red-700">Clear</button>
                    </div>
                    <p class="mt-1 text-xs text-charcoal/60">Selected slots are held for 15 minutes when you click Continue.</p>

                    <div x-show="pickedList().length === 0" class="mt-4 rounded-lg border border-sage bg-white p-5 text-center text-xs text-charcoal/50">
                        Tap any green Available slot on the matrix to start.
                    </div>

                    <div x-cloak x-show="pickedList().length > 0" class="mt-4 space-y-3">
                        <div class="max-h-72 space-y-1.5 overflow-y-auto rounded-lg border border-sage bg-white p-3 text-xs">
                            <template x-for="s in pickedList()" :key="s.key">
                                <div class="flex items-center justify-between gap-2 border-b border-sage/50 pb-1.5 last:border-b-0 last:pb-0">
                                    <div>
                                        <div class="font-semibold text-charcoal" x-text="s.table_name"></div>
                                        <div class="text-[11px] text-charcoal/60" x-text="`${s.shift_date} · ${s.label}`"></div>
                                    </div>
                                    <div class="flex items-center gap-2">
                                        <span class="font-semibold tabular-nums" x-text="formatPeso(s.rate)"></span>
                                        <button type="button" @click="delete picked[s.key]" class="text-charcoal/40 hover:text-red-700">✕</button>
                                    </div>
                                </div>
                            </template>
                        </div>

                        <div class="flex items-baseline justify-between rounded-lg border border-sage bg-white px-4 py-3">
                            <span class="text-xs font-semibold text-charcoal/70" x-text="`Total (${pickedList().length} hour${pickedList().length > 1 ? 's' : ''})`"></span>
                            <span class="text-lg font-bold tabular-nums text-forest" x-text="formatPeso(pickedTotal())"></span>
                        </div>

                        <button
                            type="button"
                            @click="$wire.continueToDetails(pickedList().map(x => ({ billiard_table_id: x.billiard_table_id, shift_date: x.shift_date, slot_hour: x.slot_hour })))"
                            wire:loading.attr="disabled"
                            wire:target="continueToDetails"
                            class="touch-manipulation w-full rounded-lg bg-forest px-4 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-pine disabled:opacity-50"
                        >
                            <span wire:loading.remove wire:target="continueToDetails">Continue</span>
                            <span wire:loading wire:target="continueToDetails">Holding Slots…</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @elseif ($step === 2 && $activeReservation)
        <!-- STEP 2: ENTER YOUR DETAILS -->
        <div class="mx-auto max-w-xl rounded-lg border border-sage bg-surface p-6 sm:p-8">
            <div class="flex items-center justify-between gap-2 border-b border-sage pb-4">
                <div>
                    <h2 class="text-lg font-semibold text-forest">Enter Your Details</h2>
                    <p class="text-xs text-charcoal/65">For booking contact & email confirmation</p>
                </div>
                @if ($activeReservation->hold_expires_at)
                    <div class="rounded-lg border border-amber bg-amber/20 px-3 py-1.5 text-xs font-semibold tabular-nums text-charcoal">
                        Hold expires in <span x-text="holdCountdown({{ $activeReservation->hold_expires_at->timestamp }})">15:00</span>
                    </div>
                @endif
            </div>

            <form wire:submit="submitDetails" novalidate class="mt-5 space-y-4">
                <div>
                    <x-input-label for="cust_name" value="Full Name" />
                    <x-text-input id="cust_name" wire:model="customerName" type="text" class="mt-1 block w-full text-sm" placeholder="Juan Dela Cruz" autofocus />
                    <x-input-error :messages="$errors->get('customerName')" class="mt-1" />
                </div>

                <div>
                    <x-input-label for="cust_mobile" value="Mobile Number (PH)" />
                    <x-text-input id="cust_mobile" wire:model="customerMobile" type="tel" inputmode="tel" maxlength="13" class="mt-1 block w-full text-sm" placeholder="0917 123 4567" />
                    <x-input-error :messages="$errors->get('customerMobile')" class="mt-1" />
                </div>

                <div>
                    <x-input-label for="cust_email" value="Gmail Address" />
                    <x-text-input id="cust_email" wire:model="customerEmail" type="email" inputmode="email" class="mt-1 block w-full text-sm" placeholder="juan.delacruz@gmail.com" />
                    <x-input-error :messages="$errors->get('customerEmail')" class="mt-1" />
                </div>

                <div class="flex items-center justify-between border-t border-sage pt-4">
                    <x-secondary-button wire:click="cancelHoldAndRestart">Back</x-secondary-button>
                    <x-primary-button>Continue</x-primary-button>
                </div>
            </form>
        </div>
    @elseif ($step === 3 && $activeReservation)
        <!-- STEP 3: PAYMENT -->
        <div
            x-data="{
                selectedIdx: 0,
                copied: false,
                qrZoomUrl: null,
                qrZoomLabel: '',
                copyText(text) {
                    if (!text || !navigator.clipboard) return;
                    navigator.clipboard.writeText(text);
                    this.copied = true;
                    setTimeout(() => { this.copied = false }, 1800);
                }
            }"
            class="mx-auto max-w-xl rounded-lg border border-sage bg-surface p-6 sm:p-8"
        >
            <div class="flex items-center justify-between gap-2 border-b border-sage pb-4">
                <div>
                    <h2 class="text-lg font-semibold text-forest">Payment</h2>
                    <p class="text-xs text-charcoal/65">Scan a QR code or send payment and upload your receipt screenshot for {{ $activeReservation->customer_name }}</p>
                </div>
                @if ($activeReservation->hold_expires_at)
                    <div class="rounded-lg border border-amber bg-amber/20 px-3 py-1.5 text-xs font-semibold tabular-nums text-charcoal">
                        Hold: <span x-text="holdCountdown({{ $activeReservation->hold_expires_at->timestamp }})">15:00</span>
                    </div>
                @endif
            </div>

            <div class="mt-4 rounded-lg border border-sage bg-white p-4 text-xs shadow-sm">
                <div class="flex items-baseline justify-between border-b border-sage pb-3">
                    <span class="font-medium text-charcoal/70">Total Amount to Pay</span>
                    <span class="text-xl font-bold tabular-nums text-forest">₱{{ number_format((float) $activeReservation->total_amount, 2) }}</span>
                </div>

                <!-- Payment Method Selector Tabs -->
                @if (count($paymentChannels) > 0)
                    <div class="mt-3">
                        <div class="text-[11px] font-semibold uppercase tracking-wider text-charcoal/60">Select Payment Method</div>
                        <div class="mt-2 flex flex-wrap gap-2">
                            @foreach ($paymentChannels as $chIdx => $channel)
                                <button
                                    type="button"
                                    x-on:click="selectedIdx = {{ $chIdx }}; copied = false"
                                    :class="selectedIdx === {{ $chIdx }}
                                        ? 'border-forest bg-forest text-white shadow-sm'
                                        : 'border-sage bg-canvas text-charcoal hover:border-pine'"
                                    class="touch-manipulation rounded-lg border px-3 py-1.5 text-xs font-semibold transition"
                                >
                                    {{ $channel['label'] }}
                                </button>
                            @endforeach
                        </div>
                    </div>

                    @foreach ($paymentChannels as $chIdx => $channel)
                        <div
                            x-show="selectedIdx === {{ $chIdx }}"
                            @if ($chIdx > 0) x-cloak @endif
                            class="mt-4 grid items-center gap-4 border-t border-sage pt-4 sm:grid-cols-12"
                        >
                            <!-- Scannable QR Code -->
                            <div class="flex flex-col items-center justify-center rounded-lg border border-sage bg-canvas/50 p-3 sm:col-span-5">
                                @if (! empty($channel['qr_url']))
                                    <button
                                        type="button"
                                        x-on:click="qrZoomUrl = '{{ $channel['qr_url'] }}'; qrZoomLabel = '{{ addslashes($channel['label']) }}'"
                                        class="group relative block rounded-lg bg-white p-1.5 shadow-sm transition hover:ring-2 hover:ring-pine"
                                        title="Click to enlarge QR code"
                                    >
                                        <img
                                            src="{{ $channel['qr_url'] }}"
                                            alt="{{ $channel['label'] }} Payment QR Code"
                                            class="h-40 w-40 object-contain"
                                        >
                                    </button>
                                    <div class="mt-2 text-center text-[11px] font-medium text-forest">
                                        Scan with {{ $channel['label'] }}
                                    </div>
                                    <button
                                        type="button"
                                        x-on:click="qrZoomUrl = '{{ $channel['qr_url'] }}'; qrZoomLabel = '{{ addslashes($channel['label']) }}'"
                                        class="mt-0.5 text-[11px] text-pine underline hover:text-forest"
                                    >
                                        Enlarge QR
                                    </button>
                                @else
                                    <div class="flex h-36 w-36 flex-col items-center justify-center rounded-lg border border-dashed border-sage bg-white p-3 text-center">
                                        <svg class="h-8 w-8 text-charcoal/30" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 4.875c0-.621.504-1.125 1.125-1.125h4.5c.621 0 1.125.504 1.125 1.125v4.5c0 .621-.504 1.125-1.125 1.125h-4.5A1.125 1.125 0 013.75 9.375v-4.5zM3.75 14.625c0-.621.504-1.125 1.125-1.125h4.5c.621 0 1.125.504 1.125 1.125v4.5c0 .621-.504 1.125-1.125 1.125h-4.5a1.125 1.125 0 01-1.125-1.125v-4.5zM13.5 4.875c0-.621.504-1.125 1.125-1.125h4.5c.621 0 1.125.504 1.125 1.125v4.5c0 .621-.504 1.125-1.125 1.125h-4.5A1.125 1.125 0 0113.5 9.375v-4.5z" />
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M6.75 6.75h.75v.75h-.75v-.75zM6.75 16.5h.75v.75h-.75v-.75zM16.5 6.75h.75v.75h-.75v-.75zM13.5 13.5h.75v.75h-.75v-.75zM13.5 19.5h.75v.75h-.75v-.75zM19.5 13.5h.75v.75h-.75v-.75zM19.5 19.5h.75v.75h-.75v-.75zM16.5 16.5h.75v.75h-.75v-.75z" />
                                        </svg>
                                        <span class="mt-2 text-[11px] text-charcoal/55">{{ $channel['label'] }} QR not uploaded yet</span>
                                    </div>
                                @endif
                            </div>

                            <!-- Account Details -->
                            <div class="space-y-2 sm:col-span-7">
                                <div>
                                    <span class="text-charcoal/60">{{ $channel['label'] }} Account Name:</span>
                                    <div class="mt-0.5 font-semibold text-charcoal">{{ $channel['account_name'] }}</div>
                                </div>
                                @if (! empty($channel['account_number']))
                                    <div>
                                        <span class="text-charcoal/60">Account / Mobile Number:</span>
                                        <div class="mt-0.5 flex items-center gap-2">
                                            <strong class="text-sm tabular-nums text-forest">{{ $channel['account_number'] }}</strong>
                                            <button
                                                type="button"
                                                x-on:click="copyText('{{ addslashes($channel['account_number']) }}')"
                                                class="rounded border border-sage bg-canvas px-2 py-0.5 text-[11px] font-medium text-charcoal hover:border-pine"
                                            >
                                                <span x-show="!copied">Copy</span>
                                                <span x-cloak x-show="copied" class="text-selected">Copied</span>
                                            </button>
                                        </div>
                                    </div>
                                @endif
                                @if (! empty($channel['instructions']))
                                    <p class="pt-1 leading-relaxed text-charcoal/70">{{ $channel['instructions'] }}</p>
                                @endif
                            </div>
                        </div>
                    @endforeach
                @endif
            </div>

            <!-- QR Zoom Lightbox Modal -->
            <div
                x-cloak
                x-show="qrZoomUrl !== null"
                x-on:click.self="qrZoomUrl = null"
                x-on:keydown.escape.window="qrZoomUrl = null"
                class="fixed inset-0 z-50 flex items-center justify-center bg-charcoal/70 p-4"
            >
                <div class="w-full max-w-sm rounded-lg border border-sage bg-white p-5 text-center shadow-sm">
                    <div class="flex items-center justify-between border-b border-sage pb-3">
                        <h3 class="text-sm font-semibold text-forest"><span x-text="qrZoomLabel"></span> QR Code</h3>
                        <button type="button" x-on:click="qrZoomUrl = null" class="text-xs font-semibold text-charcoal/60 hover:text-charcoal">Close</button>
                    </div>
                    <img :src="qrZoomUrl" :alt="qrZoomLabel + ' QR Code'" class="mx-auto mt-4 max-h-80 w-full object-contain">
                    <p class="mt-3 text-xs text-charcoal/65">Amount to pay: <strong class="tabular-nums text-forest">₱{{ number_format((float) $activeReservation->total_amount, 2) }}</strong></p>
                </div>
            </div>

            <form wire:submit="submitPayment" novalidate class="mt-5 space-y-4">
                @if ($errors->has('reservation') || $errors->has('gcash_reference'))
                    <div class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs font-medium text-red-800">
                        {{ $errors->first('reservation') ?: $errors->first('gcash_reference') }}
                    </div>
                @endif

                <div>
                    <x-input-label for="gcash_ref" value="Payment Reference Number" />
                    <x-text-input id="gcash_ref" wire:model="gcashReference" type="text" class="mt-1 block w-full text-sm tabular-nums" placeholder="e.g. 9012345678901" />
                    <x-input-error :messages="$errors->get('gcashReference')" class="mt-1" />
                </div>

                <!-- Downpayment Toggle & Amount Field -->
                <div class="rounded-lg border border-sage bg-white p-3.5">
                    <label class="flex cursor-pointer items-center justify-between gap-2 text-xs font-semibold text-forest">
                        <span class="flex items-center gap-2">
                            <input type="checkbox" wire:model.live="isDownpayment" class="rounded border-sage text-forest focus:ring-pine">
                            <span>Pay Downpayment Only (Partial Payment)</span>
                        </span>
                        <span class="text-[11px] font-normal text-charcoal/60">Remaining balance settled at venue</span>
                    </label>

                    @if ($isDownpayment)
                        <div class="mt-3 border-t border-sage pt-3">
                            <x-input-label for="dp_amount" value="Downpayment Amount Paid (₱)" />
                            <x-text-input
                                id="dp_amount"
                                wire:model.live="downpaymentAmount"
                                type="number"
                                step="0.01"
                                class="mt-1 block w-full text-sm tabular-nums"
                                placeholder="e.g. {{ number_format((float) $activeReservation->total_amount / 2, 2, '.', '') }}"
                            />
                            <x-input-error :messages="$errors->get('downpaymentAmount')" class="mt-1" />
                            @php
                                $dpVal = is_numeric($downpaymentAmount) ? (float) $downpaymentAmount : 0;
                                $balVal = max(0, (float) $activeReservation->total_amount - $dpVal);
                            @endphp
                            <div class="mt-1.5 flex justify-between text-xs text-charcoal/70">
                                <span>Remaining Balance at Hub 97:</span>
                                <strong class="tabular-nums text-forest">₱{{ number_format($balVal, 2) }}</strong>
                            </div>
                        </div>
                    @endif
                </div>

                <div
                    x-data="{
                        uploading: false,
                        ready: false,
                        uploadError: '',
                        async handleFile(event) {
                            const file = event.target.files?.[0];
                            if (!file) return;
                            this.uploadError = '';
                            this.ready = false;
                            this.uploading = true;

                            try {
                                const bmp = await createImageBitmap(file);
                                const maxDim = 1000;
                                const scale = Math.min(1, maxDim / Math.max(bmp.width, bmp.height));
                                const canvas = document.createElement('canvas');
                                canvas.width = Math.round(bmp.width * scale);
                                canvas.height = Math.round(bmp.height * scale);
                                const ctx = canvas.getContext('2d');
                                ctx.drawImage(bmp, 0, 0, canvas.width, canvas.height);
                                const dataUrl = canvas.toDataURL('image/jpeg', 0.75);

                                await $wire.set('paymentScreenshotData', dataUrl, false);
                                this.uploading = false;
                                this.ready = true;
                            } catch (e) {
                                const reader = new FileReader();
                                reader.onload = async () => {
                                    await $wire.set('paymentScreenshotData', String(reader.result || ''), false);
                                    this.uploading = false;
                                    this.ready = true;
                                };
                                reader.onerror = () => {
                                    this.uploading = false;
                                    this.uploadError = 'Could not read image file. Please try another JPG or PNG.';
                                };
                                reader.readAsDataURL(file);
                            }
                        }
                    }"
                >
                    <x-input-label for="gcash_proof" value="Upload Payment Receipt Screenshot (JPG / PNG / WebP)" />
                    <input
                        id="gcash_proof"
                        type="file"
                        x-on:change="handleFile($event)"
                        accept=".jpg,.jpeg,.png,.webp,.jfif,image/*"
                        @class([
                            'mt-1 block w-full rounded-lg border p-2 text-xs text-charcoal',
                            'border-red-500 bg-red-50/40' => $errors->has('paymentScreenshot'),
                            'border-sage bg-white' => ! $errors->has('paymentScreenshot'),
                        ])
                    >
                    <div x-cloak x-show="uploading" class="mt-1 text-xs font-medium text-pine">
                        Optimizing &amp; uploading screenshot…
                    </div>
                    <div x-cloak x-show="ready && !uploading" class="mt-1 text-xs font-medium text-selected">
                        Screenshot ready to submit.
                    </div>
                    <div x-cloak x-show="uploadError" class="mt-1 text-xs font-medium text-red-700" x-text="uploadError"></div>
                    <x-input-error :messages="$errors->get('paymentScreenshot')" class="mt-1" />
                </div>

                <div class="flex items-center justify-between border-t border-sage pt-4">
                    <x-secondary-button wire:click="goToStep(2)">Back</x-secondary-button>
                    <button
                        type="submit"
                        wire:loading.attr="disabled"
                        wire:target="submitPayment"
                        class="inline-flex items-center justify-center gap-2 rounded-lg bg-forest px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-pine focus:outline-none focus-visible:ring-2 focus-visible:ring-pine disabled:opacity-60"
                    >
                        <span wire:loading.remove wire:target="submitPayment">Submit Payment</span>
                        <span wire:loading wire:target="submitPayment">Submitting…</span>
                    </button>
                </div>
            </form>
        </div>
    @elseif ($step === 4 && $activeReservation)
        <!-- STEP 4: CONFIRMATION & RESERVATION ID -->
        <div class="mx-auto max-w-xl rounded-lg border border-sage bg-white p-6 text-center shadow-sm sm:p-8">
            <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-surface text-lg font-bold text-forest">✓</div>
            <h2 class="mt-3 text-xl font-semibold text-forest">Reservation Submitted!</h2>
            <p class="mt-1 text-xs text-charcoal/65">Your GCash receipt is now queued for verification by the Owner.</p>

            <div class="mt-5 rounded-lg border border-sage bg-surface p-4">
                <div class="text-xs text-charcoal/60">Your Reservation ID</div>
                <div class="mt-1 text-3xl font-bold tracking-tight tabular-nums text-forest">{{ $activeReservation->code }}</div>
                <div class="mt-2 inline-block rounded-full bg-amber/30 px-3 py-0.5 text-xs font-semibold text-charcoal">
                    {{ $activeReservation->status->label() }}
                </div>
            </div>

            <div class="mt-4 space-y-1.5 text-left text-xs">
                @foreach ($activeReservation->slots as $slot)
                    <div class="flex justify-between rounded border border-sage bg-canvas px-3 py-2">
                        <span>{{ $slot->table?->name }} · {{ $slot->shift_date->format('M j, Y') }} ({{ \App\Support\Shift::slotLabel($slot->slot_hour) }})</span>
                        <span class="font-semibold tabular-nums">₱{{ number_format((float) $slot->rate, 2) }}</span>
                    </div>
                @endforeach
            </div>

            <div class="mt-6 flex flex-wrap items-center justify-center gap-3">
                <a href="{{ route('my-reservations', ['code' => $activeReservation->code]) }}" wire:navigate class="rounded-lg bg-forest px-4 py-2.5 text-xs font-semibold text-white hover:bg-pine">
                    My Reservation
                </a>
                <button type="button" wire:click="cancelHoldAndRestart" class="rounded-lg border border-sage bg-white px-4 py-2.5 text-xs font-medium text-charcoal hover:border-pine">
                    Reserve Table
                </button>
            </div>
        </div>
    @endif

    <!-- TABLE PHOTO LIGHTBOX MODAL -->
    <div x-cloak x-show="lightboxTableId !== null" class="fixed inset-0 z-50 flex items-center justify-center bg-charcoal/50 p-4">
        <div @click.outside="lightboxTableId = null" class="w-full max-w-md rounded-lg border border-sage bg-canvas p-5 shadow-sm">
            <div class="flex items-start justify-between">
                <div>
                    <h3 class="text-base font-semibold text-forest" x-text="lightboxTableId && tablePhotos[lightboxTableId] ? tablePhotos[lightboxTableId].name : ''"></h3>
                    <p class="text-xs text-charcoal/65" x-text="lightboxTableId && tablePhotos[lightboxTableId] ? `${tablePhotos[lightboxTableId].type} · ${formatPeso(tablePhotos[lightboxTableId].rate)}/hour` : ''"></p>
                </div>
                <button type="button" @click="lightboxTableId = null" class="text-sm text-charcoal/50 hover:text-charcoal">✕</button>
            </div>

            <div class="mt-4 overflow-hidden rounded-lg border border-sage bg-surface">
                <template x-if="lightboxTableId && tablePhotos[lightboxTableId] && tablePhotos[lightboxTableId].url">
                    <img :src="tablePhotos[lightboxTableId].url" alt="Table preview" class="h-60 w-full object-cover">
                </template>
                <template x-if="lightboxTableId && tablePhotos[lightboxTableId] && !tablePhotos[lightboxTableId].url">
                    <div class="flex h-52 flex-col items-center justify-center p-6 text-center">
                        <div class="flex h-12 w-24 items-center justify-center rounded-md border-2 border-forest bg-pine text-xs font-semibold text-white shadow-sm">
                            97 POOL
                        </div>
                        <p class="mt-3 text-xs text-charcoal/65">Regulation billiard table — custom photo can be uploaded by the Owner.</p>
                    </div>
                </template>
            </div>
        </div>
    </div>
</div>
