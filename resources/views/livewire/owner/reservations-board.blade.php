<?php

use App\Enums\ReservationStatus;
use App\Models\Reservation;
use App\Services\ReservationFlowService;
use App\Services\TableMatrixService;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

new class extends Component
{
    public function boot(): void
    {
        abort_unless(auth()->user()?->hasRole('owner', 'cashier'), 403);
    }

    public ?int $rejectingId = null;

    public string $rejectReason = '';

    public ?int $inspectingId = null;

    public string $filterTab = 'all';

    public ?string $flashBanner = null;

    public string $search = '';

    public function inspectReservation(int $reservationId): void
    {
        $this->inspectingId = $reservationId;
        $this->rejectingId = null;
        $this->rejectReason = '';
        $this->resetErrorBag('rejection_reason');
    }

    public function closeInspector(): void
    {
        $this->inspectingId = null;
        $this->cancelRejectPrompt();
    }

    public function confirmReservation(int $reservationId, ReservationFlowService $flowService): void
    {
        $reservation = Reservation::query()->findOrFail($reservationId);
        $confirmed = $flowService->confirmByOwner($reservation, auth()->user());
        $this->rejectingId = null;
        $this->flashBanner = "Confirmed {$confirmed->code} ({$confirmed->customer_name}) and sent confirmation email.";
    }

    public function promptReject(int $reservationId): void
    {
        $this->rejectingId = $reservationId;
        $this->rejectReason = '';
        $this->resetErrorBag('rejection_reason');
    }

    public function cancelRejectPrompt(): void
    {
        $this->rejectingId = null;
        $this->rejectReason = '';
    }

    public function confirmReject(ReservationFlowService $flowService): void
    {
        if ($this->rejectingId === null) {
            return;
        }

        $reservation = Reservation::query()->findOrFail($this->rejectingId);
        $rejected = $flowService->rejectByOwner($reservation, auth()->user(), $this->rejectReason);
        $this->cancelRejectPrompt();
        $this->flashBanner = "Rejected {$rejected->code} and released slots back to Available.";
    }

    /**
     * @return array<string, mixed>
     */
    public function with(TableMatrixService $matrixService): array
    {
        $matrixService->releaseExpiredHoldsThrottled();

        $needle = mb_strtolower(trim($this->search));

        $all = Reservation::query()
            ->with(['slots.table', 'verifier'])
            ->latest('id')
            ->limit(100)
            ->get();

        $pendingCount = $all->where('status', ReservationStatus::PendingVerification)->count();
        $archiveStatuses = [
            ReservationStatus::Rejected->value,
            ReservationStatus::Expired->value,
            ReservationStatus::Cancelled->value,
            ReservationStatus::Completed->value,
        ];
        $archiveCount = $all->filter(fn (Reservation $r) => in_array($r->status->value, $archiveStatuses, true))->count();

        $filtered = match ($this->filterTab) {
            'pending' => $all->where('status', ReservationStatus::PendingVerification)->values(),
            'confirmed' => $all->where('status', ReservationStatus::Confirmed)->values(),
            'archive' => $all->filter(fn (Reservation $r) => in_array($r->status->value, $archiveStatuses, true))->values(),
            default => $all->values(),
        };

        if ($needle !== '') {
            $filtered = $filtered->filter(fn (Reservation $r) => str_contains(
                mb_strtolower($r->code.' '.$r->customer_name.' '.($r->customer_mobile ?? '').' '.($r->customer_email ?? '').' '.($r->gcash_reference ?? '')),
                $needle
            ))->values();
        }

        $inspecting = $this->inspectingId
            ? ($all->firstWhere('id', $this->inspectingId) ?? Reservation::query()->with(['slots.table', 'verifier'])->find($this->inspectingId))
            : null;

        return [
            'reservations' => $filtered,
            'pendingCount' => $pendingCount,
            'archiveCount' => $archiveCount,
            'inspecting' => $inspecting,
        ];
    }
}; ?>

<div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
    <x-flash-banner :message="$flashBanner" type="success" />

    <!-- Filter Tabs & Search Bar -->
    <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-sage bg-surface p-3">
        <div class="flex flex-wrap items-center gap-2">
            @foreach ([
                'all' => ['label' => 'All Reservations', 'count' => null],
                'pending' => ['label' => 'Needs Payment Check', 'count' => $pendingCount],
                'confirmed' => ['label' => 'Confirmed', 'count' => null],
                'archive' => ['label' => 'Archive', 'count' => $archiveCount],
            ] as $tabKey => $tabMeta)
                <button
                    type="button"
                    wire:click="$set('filterTab', '{{ $tabKey }}')"
                    @class([
                        'inline-flex items-center gap-1.5 rounded-lg px-3.5 py-2 text-xs font-semibold transition',
                        'bg-forest text-white shadow-sm' => $filterTab === $tabKey,
                        'border border-sage bg-white text-charcoal hover:border-pine' => $filterTab !== $tabKey,
                    ])
                >
                    <span>{{ $tabMeta['label'] }}</span>
                    @if ($tabMeta['count'] !== null && $tabMeta['count'] > 0)
                        <span @class([
                            'rounded-full px-1.5 py-0.5 text-[10px] font-bold tabular-nums',
                            'bg-lime text-forest' => $filterTab === $tabKey,
                            'bg-amber/35 text-charcoal' => $filterTab !== $tabKey,
                        ])>{{ $tabMeta['count'] }}</span>
                    @endif
                </button>
            @endforeach
        </div>

        <div class="flex w-full items-center gap-2 sm:w-auto">
            <input
                type="search"
                wire:model.live.debounce.200ms="search"
                placeholder="Search ID, customer, or reference..."
                class="w-full rounded-lg border-sage bg-white px-3 py-2 text-xs text-charcoal placeholder:text-charcoal/40 focus:border-pine focus:ring-pine sm:w-64"
            >
            <button
                type="button"
                wire:click="$refresh"
                class="shrink-0 rounded-lg border border-sage bg-white px-3 py-2 text-xs font-medium text-charcoal shadow-sm hover:border-pine"
            >
                ↻
            </button>
        </div>
    </div>

    <!-- Main Split Layout: Reservations Table + Right Inspection Panel -->
    <div class="mt-5 grid items-start gap-6 lg:grid-cols-12">
        <div @class([
            'overflow-hidden rounded-lg border border-sage bg-white shadow-sm',
            'lg:col-span-7' => $inspecting !== null,
            'lg:col-span-12' => $inspecting === null,
        ])>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-sage text-xs">
                    <thead class="bg-surface/80">
                        <tr>
                            <th class="px-4 py-3 text-left font-semibold uppercase tracking-wider text-charcoal/70">Reservation ID</th>
                            <th class="px-3 py-3 text-left font-semibold uppercase tracking-wider text-charcoal/70">Customer</th>
                            <th class="px-3 py-3 text-left font-semibold uppercase tracking-wider text-charcoal/70">Table &amp; Schedule</th>
                            <th class="px-3 py-3 text-left font-semibold uppercase tracking-wider text-charcoal/70">Payment Ref</th>
                            <th class="px-3 py-3 text-right font-semibold uppercase tracking-wider text-charcoal/70">Total</th>
                            <th class="px-3 py-3 text-left font-semibold uppercase tracking-wider text-charcoal/70">Status</th>
                            <th class="px-4 py-3 text-right font-semibold uppercase tracking-wider text-charcoal/70">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-sage">
                        @forelse ($reservations as $r)
                            @php
                                $statusBadge = match ($r->status) {
                                    ReservationStatus::Confirmed => 'border-selected/30 bg-selected/15 text-selected',
                                    ReservationStatus::PendingVerification => 'border-amber bg-amber/30 text-charcoal',
                                    ReservationStatus::Rejected => 'border-red-300 bg-red-100 text-red-800',
                                    ReservationStatus::Held => 'border-pine/30 bg-surface text-forest',
                                    default => 'border-sage bg-surface text-charcoal/70',
                                };
                                $isSelectedRow = $inspecting?->id === $r->id;
                            @endphp
                            <tr @class(['transition hover:bg-canvas/70', 'bg-surface/60' => $isSelectedRow])>
                                <td class="whitespace-nowrap px-4 py-3 font-bold tabular-nums text-forest">{{ $r->code }}</td>
                                <td class="px-3 py-3">
                                    <div class="font-semibold text-charcoal">{{ $r->customer_name }}</div>
                                    <div class="text-[11px] tabular-nums text-charcoal/55">{{ $r->customer_mobile }}</div>
                                </td>
                                <td class="px-3 py-3 text-[11px] text-charcoal/75">
                                    @php $firstSlot = $r->slots->first(); @endphp
                                    @if ($firstSlot)
                                        <div class="font-medium text-charcoal">{{ $firstSlot->shift_date->format('M j, Y') }}</div>
                                        <div>{{ $firstSlot->table?->name }} ({{ \App\Support\Shift::slotLabel($firstSlot->slot_hour) }})@if($r->slots->count() > 1) +{{ $r->slots->count() - 1 }}@endif</div>
                                    @else
                                        <span class="text-charcoal/45">—</span>
                                    @endif
                                </td>
                                <td class="px-3 py-3 font-mono text-[11px] text-charcoal/80">{{ $r->gcash_reference ?: '—' }}</td>
                                <td class="whitespace-nowrap px-3 py-3 text-right font-semibold tabular-nums text-charcoal">
                                    <div>₱{{ number_format((float) $r->total_amount, 2) }}</div>
                                    @if ((float) $r->prepaid_amount > 0 && (float) $r->prepaid_amount < (float) $r->total_amount)
                                        <span class="mt-0.5 inline-block rounded-full border border-amber bg-amber/30 px-2 py-0.5 text-[10px] font-semibold text-charcoal">
                                            Partial · ₱{{ number_format((float) $r->prepaid_amount, 2) }}
                                        </span>
                                    @endif
                                </td>
                                @php
                                    $isRowPartial = (float) $r->prepaid_amount > 0 && (float) $r->prepaid_amount < (float) $r->total_amount;
                                    $rowStatusLabel = match (true) {
                                        $isRowPartial && $r->status === ReservationStatus::Confirmed => 'Confirmed · Partial',
                                        $isRowPartial && $r->status === ReservationStatus::PendingVerification => 'Pending · Partial',
                                        default => $r->status->label(),
                                    };
                                    $rowStatusClass = ($isRowPartial && in_array($r->status, [ReservationStatus::Confirmed, ReservationStatus::PendingVerification], true))
                                        ? 'border-amber bg-amber/30 text-charcoal'
                                        : $statusBadge;
                                @endphp
                                <td class="px-3 py-3">
                                    <span class="inline-block whitespace-nowrap rounded-full border px-2.5 py-0.5 text-[11px] font-semibold {{ $rowStatusClass }}">
                                        {{ $rowStatusLabel }}
                                    </span>
                                </td>
                                <td class="whitespace-nowrap px-4 py-3 text-right">
                                    <button
                                        type="button"
                                        wire:click="inspectReservation({{ $r->id }})"
                                        @class([
                                            'rounded-lg border px-3 py-1.5 text-xs font-semibold transition',
                                            'border-forest bg-forest text-white' => $isSelectedRow,
                                            'border-pine bg-surface text-forest hover:bg-forest hover:text-white' => ! $isSelectedRow,
                                        ])
                                    >
                                        Inspect
                                    </button>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="px-4 py-10 text-center text-charcoal/55">
                                    No reservations found for this filter.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <!-- RIGHT INSPECTION PANEL (Desktop) / POP-UP MODAL (Mobile & Tablet) -->
        @if ($inspecting)
            <div
                @click.self="$wire.closeInspector()"
                class="max-lg:fixed max-lg:inset-0 max-lg:z-50 max-lg:flex max-lg:items-center max-lg:justify-center max-lg:overflow-y-auto max-lg:bg-charcoal/45 max-lg:p-4 lg:sticky lg:top-20 lg:col-span-5"
            >
                <div class="w-full rounded-lg border border-sage bg-surface p-5 shadow-sm max-lg:my-auto max-lg:max-h-[90vh] max-lg:max-w-lg max-lg:overflow-y-auto max-lg:shadow-md">
                <div class="flex items-start justify-between gap-3 border-b border-sage pb-3">
                    <div>
                        <div class="text-[11px] font-semibold uppercase tracking-wider text-pine">Reservation Verification</div>
                        <div class="mt-0.5 flex items-center gap-2">
                            <span class="text-lg font-bold tabular-nums text-forest">{{ $inspecting->code }}</span>
                            <button
                                type="button"
                                onclick="navigator.clipboard.writeText('{{ $inspecting->code }}')"
                                class="rounded border border-sage bg-white px-2 py-0.5 text-[10px] font-medium text-charcoal/70 hover:border-pine hover:text-forest"
                            >Copy</button>
                        </div>
                        <div class="mt-0.5 text-xs text-charcoal/70">{{ $inspecting->customer_name }} · {{ $inspecting->customer_mobile }}</div>
                        @if ($inspecting->customer_email)
                            <div class="text-[11px] text-charcoal/55">{{ $inspecting->customer_email }}</div>
                        @endif
                    </div>

                    <button
                        type="button"
                        wire:click="closeInspector"
                        class="rounded-lg border border-sage bg-white px-2.5 py-1 text-xs font-semibold text-charcoal/70 hover:border-pine hover:text-charcoal"
                    >✕</button>
                </div>

                <!-- Summary Card -->
                <div class="mt-4 space-y-2.5 rounded-lg border border-sage bg-white p-4 text-xs">
                    <div class="flex items-start justify-between gap-3">
                        <span class="text-charcoal/60">Table &amp; Hours</span>
                        <div class="text-right font-medium text-charcoal">
                            @foreach ($inspecting->slots as $slot)
                                <div>{{ $slot->table?->name }} · {{ $slot->shift_date->format('M j, Y') }} ({{ \App\Support\Shift::slotLabel($slot->slot_hour) }})</div>
                            @endforeach
                        </div>
                    </div>
                    <div class="flex items-center justify-between gap-3 border-t border-sage/60 pt-2">
                        <span class="text-charcoal/60">Payment Reference</span>
                        <div class="flex items-center gap-1.5 font-mono font-semibold text-forest">
                            <span>{{ $inspecting->gcash_reference ?: '—' }}</span>
                            @if ($inspecting->gcash_reference)
                                <button
                                    type="button"
                                    onclick="navigator.clipboard.writeText('{{ $inspecting->gcash_reference }}')"
                                    class="rounded border border-sage bg-surface px-1.5 py-0.5 font-sans text-[10px] font-medium text-charcoal/70 hover:border-pine"
                                >Copy</button>
                            @endif
                        </div>
                    </div>
                    <div class="flex items-center justify-between gap-3 border-t border-sage/60 pt-2">
                        <span class="text-charcoal/60">Total Amount</span>
                        <span class="text-base font-bold tabular-nums text-forest">₱{{ number_format((float) $inspecting->total_amount, 2) }}</span>
                    </div>
                    @php
                        $prepaidAmt = (float) $inspecting->prepaid_amount;
                        $totalAmt = (float) $inspecting->total_amount;
                        $isPartialPayment = $prepaidAmt > 0 && $prepaidAmt < $totalAmt;
                    @endphp
                    <div class="flex items-center justify-between gap-3 border-t border-sage/60 pt-2">
                        <span class="text-charcoal/60">Payment Type</span>
                        @if ($isPartialPayment)
                            <span class="inline-flex items-center rounded-full border border-amber bg-amber/30 px-2.5 py-0.5 text-[11px] font-semibold text-charcoal">
                                Partial (Downpayment)
                            </span>
                        @elseif ($prepaidAmt >= $totalAmt && $totalAmt > 0)
                            <span class="inline-flex items-center rounded-full border border-selected/30 bg-selected/15 px-2.5 py-0.5 text-[11px] font-semibold text-selected">
                                Full Payment
                            </span>
                        @else
                            <span class="text-charcoal/55">—</span>
                        @endif
                    </div>
                    @if ($isPartialPayment)
                        <div class="flex items-center justify-between gap-3 border-t border-sage/60 pt-2">
                            <span class="text-charcoal/60">Paid (Downpayment)</span>
                            <span class="font-semibold tabular-nums text-forest">₱{{ number_format($prepaidAmt, 2) }}</span>
                        </div>
                        <div class="flex items-center justify-between gap-3 border-t border-sage/60 pt-2">
                            <span class="text-charcoal/60">Remaining Balance</span>
                            <span class="font-bold tabular-nums text-amber-800">₱{{ number_format(max(0, $totalAmt - $prepaidAmt), 2) }}</span>
                        </div>
                    @endif
                </div>

                <!-- Submitted Payment Screenshot -->
                @php
                    $proofUrl = auth()->user()?->isOwner()
                        ? route('owner.reservations.proof', $inspecting)
                        : route('cashier.reservations.proof', $inspecting);
                @endphp
                <div class="mt-4">
                    <div class="flex items-center justify-between text-xs">
                        <span class="font-semibold text-charcoal">Submitted Payment Screenshot</span>
                        @if ($inspecting->payment_proof_path)
                            <a
                                href="{{ $proofUrl }}"
                                target="_blank"
                                class="font-medium text-pine hover:underline"
                            >Open Full Size ↗</a>
                        @endif
                    </div>

                    @if ($inspecting->payment_proof_path)
                        <div class="mt-2 overflow-hidden rounded-lg border border-sage bg-white">
                            <img
                                src="{{ $proofUrl }}"
                                alt="Payment Screenshot for {{ $inspecting->code }}"
                                class="max-h-72 w-full object-contain"
                            >
                        </div>
                    @else
                        <div class="mt-2 rounded-lg border border-sage bg-white p-4 text-center text-xs text-charcoal/55">
                            No payment screenshot uploaded yet.
                        </div>
                    @endif
                </div>

                <!-- Verification Actions (Confirm or Reject with Mandatory Reason) -->
                @if ($inspecting->status === ReservationStatus::PendingVerification)
                    <div class="mt-5 space-y-3 border-t border-sage pt-4">
                        <div class="grid grid-cols-2 gap-2.5">
                            <button
                                type="button"
                                wire:click="confirmReservation({{ $inspecting->id }})"
                                wire:loading.attr="disabled"
                                class="rounded-lg bg-forest px-4 py-2.5 text-xs font-semibold text-white shadow-sm transition hover:bg-pine disabled:opacity-50"
                            >
                                Confirm
                            </button>
                            <button
                                type="button"
                                wire:click="promptReject({{ $inspecting->id }})"
                                class="rounded-lg border border-red-300 bg-white px-4 py-2.5 text-xs font-semibold text-red-700 transition hover:bg-red-50"
                            >
                                Reject
                            </button>
                        </div>

                        @if ($rejectingId === $inspecting->id)
                            <div class="space-y-2 rounded-lg border border-red-300 bg-white p-3.5">
                                <x-input-label value="Rejection Reason (Required)" />
                                <textarea
                                    wire:model="rejectReason"
                                    rows="2"
                                    placeholder="Explain why this payment was rejected (releases slots back to Available)..."
                                    @class([
                                        'block w-full rounded-lg text-xs text-charcoal focus:ring-red-400',
                                        'border-red-500 bg-red-50/40 focus:border-red-500' => $errors->has('rejection_reason'),
                                        'border-sage bg-canvas focus:border-red-400' => ! $errors->has('rejection_reason'),
                                    ])
                                ></textarea>
                                <x-input-error :messages="$errors->get('rejection_reason')" />
                                <div class="flex justify-end gap-2">
                                    <x-secondary-button wire:click="cancelRejectPrompt">Cancel</x-secondary-button>
                                    <x-danger-button wire:click="confirmReject">Confirm Reject</x-danger-button>
                                </div>
                            </div>
                        @endif
                    </div>
                @elseif ($inspecting->status === ReservationStatus::Rejected && $inspecting->rejection_reason)
                    <div class="mt-4 rounded-lg border border-red-200 bg-red-50 p-3 text-xs text-red-800">
                        <div class="font-semibold">Rejection Reason</div>
                        <p class="mt-0.5">{{ $inspecting->rejection_reason }}</p>
                    </div>
                @endif
                </div>
            </div>
        @endif
    </div>
</div>
