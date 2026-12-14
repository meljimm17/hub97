<x-app-layout>
    <x-slot name="title">Official Receipts</x-slot>

    <div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-lg font-semibold tracking-tight text-forest">
                    {{ $showAll ? 'All Customer History & Receipts' : 'Shift Official Receipts' }}
                </h1>
                <p class="text-xs text-charcoal/60">
                    {{ $showAll ? 'All recorded customer checkouts across previous & current shifts' : 'Shift of '.$shiftDate->format('l, F j, Y').' · Combined Billiard & F&B Billing' }}
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <a
                    href="{{ route('cashier.receipts.index', ['date' => \App\Support\Shift::today()->toDateString()]) }}"
                    wire:navigate
                    @class([
                        'rounded-lg border px-3 py-1.5 text-xs font-semibold transition',
                        'border-forest bg-forest text-white' => ! $showAll,
                        'border-sage bg-white text-charcoal hover:border-pine' => $showAll,
                    ])
                >
                    Today's Shift
                </a>
                <a
                    href="{{ route('cashier.receipts.index', ['scope' => 'all']) }}"
                    wire:navigate
                    @class([
                        'rounded-lg border px-3 py-1.5 text-xs font-semibold transition',
                        'border-forest bg-forest text-white' => $showAll,
                        'border-sage bg-white text-charcoal hover:border-pine' => ! $showAll,
                    ])
                >
                    All History
                </a>
                <a
                    href="{{ route('cashier.end-shift-report', ['date' => $shiftDate->toDateString()]) }}"
                    class="inline-flex items-center gap-1.5 rounded-lg border border-forest bg-surface px-3 py-1.5 text-xs font-semibold text-forest shadow-sm transition hover:bg-forest hover:text-white"
                >
                    <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 16v-8m0 8l-3-3m3 3l3-3M4 17v2a2 2 0 002 2h12a2 2 0 002-2v-2" />
                    </svg>
                    <span>End of Shift Report (PDF)</span>
                </a>

                <form method="GET" action="{{ route('cashier.receipts.index') }}" class="flex flex-wrap items-center gap-2">
                    <input
                        type="date"
                        name="date"
                        value="{{ $showAll ? '' : $shiftDate->toDateString() }}"
                        class="rounded-lg border-sage bg-white px-3 py-1.5 text-xs text-charcoal focus:border-pine focus:ring-pine"
                    >
                    <input
                        type="search"
                        name="q"
                        value="{{ $search }}"
                        placeholder="OR #, guest, or ref..."
                        class="rounded-lg border-sage bg-white px-3 py-1.5 text-xs text-charcoal placeholder:text-charcoal/40 focus:border-pine focus:ring-pine"
                    >
                    <button type="submit" class="rounded-lg bg-forest px-3.5 py-1.5 text-xs font-medium text-white hover:bg-pine">
                        Filter
                    </button>
                </form>
            </div>
        </div>

        <!-- Shift Summary Strip -->
        <div class="mt-5 grid gap-3.5 sm:grid-cols-2 lg:grid-cols-4">
            <div class="rounded-lg border border-sage bg-white p-4 shadow-sm">
                <div class="text-xs font-medium text-charcoal/60">Net Collected ({{ $summary['count'] }} ORs)</div>
                <div class="mt-1 text-2xl font-semibold tabular-nums text-forest">₱{{ number_format($summary['net_collected'], 2) }}</div>
            </div>
            <div class="rounded-lg border border-sage bg-white p-4 shadow-sm">
                <div class="text-xs font-medium text-charcoal/60">Billiard Table Time</div>
                <div class="mt-1 text-2xl font-semibold tabular-nums text-charcoal">₱{{ number_format($summary['table_sales'], 2) }}</div>
            </div>
            <div class="rounded-lg border border-sage bg-white p-4 shadow-sm">
                <div class="text-xs font-medium text-charcoal/60">Food & Beverage</div>
                <div class="mt-1 text-2xl font-semibold tabular-nums text-charcoal">₱{{ number_format($summary['fnb_sales'], 2) }}</div>
            </div>
            <div class="rounded-lg border border-sage bg-surface p-4">
                <div class="text-xs font-medium text-charcoal/70">By Payment Method</div>
                <div class="mt-1.5 space-y-0.5 text-xs tabular-nums">
                    @foreach ($summary['by_method'] as $methodRow)
                        <div class="flex justify-between">
                            <span class="text-charcoal/65">{{ $methodRow['label'] }} ({{ $methodRow['count'] }})</span>
                            <span class="font-medium text-charcoal">₱{{ number_format($methodRow['total'], 2) }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>

        <!-- Receipts Table -->
        <div class="mt-6 overflow-hidden rounded-lg border border-sage bg-white shadow-sm">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-sage text-xs">
                    <thead class="bg-surface/80">
                        <tr>
                            <th class="px-4 py-3 text-left font-semibold text-charcoal">Receipt No.</th>
                            <th class="px-4 py-3 text-left font-semibold text-charcoal">Customer / Tab</th>
                            <th class="px-3 py-3 text-right font-semibold text-charcoal">Table</th>
                            <th class="px-3 py-3 text-right font-semibold text-charcoal">F&B</th>
                            <th class="px-3 py-3 text-right font-semibold text-charcoal">Prepaid</th>
                            <th class="px-3 py-3 text-right font-semibold text-charcoal">Total Paid</th>
                            <th class="px-3 py-3 text-left font-semibold text-charcoal">Method</th>
                            <th class="px-3 py-3 text-left font-semibold text-charcoal">Time</th>
                            <th class="px-4 py-3 text-right font-semibold text-charcoal">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-sage">
                        @forelse ($receipts as $receipt)
                            <tr class="hover:bg-canvas/60">
                                <td class="px-4 py-3 font-semibold tabular-nums text-forest">{{ $receipt->receipt_no }}</td>
                                <td class="px-4 py-3">
                                    <div class="font-medium text-charcoal">{{ $receipt->customer_name }}</div>
                                    <div class="text-[11px] text-charcoal/55">{{ $receipt->tab?->code }}</div>
                                </td>
                                <td class="px-3 py-3 text-right tabular-nums">₱{{ number_format((float) $receipt->table_subtotal, 2) }}</td>
                                <td class="px-3 py-3 text-right tabular-nums">₱{{ number_format((float) $receipt->fnb_subtotal, 2) }}</td>
                                <td class="px-3 py-3 text-right tabular-nums text-selected">
                                    {{ (float) $receipt->prepayment_deduction > 0 ? '−₱'.number_format((float) $receipt->prepayment_deduction, 2) : '—' }}
                                </td>
                                <td class="px-3 py-3 text-right font-semibold tabular-nums text-charcoal">₱{{ number_format((float) $receipt->total_due, 2) }}</td>
                                <td class="px-3 py-3">
                                    <span class="rounded border border-sage bg-surface px-2 py-0.5 text-[11px] font-medium">
                                        {{ $receipt->payment_method->label() }}
                                    </span>
                                </td>
                                <td class="px-3 py-3 tabular-nums text-charcoal/65">
                                    {{ $showAll ? $receipt->paid_at->format('M j, Y · g:i A') : $receipt->paid_at->format('g:i A') }}
                                </td>
                                <td class="px-4 py-3 text-right">
                                    <a
                                        href="{{ route('cashier.receipts.show', $receipt) }}"
                                        wire:navigate
                                        class="rounded-md border border-sage bg-white px-2.5 py-1 text-xs font-medium text-forest hover:border-pine"
                                    >
                                        View / Print
                                    </a>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="px-4 py-10 text-center text-charcoal/55">
                                    No official receipts recorded for this shift yet.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</x-app-layout>
