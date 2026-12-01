<x-app-layout>
    <x-slot name="title">Kitchen Display</x-slot>
    <x-page title="Kitchen Display" :subtitle="'Shift of '.$shiftDate->format('l, F j, Y').' · 3:00 PM – 1:00 AM'">
        <div class="grid gap-4 md:grid-cols-2">
            <x-module-card title="Kitchen Order Queue" phase="Phase 3" description="Live queue of confirmed food orders from POS rounds, moving cleanly from Preparing to Served." />
            <x-module-card title="Kitchen Stock & Replenishment Receiving" phase="Phase 3" description="Live ingredient levels and supply receiving logs. Dish availability at the POS is detected automatically from ingredient stock." />
        </div>
    </x-page>
</x-app-layout>
