<?php

use App\Enums\KitchenStatus;
use App\Enums\OrderStatus;
use App\Enums\ReservationStatus;
use App\Enums\Station;
use App\Livewire\Actions\Logout;
use Illuminate\Support\Facades\DB;
use Livewire\Volt\Component;

new class extends Component
{
    public string $pageTitle = 'Workspace';

    public function logout(Logout $logout): void
    {
        $logout();

        $this->redirect('/', navigate: true);
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $user = auth()->user();

        $counts = DB::selectOne(
            'SELECT
                (SELECT COUNT(*) FROM reservations WHERE status = ?) AS pending_res,
                (SELECT COUNT(*) FROM inventory_items WHERE is_archived = false AND station = ? AND stock_qty <= min_qty) AS low_bar_stock,
                (SELECT COUNT(*) FROM order_items oi INNER JOIN orders o ON o.id = oi.order_id WHERE o.status = ? AND oi.station = ? AND oi.kitchen_status = ?) AS preparing_kitchen',
            [
                ReservationStatus::PendingVerification->value,
                Station::Bar->value,
                OrderStatus::Confirmed->value,
                Station::Kitchen->value,
                KitchenStatus::Preparing->value,
            ]
        );

        $pendingRes = (int) ($counts->pending_res ?? 0);
        $lowStock = (int) ($counts->low_bar_stock ?? 0);
        $preparingKitchen = (int) ($counts->preparing_kitchen ?? 0);

        $adminLinks = [];
        if ($user->isOwner()) {
            $adminLinks = [
                ['label' => 'Dashboard', 'route' => 'owner.dashboard', 'active' => 'owner.dashboard', 'icon' => 'dashboard', 'badge' => null],
                ['label' => 'Reservations', 'route' => 'owner.reservations', 'active' => 'owner.reservations*', 'icon' => 'calendar', 'badge' => $pendingRes > 0 ? (string) $pendingRes : null],
                ['label' => 'Management', 'route' => 'owner.manage', 'active' => 'owner.manage', 'icon' => 'sliders', 'badge' => null],
                ['label' => 'Reports', 'route' => 'owner.reports', 'active' => 'owner.reports*', 'icon' => 'receipt', 'badge' => null],
                ['label' => 'Audit Logs', 'route' => 'owner.audit-logs', 'active' => 'owner.audit-logs', 'icon' => 'shield', 'badge' => null],
            ];
        }

        $cashierLinks = [
            ['label' => 'POS', 'route' => 'cashier.pos', 'active' => 'cashier.pos', 'icon' => 'pos', 'badge' => null],
            ['label' => 'Table Matrix', 'route' => 'cashier.matrix', 'active' => 'cashier.matrix', 'icon' => 'grid', 'badge' => null],
            ['label' => 'Reservations', 'route' => 'cashier.reservations', 'active' => 'cashier.reservations*', 'icon' => 'calendar', 'badge' => $pendingRes > 0 ? (string) $pendingRes : null],
            ['label' => 'Inventory / Stock', 'route' => 'cashier.stock', 'active' => 'cashier.stock', 'icon' => 'box', 'badge' => $lowStock > 0 ? (string) $lowStock : null],
            ['label' => 'Customer', 'route' => 'cashier.receipts.index', 'active' => 'cashier.receipts.*', 'icon' => 'receipt', 'badge' => null],
        ];

        $kitchenLinks = [
            ['label' => 'Kitchen Display', 'route' => 'kitchen.display', 'active' => 'kitchen.display', 'icon' => 'flame', 'badge' => $preparingKitchen > 0 ? (string) $preparingKitchen : null],
            ['label' => 'Kitchen Stock', 'route' => 'kitchen.stock', 'active' => 'kitchen.stock', 'icon' => 'box', 'badge' => null],
        ];

        return [
            'isOwner' => $user->isOwner(),
            'canCashier' => $user->hasRole('cashier', 'owner'),
            'canKitchen' => $user->hasRole('kitchen_chief', 'owner'),
            'adminLinks' => $adminLinks,
            'cashierLinks' => $cashierLinks,
            'kitchenLinks' => $kitchenLinks,
            'cashierActive' => request()->routeIs('cashier.*'),
            'kitchenActive' => request()->routeIs('kitchen.*'),
        ];
    }
}; ?>

<div
    x-data="{
        cashierOpen: {{ $cashierActive ? 'true' : 'false' }},
        kitchenOpen: {{ $kitchenActive ? 'true' : 'false' }}
    }"
    class="no-print"
>
    <!-- Mobile Drawer Backdrop -->
    <div
        x-cloak
        x-show="sidebarOpen"
        @click="sidebarOpen = false"
        class="fixed inset-0 z-40 bg-charcoal/40 lg:hidden"
    ></div>

    <!-- Permanent Desktop Sidebar + Mobile Slide-Over -->
    <aside
        :class="sidebarOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0'"
        class="fixed inset-y-0 left-0 z-50 flex w-64 flex-col border-r border-sage bg-white transition-transform duration-200 ease-out"
    >
        <!-- Brand Header -->
        <div class="flex h-16 items-center justify-between border-b border-sage px-5">
            <a href="{{ auth()->user()->homeUrl() }}" wire:navigate class="flex items-center gap-2.5">
                <x-application-logo class="h-8 w-8 rounded-full shadow-sm" />
                <div class="leading-tight">
                    <span class="block text-base font-semibold tracking-tight text-forest">Hub 97</span>
                    <span class="block text-[11px] font-medium text-charcoal/55">{{ auth()->user()->role->label() }}</span>
                </div>
            </a>

            <button type="button" @click="sidebarOpen = false" class="rounded-lg p-1.5 text-charcoal/60 hover:bg-surface lg:hidden" aria-label="Close sidebar">
                ✕
            </button>
        </div>

        <!-- Role Navigation -->
        <div class="flex-1 space-y-4 overflow-y-auto px-3 py-5">
            @if ($isOwner)
                <div>
                    <div class="px-3 text-[11px] font-semibold uppercase tracking-wider text-charcoal/45">Administration</div>
                    <nav class="mt-2 space-y-1">
                        @foreach ($adminLinks as $item)
                            @php $isActive = request()->routeIs($item['active']); @endphp
                            <a
                                href="{{ route($item['route']) }}"
                                wire:navigate.hover
                                @click="sidebarOpen = false"
                                @class([
                                    'flex items-center justify-between rounded-lg px-3 py-2.5 text-sm font-medium transition',
                                    'bg-forest text-white shadow-sm' => $isActive,
                                    'text-charcoal/80 hover:bg-surface hover:text-forest' => ! $isActive,
                                ])
                            >
                                <span class="flex items-center gap-3">
                                    @include('livewire.layout.partials.nav-icon', ['icon' => $item['icon']])
                                    <span>{{ $item['label'] }}</span>
                                </span>
                                @if ($item['badge'])
                                    <span @class(['rounded-full px-2 py-0.5 text-[11px] font-semibold tabular-nums', 'bg-white/20 text-white' => $isActive, 'bg-amber/30 text-charcoal' => ! $isActive])>{{ $item['badge'] }}</span>
                                @endif
                            </a>
                        @endforeach
                    </nav>
                </div>

                <!-- Collapsible Cashier Operations Dropdown -->
                <div class="border-t border-sage pt-3">
                    <button
                        type="button"
                        @click="cashierOpen = !cashierOpen"
                        class="flex w-full items-center justify-between rounded-lg px-3 py-2 text-xs font-semibold uppercase tracking-wider text-charcoal/65 transition hover:bg-surface hover:text-forest"
                    >
                        <span>Cashier Operations</span>
                        <svg :class="cashierOpen ? 'rotate-180' : ''" class="h-4 w-4 transition-transform" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
                        </svg>
                    </button>

                    <nav x-cloak x-show="cashierOpen" class="mt-1.5 space-y-1 pl-1">
                        @foreach ($cashierLinks as $item)
                            @php $isActive = request()->routeIs($item['active']); @endphp
                            <a
                                href="{{ route($item['route']) }}"
                                wire:navigate.hover
                                @click="sidebarOpen = false"
                                @class([
                                    'flex items-center justify-between rounded-lg px-3 py-2 text-sm font-medium transition',
                                    'bg-forest text-white shadow-sm' => $isActive,
                                    'text-charcoal/80 hover:bg-surface hover:text-forest' => ! $isActive,
                                ])
                            >
                                <span class="flex items-center gap-3">
                                    @include('livewire.layout.partials.nav-icon', ['icon' => $item['icon']])
                                    <span>{{ $item['label'] }}</span>
                                </span>
                                @if ($item['badge'])
                                    <span @class(['rounded-full px-2 py-0.5 text-[11px] font-semibold tabular-nums', 'bg-white/20 text-white' => $isActive, 'bg-amber/30 text-charcoal' => ! $isActive])>{{ $item['badge'] }}</span>
                                @endif
                            </a>
                        @endforeach
                    </nav>
                </div>

                <!-- Collapsible Kitchen Operations Dropdown -->
                <div class="border-t border-sage pt-3">
                    <button
                        type="button"
                        @click="kitchenOpen = !kitchenOpen"
                        class="flex w-full items-center justify-between rounded-lg px-3 py-2 text-xs font-semibold uppercase tracking-wider text-charcoal/65 transition hover:bg-surface hover:text-forest"
                    >
                        <span>Kitchen Operations</span>
                        <svg :class="kitchenOpen ? 'rotate-180' : ''" class="h-4 w-4 transition-transform" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
                        </svg>
                    </button>

                    <nav x-cloak x-show="kitchenOpen" class="mt-1.5 space-y-1 pl-1">
                        @foreach ($kitchenLinks as $item)
                            @php $isActive = request()->routeIs($item['active']); @endphp
                            <a
                                href="{{ route($item['route']) }}"
                                wire:navigate.hover
                                @click="sidebarOpen = false"
                                @class([
                                    'flex items-center justify-between rounded-lg px-3 py-2 text-sm font-medium transition',
                                    'bg-forest text-white shadow-sm' => $isActive,
                                    'text-charcoal/80 hover:bg-surface hover:text-forest' => ! $isActive,
                                ])
                            >
                                <span class="flex items-center gap-3">
                                    @include('livewire.layout.partials.nav-icon', ['icon' => $item['icon']])
                                    <span>{{ $item['label'] }}</span>
                                </span>
                                @if ($item['badge'])
                                    <span @class(['rounded-full px-2 py-0.5 text-[11px] font-semibold tabular-nums', 'bg-white/20 text-white' => $isActive, 'bg-amber/30 text-charcoal' => ! $isActive])>{{ $item['badge'] }}</span>
                                @endif
                            </a>
                        @endforeach
                    </nav>
                </div>
            @elseif ($canCashier)
                <div>
                    <div class="px-3 text-[11px] font-semibold uppercase tracking-wider text-charcoal/45">Cashier Workspace</div>
                    <nav class="mt-2 space-y-1">
                        @foreach ($cashierLinks as $item)
                            @php $isActive = request()->routeIs($item['active']); @endphp
                            <a
                                href="{{ route($item['route']) }}"
                                wire:navigate.hover
                                @click="sidebarOpen = false"
                                @class([
                                    'flex items-center justify-between rounded-lg px-3 py-2.5 text-sm font-medium transition',
                                    'bg-forest text-white shadow-sm' => $isActive,
                                    'text-charcoal/80 hover:bg-surface hover:text-forest' => ! $isActive,
                                ])
                            >
                                <span class="flex items-center gap-3">
                                    @include('livewire.layout.partials.nav-icon', ['icon' => $item['icon']])
                                    <span>{{ $item['label'] }}</span>
                                </span>
                                @if ($item['badge'])
                                    <span @class(['rounded-full px-2 py-0.5 text-[11px] font-semibold tabular-nums', 'bg-white/20 text-white' => $isActive, 'bg-amber/30 text-charcoal' => ! $isActive])>{{ $item['badge'] }}</span>
                                @endif
                            </a>
                        @endforeach
                    </nav>
                </div>
            @elseif ($canKitchen)
                <div>
                    <div class="px-3 text-[11px] font-semibold uppercase tracking-wider text-charcoal/45">Kitchen Workspace</div>
                    <nav class="mt-2 space-y-1">
                        @foreach ($kitchenLinks as $item)
                            @php $isActive = request()->routeIs($item['active']); @endphp
                            <a
                                href="{{ route($item['route']) }}"
                                wire:navigate.hover
                                @click="sidebarOpen = false"
                                @class([
                                    'flex items-center justify-between rounded-lg px-3 py-2.5 text-sm font-medium transition',
                                    'bg-forest text-white shadow-sm' => $isActive,
                                    'text-charcoal/80 hover:bg-surface hover:text-forest' => ! $isActive,
                                ])
                            >
                                <span class="flex items-center gap-3">
                                    @include('livewire.layout.partials.nav-icon', ['icon' => $item['icon']])
                                    <span>{{ $item['label'] }}</span>
                                </span>
                                @if ($item['badge'])
                                    <span @class(['rounded-full px-2 py-0.5 text-[11px] font-semibold tabular-nums', 'bg-white/20 text-white' => $isActive, 'bg-amber/30 text-charcoal' => ! $isActive])>{{ $item['badge'] }}</span>
                                @endif
                            </a>
                        @endforeach
                    </nav>
                </div>
            @endif
        </div>

        <!-- Account Footer -->
        <div class="space-y-1 border-t border-sage p-3">
            <a
                href="{{ route('profile') }}"
                wire:navigate.hover
                @click="sidebarOpen = false"
                @class([
                    'flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium transition',
                    'bg-forest text-white' => request()->routeIs('profile'),
                    'text-charcoal/80 hover:bg-surface hover:text-forest' => ! request()->routeIs('profile'),
                ])
            >
                <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" stroke-width="1.75" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5.121 17.804A9 9 0 1118.879 6.196M15 11a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
                <span>Profile</span>
            </a>

            <button
                type="button"
                wire:click="logout"
                class="flex w-full items-center gap-3 rounded-lg px-3 py-2 text-left text-sm font-medium text-charcoal/75 transition hover:bg-red-50 hover:text-red-700"
            >
                <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" stroke-width="1.75" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" /></svg>
                <span>Logout</span>
            </button>
        </div>
    </aside>
</div>
