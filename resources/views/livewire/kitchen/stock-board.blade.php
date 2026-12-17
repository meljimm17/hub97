<?php

use App\Enums\Station;
use App\Models\InventoryItem;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\SupplyReceiving;
use App\Services\KitchenService;
use App\Support\Shift;
use Livewire\Volt\Component;

new class extends Component
{
    public function boot(): void
    {
        abort_unless(auth()->user()?->hasRole('kitchen_chief', 'owner'), 403);
    }

    public ?string $flashBanner = null;

    /**
     * @param  list<string>  $categoryTags
     */
    public function createRawIngredient(
        string $name,
        string $unit,
        float $initialQty,
        float $minQty,
        string $unitCost,
        KitchenService $kitchenService,
        array $categoryTags = [],
    ): void {
        $cost = trim($unitCost) !== '' ? (float) $unitCost : null;
        $item = $kitchenService->createRawIngredient(
            staff: auth()->user(),
            name: $name,
            unit: $unit,
            initialQty: $initialQty,
            minQty: $minQty,
            unitCost: $cost,
            categoryTags: $categoryTags,
        );

        $this->dispatch('raw-ingredient-created');
        $this->flashBanner = "Added raw ingredient {$item->name} ({$item->formattedQty()} {$item->unit}).";
    }

    /**
     * Receive supplies submitted from Alpine form in one round-trip.
     *
     * @param  list<array{inventory_item_id: int|string, quantity: float|int|string, unit_cost?: float|int|string|null}>  $lines
     */
    public function submitReceiving(
        array $lines,
        string $supplier,
        string $notes,
        KitchenService $kitchenService,
    ): void {
        $receiving = $kitchenService->receiveSupplies(
            staff: auth()->user(),
            lines: $lines,
            supplier: $supplier,
            notes: $notes,
        );

        $this->dispatch('receiving-recorded');
        $this->flashBanner = "Recorded {$receiving->receiving_no} ({$receiving->items->count()} item(s) restocked). POS dish availability updated.";
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $shiftDate = Shift::today();

        $kitchenItems = InventoryItem::query()
            ->with(['menuIngredients.menuItem.menuIngredients.inventoryItem'])
            ->where('is_archived', false)
            ->where('station', Station::Kitchen->value)
            ->orderBy('name')
            ->get();

        $lowCount = $kitchenItems->filter(fn (InventoryItem $i) => $i->isLowStock())->count();

        $receivings = SupplyReceiving::query()
            ->with(['items.inventoryItem', 'receiver'])
            ->whereDate('shift_date', $shiftDate->toDateString())
            ->latest('received_at')
            ->latest('id')
            ->limit(15)
            ->get();

        $itemsMeta = [];
        $selectOptions = [];
        foreach ($kitchenItems as $inv) {
            $itemsMeta[$inv->id] = [
                'low' => $inv->isLowStock(),
                'search' => strtolower($inv->name),
            ];
            $selectOptions[] = [
                'id' => $inv->id,
                'name' => $inv->name,
                'unit' => $inv->unit,
            ];
        }

        $kitchenDishes = MenuItem::query()
            ->with(['category', 'menuIngredients.inventoryItem'])
            ->where('is_archived', false)
            ->where('is_active', true)
            ->whereHas('category', fn ($q) => $q->where('station', Station::Kitchen->value))
            ->orderBy('menu_category_id')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $dishMeta = [];
        foreach ($kitchenDishes as $dish) {
            $dishMeta[$dish->id] = [
                'soldOut' => $dish->isSoldOut(),
                'search' => strtolower($dish->name.' '.($dish->category?->name ?? '')),
            ];
        }

        return [
            'shiftDate' => $shiftDate,
            'kitchenItems' => $kitchenItems,
            'kitchenDishes' => $kitchenDishes,
            'dishMeta' => $dishMeta,
            'kitchenCategories' => MenuCategory::query()
                ->where('station', Station::Kitchen->value)
                ->orderBy('sort_order')
                ->pluck('name')
                ->all(),
            'itemsMeta' => $itemsMeta,
            'selectOptions' => $selectOptions,
            'lowCount' => $lowCount,
            'receivings' => $receivings,
        ];
    }
}; ?>

<div
    x-on:receiving-recorded.window="resetForm()"
    x-on:raw-ingredient-created.window="newIngModal = false; newIngName = ''; newIngQty = ''; newIngMin = ''; newIngCost = ''; newIngCategories = []"
    x-data="{
        viewMode: 'ingredients',
        lowOnly: false,
        q: '',
        meta: @js($itemsMeta),
        dishMeta: @js($dishMeta),
        options: @js($selectOptions),
        supplier: '',
        notes: '',
        rows: [{ inventory_item_id: @js($selectOptions[0]['id'] ?? ''), quantity: '', unit_cost: '' }],
        newIngModal: false,
        newIngName: '',
        newIngUnit: 'kg',
        newIngCategories: [],
        newIngQty: '',
        newIngMin: '1',
        newIngCost: '',

        showRow(id) {
            const m = this.meta[id];
            if (!m) return true;
            if (this.lowOnly && !m.low) return false;
            if (this.q.trim() !== '' && !m.search.includes(this.q.trim().toLowerCase())) return false;
            return true;
        },
        showDish(id) {
            const m = this.dishMeta[id];
            if (!m) return true;
            if (this.q.trim() !== '' && !m.search.includes(this.q.trim().toLowerCase())) return false;
            return true;
        },
        addRow(presetId = null) {
            const fallbackId = this.options.length ? this.options[0].id : '';
            this.rows.push({ inventory_item_id: presetId || fallbackId, quantity: '', unit_cost: '' });
        },
        quickRestock(itemId) {
            const emptyRow = this.rows.find(r => !r.quantity);
            if (emptyRow) {
                emptyRow.inventory_item_id = itemId;
            } else {
                this.addRow(itemId);
            }
            document.getElementById('receiving-form-card')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        },
        removeRow(idx) {
            if (this.rows.length > 1) {
                this.rows.splice(idx, 1);
            }
        },
        unitFor(itemId) {
            const found = this.options.find(o => Number(o.id) === Number(itemId));
            return found ? found.unit : '';
        },
        resetForm() {
            const fallbackId = this.options.length ? this.options[0].id : '';
            this.rows = [{ inventory_item_id: fallbackId, quantity: '', unit_cost: '' }];
            this.supplier = '';
            this.notes = '';
        }
    }"
    x-effect="meta = @js($itemsMeta); dishMeta = @js($dishMeta)"
    class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8"
>
    <x-flash-banner :message="$flashBanner" type="success" />

    <div class="grid items-start gap-6 lg:grid-cols-12">
        <!-- LEFT 7 COLS: KITCHEN INGREDIENT LEVELS (AUTO SOLD-OUT STATUS ONLY) -->
        <div class="lg:col-span-7">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h1 class="text-lg font-semibold tracking-tight text-forest">Kitchen Ingredient Stock</h1>
                    <p class="text-xs text-charcoal/60">
                        Dishes mark Sold Out automatically when ingredients run low and restore automatically on receiving.
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        @click="newIngModal = true"
                        class="touch-manipulation rounded-lg bg-forest px-3 py-1.5 text-xs font-medium text-white shadow-sm transition hover:bg-pine"
                    >
                        + New Raw Ingredient
                    </button>

                    <button
                        type="button"
                        @click="viewMode = 'ingredients'; lowOnly = false"
                        :class="viewMode === 'ingredients' && !lowOnly ? 'bg-forest text-white shadow-sm' : 'border border-sage bg-white text-charcoal hover:border-pine'"
                        class="touch-manipulation rounded-lg px-3 py-1.5 text-xs font-medium transition"
                    >
                        Ingredients ({{ $kitchenItems->count() }})
                    </button>

                    <button
                        type="button"
                        @click="viewMode = 'ingredients'; lowOnly = true"
                        :class="viewMode === 'ingredients' && lowOnly ? 'bg-amber text-charcoal font-semibold' : 'border border-sage bg-white text-charcoal hover:border-amber'"
                        class="touch-manipulation rounded-lg px-3 py-1.5 text-xs font-medium transition"
                    >
                        Low Stock ({{ $lowCount }})
                    </button>

                    <button
                        type="button"
                        @click="viewMode = 'menu'; lowOnly = false"
                        :class="viewMode === 'menu' ? 'bg-forest text-white shadow-sm' : 'border border-sage bg-white text-charcoal hover:border-pine'"
                        class="touch-manipulation rounded-lg px-3 py-1.5 text-xs font-medium transition"
                    >
                        Kitchen Menu ({{ $kitchenDishes->count() }})
                    </button>

                    <a
                        href="{{ route('kitchen.end-shift-report') }}"
                        class="touch-manipulation inline-flex items-center gap-1.5 rounded-lg border border-forest bg-surface px-3 py-1.5 text-xs font-semibold text-forest shadow-sm transition hover:bg-forest hover:text-white"
                    >
                        <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 16v-8m0 8l-3-3m3 3l3-3M4 17v2a2 2 0 002 2h12a2 2 0 002-2v-2" />
                        </svg>
                        <span>End of Shift Report (PDF)</span>
                    </a>

                    <input
                        type="search"
                        x-model="q"
                        :placeholder="viewMode === 'menu' ? 'Search dish or category...' : 'Search ingredient...'"
                        class="rounded-lg border-sage bg-white px-3 py-1.5 text-xs text-charcoal placeholder:text-charcoal/40 focus:border-pine focus:ring-pine"
                    >
                </div>
            </div>

            <div x-show="viewMode === 'ingredients'" class="mt-4 overflow-hidden rounded-lg border border-sage bg-white shadow-sm">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-sage text-xs">
                        <thead class="bg-surface/80">
                            <tr>
                                <th class="px-4 py-3 text-left font-semibold text-charcoal">Ingredient & Linked Dishes</th>
                                <th class="px-3 py-3 text-right font-semibold text-charcoal">On Hand</th>
                                <th class="px-3 py-3 text-right font-semibold text-charcoal">Min Alert</th>
                                <th class="px-3 py-3 text-left font-semibold text-charcoal">Status</th>
                                <th class="px-4 py-3 text-right font-semibold text-charcoal">Restock</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-sage">
                            @foreach ($kitchenItems as $inv)
                                @php
                                    $low = $inv->isLowStock();
                                    $zero = (float) $inv->stock_qty <= 0;
                                    $linkedDishes = $inv->menuIngredients->pluck('menuItem')->filter(fn ($m) => $m && $m->is_active && ! $m->is_archived);
                                @endphp
                                <tr x-show="showRow({{ $inv->id }})" class="hover:bg-canvas/60">
                                    <td class="px-4 py-3">
                                        <div class="font-semibold text-charcoal">{{ $inv->name }}</div>
                                        @if ($linkedDishes->isNotEmpty())
                                            <div class="mt-1 flex flex-wrap gap-1">
                                                @foreach ($linkedDishes as $dish)
                                                    <span @class([
                                                        'rounded px-1.5 py-0.5 text-[10px] font-medium',
                                                        'bg-red-100 text-red-800' => $dish->isSoldOut(),
                                                        'bg-surface text-charcoal/70' => ! $dish->isSoldOut(),
                                                    ])>
                                                        {{ $dish->name }}{{ $dish->isSoldOut() ? ' (Auto Sold Out)' : '' }}
                                                    </span>
                                                @endforeach
                                            </div>
                                        @endif
                                    </td>
                                    <td class="px-3 py-3 text-right font-semibold tabular-nums text-charcoal">
                                        {{ $inv->formattedQty() }} <span class="font-normal text-charcoal/55">{{ $inv->unit }}</span>
                                        @if ($inv->unit === 'kg')
                                            <div class="text-[10px] font-normal text-charcoal/50">({{ number_format((float) $inv->stock_qty * 1000, 0) }} g)</div>
                                        @endif
                                    </td>
                                    <td class="px-3 py-3 text-right tabular-nums text-charcoal/65">
                                        {{ $inv->formattedQty((string) $inv->min_qty) }} {{ $inv->unit }}
                                    </td>
                                    <td class="px-3 py-3">
                                        @php $meta = $inv->statusMeta(); @endphp
                                        <span class="inline-block rounded-full border px-2 py-0.5 text-[11px] font-semibold {{ $meta['badgeClass'] }}">
                                            {{ $meta['label'] }}
                                        </span>
                                        @if ($inv->expires_at)
                                            <div class="mt-0.5 text-[10px] tabular-nums text-charcoal/55">Exp {{ $inv->expires_at->format('M j, Y') }}</div>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-right">
                                        <button
                                            type="button"
                                            @click="quickRestock({{ $inv->id }})"
                                            class="touch-manipulation rounded-md border border-sage bg-white px-2.5 py-1 text-[11px] font-medium text-forest hover:border-pine"
                                        >
                                            + Receive
                                        </button>
                                    </td>
                                </tr>
                            @endforeach

                            @if ($lowCount === 0)
                                <tr x-cloak x-show="lowOnly">
                                    <td colspan="5" class="px-4 py-8 text-center">
                                        <p class="text-sm font-semibold text-forest">All kitchen ingredients are well-stocked</p>
                                        <p class="mt-1 text-xs text-charcoal/60">No ingredients are currently at or below their minimum alert level.</p>
                                        <button
                                            type="button"
                                            @click="lowOnly = false"
                                            class="mt-3 rounded-lg bg-forest px-3.5 py-1.5 text-xs font-semibold text-white transition hover:bg-pine"
                                        >
                                            Show All Stock
                                        </button>
                                    </td>
                                </tr>
                            @endif
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- KITCHEN MENU & LIVE AUTO AVAILABILITY TABLE -->
            <div x-cloak x-show="viewMode === 'menu'" class="mt-4 overflow-hidden rounded-lg border border-sage bg-white shadow-sm">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-sage text-xs">
                        <thead class="bg-surface/80">
                            <tr>
                                <th class="px-4 py-3 text-left font-semibold text-charcoal">Dish &amp; Recipe Ingredients</th>
                                <th class="px-3 py-3 text-left font-semibold text-charcoal">Category</th>
                                <th class="px-3 py-3 text-right font-semibold text-charcoal">Price</th>
                                <th class="px-4 py-3 text-left font-semibold text-charcoal">POS Status</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-sage">
                            @foreach ($kitchenDishes as $dish)
                                @php $soldOut = $dish->isSoldOut(); @endphp
                                <tr x-show="showDish({{ $dish->id }})" class="hover:bg-canvas/60">
                                    <td class="px-4 py-3">
                                        <div class="font-semibold text-charcoal">{{ $dish->name }}</div>
                                        @if ($dish->menuIngredients->isNotEmpty())
                                            <div class="mt-1 flex flex-wrap gap-1">
                                                @foreach ($dish->menuIngredients as $ing)
                                                    @php
                                                        $inv = $ing->inventoryItem;
                                                        $short = $inv && (float) $inv->stock_qty < (float) $ing->quantity;
                                                    @endphp
                                                    @if ($inv)
                                                        <button
                                                            type="button"
                                                            @click="quickRestock({{ $inv->id }})"
                                                            title="Click to restock {{ $inv->name }}"
                                                            @class([
                                                                'rounded px-1.5 py-0.5 text-[10px] font-medium transition',
                                                                'bg-red-100 text-red-800 hover:bg-red-200' => $short,
                                                                'bg-surface text-charcoal/70 hover:bg-sage/40' => ! $short,
                                                            ])
                                                        >
                                                            {{ $inv->name }}: {{ $inv->formattedQty((string) $ing->quantity) }} {{ $inv->unit }}
                                                            @if ($short)
                                                                (Short · {{ $inv->formattedQty() }} left)
                                                            @endif
                                                        </button>
                                                    @endif
                                                @endforeach
                                            </div>
                                        @endif
                                    </td>
                                    <td class="px-3 py-3 text-charcoal/75">{{ $dish->category?->name ?? '—' }}</td>
                                    <td class="px-3 py-3 text-right font-semibold tabular-nums text-charcoal">₱{{ number_format((float) $dish->price, 2) }}</td>
                                    <td class="px-4 py-3">
                                        @if ($soldOut)
                                            <span class="inline-block rounded-full border border-red-300 bg-red-100 px-2 py-0.5 text-[11px] font-semibold text-red-800">
                                                Auto Sold Out
                                            </span>
                                        @else
                                            <span class="inline-block rounded-full border border-selected/30 bg-selected/15 px-2 py-0.5 text-[11px] font-semibold text-forest">
                                                Available
                                            </span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- RIGHT 5 COLS: REPLENISHMENT RECEIVING FORM & HISTORY -->
        <div class="space-y-6 lg:col-span-5">
            <div id="receiving-form-card" class="scroll-mt-20 rounded-lg border border-sage bg-surface p-4 sm:p-5">
                <h2 class="text-base font-semibold text-forest">Log Replenishment Receiving</h2>
                <p class="mt-0.5 text-xs text-charcoal/60">Record supplies purchased by the Owner to restock kitchen inventory.</p>

                @error('lines')
                    <div class="mt-3 rounded-lg border border-red-300 bg-red-50 px-3 py-2 text-xs text-red-800">{{ $message }}</div>
                @enderror

                <form @submit.prevent="$wire.submitReceiving(rows, supplier, notes)" class="mt-4 space-y-3">
                    <div class="space-y-2.5">
                        <template x-for="(row, idx) in rows" :key="idx">
                            <div class="rounded-lg border border-sage bg-white p-3">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="text-[11px] font-semibold uppercase tracking-wide text-charcoal/60" x-text="'Item #' + (idx + 1)"></span>
                                    <button
                                        type="button"
                                        x-show="rows.length > 1"
                                        @click="removeRow(idx)"
                                        class="text-xs text-red-700 hover:underline"
                                    >Remove</button>
                                </div>

                                <select
                                    x-model="row.inventory_item_id"
                                    class="mt-1.5 block w-full rounded-lg border-sage bg-canvas text-xs text-charcoal focus:border-pine focus:ring-pine"
                                >
                                    @foreach ($kitchenItems as $opt)
                                        <option value="{{ $opt->id }}">{{ $opt->name }} ({{ $opt->unit }})</option>
                                    @endforeach
                                </select>

                                <div class="mt-2 grid grid-cols-2 gap-2">
                                    <div>
                                        <label class="block text-[11px] text-charcoal/65">
                                            Qty Received (<span x-text="unitFor(row.inventory_item_id)"></span>)
                                        </label>
                                        <input
                                            type="number"
                                            step="0.001"
                                            min="0.001"
                                            x-model="row.quantity"
                                            placeholder="0.000"
                                            required
                                            class="mt-1 block w-full rounded-lg border-sage bg-white text-xs tabular-nums focus:border-pine focus:ring-pine"
                                        >
                                    </div>
                                    <div>
                                        <label class="block text-[11px] text-charcoal/65">Unit Cost (₱, opt.)</label>
                                        <input
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            x-model="row.unit_cost"
                                            placeholder="Optional"
                                            class="mt-1 block w-full rounded-lg border-sage bg-white text-xs tabular-nums focus:border-pine focus:ring-pine"
                                        >
                                    </div>
                                </div>
                            </div>
                        </template>
                    </div>

                    <button
                        type="button"
                        @click="addRow()"
                        class="touch-manipulation w-full rounded-lg border border-dashed border-pine/50 bg-white px-3 py-2 text-xs font-medium text-forest hover:bg-canvas"
                    >
                        + Add Another Ingredient
                    </button>

                    <div class="grid gap-2.5 sm:grid-cols-2">
                        <div>
                            <x-input-label value="Supplier / Market (opt.)" />
                            <x-text-input x-model="supplier" type="text" class="mt-1 block w-full text-xs" placeholder="e.g. Public Market" />
                        </div>
                        <div>
                            <x-input-label value="Notes (opt.)" />
                            <x-text-input x-model="notes" type="text" class="mt-1 block w-full text-xs" placeholder="e.g. Morning delivery" />
                        </div>
                    </div>

                    <x-primary-button class="w-full text-xs" wire:loading.attr="disabled" wire:target="submitReceiving">
                        <span wire:loading.remove wire:target="submitReceiving">Record Received Supplies</span>
                        <span wire:loading wire:target="submitReceiving">Updating Stock…</span>
                    </x-primary-button>
                </form>
            </div>

            <!-- Shift Receiving History -->
            <div class="rounded-lg border border-sage bg-surface p-4 sm:p-5">
                <h2 class="text-sm font-semibold text-forest">Shift Receiving Logs ({{ $shiftDate->format('M j') }})</h2>
                <p class="text-xs text-charcoal/60">Recent replenishment batches</p>

                <div class="mt-3 space-y-2.5">
                    @forelse ($receivings as $rec)
                        <div class="rounded-lg border border-sage bg-white p-3 text-xs shadow-sm">
                            <div class="flex items-center justify-between gap-2">
                                <span class="font-semibold tabular-nums text-forest">{{ $rec->receiving_no }}</span>
                                <span class="tabular-nums text-[11px] text-charcoal/55">{{ $rec->received_at->format('g:i A') }}</span>
                            </div>
                            @if ($rec->supplier)
                                <div class="mt-0.5 text-[11px] text-charcoal/70">Supplier: {{ $rec->supplier }}</div>
                            @endif
                            <ul class="mt-1.5 space-y-0.5 border-t border-sage/60 pt-1.5 text-charcoal/80">
                                @foreach ($rec->items as $rItem)
                                    <li class="flex justify-between tabular-nums">
                                        <span>{{ $rItem->inventoryItem?->name }}</span>
                                        <span class="font-semibold text-selected">
                                            +{{ rtrim(rtrim(number_format((float) $rItem->quantity, 3, '.', ','), '0'), '.') }} {{ $rItem->inventoryItem?->unit }}
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @empty
                        <div class="rounded-lg border border-sage bg-white p-4 text-center text-xs text-charcoal/50">
                            No supplies received on this shift yet.
                        </div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>

    <!-- MODAL: NEW RAW INGREDIENT -->
    <div x-cloak x-show="newIngModal" class="fixed inset-0 z-50 flex items-center justify-center bg-charcoal/40 p-4">
        <div @click.outside="newIngModal = false" class="w-full max-w-md rounded-lg border border-sage bg-canvas p-6 shadow-sm">
            <h3 class="text-base font-semibold text-forest">Add New Raw Kitchen Ingredient</h3>
            <p class="mt-1 text-xs text-charcoal/60">Use base units like <strong>pcs</strong> (e.g. Chicken Wings, Fresh Egg) or <strong>kg</strong> (e.g. Beef Chuck — 100g = 0.100 kg).</p>

            <form novalidate @submit.prevent="$wire.createRawIngredient(newIngName, newIngUnit, parseFloat(newIngQty || 0), parseFloat(newIngMin || 0), newIngCost, newIngCategories)" class="mt-4 space-y-3.5">
                <div>
                    <x-input-label value="Raw Ingredient Name" />
                    <x-text-input x-model="newIngName" name="name" type="text" class="mt-1 block w-full text-sm" placeholder="e.g. Beef Brisket / Chicken Wings" />
                    <x-input-error :messages="$errors->get('name')" class="mt-1" />
                </div>

                <div>
                    <x-input-label value="Menu Categories (Select one or more)" />
                    <div class="mt-1.5 flex flex-wrap gap-2 rounded-lg border border-sage bg-white p-2.5">
                        @foreach ($kitchenCategories as $kCat)
                            <label class="inline-flex cursor-pointer items-center gap-1.5 text-xs text-charcoal">
                                <input type="checkbox" x-model="newIngCategories" value="{{ $kCat }}" class="rounded border-sage text-forest focus:ring-pine">
                                <span>{{ $kCat }}</span>
                            </label>
                        @endforeach
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <x-input-label value="Base Unit" />
                        <select x-model="newIngUnit" class="mt-1 block w-full rounded-lg border-sage bg-white text-sm text-charcoal focus:border-pine focus:ring-pine">
                            <option value="kg">kg (100g = 0.100 kg)</option>
                            <option value="pcs">pcs (pieces)</option>
                            <option value="g">g (grams)</option>
                            <option value="L">L (liters)</option>
                            <option value="ml">ml (milliliters)</option>
                            <option value="pack">pack</option>
                        </select>
                    </div>
                    <div>
                        <x-input-label value="Initial Qty Received" />
                        <x-text-input x-model="newIngQty" name="qty" type="number" step="0.001" class="mt-1 block w-full text-sm tabular-nums" placeholder="e.g. 100 or 5.000" />
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <x-input-label value="Low-Stock Alert Min" />
                        <x-text-input x-model="newIngMin" name="min" type="number" step="0.001" class="mt-1 block w-full text-sm tabular-nums" />
                    </div>
                    <div>
                        <x-input-label value="Unit Cost (₱, optional)" />
                        <x-text-input x-model="newIngCost" type="number" step="0.01" min="0" class="mt-1 block w-full text-sm tabular-nums" placeholder="Optional" />
                    </div>
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <x-secondary-button @click="newIngModal = false">Cancel</x-secondary-button>
                    <x-primary-button wire:loading.attr="disabled" wire:target="createRawIngredient">
                        <span wire:loading.remove wire:target="createRawIngredient">Save Raw Ingredient</span>
                        <span wire:loading wire:target="createRawIngredient">Saving…</span>
                    </x-primary-button>
                </div>
            </form>
        </div>
    </div>
</div>
