@php
    use App\Enums\ReservationStatus;
    use Illuminate\Support\Facades\DB;

    $counts = DB::selectOne(
        'SELECT
            (SELECT COUNT(*) FROM reservations WHERE status = ?) AS pending_res,
            (SELECT COUNT(*) FROM inventory_items WHERE stock_qty <= min_qty) AS low_stock',
        [ReservationStatus::PendingVerification->value]
    );

    $pendingCount = (int) ($counts->pending_res ?? 0);
    $lowCount = (int) ($counts->low_stock ?? 0);

    $tabs = [
        [
            'label' => 'Dashboard & 1 AM Closing',
            'route' => 'owner.dashboard',
            'active' => request()->routeIs('owner.dashboard'),
            'badge' => $lowCount > 0 ? $lowCount.' low stock' : 'Report',
        ],
        [
            'label' => 'Reservation Verification',
            'route' => 'owner.reservations',
            'active' => request()->routeIs('owner.reservations*'),
            'badge' => $pendingCount > 0 ? $pendingCount.' pending' : '0 pending',
        ],
        [
            'label' => 'Management & Recipes',
            'route' => 'owner.manage',
            'active' => request()->routeIs('owner.manage'),
            'badge' => 'CRUD',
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
    </div>
</div>
