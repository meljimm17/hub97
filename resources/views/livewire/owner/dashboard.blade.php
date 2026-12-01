<?php

use App\Support\Shift;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] #[Title('Owner Dashboard')] class extends Component
{
    public function with(): array
    {
        return ['shiftDate' => Shift::today()];
    }
}; ?>

<x-page title="Owner Dashboard" :subtitle="'Shift of '.$shiftDate->format('l, F j, Y').' · 3:00 PM – 1:00 AM'">
    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        @foreach (['Table sales', 'F&B sales', 'Pending reservations', 'Low-stock items'] as $kpi)
            <div class="rounded-lg border border-sage bg-surface p-5">
                <div class="text-xs uppercase tracking-wide text-charcoal/50">{{ $kpi }}</div>
                <div class="mt-2 text-2xl font-semibold tabular-nums text-charcoal/30">—</div>
            </div>
        @endforeach
    </div>

    <div class="mt-6 grid gap-4 md:grid-cols-2 lg:grid-cols-3">
        <x-module-card title="Reservation verification" phase="Phase 4" description="Review GCash screenshots, then Confirm or Reject pending reservations." />
        <x-module-card title="1:00 AM closing report" phase="Phase 4" description="Combined sales-vs-inventory report per shift date with spot-check variance." />
        <x-module-card title="Shopping list" phase="Phase 4" description="Auto-generated Bar & Kitchen list for items at or below minimum stock." />
        <x-module-card title="Management" phase="Phase 4" description="GCash settings, table rates & photos, menu & recipes, inventory and staff accounts." />
        <x-module-card title="Cashier POS" phase="Phase 2" description="Owners can open the Cashier workspace from the top navigation." />
        <x-module-card title="Kitchen display" phase="Phase 3" description="Owners can open the Kitchen workspace from the top navigation." />
    </div>
</x-page>
