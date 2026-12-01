<?php

use App\Models\InventoryItem;
use App\Models\StockMovement;
use App\Support\Shift;
use Livewire\Volt\Component;

new class extends Component
{
    public string $stationFilter = 'all';

    public bool $lowStockOnly = false;

    public string $search = '';

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $shiftDate = Shift::today();

        $items = InventoryItem::query()
            ->with(['menuIngredients.menuItem'])
            ->when($this->stationFilter !== 'all', fn ($q) => $q->where('station', $this->stationFilter))
            ->when($this->lowStockOnly, fn ($q) => $q->whereColumn('stock_qty', '<=', 'min_qty'))
            ->when(trim($this->search) !== '', fn ($q) => $q->where('name', 'like', '%'.trim($this->search).'%'))
            ->orderBy('station')
            ->orderBy('name')
            ->get();

        $lowCount = InventoryItem::query()->whereColumn('stock_qty', '<=', 'min_qty')->count();

        $movements = StockMovement::query()
            ->with(['inventoryItem', 'user'])
            ->whereDate('shift_date', $shiftDate->toDateString())
            ->latest('id')
            ->limit(25)
            ->get();

        return [
            'shiftDate' => $shiftDate,
            'items' => $items,
            'lowCount' => $lowCount,
            'movements' => $movements,
        ];
    }
}; ?>

<div wire:poll.5s class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-lg font-semibold tracking-tight text-forest">Live Bar & Kitchen Stock Monitor</h1>
            <p class="text-xs text-charcoal/60">Auto-deducted on POS round confirmation · Auto-restored on void</p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @foreach (['all' => 'All Stations', 'bar' => 'Bar Stock', 'kitchen' => 'Kitchen Stock'] as $key => $label)
                <button
                    type="button"
                    wire:click="$set('stationFilter', '{{ $key }}')"
                    @class([
                        'rounded-lg px-3 py-1.5 text-xs font-medium transition',
                        'bg-forest text-white shadow-sm' => $stationFilter === $key,
                        'border border-sage bg-white text-charcoal hover:border-pine' => $stationFilter !== $key,
                    ])
                >
                    {{ $label }}
                </button>
            @endforeach

            <button
                type="button"
                wire:click="$toggle('lowStockOnly')"
                @class([
                    'rounded-lg px-3 py-1.5 text-xs font-medium transition',
                    'bg-amber text-charcoal font-semibold' => $lowStockOnly,
                    'border border-sage bg-white text-charcoal hover:border-amber' => ! $lowStockOnly,
                ])
            >
                Low Stock ({{ $lowCount }})
            </button>

            <input
                type="search"
                wire:model.live.debounce.200ms="search"
                placeholder="Search ingredient/drink..."
                class="rounded-lg border-sage bg-white px-3 py-1.5 text-xs text-charcoal placeholder:text-charcoal/40 focus:border-pine focus:ring-pine"
            >
        </div>
    </div>

    <div class="mt-5 grid items-start gap-6 lg:grid-cols-12">
        <!-- Stock Levels Table -->
        <div class="overflow-hidden rounded-lg border border-sage bg-white shadow-sm lg:col-span-8">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-sage text-xs">
                    <thead class="bg-surface/80">
                        <tr>
                            <th class="px-4 py-3 text-left font-semibold text-charcoal">Item</th>
                            <th class="px-3 py-3 text-left font-semibold text-charcoal">Station</th>
                            <th class="px-3 py-3 text-right font-semibold text-charcoal">On Hand</th>
                            <th class="px-3 py-3 text-right font-semibold text-charcoal">Min Alert</th>
                            <th class="px-4 py-3 text-left font-semibold text-charcoal">Status</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-sage">
                        @forelse ($items as $inv)
                            @php
                                $low = $inv->isLowStock();
                                $zero = (float) $inv->stock_qty <= 0;
                                $linkedDishes = $inv->menuIngredients->pluck('menuItem.name')->filter()->values()->all();
                            @endphp
                            <tr class="hover:bg-canvas/60">
                                <td class="px-4 py-2.5">
                                    <div class="font-semibold text-charcoal">{{ $inv->name }}</div>
                                    @if ($linkedDishes !== [])
                                        <div class="text-[11px] text-charcoal/55">Used in: {{ implode(', ', $linkedDishes) }}</div>
                                    @endif
                                </td>
                                <td class="px-3 py-2.5">
                                    <span class="rounded border border-sage bg-surface px-2 py-0.5 text-[11px] font-medium text-charcoal">
                                        {{ $inv->station->label() }}
                                    </span>
                                </td>
                                <td class="px-3 py-2.5 text-right font-semibold tabular-nums text-charcoal">
                                    {{ $inv->formattedQty() }} <span class="font-normal text-charcoal/55">{{ $inv->unit }}</span>
                                </td>
                                <td class="px-3 py-2.5 text-right tabular-nums text-charcoal/65">
                                    {{ $inv->formattedQty((string) $inv->min_qty) }} {{ $inv->unit }}
                                </td>
                                <td class="px-4 py-2.5">
                                    @if ($zero)
                                        <span class="rounded-full bg-red-100 px-2 py-0.5 text-[11px] font-semibold text-red-800">Out of Stock</span>
                                    @elseif ($low)
                                        <span class="rounded-full bg-amber/30 px-2 py-0.5 text-[11px] font-semibold text-charcoal">Low Stock</span>
                                    @else
                                        <span class="inline-flex items-center gap-1 text-[11px] font-medium text-selected">
                                            <span class="h-1.5 w-1.5 rounded-full bg-lime"></span> In Stock
                                        </span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-4 py-8 text-center text-charcoal/55">No inventory items match this filter.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Shift Stock Ledger -->
        <div class="rounded-lg border border-sage bg-surface p-4 lg:col-span-4">
            <h2 class="text-sm font-semibold text-forest">Shift Stock Ledger ({{ $shiftDate->format('M j') }})</h2>
            <p class="text-xs text-charcoal/60">Latest 25 inventory movements</p>

            <div class="mt-3 space-y-2">
                @forelse ($movements as $mov)
                    <div class="rounded-lg border border-sage bg-white p-2.5 text-xs shadow-sm">
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-semibold text-charcoal">{{ $mov->inventoryItem?->name }}</span>
                            <span @class([
                                'font-semibold tabular-nums',
                                'text-red-700' => (float) $mov->quantity < 0,
                                'text-selected' => (float) $mov->quantity >= 0,
                            ])>
                                {{ (float) $mov->quantity > 0 ? '+' : '' }}{{ rtrim(rtrim(number_format((float) $mov->quantity, 3, '.', ','), '0'), '.') }}
                                {{ $mov->inventoryItem?->unit }}
                            </span>
                        </div>
                        <div class="mt-1 flex items-center justify-between text-[11px] text-charcoal/60">
                            <span>{{ $mov->type->label() }}</span>
                            <span class="tabular-nums">Bal: {{ rtrim(rtrim(number_format((float) $mov->balance_after, 3, '.', ','), '0'), '.') }}</span>
                        </div>
                        @if ($mov->notes)
                            <div class="mt-0.5 truncate text-[11px] text-charcoal/50">{{ $mov->notes }}</div>
                        @endif
                    </div>
                @empty
                    <div class="rounded-lg border border-sage bg-white p-4 text-center text-xs text-charcoal/50">
                        No stock movements logged on this shift yet.
                    </div>
                @endforelse
            </div>
        </div>
    </div>
</div>
