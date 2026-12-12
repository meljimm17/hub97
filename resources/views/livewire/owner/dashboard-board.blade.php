<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReservationStatus;
use App\Enums\SessionStatus;
use App\Models\InventoryItem;
use App\Models\OrderItem;
use App\Models\Receipt;
use App\Models\Reservation;
use App\Models\TableSession;
use App\Support\Shift;
use Illuminate\Support\Facades\DB;
use Livewire\Volt\Component;

new class extends Component
{
    public function boot(): void
    {
        abort_unless(auth()->user()?->hasRole('owner'), 403);
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $today = Shift::today();
        $todayStr = $today->toDateString();
        $startStr = $today->subDays(6)->toDateString();

        $weekReceipts = Receipt::query()
            ->whereDate('shift_date', '>=', $startStr)
            ->whereDate('shift_date', '<=', $todayStr)
            ->get();

        $todayReceipts = $weekReceipts->filter(fn (Receipt $r) => $r->shift_date->toDateString() === $todayStr);

        $todayTableSales = round((float) $todayReceipts->sum('table_subtotal'), 2);
        $todayFnbSales = round((float) $todayReceipts->sum('fnb_subtotal'), 2);
        $todayNet = round((float) $todayReceipts->sum('total_due'), 2);

        $byMethod = [];
        foreach (PaymentMethod::cases() as $pm) {
            $byMethod[$pm->value] = [
                'label' => $pm->label(),
                'total' => round((float) $todayReceipts->where('payment_method', $pm)->sum('total_due'), 2),
            ];
        }

        // 7-day stacked revenue trend (Table vs F&B)
        $dailyTrend = [];
        $maxDaily = 100.0;
        for ($i = 6; $i >= 0; $i--) {
            $d = $today->subDays($i);
            $ds = $d->toDateString();
            $dayRows = $weekReceipts->filter(fn (Receipt $r) => $r->shift_date->toDateString() === $ds);
            $tSales = round((float) $dayRows->sum('table_subtotal'), 2);
            $fSales = round((float) $dayRows->sum('fnb_subtotal'), 2);
            $gross = round($tSales + $fSales, 2);
            $maxDaily = max($maxDaily, $gross);

            $dailyTrend[] = [
                'raw_date' => $ds,
                'label' => $d->format('D'),
                'date' => $d->format('M j'),
                'table' => $tSales,
                'fnb' => $fSales,
                'total' => $gross,
            ];
        }

        // Top 5 selling menu items (last 7 days)
        $topItems = OrderItem::query()
            ->select('name', DB::raw('SUM(quantity) as total_qty'), DB::raw('SUM(line_total) as total_rev'))
            ->whereHas('order', fn ($q) => $q->where('status', OrderStatus::Confirmed->value))
            ->where('created_at', '>=', $today->subDays(6)->startOfDay())
            ->groupBy('name')
            ->orderByDesc('total_qty')
            ->limit(5)
            ->get();

        $maxItemQty = max(1, (int) ($topItems->max('total_qty') ?? 1));

        $activeSessions = TableSession::query()
            ->with(['segments.table'])
            ->where('status', SessionStatus::Active->value)
            ->get();

        $pendingReservations = Reservation::query()
            ->with(['slots.table'])
            ->where('status', ReservationStatus::PendingVerification->value)
            ->latest('created_at')
            ->limit(5)
            ->get();

        $pendingCount = Reservation::query()
            ->where('status', ReservationStatus::PendingVerification->value)
            ->count();

        $activeInventory = InventoryItem::query()
            ->where('is_archived', false)
            ->orderBy('station')
            ->orderBy('name')
            ->get();

        $alertItems = $activeInventory
            ->filter(fn (InventoryItem $i) => $i->isExpired() || $i->isExpiringSoon() || $i->isLowStock())
            ->values();

        $expiredCount = $activeInventory->filter(fn (InventoryItem $i) => $i->isExpired())->count();
        $expiringSoonCount = $activeInventory->filter(fn (InventoryItem $i) => $i->isExpiringSoon())->count();
        $lowStockCount = $activeInventory->filter(fn (InventoryItem $i) => $i->isLowStock())->count();
        $totalInventoryCount = $activeInventory->count();
        $freshCount = max(0, $totalInventoryCount - $expiredCount - $expiringSoonCount);

        $recentReceipts = Receipt::query()
            ->latest('paid_at')
            ->limit(5)
            ->get();

        return [
            'today' => $today,
            'todayNet' => $todayNet,
            'todayTableSales' => $todayTableSales,
            'todayFnbSales' => $todayFnbSales,
            'todayReceiptsCount' => $todayReceipts->count(),
            'byMethod' => $byMethod,
            'dailyTrend' => $dailyTrend,
            'maxDaily' => $maxDaily,
            'topItems' => $topItems,
            'maxItemQty' => $maxItemQty,
            'activeSessions' => $activeSessions,
            'pendingReservations' => $pendingReservations,
            'pendingCount' => $pendingCount,
            'lowStockCount' => $lowStockCount,
            'expiredCount' => $expiredCount,
            'expiringSoonCount' => $expiringSoonCount,
            'freshCount' => $freshCount,
            'totalInventoryCount' => $totalInventoryCount,
            'alertItems' => $alertItems,
            'recentReceipts' => $recentReceipts,
        ];
    }
}; ?>

<div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-lg font-semibold tracking-tight text-forest">Business Overview</h1>
            <p class="text-xs text-charcoal/60">Shift of {{ $today->format('l, F j, Y') }} · Real-time sales, floor occupancy & trends</p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ route('owner.reports') }}" wire:navigate class="rounded-lg border border-sage bg-white px-3.5 py-2 text-xs font-medium text-charcoal shadow-sm transition hover:border-pine hover:text-forest">
                Open Reports & PDFs →
            </a>
        </div>
    </div>

    <!-- EXECUTIVE KPI STRIP (All 4 cards clickable with hover purpose tooltips) -->
    <div class="mt-5 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <a
            href="{{ route('cashier.receipts.index') }}"
            wire:navigate
            class="group relative block rounded-lg border border-sage bg-white p-4 shadow-sm transition duration-150 hover:-translate-y-0.5 hover:border-pine hover:shadow-md focus:outline-none focus:ring-2 focus:ring-pine"
        >
            <div class="flex items-center justify-between gap-2">
                <span class="text-xs font-medium text-charcoal/65">Today's Net Sales</span>
                <span class="flex h-7 w-7 items-center justify-center rounded-full border border-sage bg-surface text-forest transition group-hover:border-pine group-hover:bg-forest group-hover:text-white">
                    <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18.75a60.07 60.07 0 0115.797 2.101c.727.198 1.453-.342 1.453-1.096V18.75M3.75 4.5v.75A.75.75 0 013 6h-.75m0 0v-.375c0-.621.504-1.125 1.125-1.125H20.25M2.25 6v9m18-10.5v.75c0 .414.336.75.75.75h.75m-1.5-1.5h.375c.621 0 1.125.504 1.125 1.125v9.75c0 .621-.504 1.125-1.125 1.125h-.375m1.5-1.5H21a.75.75 0 00-.75.75v.75m0 0H3.75m0 0h-.375a1.125 1.125 0 01-1.125-1.125V15m1.5 1.5v-.75A.75.75 0 003 15h-.75M15 10.5a3 3 0 11-6 0 3 3 0 016 0z" />
                    </svg>
                </span>
            </div>
            <div class="mt-1 text-2xl font-semibold tabular-nums text-forest">₱{{ number_format($todayNet, 2) }}</div>
            <div class="mt-1 text-[11px] tabular-nums text-charcoal/55 group-hover:text-pine">{{ $todayReceiptsCount }} official receipt(s) · View receipts →</div>

            <div class="pointer-events-none absolute left-0 right-0 top-full z-30 mt-2 rounded-lg border border-pine bg-forest p-3 text-xs leading-relaxed text-white opacity-0 shadow-md transition-opacity duration-150 group-hover:opacity-100">
                <div class="font-semibold text-lime">Shift Revenue</div>
                <p class="mt-0.5 text-white/90">Total collected sales for the current shift (table time + F&amp;B minus verified GCash prepayments). Click to view Official Receipts.</p>
            </div>
        </a>

        <a
            href="{{ route('cashier.pos') }}"
            wire:navigate
            class="group relative block rounded-lg border border-sage bg-white p-4 shadow-sm transition duration-150 hover:-translate-y-0.5 hover:border-pine hover:shadow-md focus:outline-none focus:ring-2 focus:ring-pine"
        >
            <div class="flex items-center justify-between gap-2">
                <span class="text-xs font-medium text-charcoal/65">Active Billiard Tables</span>
                <span class="flex h-7 w-7 items-center justify-center rounded-full border border-sage bg-surface text-forest transition group-hover:border-pine group-hover:bg-forest group-hover:text-white">
                    <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                        <circle cx="12" cy="12" r="9" />
                        <circle cx="12" cy="12" r="3" />
                    </svg>
                </span>
            </div>
            <div class="mt-1 text-2xl font-semibold tabular-nums text-charcoal">{{ $activeSessions->count() }} <span class="text-sm font-normal text-charcoal/50">/ 5</span></div>
            <div class="mt-1 text-[11px] text-charcoal/55 group-hover:text-pine">Live floor sessions · Open POS →</div>

            <div class="pointer-events-none absolute left-0 right-0 top-full z-30 mt-2 rounded-lg border border-pine bg-forest p-3 text-xs leading-relaxed text-white opacity-0 shadow-md transition-opacity duration-150 group-hover:opacity-100">
                <div class="font-semibold text-lime">Floor Occupancy</div>
                <p class="mt-0.5 text-white/90">Number of billiard tables currently running a live timer out of 5 tables. Click to inspect active timers and tabs in Cashier POS.</p>
            </div>
        </a>

        <a
            href="{{ route('owner.reservations') }}"
            wire:navigate
            class="group relative block rounded-lg border border-sage bg-surface p-4 shadow-sm transition duration-150 hover:-translate-y-0.5 hover:border-pine hover:shadow-md focus:outline-none focus:ring-2 focus:ring-pine"
        >
            <div class="flex items-center justify-between gap-2">
                <span class="text-xs font-medium text-charcoal/65">Pending Payments Verification</span>
                <span class="flex h-7 w-7 items-center justify-center rounded-full border border-sage bg-white text-forest transition group-hover:border-pine group-hover:bg-forest group-hover:text-white">
                    <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75m-3-7.036A11.959 11.959 0 013.598 6 11.99 11.99 0 003 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285z" />
                    </svg>
                </span>
            </div>
            <div class="mt-1 text-2xl font-semibold tabular-nums text-forest">{{ $pendingCount }}</div>
            <div class="mt-1 text-[11px] text-pine">Click to review proofs →</div>

            <div class="pointer-events-none absolute left-0 right-0 top-full z-30 mt-2 rounded-lg border border-pine bg-forest p-3 text-xs leading-relaxed text-white opacity-0 shadow-md transition-opacity duration-150 group-hover:opacity-100">
                <div class="font-semibold text-lime">Payment Approval</div>
                <p class="mt-0.5 text-white/90">Online reservations waiting for GCash screenshot verification. Click to Confirm (emails customer) or Reject (releases slots).</p>
            </div>
        </a>

        <a
            href="{{ route('owner.reports') }}"
            wire:navigate
            class="group relative block rounded-lg border {{ ($expiredCount + $lowStockCount + $expiringSoonCount) > 0 ? 'border-amber bg-amber/20' : 'border-sage bg-surface' }} p-4 shadow-sm transition duration-150 hover:-translate-y-0.5 hover:border-pine hover:shadow-md focus:outline-none focus:ring-2 focus:ring-pine"
        >
            <div class="flex items-center justify-between gap-2">
                <span class="text-xs font-medium text-charcoal/75">Low Stock &amp; Expiry Alerts</span>
                <span class="flex h-7 w-7 items-center justify-center rounded-full border border-sage bg-white text-forest transition group-hover:border-pine group-hover:bg-forest group-hover:text-white">
                    <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z" />
                    </svg>
                </span>
            </div>
            <div class="mt-1 flex items-baseline gap-2">
                <span class="text-2xl font-semibold tabular-nums text-charcoal">{{ $alertItems->count() }}</span>
                @if ($expiredCount > 0)
                    <span class="rounded border border-red-300 bg-red-100 px-1.5 py-0.5 text-[10px] font-semibold text-red-800">{{ $expiredCount }} expired</span>
                @elseif ($expiringSoonCount > 0)
                    <span class="rounded border border-amber bg-white px-1.5 py-0.5 text-[10px] font-semibold text-charcoal">{{ $expiringSoonCount }} expiring</span>
                @endif
            </div>
            <div class="mt-1 text-[11px] text-pine">View shopping list &amp; PDF →</div>

            <div class="pointer-events-none absolute left-0 right-0 top-full z-30 mt-2 rounded-lg border border-pine bg-forest p-3 text-xs leading-relaxed text-white opacity-0 shadow-md transition-opacity duration-150 group-hover:opacity-100">
                <div class="font-semibold text-lime">Stock &amp; Freshness</div>
                <p class="mt-0.5 text-white/90">Counts raw materials at/below minimum stock, out of stock, expired, or expiring within 3 days. Click to open Reports &amp; Shopping List PDF.</p>
            </div>
        </a>
    </div>

    <!-- STOCK & EXPIRY ALERT PANEL (visible whenever any item is low, out, expiring, or expired) -->
    @if ($alertItems->isNotEmpty())
        <div class="mt-5 rounded-lg border border-amber bg-amber/15 p-4 shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-2.5">
                    <span class="inline-block h-2.5 w-2.5 rounded-full bg-amber"></span>
                    <div>
                        <h2 class="text-sm font-semibold text-charcoal">Inventory &amp; Expiry Alerts ({{ $alertItems->count() }})</h2>
                        <p class="text-xs text-charcoal/70">Items requiring immediate restock, replacement, or inspection before shift service.</p>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <a href="{{ route('owner.manage') }}" wire:navigate class="rounded-lg border border-pine bg-white px-3 py-1.5 text-xs font-medium text-forest transition hover:bg-surface">
                        Manage Stock &amp; Expiry
                    </a>
                    <a href="{{ route('owner.reports') }}" wire:navigate class="rounded-lg bg-forest px-3 py-1.5 text-xs font-medium text-white transition hover:bg-pine">
                        Generate Shopping List PDF
                    </a>
                </div>
            </div>

            <div class="mt-3 flex flex-wrap gap-2">
                @foreach ($alertItems->take(8) as $alert)
                    @php $meta = $alert->statusMeta(); @endphp
                    <div class="flex items-center gap-2 rounded-lg border border-sage bg-white px-3 py-1.5 text-xs">
                        <span class="font-medium text-charcoal">{{ $alert->name }}</span>
                        <span class="tabular-nums text-charcoal/65">{{ $alert->formattedQty() }} {{ $alert->unit }}</span>
                        <span class="rounded border px-1.5 py-0.5 text-[10px] font-semibold {{ $meta['badgeClass'] }}">
                            {{ $meta['label'] }}
                        </span>
                        @if ($alert->expires_at)
                            <span class="text-[10px] tabular-nums text-charcoal/55">Exp {{ $alert->expires_at->format('M j') }}</span>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    <!-- CHARTS ROW: 7-DAY REVENUE TREND + PAYMENT MIX / TOP ITEMS -->
    <div class="mt-6 grid gap-6 lg:grid-cols-12">
        <!-- 7-Day Revenue Stacked Bar Chart (clickable bars -> Receipts for that day; header -> Reports) -->
        <div class="rounded-lg border border-sage bg-white p-5 shadow-sm transition hover:border-pine lg:col-span-7">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <a href="{{ route('owner.reports') }}" wire:navigate class="group">
                    <h2 class="text-base font-semibold text-forest group-hover:underline">7-Day Revenue Trend</h2>
                    <p class="text-xs text-charcoal/60">Click any bar to view that shift's receipts, or click here for Reports →</p>
                </a>
                <div class="flex items-center gap-3 text-[11px] font-medium text-charcoal/75">
                    <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-sm bg-forest"></span> Table</span>
                    <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-sm bg-lime"></span> F&B</span>
                </div>
            </div>

            <div class="mt-6 grid h-52 grid-cols-7 items-end gap-2 border-b border-sage pb-2">
                @foreach ($dailyTrend as $day)
                    @php
                        $totalPct = $maxDaily > 0 ? min(100, round(($day['total'] / $maxDaily) * 100)) : 0;
                        $tableH = $day['total'] > 0 ? round(($day['table'] / $day['total']) * $totalPct) : 0;
                        $fnbH = max(0, $totalPct - $tableH);
                    @endphp
                    <a
                        href="{{ route('cashier.receipts.index', ['date' => $day['raw_date']]) }}"
                        wire:navigate
                        title="View {{ $day['date'] }} Official Receipts (₱{{ number_format($day['total'], 2) }})"
                        class="group flex h-full flex-col items-center justify-end gap-1.5 rounded-md p-1 transition hover:bg-surface/70"
                    >
                        <div class="text-[10px] font-semibold tabular-nums text-charcoal/70 group-hover:text-forest">
                            {{ $day['total'] > 0 ? '₱'.number_format($day['total'], 0) : '—' }}
                        </div>
                        <div class="flex w-full max-w-[40px] flex-1 flex-col justify-end overflow-hidden rounded-t-md bg-surface/60 ring-1 ring-transparent transition group-hover:ring-pine/40">
                            @if ($fnbH > 0)
                                <div class="w-full bg-lime transition-all" style="height: {{ $fnbH }}%" title="F&B: ₱{{ number_format($day['fnb'], 2) }}"></div>
                            @endif
                            @if ($tableH > 0)
                                <div class="w-full bg-forest transition-all" style="height: {{ $tableH }}%" title="Table: ₱{{ number_format($day['table'], 2) }}"></div>
                            @endif
                        </div>
                    </a>
                @endforeach
            </div>

            <div class="mt-2 grid grid-cols-7 gap-2 text-center">
                @foreach ($dailyTrend as $day)
                    <a href="{{ route('cashier.receipts.index', ['date' => $day['raw_date']]) }}" wire:navigate class="rounded py-0.5 transition hover:bg-surface">
                        <div class="text-xs font-semibold text-charcoal">{{ $day['label'] }}</div>
                        <div class="text-[10px] text-charcoal/55">{{ $day['date'] }}</div>
                    </a>
                @endforeach
            </div>
        </div>

        <!-- Inventory Expiry Status (Large Doughnut) & Top Selling Menu Items -->
        <div class="space-y-6 lg:col-span-5">
            <!-- Larger 3-Color Expiry Status Doughnut Card -->
            @php
                $expTotal = max(1, $totalInventoryCount);
                $circ = 251.327;
                $freshLen = round(($freshCount / $expTotal) * $circ, 2);
                $soonLen = round(($expiringSoonCount / $expTotal) * $circ, 2);
                $expiredLen = round(($expiredCount / $expTotal) * $circ, 2);
                $soonOffset = -$freshLen;
                $expiredOffset = -($freshLen + $soonLen);
            @endphp
            <div
                x-data="{ hoverLabel: null, hoverCount: null }"
                class="rounded-lg border border-sage bg-surface p-5 shadow-sm"
            >
                <div class="flex items-start justify-between gap-2">
                    <div>
                        <h2 class="text-base font-semibold text-forest">Inventory Expiry Status</h2>
                        <p class="text-xs text-charcoal/60">3-color freshness breakdown across active stock</p>
                    </div>
                    <span class="rounded-lg border border-sage bg-white px-2.5 py-1 text-xs font-semibold tabular-nums text-charcoal">
                        Total: {{ $totalInventoryCount }}
                    </span>
                </div>

                <div class="mt-5 flex flex-col items-center justify-between gap-5 sm:flex-row">
                    <a
                        href="{{ route('owner.manage', ['tab' => 'inventory']) }}"
                        wire:navigate
                        title="Click to open Inventory & Expiry Management"
                        class="relative h-44 w-44 shrink-0 cursor-pointer rounded-full transition hover:scale-[1.02]"
                    >
                        <svg viewBox="0 0 100 100" class="h-full w-full -rotate-90">
                            <circle cx="50" cy="50" r="40" fill="none" stroke="#FFFDF5" stroke-width="14" />
                            @if ($freshCount > 0)
                                <circle
                                    cx="50" cy="50" r="40" fill="none"
                                    stroke="#15803D" stroke-width="14"
                                    stroke-dasharray="{{ $freshLen }} {{ $circ }}"
                                    stroke-dashoffset="0"
                                    class="cursor-pointer transition-opacity hover:opacity-80"
                                    @mouseenter="hoverLabel = 'Fresh / Safe'; hoverCount = {{ $freshCount }}"
                                    @mouseleave="hoverLabel = null; hoverCount = null"
                                />
                            @endif
                            @if ($expiringSoonCount > 0)
                                <circle
                                    cx="50" cy="50" r="40" fill="none"
                                    stroke="#FBBF24" stroke-width="14"
                                    stroke-dasharray="{{ $soonLen }} {{ $circ }}"
                                    stroke-dashoffset="{{ $soonOffset }}"
                                    class="cursor-pointer transition-opacity hover:opacity-80"
                                    @mouseenter="hoverLabel = 'Expiring ≤ 3d'; hoverCount = {{ $expiringSoonCount }}"
                                    @mouseleave="hoverLabel = null; hoverCount = null"
                                />
                            @endif
                            @if ($expiredCount > 0)
                                <circle
                                    cx="50" cy="50" r="40" fill="none"
                                    stroke="#DC2626" stroke-width="14"
                                    stroke-dasharray="{{ $expiredLen }} {{ $circ }}"
                                    stroke-dashoffset="{{ $expiredOffset }}"
                                    class="cursor-pointer transition-opacity hover:opacity-80"
                                    @mouseenter="hoverLabel = 'Expired'; hoverCount = {{ $expiredCount }}"
                                    @mouseleave="hoverLabel = null; hoverCount = null"
                                />
                            @endif
                        </svg>
                        <div class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center text-center">
                            <span class="text-2xl font-semibold tabular-nums text-charcoal" x-text="hoverCount !== null ? hoverCount : {{ $totalInventoryCount }}"></span>
                            <span class="max-w-[90px] truncate text-xs font-medium text-charcoal/60" x-text="hoverLabel ?? 'Items'"></span>
                        </div>
                    </a>

                    <div class="w-full flex-1 space-y-2.5 text-xs">
                        <a href="{{ route('owner.manage', ['tab' => 'inventory']) }}" wire:navigate class="flex items-center justify-between rounded-lg border border-sage bg-white px-3 py-2 transition hover:border-pine">
                            <span class="flex items-center gap-2 font-medium text-charcoal">
                                <span class="h-3 w-3 rounded-sm bg-selected"></span> Fresh / Safe
                            </span>
                            <span class="font-semibold tabular-nums text-charcoal">{{ $freshCount }}</span>
                        </a>
                        <a href="{{ route('owner.manage', ['tab' => 'inventory']) }}" wire:navigate class="flex items-center justify-between rounded-lg border border-sage bg-white px-3 py-2 transition hover:border-pine">
                            <span class="flex items-center gap-2 font-medium text-charcoal">
                                <span class="h-3 w-3 rounded-sm bg-amber"></span> Expiring (≤3d)
                            </span>
                            <span class="font-semibold tabular-nums text-charcoal">{{ $expiringSoonCount }}</span>
                        </a>
                        <a href="{{ route('owner.manage', ['tab' => 'inventory']) }}" wire:navigate class="flex items-center justify-between rounded-lg border border-sage bg-white px-3 py-2 transition hover:border-pine">
                            <span class="flex items-center gap-2 font-medium text-charcoal">
                                <span class="h-3 w-3 rounded-sm bg-red-600"></span> Expired
                            </span>
                            <span class="font-semibold tabular-nums text-red-700">{{ $expiredCount }}</span>
                        </a>
                    </div>
                </div>
            </div>

            <!-- Top-Selling Menu Items Bar Chart (clickable -> Menu & Recipes) -->
            <a href="{{ route('owner.manage', ['tab' => 'menu']) }}" wire:navigate class="block rounded-lg border border-sage bg-white p-5 shadow-sm transition hover:border-pine">
                <div class="flex items-center justify-between">
                    <h2 class="text-base font-semibold text-forest">Top-Selling Items (7 Days)</h2>
                    <span class="text-xs font-medium text-pine">Menu →</span>
                </div>
                @if ($topItems->isEmpty())
                    <p class="mt-3 text-xs text-charcoal/55">No confirmed F&B orders in the last 7 days yet.</p>
                @else
                    <div class="mt-3 space-y-3">
                        @foreach ($topItems as $ti)
                            @php $wPct = round(((int) $ti->total_qty / $maxItemQty) * 100); @endphp
                            <div>
                                <div class="flex justify-between text-xs">
                                    <span class="font-medium text-charcoal">{{ $ti->name }}</span>
                                    <span class="tabular-nums text-charcoal/70">{{ (int) $ti->total_qty }} sold · ₱{{ number_format((float) $ti->total_rev, 0) }}</span>
                                </div>
                                <div class="mt-1 h-2 w-full overflow-hidden rounded-full bg-surface">
                                    <div class="h-full rounded-full bg-pine" style="width: {{ $wPct }}%"></div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </a>
        </div>
    </div>

    <!-- LIVE SNAPSHOT: REVENUE MIX + ACTIVE TABLES + RECENT TRANSACTIONS -->
    <div class="mt-6 grid gap-6 lg:grid-cols-3">
        <!-- Today's Revenue Mix (clickable -> Receipts) -->
        <a href="{{ route('cashier.receipts.index') }}" wire:navigate class="block rounded-lg border border-sage bg-white p-5 shadow-sm transition hover:border-pine">
            <div class="flex items-center justify-between">
                <h2 class="text-base font-semibold text-forest">Today's Revenue Mix</h2>
                <span class="text-xs font-medium text-pine">Receipts →</span>
            </div>
            @php
                $grossToday = max(0.01, $todayTableSales + $todayFnbSales);
                $tPct = ($todayTableSales + $todayFnbSales) > 0 ? round(($todayTableSales / $grossToday) * 100) : 0;
                $fPct = ($todayTableSales + $todayFnbSales) > 0 ? (100 - $tPct) : 0;
            @endphp

            <div class="mt-3">
                <div class="flex justify-between text-xs font-medium tabular-nums">
                    <span>Billiards ({{ $tPct }}%) · ₱{{ number_format($todayTableSales, 2) }}</span>
                    <span>F&amp;B ({{ $fPct }}%) · ₱{{ number_format($todayFnbSales, 2) }}</span>
                </div>
                <div class="mt-1.5 flex h-3 w-full overflow-hidden rounded-full border border-sage bg-surface">
                    <div class="bg-forest" style="width: {{ $tPct }}%"></div>
                    <div class="bg-lime" style="width: {{ $fPct }}%"></div>
                </div>
            </div>

            <div class="mt-4 grid grid-cols-2 gap-2 text-xs tabular-nums">
                @foreach ($byMethod as $m)
                    <div class="rounded-lg border border-sage bg-surface/60 px-3 py-2">
                        <div class="text-[11px] text-charcoal/60">{{ $m['label'] }}</div>
                        <div class="font-semibold text-charcoal">₱{{ number_format($m['total'], 2) }}</div>
                    </div>
                @endforeach
            </div>
        </a>
        <div class="rounded-lg border border-sage bg-white p-5 shadow-sm">
            <div class="flex items-center justify-between">
                <h2 class="text-base font-semibold text-forest">Active Table Sessions</h2>
                <a href="{{ route('cashier.pos') }}" wire:navigate class="text-xs font-medium text-pine hover:underline">Open POS →</a>
            </div>
            @if ($activeSessions->isEmpty())
                <p class="mt-3 text-xs text-charcoal/55">All 5 billiard tables are currently vacant.</p>
            @else
                <div class="mt-3 divide-y divide-sage text-xs">
                    @foreach ($activeSessions as $sess)
                        @php $currSeg = $sess->segments->whereNull('ended_at')->first(); @endphp
                        <div class="flex items-center justify-between py-2.5">
                            <div>
                                <span class="font-semibold text-forest">{{ $currSeg?->table?->name }}</span>
                                <span class="ml-1.5 text-charcoal">{{ $sess->customer_name }}</span>
                            </div>
                            <span class="tabular-nums text-charcoal/65">Started {{ $sess->started_at->format('g:i A') }}</span>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>

        <div class="rounded-lg border border-sage bg-white p-5 shadow-sm">
            <div class="flex items-center justify-between">
                <h2 class="text-base font-semibold text-forest">Recent Official Receipts</h2>
                <a href="{{ route('cashier.receipts.index') }}" wire:navigate class="text-xs font-medium text-pine hover:underline">View All →</a>
            </div>
            @if ($recentReceipts->isEmpty())
                <p class="mt-3 text-xs text-charcoal/55">No official receipts issued yet.</p>
            @else
                <div class="mt-3 divide-y divide-sage text-xs">
                    @foreach ($recentReceipts as $rc)
                        <div class="flex items-center justify-between py-2.5 tabular-nums">
                            <div>
                                <span class="font-semibold text-forest">{{ $rc->receipt_no }}</span>
                                <span class="ml-1.5 text-charcoal">{{ $rc->customer_name }}</span>
                            </div>
                            <span class="font-semibold text-charcoal">₱{{ number_format((float) $rc->total_due, 2) }} · {{ $rc->payment_method->label() }}</span>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </div>
</div>
