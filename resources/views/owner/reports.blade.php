<x-app-layout>
    <x-slot name="title">Reports & 1:00 AM Closing</x-slot>

    <!-- SEPARATE PDF REPORT GENERATORS WITH FILTERS -->
    <div
        x-data="{
            reportDate: '{{ \App\Support\Shift::today()->toDateString() }}',
            closingSection: 'all',
            shopStation: 'all',
            shopLevel: 'all'
        }"
        class="mx-auto max-w-7xl px-4 pt-6 sm:px-6 lg:px-8"
    >
        <div class="grid gap-4 lg:grid-cols-2">
            <!-- 1. Shift Closing Report PDF -->
            <div class="rounded-lg border border-sage bg-surface p-5">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <span class="text-[11px] font-semibold uppercase tracking-wider text-pine">PDF Generator 1</span>
                        <h2 class="mt-0.5 text-base font-semibold text-forest">Shift Closing Report (PDF)</h2>
                        <p class="mt-0.5 text-xs text-charcoal/65">Filter what section to generate for the selected shift date.</p>
                    </div>
                </div>

                <div class="mt-4 grid gap-3 sm:grid-cols-2">
                    <div>
                        <label class="block text-xs font-medium text-charcoal/75">Shift Date</label>
                        <input
                            type="date"
                            x-model="reportDate"
                            class="mt-1 block w-full rounded-lg border-sage bg-white text-xs text-charcoal focus:border-pine focus:ring-pine"
                        >
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-charcoal/75">What to Include</label>
                        <select
                            x-model="closingSection"
                            class="mt-1 block w-full rounded-lg border-sage bg-white text-xs text-charcoal focus:border-pine focus:ring-pine"
                        >
                            <option value="all">All (Sales + Inventory)</option>
                            <option value="sales">Sales Summary Only</option>
                            <option value="inventory">Inventory & Spot-Check Only</option>
                        </select>
                    </div>
                </div>

                <div class="mt-4">
                    <a
                        :href="`{{ route('owner.reports.closing-pdf') }}?date=${reportDate}&section=${closingSection}`"
                        class="inline-flex w-full items-center justify-center gap-2 rounded-lg bg-forest px-4 py-2.5 text-xs font-semibold text-white shadow-sm transition hover:bg-pine sm:w-auto"
                    >
                        Download Closing Report PDF
                    </a>
                </div>
            </div>

            <!-- 2. Tomorrow's Shopping List (Low-Stock Raw Materials) PDF -->
            <div class="rounded-lg border border-sage bg-surface p-5">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <span class="text-[11px] font-semibold uppercase tracking-wider text-pine">PDF Generator 2</span>
                        <h2 class="mt-0.5 text-base font-semibold text-forest">Tomorrow's Shopping List — Low Stock (PDF)</h2>
                        <p class="mt-0.5 text-xs text-charcoal/65">Generate only the raw materials & drinks needed to buy for tomorrow.</p>
                    </div>
                </div>

                <div class="mt-4 grid gap-3 sm:grid-cols-2">
                    <div>
                        <label class="block text-xs font-medium text-charcoal/75">Station Filter</label>
                        <select
                            x-model="shopStation"
                            class="mt-1 block w-full rounded-lg border-sage bg-white text-xs text-charcoal focus:border-pine focus:ring-pine"
                        >
                            <option value="all">All Stations (Kitchen + Bar)</option>
                            <option value="kitchen">Kitchen Raw Materials Only</option>
                            <option value="bar">Bar & Café Only</option>
                        </select>
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-charcoal/75">Stock Level Filter</label>
                        <select
                            x-model="shopLevel"
                            class="mt-1 block w-full rounded-lg border-sage bg-white text-xs text-charcoal focus:border-pine focus:ring-pine"
                        >
                            <option value="all">All Low & Out of Stock (≤ min)</option>
                            <option value="out">Out of Stock Only (0)</option>
                            <option value="low_only">Low Stock Above Zero</option>
                        </select>
                    </div>
                </div>

                <div class="mt-4">
                    <a
                        :href="`{{ route('owner.reports.shopping-list-pdf') }}?station=${shopStation}&level=${shopLevel}`"
                        class="inline-flex w-full items-center justify-center gap-2 rounded-lg bg-forest px-4 py-2.5 text-xs font-semibold text-white shadow-sm transition hover:bg-pine sm:w-auto"
                    >
                        Download Shopping List PDF
                    </a>
                </div>
            </div>
        </div>
    </div>

    <livewire:owner.reports-board />
</x-app-layout>
