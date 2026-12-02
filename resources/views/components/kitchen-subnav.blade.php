@php
    use App\Enums\KitchenStatus;
    use App\Enums\OrderStatus;
    use App\Enums\Station;
    use App\Support\Shift;
    use Illuminate\Support\Facades\DB;

    $todayShift = Shift::today()->toDateString();

    $counts = DB::selectOne(
        'SELECT
            (SELECT COUNT(*)
                FROM order_items oi
                INNER JOIN orders o ON o.id = oi.order_id
                INNER JOIN tabs t ON t.id = o.tab_id
                WHERE t.shift_date = ? AND o.status = ? AND oi.station = ? AND oi.kitchen_status = ?) AS preparing_count,
            (SELECT COUNT(*)
                FROM inventory_items
                WHERE station = ? AND stock_qty <= min_qty) AS low_kitchen_count',
        [$todayShift, OrderStatus::Confirmed->value, Station::Kitchen->value, KitchenStatus::Preparing->value, Station::Kitchen->value]
    );

    $preparingCount = (int) ($counts->preparing_count ?? 0);
    $lowKitchenCount = (int) ($counts->low_kitchen_count ?? 0);

    $tabs = [
        [
            'label' => 'Order Display Queue',
            'route' => 'kitchen.display',
            'active' => request()->routeIs('kitchen.display'),
            'badge' => $preparingCount > 0 ? $preparingCount.' preparing' : 'All clear',
        ],
        [
            'label' => 'Kitchen Stock & Receiving',
            'route' => 'kitchen.stock',
            'active' => request()->routeIs('kitchen.stock'),
            'badge' => $lowKitchenCount > 0 ? $lowKitchenCount.' low stock' : 'Stocked',
        ],
    ];
@endphp

<div class="no-print border-b border-sage bg-surface/70">
    <div class="mx-auto flex max-w-7xl items-center justify-between gap-4 overflow-x-auto px-4 py-2.5 sm:px-6 lg:px-8">
        <div class="flex items-center gap-1.5">
            @foreach ($tabs as $tab)
                <a
                    href="{{ route($tab['route']) }}"
                    wire:navigate.hover
                    @class([
                        'touch-manipulation inline-flex items-center gap-2 whitespace-nowrap rounded-lg px-3.5 py-2 text-sm font-medium transition',
                        'bg-forest text-white shadow-sm' => $tab['active'],
                        'bg-white/70 text-charcoal/80 border border-sage hover:bg-white hover:text-forest' => ! $tab['active'],
                    ])
                >
                    <span>{{ $tab['label'] }}</span>
                    <span @class([
                        'rounded-md px-1.5 py-0.5 text-[11px] font-semibold tabular-nums',
                        'bg-white/20 text-white' => $tab['active'],
                        'bg-surface text-charcoal/70' => ! $tab['active'],
                    ])>{{ $tab['badge'] }}</span>
                </a>
            @endforeach
        </div>

        <div class="hidden items-center gap-2 text-xs text-charcoal/60 md:flex">
            <span class="inline-block h-2 w-2 rounded-full bg-lime"></span>
            <span>Auto-detected menu availability (no manual toggle)</span>
        </div>
    </div>
</div>
