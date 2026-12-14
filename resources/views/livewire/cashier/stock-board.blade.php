<?php

use App\Enums\Station;
use App\Enums\StockMovementType;
use App\Support\InputRules;
use App\Models\AuditLog;
use App\Models\InventoryItem;
use App\Models\MenuCategory;
use App\Models\MenuIngredient;
use App\Models\MenuItem;
use App\Models\StockMovement;
use App\Support\Shift;
use Illuminate\Support\Facades\DB;
use Livewire\Volt\Component;

new class extends Component
{
    public function boot(): void
    {
        abort_unless(auth()->user()?->hasRole('cashier', 'owner'), 403);
    }

    public string $stationFilter = 'all';

    public bool $lowStockOnly = false;

    public string $search = '';

    public ?string $flashBanner = null;

    // 1. Add Bar / Coffee Ingredient
    public string $newIngName = '';

    public string $newIngUnit = 'ml';

    public string $newIngQty = '0';

    public string $newIngMin = '250';

    public string $newIngCost = '';

    public string $newIngExpiresAt = '';

    /** @var list<string> */
    public array $newIngCategories = ['Coffee & Non-Alcoholic'];

    // 2. Quick Bar Restock
    /** @var array<int, string> */
    public array $restockQty = [];

    // 3. Create Coffee / Drink Recipe
    public ?int $drinkCategoryId = null;

    public string $drinkName = '';

    public string $drinkPrice = '';

    public string $drinkDescription = '';

    /** @var list<array{inventory_item_id: int|string, quantity: string}> */
    public array $recipeRows = [];

    public function mount(): void
    {
        $firstBarCat = MenuCategory::query()
            ->where('station', Station::Bar->value)
            ->orderBy('sort_order')
            ->first();

        $this->drinkCategoryId = $firstBarCat?->id;
        $this->recipeRows = [];
    }

    public function addRecipeRow(): void
    {
        $this->recipeRows[] = ['inventory_item_id' => '', 'quantity' => ''];
    }

    public function removeRecipeRow(int $index): void
    {
        unset($this->recipeRows[$index]);
        $this->recipeRows = array_values($this->recipeRows);
    }

    public function createBarIngredient(): void
    {
        $validated = $this->validate([
            'newIngName' => ['required', 'string', 'max:120', 'unique:inventory_items,name', InputRules::itemLabel()],
            'newIngUnit' => ['required', 'string', 'max:20'],
            'newIngQty' => ['required', 'numeric', 'min:0'],
            'newIngMin' => ['required', 'numeric', 'min:0'],
            'newIngCost' => ['nullable', 'numeric', 'min:0'],
            'newIngExpiresAt' => ['nullable', 'date'],
            'newIngCategories' => ['required', 'array', 'min:1'],
        ]);

        $item = DB::transaction(function () use ($validated): InventoryItem {
            $qty = round((float) $validated['newIngQty'], 3);
            $item = InventoryItem::query()->create([
                'name' => trim($validated['newIngName']),
                'station' => Station::Bar,
                'category_tags' => array_values($validated['newIngCategories']),
                'unit' => trim($validated['newIngUnit']),
                'stock_qty' => $qty,
                'min_qty' => round((float) $validated['newIngMin'], 3),
                'unit_cost' => $validated['newIngCost'] !== '' && $validated['newIngCost'] !== null ? round((float) $validated['newIngCost'], 2) : null,
                'expires_at' => $validated['newIngExpiresAt'] !== '' && $validated['newIngExpiresAt'] !== null ? $validated['newIngExpiresAt'] : null,
            ]);

            if ($qty > 0) {
                StockMovement::query()->create([
                    'inventory_item_id' => $item->id,
                    'type' => StockMovementType::Receiving,
                    'quantity' => $qty,
                    'balance_after' => $qty,
                    'shift_date' => Shift::today()->toDateString(),
                    'user_id' => auth()->id(),
                    'notes' => 'Barista added raw ingredient',
                ]);
            }

            return $item;
        });

        AuditLog::record('Bar Inventory', 'ingredient_created', "Barista added \"{$item->name}\" ({$item->formattedQty()} {$item->unit}).", $item);

        $this->newIngName = '';
        $this->newIngQty = '0';
        $this->newIngCost = '';
        $this->newIngExpiresAt = '';
        $this->flashBanner = "Added Bar ingredient \"{$item->name}\" ({$item->formattedQty()} {$item->unit}).";
        $this->dispatch('bar-ing-saved');
    }

    public function restockBarItem(int $inventoryItemId): void
    {
        $qty = round((float) ($this->restockQty[$inventoryItemId] ?? 0), 3);
        if ($qty <= 0) {
            return;
        }

        $item = DB::transaction(function () use ($inventoryItemId, $qty): InventoryItem {
            /** @var InventoryItem $locked */
            $locked = InventoryItem::query()->lockForUpdate()->findOrFail($inventoryItemId);
            $next = round((float) $locked->stock_qty + $qty, 3);
            $locked->update(['stock_qty' => $next]);

            StockMovement::query()->create([
                'inventory_item_id' => $locked->id,
                'type' => StockMovementType::Receiving,
                'quantity' => $qty,
                'balance_after' => $next,
                'shift_date' => Shift::today()->toDateString(),
                'user_id' => auth()->id(),
                'notes' => 'Barista restock',
            ]);

            return $locked;
        });

        AuditLog::record('Bar Inventory', 'bar_restocked', "Restocked {$item->name} (+{$qty} {$item->unit}, new balance: {$item->formattedQty()} {$item->unit}).", $item);

        unset($this->restockQty[$inventoryItemId]);
        $this->flashBanner = "Restocked {$item->name} (+{$qty} {$item->unit}).";
    }

    public function logStockTransaction(int $itemId, string $type, float $qty, string $reason): void
    {
        $cleanReason = trim($reason);
        if ($qty <= 0 || $cleanReason === '') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'txReason' => 'Enter a positive quantity and reason.',
            ]);
        }

        $movementType = StockMovementType::from($type);
        $isReturn = $movementType === StockMovementType::EquipmentIn;

        $item = DB::transaction(function () use ($itemId, $movementType, $qty, $cleanReason, $isReturn): InventoryItem {
            /** @var InventoryItem $locked */
            $locked = InventoryItem::query()->lockForUpdate()->findOrFail($itemId);
            $delta = $isReturn ? round($qty, 3) : -round($qty, 3);
            $next = max(0.0, round((float) $locked->stock_qty + $delta, 3));

            $locked->update(['stock_qty' => $next]);

            StockMovement::query()->create([
                'inventory_item_id' => $locked->id,
                'type' => $movementType,
                'quantity' => $delta,
                'balance_after' => $next,
                'shift_date' => Shift::today()->toDateString(),
                'user_id' => auth()->id(),
                'notes' => $cleanReason,
            ]);

            return $locked;
        });

        AuditLog::record('Inventory', 'stock_transaction', "{$movementType->label()}: {$item->name} ({$qty} {$item->unit}) — {$cleanReason}", $item);

        $this->dispatch('stock-tx-saved');
        $this->flashBanner = "{$movementType->label()} logged for {$item->name}.";
    }

    public function logMenuConsumption(int $menuItemId, float $qty, string $reason): void
    {
        $cleanReason = trim($reason);
        if ($qty <= 0 || $cleanReason === '') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'txReason' => 'Enter a positive quantity and reason.',
            ]);
        }

        $menuItem = MenuItem::query()->with('menuIngredients')->findOrFail($menuItemId);

        DB::transaction(function () use ($menuItem, $qty, $cleanReason): void {
            foreach ($menuItem->menuIngredients as $recipe) {
                /** @var InventoryItem|null $locked */
                $locked = InventoryItem::query()->lockForUpdate()->find($recipe->inventory_item_id);
                if ($locked === null) {
                    continue;
                }

                $deduct = round((float) $recipe->quantity * $qty, 3);
                $next = max(0.0, round((float) $locked->stock_qty - $deduct, 3));
                $locked->update(['stock_qty' => $next]);

                StockMovement::query()->create([
                    'inventory_item_id' => $locked->id,
                    'type' => StockMovementType::EmployeeUse,
                    'quantity' => -$deduct,
                    'balance_after' => $next,
                    'shift_date' => Shift::today()->toDateString(),
                    'user_id' => auth()->id(),
                    'notes' => "Employee consumption: {$menuItem->name} (×{$qty}) — {$cleanReason}",
                ]);
            }
        });

        AuditLog::record('Inventory', 'employee_consumption', "Employee consumption: {$menuItem->name} (×{$qty}) — {$cleanReason}", $menuItem);

        $this->dispatch('stock-tx-saved');
        $this->flashBanner = "Employee consumption logged for {$menuItem->name} (×{$qty}).";
    }

    private function isAlcoholicCategory(?MenuCategory $category): bool
    {
        if ($category === null) {
            return false;
        }

        $name = strtolower($category->name);

        return str_contains($name, 'alcohol') && ! str_contains($name, 'non-alcohol');
    }

    public function saveCoffeeRecipe(): void
    {
        $selectedCat = MenuCategory::query()->find($this->drinkCategoryId);
        $isAlcoholic = $this->isAlcoholicCategory($selectedCat);

        $rules = [
            'drinkCategoryId' => ['required', 'exists:menu_categories,id'],
            'drinkName' => ['required', 'string', 'max:120', InputRules::itemLabel()],
            'drinkPrice' => ['required', 'numeric', 'min:1'],
            'drinkDescription' => ['nullable', 'string', 'max:255'],
        ];

        if (! $isAlcoholic && $this->recipeRows !== []) {
            $rules['recipeRows'] = ['array'];
            $rules['recipeRows.*.inventory_item_id'] = ['required', 'exists:inventory_items,id'];
            $rules['recipeRows.*.quantity'] = ['required', 'numeric', 'gt:0'];
        }

        $validated = $this->validate($rules);

        $menuItem = DB::transaction(function () use ($validated, $isAlcoholic): MenuItem {
            $nextSort = (int) MenuItem::query()->where('menu_category_id', $validated['drinkCategoryId'])->max('sort_order') + 1;

            $menuItem = MenuItem::query()->create([
                'menu_category_id' => $validated['drinkCategoryId'],
                'name' => trim($validated['drinkName']),
                'description' => trim((string) ($validated['drinkDescription'] ?? '')) ?: null,
                'price' => round((float) $validated['drinkPrice'], 2),
                'is_active' => true,
                'sort_order' => $nextSort,
            ]);

            if (! $isAlcoholic && ! empty($validated['recipeRows'])) {
                foreach ($validated['recipeRows'] as $row) {
                    MenuIngredient::query()->updateOrCreate(
                        [
                            'menu_item_id' => $menuItem->id,
                            'inventory_item_id' => (int) $row['inventory_item_id'],
                        ],
                        ['quantity' => round((float) $row['quantity'], 3)],
                    );
                }
            }

            return $menuItem;
        });

        AuditLog::record(
            'Menu',
            'bar_recipe_created',
            "Barista created drink \"{$menuItem->name}\" (₱" . number_format((float) $menuItem->price, 2) . ').',
            $menuItem,
        );

        $this->drinkName = '';
        $this->drinkPrice = '';
        $this->drinkDescription = '';
        $this->recipeRows = [];
        $this->flashBanner = $isAlcoholic
            ? "Added \"{$menuItem->name}\" to Alcoholic Drinks. Ready on Cashier POS!"
            : "Created \"{$menuItem->name}\" with auto-deducting ingredients. Ready on Cashier POS!";
        $this->dispatch('bar-recipe-saved');
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $shiftDate = Shift::today();

        $items = InventoryItem::query()
            ->with(['menuIngredients.menuItem'])
            ->where('is_archived', false)
            ->when($this->stationFilter !== 'all', fn ($q) => $q->where('station', $this->stationFilter))
            ->when($this->lowStockOnly, fn ($q) => $q->whereColumn('stock_qty', '<=', 'min_qty'))
            ->when(trim($this->search) !== '', fn ($q) => $q->where('name', 'like', '%'.trim($this->search).'%'))
            ->orderBy('station')
            ->orderBy('name')
            ->get();

        $lowCount = $items->filter(fn (InventoryItem $i) => $i->isLowStock())->count();

        $movements = StockMovement::query()
            ->with(['inventoryItem', 'user'])
            ->whereDate('shift_date', $shiftDate->toDateString())
            ->latest('id')
            ->limit(25)
            ->get();

        $itemsMeta = [];
        foreach ($items as $inv) {
            $itemsMeta[$inv->id] = [
                'station' => $inv->station->value,
                'low' => $inv->isLowStock(),
                'search' => strtolower($inv->name),
            ];
        }

        $barCategories = MenuCategory::query()->where('station', Station::Bar->value)->orderBy('sort_order')->get();
        $selectedCat = $barCategories->firstWhere('id', (int) $this->drinkCategoryId);
        $isAlcoholicCategory = $this->isAlcoholicCategory($selectedCat);

        $barIngredients = InventoryItem::query()
            ->where('is_archived', false)
            ->where('station', Station::Bar->value)
            ->orderBy('name')
            ->get()
            ->filter(fn (InventoryItem $inv) => $selectedCat ? $inv->belongsToMenuCategory($selectedCat) : true)
            ->values();

        $menuItems = MenuItem::query()
            ->with('category')
            ->where('is_active', true)
            ->where('is_archived', false)
            ->orderBy('name')
            ->get();

        return [
            'shiftDate' => $shiftDate,
            'items' => $items,
            'menuItems' => $menuItems,
            'barCategories' => $barCategories,
            'isAlcoholicCategory' => $isAlcoholicCategory,
            'barIngredients' => $barIngredients,
            'itemsMeta' => $itemsMeta,
            'lowCount' => $lowCount,
            'movements' => $movements,
        ];
    }
}; ?>

<div
    x-on:bar-ing-saved.window="ingModal = false"
    x-on:bar-recipe-saved.window="recipeModal = false"
    x-on:stock-tx-saved.window="txModal = false; txQty = '1'; txReason = ''"
    x-data="{
        station: 'all',
        lowOnly: false,
        q: '',
        ingModal: false,
        recipeModal: false,
        txModal: false,
        txItemId: '{{ $items->first()?->id ?? '' }}',
        txMenuId: '{{ $menuItems->first()?->id ?? '' }}',
        txType: 'damaged',
        txQty: '1',
        txReason: '',
        meta: @js($itemsMeta),
        showRow(id) {
            const m = this.meta[id];
            if (!m) return true;
            if (this.station !== 'all' && m.station !== this.station) return false;
            if (this.lowOnly && !m.low) return false;
            if (this.q.trim() !== '' && !m.search.includes(this.q.trim().toLowerCase())) return false;
            return true;
        }
    }"
    x-effect="meta = @js($itemsMeta)"
    class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8"
>
    <x-flash-banner :message="$flashBanner" type="success" />

    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-lg font-semibold tracking-tight text-forest">Live Bar & Kitchen Stock Monitor</h1>
            <p class="text-xs text-charcoal/60">Auto-deducted on POS round confirmation · Add Bar/Coffee ingredients (ml/g/tbsp) &amp; drink recipes</p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <button
                type="button"
                @click="ingModal = true"
                class="touch-manipulation rounded-lg bg-forest px-3 py-1.5 text-xs font-medium text-white shadow-sm transition hover:bg-pine"
            >
                + New Bar Ingredient
            </button>

            <button
                type="button"
                @click="recipeModal = true"
                class="touch-manipulation rounded-lg border border-pine bg-surface px-3 py-1.5 text-xs font-semibold text-forest shadow-sm transition hover:bg-forest hover:text-white"
            >
                + New Coffee / Drink
            </button>

            <button
                type="button"
                @click="txModal = true"
                class="touch-manipulation rounded-lg border border-amber bg-amber/20 px-3 py-1.5 text-xs font-semibold text-charcoal shadow-sm transition hover:bg-amber"
            >
                Damage / Staff / Equip
            </button>

            <a
                href="{{ route('cashier.end-shift-report') }}"
                class="touch-manipulation inline-flex items-center gap-1.5 rounded-lg border border-forest bg-white px-3 py-1.5 text-xs font-semibold text-forest shadow-sm transition hover:bg-forest hover:text-white"
            >
                <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 16v-8m0 8l-3-3m3 3l3-3M4 17v2a2 2 0 002 2h12a2 2 0 002-2v-2" />
                </svg>
                <span>End of Shift Report (PDF)</span>
            </a>
            @foreach (['all' => 'All Stations', 'bar' => 'Bar Stock', 'kitchen' => 'Kitchen Stock'] as $key => $label)
                <button
                    type="button"
                    @click="station = '{{ $key }}'"
                    :class="station === '{{ $key }}' ? 'bg-forest text-white shadow-sm' : 'border border-sage bg-white text-charcoal hover:border-pine'"
                    class="rounded-lg px-3 py-1.5 text-xs font-medium transition"
                >
                    {{ $label }}
                </button>
            @endforeach

            <button
                type="button"
                @click="lowOnly = !lowOnly"
                :class="lowOnly ? 'bg-amber text-charcoal font-semibold' : 'border border-sage bg-white text-charcoal hover:border-amber'"
                class="rounded-lg px-3 py-1.5 text-xs font-medium transition"
            >
                Low Stock ({{ $lowCount }})
            </button>

            <input
                type="search"
                x-model="q"
                placeholder="Search ingredient/drink..."
                class="rounded-lg border-sage bg-white px-3 py-1.5 text-xs text-charcoal placeholder:text-charcoal/40 focus:border-pine focus:ring-pine"
            >
        </div>
    </div>

    <div class="mt-5 grid items-start gap-6 lg:grid-cols-12">
        <div class="overflow-hidden rounded-lg border border-sage bg-white shadow-sm lg:col-span-8">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-sage text-xs">
                    <thead class="bg-surface/80">
                        <tr>
                            <th class="px-4 py-3 text-left font-semibold text-charcoal">Item</th>
                            <th class="px-3 py-3 text-left font-semibold text-charcoal">Station</th>
                            <th class="px-3 py-3 text-right font-semibold text-charcoal">On Hand</th>
                            <th class="px-3 py-3 text-right font-semibold text-charcoal">Min Alert</th>
                            <th class="px-3 py-3 text-left font-semibold text-charcoal">Status</th>
                            <th class="px-4 py-3 text-right font-semibold text-charcoal">Bar Restock</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-sage">
                        @foreach ($items as $inv)
                            @php
                                $low = $inv->isLowStock();
                                $zero = (float) $inv->stock_qty <= 0;
                                $linkedDishes = $inv->menuIngredients->pluck('menuItem.name')->filter()->values()->all();
                            @endphp
                            <tr x-show="showRow({{ $inv->id }})" class="hover:bg-canvas/60">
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
                                <td class="px-3 py-2.5">
                                    @php $meta = $inv->statusMeta(); @endphp
                                    <span class="inline-block rounded-full border px-2 py-0.5 text-[11px] font-semibold {{ $meta['badgeClass'] }}">
                                        {{ $meta['label'] }}
                                    </span>
                                    @if ($inv->expires_at)
                                        <div class="mt-0.5 text-[10px] tabular-nums text-charcoal/55">Exp {{ $inv->expires_at->format('M j, Y') }}</div>
                                    @endif
                                </td>
                                <td class="px-4 py-2.5 text-right">
                                    @if ($inv->station === Station::Bar)
                                        <div class="inline-flex items-center gap-1">
                                            <input
                                                type="number"
                                                step="0.001"
                                                min="0.001"
                                                wire:model="restockQty.{{ $inv->id }}"
                                                placeholder="+{{ $inv->unit }}"
                                                class="w-20 rounded border-sage bg-canvas px-2 py-1 text-right text-xs tabular-nums"
                                            >
                                            <button
                                                type="button"
                                                wire:click="restockBarItem({{ $inv->id }})"
                                                class="rounded bg-forest px-2.5 py-1 text-[11px] font-medium text-white transition hover:bg-pine"
                                            >
                                                Add
                                            </button>
                                        </div>
                                    @else
                                        <span class="text-[11px] text-charcoal/40">Kitchen</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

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

    <!-- MODAL 1: ADD NEW BAR / COFFEE RAW INGREDIENT -->
    <div x-cloak x-show="ingModal" class="fixed inset-0 z-50 flex items-center justify-center bg-charcoal/45 p-4 backdrop-blur-xs">
        <div @click.outside="ingModal = false" class="w-full max-w-md rounded-lg border border-sage bg-canvas p-5 shadow-md">
            <div class="flex items-start justify-between">
                <div>
                    <h3 class="text-base font-semibold text-forest">Add Bar / Coffee Ingredient</h3>
                    <p class="text-xs text-charcoal/60">Specify volume or weight (ml, g, tbsp, shot, bottle) for auto-deduction.</p>
                </div>
                <button type="button" @click="ingModal = false" class="text-sm text-charcoal/50 hover:text-charcoal">✕</button>
            </div>

            <form wire:submit="createBarIngredient" novalidate class="mt-4 space-y-3">
                <div>
                    <x-input-label value="Ingredient Name" />
                    <x-text-input wire:model="newIngName" type="text" placeholder="e.g. Vanilla Syrup, Oat Milk, Matcha Powder" class="mt-1 block w-full text-xs" />
                    <x-input-error :messages="$errors->get('newIngName')" class="mt-1" />
                </div>

                <div>
                    <x-input-label value="Ingredient Category (Coffee or Cocktails)" />
                    <div class="mt-1.5 flex flex-wrap gap-3 rounded-lg border border-sage bg-white px-3 py-2">
                        <label class="inline-flex cursor-pointer items-center gap-1.5 text-xs text-charcoal">
                            <input type="checkbox" wire:model="newIngCategories" value="Coffee & Non-Alcoholic" class="rounded border-sage text-forest focus:ring-pine">
                            <span>Coffee &amp; Non-Alcoholic</span>
                        </label>
                        <label class="inline-flex cursor-pointer items-center gap-1.5 text-xs text-charcoal">
                            <input type="checkbox" wire:model="newIngCategories" value="Alcoholic Drinks" class="rounded border-sage text-forest focus:ring-pine">
                            <span>Cocktails / Alcoholic Drinks</span>
                        </label>
                    </div>
                    <x-input-error :messages="$errors->get('newIngCategories')" class="mt-1" />
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <x-input-label value="Measurement Unit" />
                        <select wire:model="newIngUnit" class="mt-1 block w-full rounded-lg border-sage bg-white text-xs text-charcoal focus:border-pine focus:ring-pine">
                            <option value="ml">ml (milliliters)</option>
                            <option value="g">g (grams)</option>
                            <option value="tbsp">tbsp (tablespoon)</option>
                            <option value="tsp">tsp (teaspoon)</option>
                            <option value="shot">shot (espresso)</option>
                            <option value="pump">pump (syrup)</option>
                            <option value="oz">oz (ounces)</option>
                            <option value="L">L (liters)</option>
                            <option value="kg">kg (kilograms)</option>
                            <option value="bottle">bottle</option>
                            <option value="can">can</option>
                            <option value="pcs">pcs</option>
                        </select>
                    </div>
                    <div>
                        <x-input-label value="Initial Stock Qty" />
                        <x-text-input wire:model="newIngQty" type="number" step="0.001" class="mt-1 block w-full text-xs tabular-nums" />
                        <x-input-error :messages="$errors->get('newIngQty')" class="mt-1" />
                    </div>
                </div>

                <div class="grid grid-cols-3 gap-2">
                    <div>
                        <x-input-label value="Min Alert" />
                        <x-text-input wire:model="newIngMin" type="number" step="0.001" class="mt-1 block w-full text-xs tabular-nums" />
                        <x-input-error :messages="$errors->get('newIngMin')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label value="Cost (₱)" />
                        <x-text-input wire:model="newIngCost" type="number" step="0.01" min="0" class="mt-1 block w-full text-xs tabular-nums" />
                    </div>
                    <div>
                        <x-input-label value="Expiry Date" />
                        <x-text-input wire:model="newIngExpiresAt" type="date" class="mt-1 block w-full text-xs tabular-nums" />
                    </div>
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <x-secondary-button @click="ingModal = false">Cancel</x-secondary-button>
                    <x-primary-button class="text-xs">Save Ingredient</x-primary-button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL 2: CREATE NEW COFFEE / BAR DRINK WITH BARISTA MEASUREMENTS -->
    <div x-cloak x-show="recipeModal" class="fixed inset-0 z-50 flex items-center justify-center bg-charcoal/45 p-4 backdrop-blur-xs">
        <div @click.outside="recipeModal = false" class="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-lg border border-sage bg-canvas p-5 shadow-md">
            <div class="flex items-start justify-between">
                <div>
                    <h3 class="text-base font-semibold text-forest">Create Coffee / Bar Drink Recipe</h3>
                    <p class="text-xs text-charcoal/60">Link exact barista measurements so POS orders auto-deduct stock.</p>
                </div>
                <button type="button" @click="recipeModal = false" class="text-sm text-charcoal/50 hover:text-charcoal">✕</button>
            </div>

            @if (! $isAlcoholicCategory)
                <div class="mt-3 rounded-lg border border-sage bg-surface p-2.5 text-[11px] text-charcoal/80">
                    <strong class="text-forest">Barista Quick-Guide:</strong>
                    1 Espresso Shot ≈ 18 g beans · 1 tbsp ≈ 15 ml · 1 tsp ≈ 5 ml · 1 oz ≈ 30 ml · Standard Iced Latte Milk ≈ 180 ml
                </div>
            @endif

            <form wire:submit="saveCoffeeRecipe" novalidate class="mt-4 space-y-3">
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <x-input-label value="Bar Category" />
                        <select wire:model.live="drinkCategoryId" class="mt-1 block w-full rounded-lg border-sage bg-white text-xs text-charcoal focus:border-pine focus:ring-pine">
                            @foreach ($barCategories as $cat)
                                <option value="{{ $cat->id }}">{{ $cat->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label value="Price (₱)" />
                        <x-text-input wire:model="drinkPrice" type="number" step="0.01" placeholder="155.00" class="mt-1 block w-full text-xs tabular-nums" />
                        <x-input-error :messages="$errors->get('drinkPrice')" class="mt-1" />
                    </div>
                </div>

                <div>
                    <x-input-label value="Drink / Coffee Name" />
                    <x-text-input wire:model="drinkName" type="text" placeholder="e.g. Iced Vanilla Latte" class="mt-1 block w-full text-xs" />
                    <x-input-error :messages="$errors->get('drinkName')" class="mt-1" />
                </div>

                <div>
                    <x-input-label value="Short Description (Optional)" />
                    <x-text-input wire:model="drinkDescription" type="text" placeholder="e.g. Double shot espresso over cold milk and vanilla syrup." class="mt-1 block w-full text-xs" />
                </div>

                @if (! $isAlcoholicCategory)
                    <div class="border-t border-sage pt-3">
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-semibold text-forest">Ingredients &amp; Measurements (Bar Only)</span>
                            <button type="button" wire:click="addRecipeRow" class="text-xs font-medium text-pine hover:underline">+ Add Ingredient</button>
                        </div>

                        <div class="mt-2 space-y-2">
                            @forelse ($recipeRows as $idx => $row)
                                <div class="flex items-center gap-2">
                                    <select wire:model="recipeRows.{{ $idx }}.inventory_item_id" class="flex-1 rounded-lg border-sage bg-white text-xs text-charcoal">
                                        <option value="">-- Select Ingredient --</option>
                                        @foreach ($barIngredients as $ing)
                                            <option value="{{ $ing->id }}">{{ $ing->name }} ({{ $ing->unit }})</option>
                                        @endforeach
                                    </select>
                                    <input
                                        type="number"
                                        step="0.001"
                                        wire:model="recipeRows.{{ $idx }}.quantity"
                                        placeholder="Qty"
                                        class="w-24 rounded-lg border-sage bg-white px-2.5 py-1.5 text-right text-xs tabular-nums"
                                    >
                                    <button type="button" wire:click="removeRecipeRow({{ $idx }})" class="text-xs text-red-700 hover:underline">✕</button>
                                </div>
                            @empty
                                <p class="rounded-lg border border-dashed border-sage bg-white/60 px-3 py-2 text-[11px] text-charcoal/60">
                                    No ingredients linked yet. Click <strong>+ Add Ingredient</strong> to link stock items.
                                </p>
                            @endforelse
                        </div>
                        <x-input-error :messages="$errors->get('recipeRows')" class="mt-1" />
                    </div>
                @else
                    <div class="rounded-lg border border-sage bg-surface/80 p-3 text-xs text-charcoal/70">
                        Alcoholic drinks do not require barista ingredient measurements.
                    </div>
                @endif

                <div class="flex justify-end gap-2 pt-2">
                    <x-secondary-button @click="recipeModal = false">Cancel</x-secondary-button>
                    <x-primary-button class="text-xs">Create Drink &amp; Recipe</x-primary-button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL 3: LOG DAMAGED / EMPLOYEE CONSUMPTION / EQUIPMENT ISSUE & RETURN -->
    <div x-cloak x-show="txModal" class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-charcoal/45 p-4">
        <div @click.outside="txModal = false" class="my-auto max-h-[90vh] w-full max-w-md overflow-y-auto rounded-lg border border-sage bg-canvas p-5 shadow-md">
            <div class="flex items-start justify-between border-b border-sage pb-3">
                <div>
                    <h3 class="text-base font-semibold text-forest">Log Stock Usage, Damage or Equipment</h3>
                    <p class="text-xs text-charcoal/60">Records damaged/broken items, employee consumption, or billiard equipment issue/return.</p>
                </div>
                <button type="button" @click="txModal = false" class="text-sm text-charcoal/50 hover:text-charcoal">✕</button>
            </div>

            <form
                novalidate
                @submit.prevent="txType === 'employee_use' ? $wire.logMenuConsumption(Number(txMenuId), parseFloat(txQty || 0), txReason) : $wire.logStockTransaction(Number(txItemId), txType, parseFloat(txQty || 0), txReason)"
                class="mt-4 space-y-3"
            >
                <div>
                    <x-input-label value="Transaction Type" />
                    <select x-model="txType" class="mt-1 block w-full rounded-lg border-sage bg-white text-xs text-charcoal">
                        <option value="damaged">Damaged / Broken Item (Deduct)</option>
                        <option value="employee_use">Employee Consumption / Internal Use (Menu)</option>
                        <option value="equipment_out">Equipment Issued (Cue Stick / Ball / Sleeve — Deduct)</option>
                        <option value="equipment_in">Equipment Returned (Restore)</option>
                    </select>
                </div>

                <div x-show="txType === 'employee_use'">
                    <x-input-label value="Menu Item Consumed" />
                    <select x-model="txMenuId" class="mt-1 block w-full rounded-lg border-sage bg-white text-xs text-charcoal">
                        @foreach ($menuItems as $mi)
                            <option value="{{ $mi->id }}">{{ $mi->name }} — ₱{{ number_format((float) $mi->price, 2) }} ({{ $mi->category?->name ?? 'Menu' }})</option>
                        @endforeach
                    </select>
                </div>

                <div x-show="txType !== 'employee_use'">
                    <x-input-label value="Inventory / Equipment Item" />
                    <select x-model="txItemId" class="mt-1 block w-full rounded-lg border-sage bg-white text-xs text-charcoal">
                        @foreach ($items as $inv)
                            <option value="{{ $inv->id }}">{{ $inv->name }} ({{ $inv->formattedQty() }} {{ $inv->unit }})</option>
                        @endforeach
                    </select>
                </div>

                <div class="grid grid-cols-3 gap-3">
                    <div>
                        <x-input-label value="Quantity" />
                        <x-text-input x-model="txQty" name="txQty" type="number" step="0.001" class="mt-1 block w-full text-xs tabular-nums" />
                    </div>
                    <div class="col-span-2">
                        <x-input-label value="Reason / Staff Name" />
                        <x-text-input x-model="txReason" name="txReason" type="text" placeholder="e.g. Broken tip, Staff meal, Table 2 cue" class="mt-1 block w-full text-xs" />
                        <x-input-error :messages="$errors->get('txReason')" class="mt-1" />
                    </div>
                </div>

                <div class="flex justify-end gap-2 border-t border-sage pt-3">
                    <x-secondary-button @click="txModal = false">Cancel</x-secondary-button>
                    <x-primary-button class="text-xs">Save Record</x-primary-button>
                </div>
            </form>
        </div>
    </div>
</div>
