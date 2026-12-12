<?php

use App\Models\Reservation;
use App\Services\ReservationFlowService;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

new class extends Component
{
    public string $code = '';

    public string $contact = '';

    public bool $searched = false;

    #[Locked]
    public ?int $foundReservationId = null;

    public function mount(): void
    {
        $prefill = trim((string) request()->query('code', ''));
        if ($prefill !== '') {
            $this->code = strtoupper($prefill);
        }
    }

    public function search(ReservationFlowService $flowService): void
    {
        $rateKey = 'my-reservations:'.request()->ip();
        if (RateLimiter::tooManyAttempts($rateKey, 15)) {
            $seconds = RateLimiter::availableIn($rateKey);
            throw ValidationException::withMessages([
                'code' => "Too many lookup attempts. Please wait {$seconds} seconds and try again.",
            ]);
        }
        RateLimiter::hit($rateKey, 60);

        $this->validate([
            'code' => ['nullable', 'string', 'max:20', 'required_without:contact'],
            'contact' => ['nullable', 'string', 'max:160', 'required_without:code'],
        ], [
            'code.required_without' => 'Enter either a Reservation ID or your Email / Mobile Number.',
            'contact.required_without' => 'Enter either a Reservation ID or your Email / Mobile Number.',
        ]);

        $this->searched = true;
        $found = $flowService->lookup($this->code, $this->contact);
        $this->foundReservationId = $found?->id;
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $reservation = $this->foundReservationId
            ? Reservation::query()->with(['slots.table'])->find($this->foundReservationId)
            : null;

        return [
            'reservation' => $reservation,
        ];
    }
}; ?>

<div class="mx-auto max-w-2xl px-4 py-12 sm:px-6">
    <div class="rounded-lg border border-sage bg-surface p-6 sm:p-8">
        <span class="text-xs font-semibold uppercase tracking-widest text-pine">Reservation Lookup</span>
        <h1 class="mt-1 text-2xl font-semibold tracking-tight text-forest">My Reservation</h1>
        <p class="mt-1.5 text-sm text-charcoal/70">Enter either your Reservation ID (H97-XXXXXX) or the email / mobile number used during your reservation.</p>

        <form wire:submit="search" novalidate class="mt-6 space-y-4">
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <x-input-label for="res_code" value="Reservation ID (Optional)" />
                    <x-text-input id="res_code" wire:model="code" type="text" placeholder="H97-XXXXXX" class="mt-1.5 block w-full text-sm uppercase" />
                    <x-input-error :messages="$errors->get('code')" class="mt-1" />
                </div>

                <div>
                    <x-input-label for="res_contact" value="Email or Mobile Number (Optional)" />
                    <x-text-input id="res_contact" wire:model="contact" type="text" placeholder="email@... or 09XX..." class="mt-1.5 block w-full text-sm" />
                    <x-input-error :messages="$errors->get('contact')" class="mt-1" />
                </div>
            </div>

            <x-primary-button class="w-full sm:w-auto">
                <span wire:loading.remove wire:target="search">Find Reservation</span>
                <span wire:loading wire:target="search">Searching…</span>
            </x-primary-button>
        </form>
    </div>

    @if ($searched && $reservation === null)
        <div class="mt-6 rounded-lg border border-sage bg-white p-6 text-center shadow-sm">
            <p class="text-sm font-semibold text-charcoal">No matching reservation found</p>
            <p class="mt-1 text-xs text-charcoal/60">Double-check your H97-XXXXXX code or email / mobile number.</p>
        </div>
    @elseif ($reservation !== null)
        <div class="mt-6 rounded-lg border border-sage bg-white p-6 shadow-sm">
            <div class="flex flex-wrap items-start justify-between gap-3 border-b border-sage pb-4">
                <div>
                    <div class="text-xs text-charcoal/60">Reservation ID</div>
                    <div class="text-2xl font-bold tracking-tight tabular-nums text-forest">{{ $reservation->code }}</div>
                    <div class="mt-1 text-sm font-medium text-charcoal">{{ $reservation->customer_name }}</div>
                </div>

                @php
                    $statusVal = $reservation->status->value;
                    $isMyPartial = (float) $reservation->prepaid_amount > 0 && (float) $reservation->prepaid_amount < (float) $reservation->total_amount;
                    $myStatusLabel = match (true) {
                        $isMyPartial && $statusVal === 'confirmed' => 'Confirmed · Partial',
                        $isMyPartial && $statusVal === 'pending_verification' => 'Pending · Partial',
                        default => $reservation->status->label(),
                    };
                @endphp
                <span @class([
                    'rounded-full px-3 py-1 text-xs font-semibold',
                    'bg-amber/30 text-charcoal' => $isMyPartial && in_array($statusVal, ['confirmed', 'pending_verification'], true),
                    'bg-selected/15 text-selected' => ! $isMyPartial && ($statusVal === 'confirmed' || $statusVal === 'completed'),
                    'bg-amber/30 text-charcoal' => ! $isMyPartial && ($statusVal === 'pending_verification' || $statusVal === 'held'),
                    'bg-red-100 text-red-800' => $statusVal === 'rejected' || $statusVal === 'expired' || $statusVal === 'cancelled',
                ])>
                    {{ $myStatusLabel }}
                </span>
            </div>

            @if ($reservation->status->value === 'rejected' && $reservation->rejection_reason)
                <div class="mt-4 rounded-lg border border-red-200 bg-red-50 p-3 text-xs text-red-800">
                    <strong>Rejection Reason:</strong> {{ $reservation->rejection_reason }}
                </div>
            @endif

            <div class="mt-4 space-y-2 text-xs">
                <div class="font-semibold uppercase tracking-wide text-charcoal/65">Reserved Slots</div>
                @foreach ($reservation->slots as $slot)
                    <div class="flex items-center justify-between rounded-lg border border-sage bg-surface/50 px-3 py-2">
                        <span>
                            <strong class="text-forest">{{ $slot->table?->name }}</strong>
                            ({{ $slot->table?->type?->label() }})
                            · {{ $slot->shift_date->format('D, M j, Y') }}
                            · {{ \App\Support\Shift::slotLabel($slot->slot_hour) }}
                        </span>
                        <span class="font-semibold tabular-nums">₱{{ number_format((float) $slot->rate, 2) }}</span>
                    </div>
                @endforeach
            </div>

            <div class="mt-4 space-y-1.5 border-t border-sage pt-3 text-sm font-semibold tabular-nums">
                <div class="flex items-center justify-between">
                    <span>Total Amount</span>
                    <span class="text-forest">₱{{ number_format((float) $reservation->total_amount, 2) }}</span>
                </div>
                @if ((float) $reservation->prepaid_amount > 0 && (float) $reservation->prepaid_amount < (float) $reservation->total_amount)
                    <div class="flex items-center justify-between text-xs font-medium">
                        <span class="inline-flex items-center gap-1.5 text-charcoal/70">
                            <span class="rounded-full border border-amber bg-amber/30 px-2 py-0.5 text-[10px] font-semibold text-charcoal">Partial</span>
                            Paid (Downpayment)
                        </span>
                        <span class="text-forest">₱{{ number_format((float) $reservation->prepaid_amount, 2) }}</span>
                    </div>
                    <div class="flex items-center justify-between text-xs font-semibold text-charcoal">
                        <span>Remaining Balance (Pay at Venue)</span>
                        <span>₱{{ number_format(max(0, (float) $reservation->total_amount - (float) $reservation->prepaid_amount), 2) }}</span>
                    </div>
                @endif
            </div>

            @if ($reservation->gcash_reference)
                <div class="mt-2 text-xs text-charcoal/65">
                    GCash Reference: <span class="font-medium text-charcoal">{{ $reservation->gcash_reference }}</span>
                </div>
            @endif
        </div>
    @endif
</div>
