<?php

use App\Support\Shift;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] #[Title('Kitchen Display')] class extends Component
{
    public function with(): array
    {
        return ['shiftDate' => Shift::today()];
    }
}; ?>

<x-page title="Kitchen Display" :subtitle="'Shift of '.$shiftDate->format('l, F j, Y')">
    <div class="grid gap-4 md:grid-cols-2">
        <x-module-card title="Kitchen order queue" phase="Phase 3" description="Live queue of confirmed food orders, moved from Preparing to Served." />
        <x-module-card title="Kitchen stock & receiving" phase="Phase 3" description="Ingredient levels at a glance and logging of supplies purchased by the Owner. Dish availability is detected automatically from stock." />
    </div>
</x-page>
