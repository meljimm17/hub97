@php
    use App\Enums\SessionStatus;
    use App\Enums\TabStatus;
    use App\Enums\WaitingListStatus;
    use App\Models\Receipt;
    use App\Models\SessionSegment;
    use App\Models\Tab;
    use App\Models\WaitingListEntry;
    use App\Support\Shift;

    $todayShift = Shift::today()->toDateString();
    $activeTablesCount = SessionSegment::query()->whereNull('ended_at')->count();
    $openTabsCount = Tab::query()->where('status', TabStatus::Open->value)->count();
    $waitingCount = WaitingListEntry::query()
        ->whereDate('shift_date', $todayShift)
        ->where('status', WaitingListStatus::Waiting->value)
        ->count();
    $receiptsCount = Receipt::query()->whereDate('shift_date', $todayShift)->count();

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
                    wire:navigate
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
            <span>Auto-syncing every 5s</span>
        </div>
    </div>
</div>
