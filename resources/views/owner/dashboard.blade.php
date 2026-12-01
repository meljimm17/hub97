<x-app-layout>
    <x-slot name="title">Owner Overview</x-slot>
    <x-page title="Owner Overview" :subtitle="'Shift of '.$shiftDate->format('l, F j, Y').' · 3:00 PM – 1:00 AM'">
        <x-slot name="actions">
            <a href="{{ route('cashier.pos') }}" wire:navigate class="inline-flex items-center gap-2 rounded-lg bg-forest px-4 py-2.5 text-sm font-medium text-white shadow-sm transition hover:bg-pine">
                Open Cashier POS
            </a>
        </x-slot>

        <div class="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
            <x-module-card title="Cashier POS & Live Table Matrix" phase="Live · Phase 2" description="Walk-in table timers, table transfers, unified F&B POS, live stock counts, and official receipts are active in Cashier & POS." />
            <x-module-card title="Kitchen Display & Receiving" phase="Phase 3" description="Live food prep queue (Preparing → Served) and supply replenishment receiving." />
            <x-module-card title="Reservation Verification & Closing" phase="Phase 4" description="GCash screenshot verification, 1:00 AM shift closing report, shopping list, and full management CRUD." />
        </div>
    </x-page>
</x-app-layout>
