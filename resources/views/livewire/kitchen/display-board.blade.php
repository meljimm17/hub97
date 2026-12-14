<?php

use App\Enums\KitchenStatus;
use App\Enums\OrderStatus;
use App\Enums\Station;
use App\Models\Order;
use App\Models\OrderItem;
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

    public string $search = '';

    public function markItemPrepared(int $orderItemId, KitchenService $kitchenService): void
    {
        $item = OrderItem::query()->findOrFail($orderItemId);
        $updated = $kitchenService->markItemPrepared($item);
        $this->flashBanner = "Started preparing {$updated->quantity}× {$updated->name}. Serve is now unlocked.";
    }

    public function markOrderPrepared(int $orderId, KitchenService $kitchenService): void
    {
        $order = Order::query()->with('tab')->findOrFail($orderId);
        $count = $kitchenService->markOrderPrepared($order);
        $this->flashBanner = "Started preparing {$count} dish(es) in Round #{$order->round_no} ({$order->tab?->customer_name}).";
    }

    public function markItemServed(int $orderItemId, KitchenService $kitchenService): void
    {
        $item = OrderItem::query()->findOrFail($orderItemId);
        $updated = $kitchenService->markItemServed($item);
        $this->flashBanner = "Marked {$updated->quantity}× {$updated->name} as Ready to Serve (Cashier notified).";
    }

    public function markOrderServed(int $orderId, KitchenService $kitchenService): void
    {
        $order = Order::query()->with('tab')->findOrFail($orderId);
        $count = $kitchenService->markOrderServed($order);
        $this->flashBanner = "Marked {$count} dish(es) in Round #{$order->round_no} ({$order->tab?->customer_name}) as Ready to Serve (Cashier notified).";
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $shiftDate = Shift::today();

        $orders = Order::query()
            ->with([
                'tab.tableSession.segments.table',
                'items' => fn ($q) => $q->where('station', Station::Kitchen->value)->orderBy('id'),
            ])
            ->where('status', OrderStatus::Confirmed->value)
            ->whereHas('items', fn ($q) => $q->where('station', Station::Kitchen->value))
            ->where(function ($query) use ($shiftDate) {
                $query->whereHas('items', fn ($q) => $q->where('station', Station::Kitchen->value)->where('kitchen_status', KitchenStatus::Preparing->value))
                    ->orWhereHas('tab', fn ($q) => $q->whereDate('shift_date', $shiftDate->toDateString()));
            })
            ->orderBy('confirmed_at')
            ->orderBy('id')
            ->get();

        $needle = mb_strtolower(trim($this->search));
        if ($needle !== '') {
            $orders = $orders->filter(function (Order $o) use ($needle): bool {
                $tabName = $o->tab?->customer_name ?? '';
                $tableName = $o->tab?->tableSession?->segments?->sortByDesc('id')->first()?->table?->name ?? '';
                $dishNames = $o->items->pluck('name')->implode(' ');

                return str_contains(mb_strtolower("{$tabName} {$tableName} {$dishNames} #{$o->round_no}"), $needle);
            })->values();
        }

        $preparingOrdersCount = 0;
        $preparingItemsCount = 0;
        $servedOrdersCount = 0;
        $ticketMeta = [];

        foreach ($orders as $order) {
            $hasPreparing = $order->items->contains(fn (OrderItem $i) => $i->kitchen_status === KitchenStatus::Preparing);
            $prepCount = $order->items->where('kitchen_status', KitchenStatus::Preparing)->count();
            $preparingItemsCount += $prepCount;

            if ($hasPreparing) {
                $preparingOrdersCount++;
            } else {
                $servedOrdersCount++;
            }

            $ticketMeta[$order->id] = [
                'preparing' => $hasPreparing,
            ];
        }

        return [
            'shiftDate' => $shiftDate,
            'orders' => $orders,
            'ticketMeta' => $ticketMeta,
            'preparingOrdersCount' => $preparingOrdersCount,
            'preparingItemsCount' => $preparingItemsCount,
            'servedOrdersCount' => $servedOrdersCount,
        ];
    }
}; ?>

<div
    wire:poll.4s.visible
    x-data="{
        filter: 'preparing',
        meta: @js($ticketMeta),
        nowUnix: Math.floor(Date.now() / 1000),
        init() {
            setInterval(() => { this.nowUnix = Math.floor(Date.now() / 1000) }, 15000);
        },
        showTicket(orderId) {
            const m = this.meta[orderId];
            if (!m) return true;
            if (this.filter === 'preparing') return m.preparing;
            if (this.filter === 'served') return !m.preparing;
            return true;
        },
        elapsedLabel(confirmedUnix) {
            const mins = Math.max(0, Math.floor((this.nowUnix - confirmedUnix) / 60));
            return mins < 1 ? 'Just now' : mins + 'm ago';
        }
    }"
    x-effect="meta = @js($ticketMeta)"
    class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8"
>
    <x-flash-banner :message="$flashBanner" type="success" />

    <!-- Header & Instant 0ms Filter Bar -->
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-lg font-semibold tracking-tight text-forest">Kitchen Display Queue</h1>
            <p class="text-xs text-charcoal/60">
                Confirmed food orders for {{ $shiftDate->format('D, M j, Y') }} · Tap dishes or Serve All as they leave the pass
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <a
                href="{{ route('kitchen.end-shift-report') }}"
                class="touch-manipulation inline-flex items-center gap-1.5 rounded-lg border border-forest bg-surface px-3.5 py-2 text-xs font-semibold text-forest shadow-sm transition hover:bg-forest hover:text-white"
            >
                <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 16v-8m0 8l-3-3m3 3l3-3M4 17v2a2 2 0 002 2h12a2 2 0 002-2v-2" />
                </svg>
                <span>End of Shift Report (PDF)</span>
            </a>

            <button
                type="button"
                @click="filter = 'preparing'"
                :class="filter === 'preparing' ? 'bg-forest text-white shadow-sm' : 'border border-sage bg-white text-charcoal hover:border-pine'"
                class="touch-manipulation rounded-lg px-3.5 py-2 text-xs font-semibold transition"
            >
                Preparing ({{ $preparingOrdersCount }})
            </button>

            <button
                type="button"
                @click="filter = 'served'"
                :class="filter === 'served' ? 'bg-forest text-white shadow-sm' : 'border border-sage bg-white text-charcoal hover:border-pine'"
                class="touch-manipulation rounded-lg px-3.5 py-2 text-xs font-semibold transition"
            >
                Served ({{ $servedOrdersCount }})
            </button>

            <button
                type="button"
                @click="filter = 'all'"
                :class="filter === 'all' ? 'bg-forest text-white shadow-sm' : 'border border-sage bg-white text-charcoal hover:border-pine'"
                class="touch-manipulation rounded-lg px-3.5 py-2 text-xs font-semibold transition"
            >
                All Today ({{ $orders->count() }})
            </button>

            <input
                type="search"
                wire:model.live.debounce.200ms="search"
                placeholder="Search guest, table, or dish..."
                class="rounded-lg border-sage bg-white px-3 py-1.5 text-xs text-charcoal placeholder:text-charcoal/40 focus:border-pine focus:ring-pine"
            >

            <button
                type="button"
                wire:click="$refresh"
                wire:loading.attr="disabled"
                class="touch-manipulation rounded-lg border border-sage bg-white px-3.5 py-2 text-xs font-semibold text-charcoal shadow-sm transition hover:border-pine hover:text-forest disabled:opacity-50"
            >
                <span wire:loading.remove wire:target="$refresh">↻ Refresh Queue</span>
                <span wire:loading wire:target="$refresh">Syncing…</span>
            </button>
        </div>
    </div>

    <!-- Tickets Grid -->
    @php $queuePos = 0; @endphp
    <div class="mt-5 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        @foreach ($orders as $order)
            @php
                $tab = $order->tab;
                $activeSegment = $tab?->tableSession?->segments?->sortByDesc('id')->first();
                $tableLabel = $activeSegment?->table?->name;
                $pendingItems = $order->items->where('kitchen_status', KitchenStatus::Preparing)->count();
                if ($pendingItems > 0) {
                    $queuePos++;
                }
            @endphp

            <div
                x-show="showTicket({{ $order->id }})"
                @class([
                    'flex flex-col justify-between rounded-lg border bg-white p-4 shadow-sm transition',
                    'border-forest/40 ring-1 ring-forest/10' => $pendingItems > 0,
                    'border-sage opacity-80' => $pendingItems === 0,
                ])
            >
                <div>
                    <!-- Ticket Header -->
                    <div class="flex items-start justify-between gap-3 border-b border-sage pb-3">
                        <div class="min-w-0">
                            <div class="flex items-center gap-2">
                                @if ($pendingItems > 0)
                                    <span class="inline-flex h-6 min-w-[2.25rem] shrink-0 items-center justify-center rounded-md bg-forest px-2 text-xs font-bold tabular-nums text-white shadow-xs">
                                        #{{ $queuePos }}
                                    </span>
                                @endif
                                <span class="truncate text-sm font-semibold text-forest">
                                    {{ $tableLabel ? "{$tableLabel} · {$tab->customer_name}" : ($tab?->customer_name ?? 'Counter Order') }}
                                </span>
                            </div>
                            <div class="mt-0.5 flex items-center gap-2 text-xs tabular-nums text-charcoal/60">
                                <span class="font-medium text-charcoal">Round #{{ $order->round_no }}</span>
                                <span>·</span>
                                <span>{{ $order->confirmed_at?->format('g:i A') }}</span>
                                @if ($order->confirmed_at)
                                    <span
                                        class="rounded bg-surface px-1.5 py-0.5 text-[11px] font-medium text-charcoal/75"
                                        x-text="elapsedLabel({{ $order->confirmed_at->timestamp }})"
                                    ></span>
                                @endif
                            </div>
                        </div>

                        @if ($pendingItems > 0)
                            <span class="shrink-0 rounded-full bg-amber/30 px-2.5 py-0.5 text-[11px] font-semibold text-charcoal">
                                {{ $pendingItems }} preparing
                            </span>
                        @else
                            <span class="shrink-0 rounded-full bg-surface px-2.5 py-0.5 text-[11px] font-semibold text-selected">
                                Served ✓
                            </span>
                        @endif
                    </div>

                    <!-- Dish Lines -->
                    <div class="mt-3 divide-y divide-sage/70">
                        @foreach ($order->items as $item)
                            @php
                                $isServed = $item->kitchen_status === KitchenStatus::Served;
                                $isPrepared = $item->prepared_at !== null;
                            @endphp

                            <div class="flex items-center justify-between gap-3 py-2.5 first:pt-0 last:pb-0">
                                <div class="min-w-0">
                                    <div @class([
                                        'text-sm font-semibold',
                                        'text-charcoal' => ! $isServed,
                                        'text-charcoal/50 line-through' => $isServed,
                                    ])>
                                        <span class="tabular-nums text-forest">{{ $item->quantity }}×</span> {{ $item->name }}
                                    </div>
                                    @if ($item->notes)
                                        <div class="mt-0.5 text-xs text-pine">Note: {{ $item->notes }}</div>
                                    @endif
                                    @if (! $isServed && $isPrepared)
                                        <div class="mt-0.5 text-[11px] font-medium text-pine">
                                            Preparing since {{ $item->prepared_at->format('g:i A') }}
                                        </div>
                                    @elseif ($isServed && $item->served_at)
                                        <div class="mt-0.5 text-[11px] tabular-nums text-charcoal/50">
                                            Ready / Served at {{ $item->served_at->format('g:i A') }}
                                        </div>
                                    @endif
                                </div>

                                @if (! $isServed)
                                    <div class="flex w-24 shrink-0 flex-col gap-1.5">
                                        @if (! $isPrepared)
                                            <button
                                                type="button"
                                                wire:click="markItemPrepared({{ $item->id }})"
                                                wire:loading.attr="disabled"
                                                wire:target="markItemPrepared({{ $item->id }})"
                                                class="touch-manipulation w-full rounded-lg border border-amber bg-amber/25 px-2.5 py-1.5 text-xs font-semibold text-charcoal transition hover:bg-amber disabled:opacity-50"
                                            >
                                                Prepare
                                            </button>
                                        @else
                                            <span class="inline-flex w-full items-center justify-center rounded-lg border border-selected/30 bg-selected/15 px-2.5 py-1 text-[11px] font-semibold text-selected">
                                                Preparing ✓
                                            </span>
                                        @endif

                                        <button
                                            type="button"
                                            wire:click="markItemServed({{ $item->id }})"
                                            wire:loading.attr="disabled"
                                            wire:target="markItemServed({{ $item->id }})"
                                            @disabled(! $isPrepared)
                                            @class([
                                                'touch-manipulation inline-flex w-full items-center justify-center gap-1 rounded-lg px-2.5 py-1.5 text-xs font-semibold transition',
                                                'bg-forest text-white shadow-sm hover:bg-pine disabled:opacity-50' => $isPrepared,
                                                'cursor-not-allowed border border-sage bg-canvas text-charcoal/40' => ! $isPrepared,
                                            ])
                                        >
                                            @if (! $isPrepared)
                                                <svg class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M16 11V7a4 4 0 00-8 0v4M5 11h14a2 2 0 012 2v7a2 2 0 01-2 2H5a2 2 0 01-2-2v-7a2 2 0 012-2z" /></svg>
                                            @endif
                                            <span>Serve</span>
                                        </button>
                                    </div>
                                @else
                                    <span class="shrink-0 rounded-md border border-sage bg-canvas px-2.5 py-1 text-[11px] font-medium text-selected">
                                        Served
                                    </span>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>

                @if ($pendingItems > 0)
                    @php
                        $unpreparedCount = $order->items->where('kitchen_status', KitchenStatus::Preparing)->whereNull('prepared_at')->count();
                        $allPrepared = $unpreparedCount === 0;
                    @endphp
                    <div class="mt-4 space-y-2 border-t border-sage pt-3">
                        @if ($unpreparedCount > 0)
                            <button
                                type="button"
                                wire:click="markOrderPrepared({{ $order->id }})"
                                wire:loading.attr="disabled"
                                wire:target="markOrderPrepared({{ $order->id }})"
                                class="touch-manipulation w-full rounded-lg border border-amber bg-amber/25 px-4 py-2 text-xs font-semibold text-charcoal transition hover:bg-amber disabled:opacity-50"
                            >
                                Prepare All ({{ $unpreparedCount }})
                            </button>
                        @endif

                        <button
                            type="button"
                            wire:click="markOrderServed({{ $order->id }})"
                            wire:loading.attr="disabled"
                            wire:target="markOrderServed({{ $order->id }})"
                            @disabled(! $allPrepared)
                            @class([
                                'touch-manipulation w-full rounded-lg px-4 py-2.5 text-xs font-semibold transition',
                                'bg-forest text-white shadow-sm hover:bg-pine disabled:opacity-50' => $allPrepared,
                                'cursor-not-allowed border border-sage bg-canvas text-charcoal/40' => ! $allPrepared,
                            ])
                        >
                            <span wire:loading.remove wire:target="markOrderServed({{ $order->id }})" class="inline-flex items-center justify-center gap-1.5">
                                @if (! $allPrepared)
                                    <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M16 11V7a4 4 0 00-8 0v4M5 11h14a2 2 0 012 2v7a2 2 0 01-2 2H5a2 2 0 01-2-2v-7a2 2 0 012-2z" /></svg>
                                    <span>Serve All ({{ $pendingItems }}) — Prepare first</span>
                                @else
                                    <span>Serve All ({{ $pendingItems }})</span>
                                @endif
                            </span>
                            <span wire:loading wire:target="markOrderServed({{ $order->id }})">Updating…</span>
                        </button>
                    </div>
                @endif
            </div>
        @endforeach
    </div>

    <!-- Empty states per filter -->
    @if ($orders->isEmpty())
        <div class="mt-6 rounded-lg border border-sage bg-surface p-10 text-center">
            <p class="text-sm font-semibold text-forest">No kitchen orders on this shift yet</p>
            <p class="mt-1 text-xs text-charcoal/60">Confirmed food items from Cashier POS rounds will appear here automatically.</p>
        </div>
    @else
        <div x-cloak x-show="filter === 'preparing' && {{ $preparingOrdersCount }} === 0" class="mt-6 rounded-lg border border-sage bg-surface p-10 text-center">
            <p class="text-sm font-semibold text-forest">All kitchen orders are served</p>
            <p class="mt-1 text-xs text-charcoal/60">Switch to Served or All Today above to review completed tickets.</p>
        </div>
        <div x-cloak x-show="filter === 'served' && {{ $servedOrdersCount }} === 0" class="mt-6 rounded-lg border border-sage bg-surface p-10 text-center">
            <p class="text-sm font-semibold text-charcoal">No served tickets yet on this shift</p>
        </div>
    @endif
</div>
