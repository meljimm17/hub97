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
    public ?string $flashBanner = null;

    public function markItemServed(int $orderItemId, KitchenService $kitchenService): void
    {
        $item = OrderItem::query()->findOrFail($orderItemId);
        $updated = $kitchenService->markItemServed($item);
        $this->flashBanner = "Marked {$updated->quantity}× {$updated->name} as Served.";
    }

    public function markOrderServed(int $orderId, KitchenService $kitchenService): void
    {
        $order = Order::query()->with('tab')->findOrFail($orderId);
        $count = $kitchenService->markOrderServed($order);
        $this->flashBanner = "Marked {$count} dish(es) in Round #{$order->round_no} ({$order->tab?->customer_name}) as Served.";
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
    @if ($flashBanner)
        <div class="mb-5 flex items-center justify-between gap-4 rounded-lg border border-pine/30 bg-white px-4 py-3 text-sm text-forest shadow-sm">
            <div class="flex items-center gap-2.5">
                <span class="inline-block h-2.5 w-2.5 rounded-full bg-selected"></span>
                <span class="font-medium">{{ $flashBanner }}</span>
            </div>
            <button type="button" @click="$wire.set('flashBanner', null)" class="text-xs font-medium text-charcoal/50 hover:text-charcoal">Dismiss</button>
        </div>
    @endif

    <!-- Header & Instant 0ms Filter Bar -->
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-lg font-semibold tracking-tight text-forest">Kitchen Display Queue</h1>
            <p class="text-xs text-charcoal/60">
                Confirmed food orders for {{ $shiftDate->format('D, M j, Y') }} · Tap dishes or Serve All as they leave the pass
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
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
    <div class="mt-5 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        @foreach ($orders as $order)
            @php
                $tab = $order->tab;
                $activeSegment = $tab?->tableSession?->segments?->sortByDesc('id')->first();
                $tableLabel = $activeSegment?->table?->name;
                $pendingItems = $order->items->where('kitchen_status', KitchenStatus::Preparing)->count();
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
                            @php $isServed = $item->kitchen_status === KitchenStatus::Served; @endphp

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
                                    @if ($isServed && $item->served_at)
                                        <div class="mt-0.5 text-[11px] tabular-nums text-charcoal/50">
                                            Served at {{ $item->served_at->format('g:i A') }}
                                        </div>
                                    @endif
                                </div>

                                @if (! $isServed)
                                    <button
                                        type="button"
                                        wire:click="markItemServed({{ $item->id }})"
                                        wire:loading.attr="disabled"
                                        wire:target="markItemServed({{ $item->id }})"
                                        class="touch-manipulation shrink-0 rounded-lg border border-sage bg-surface px-3 py-2 text-xs font-semibold text-forest transition hover:border-forest hover:bg-forest hover:text-white disabled:opacity-50"
                                    >
                                        Mark Served
                                    </button>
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
                    <div class="mt-4 border-t border-sage pt-3">
                        <button
                            type="button"
                            wire:click="markOrderServed({{ $order->id }})"
                            wire:loading.attr="disabled"
                            wire:target="markOrderServed({{ $order->id }})"
                            class="touch-manipulation w-full rounded-lg bg-forest px-4 py-2.5 text-xs font-semibold text-white shadow-sm transition hover:bg-pine disabled:opacity-50"
                        >
                            <span wire:loading.remove wire:target="markOrderServed({{ $order->id }})">Serve All ({{ $pendingItems }})</span>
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
