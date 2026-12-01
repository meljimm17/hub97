@php
    use App\Enums\TabStatus;
    use App\Enums\WaitingListStatus;
    use App\Support\Shift;
    use Illuminate\Support\Facades\DB;

    $todayShift = Shift::today()->toDateString();

    // Single combined query instead of 4 separate network round-trips to Supabase.
    $counts = DB::selectOne(
        'SELECT
            (SELECT COUNT(*) FROM session_segments WHERE ended_at IS NULL) AS active_tables,
            (SELECT COUNT(*) FROM tabs WHERE status = ?) AS open_tabs,
            (SELECT COUNT(*) FROM waiting_list_entries WHERE shift_date = ? AND status = ?) AS waiting_count,
            (SELECT COUNT(*) FROM receipts WHERE shift_date = ?) AS receipts_count',
        [TabStatus::Open->value, $todayShift, WaitingListStatus::Waiting->value, $todayShift]
    );

    $activeTablesCount = (int) ($counts->active_tables ?? 0);
    $openTabsCount = (int) ($counts->open_tabs ?? 0);
    $waitingCount = (int) ($counts->waiting_count ?? 0);
    $receiptsCount = (int) ($counts->receipts_count ?? 0);

    $tabs = [
        [
            'label' => 'Tables & POS',
            'route' => 'cashier.pos',
            'active' => request()->routeIs('cashier.pos'),
            'badge' => $activeTablesCount.'/5 live · '.$openTabsCount.' open',
        ],
        [
            'label' => 'Time Matrix & Waiting List',
            'route' => 'cashier.matrix',
            'active' => request()->routeIs('cashier.matrix'),
            'badge' => $waitingCount > 0 ? $waitingCount.' waiting' : '3 PM – 1 AM',
        ],
        [
            'label' => 'Live Stock',
            'route' => 'cashier.stock',
            'active' => request()->routeIs('cashier.stock'),
            'badge' => 'Bar & Kitchen',
        ],
        [
            'label' => 'Official Receipts',
            'route' => 'cashier.receipts.index',
            'active' => request()->routeIs('cashier.receipts.*'),
            'badge' => (string) $receiptsCount,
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
                        'inline-flex items-center gap-2 whitespace-nowrap rounded-lg px-3.5 py-2 text-sm font-medium transition',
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

        <div class="hidden items-center gap-2 text-xs text-charcoal/60 lg:flex">
            <span class="inline-block h-2 w-2 rounded-full bg-lime"></span>
            <span>Live sync active</span>
        </div>
    </div>
</div>
