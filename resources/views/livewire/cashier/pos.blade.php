<?php

use App\Support\Shift;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] #[Title('Cashier POS')] class extends Component
{
    public function with(): array
    {
        return ['shiftDate' => Shift::today()];
    }
}; ?>

<x-page title="Cashier POS" :subtitle="'Shift of '.$shiftDate->format('l, F j, Y')">
    <div class="grid gap-4 md:grid-cols-2">
        <x-module-card title="Live table matrix & waiting list" phase="Phase 2" description="Shared 3:00 PM – 1:00 AM matrix for walk-ins, online and Owner reservations, plus a waiting list when all 5 tables are full." />
        <x-module-card title="Walk-in timers & transfers" phase="Phase 2" description="Start/stop live HH:MM:SS timers with per-minute prorating; transfer sessions between tables as segments." />
        <x-module-card title="F&B POS" phase="Phase 2" description="Categorized menu with live Bar drink counts, automatic Sold Out flags, table and counter tabs." />
        <x-module-card title="Billing & official receipt" phase="Phase 2" description="One itemized receipt combining table segments and F&B rounds — Cash, GCash, Bank Transfer or QR." />
    </div>
</x-page>
