<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReservationStatus;
use App\Enums\SessionStatus;
use App\Enums\Station;
use App\Enums\TabStatus;
use App\Models\BilliardTable;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\ReservationSlot;
use App\Models\Tab;
use App\Models\TableSession;
use App\Services\BillingService;
use App\Services\PosOrderService;
use App\Services\TableMatrixService;
use App\Services\TableSessionService;
use App\Support\Shift;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

new class extends Component
{
    public ?int $selectedCategoryId = null;

    public string $menuSearch = '';

    public ?int $selectedTabId = null;

    /**
     * Draft round lines keyed by menu_item_id: [menuItemId => ['quantity' => int, 'notes' => string]]
     *
     * @var array<int, array{quantity: int, notes: string}>
     */
    public array $cart = [];

    // Start Walk-In modal state
    public ?int $walkInTableId = null;

    public string $walkInCustomerName = '';

    public string $walkInNotes = '';

    // Transfer Table modal state
    public ?int $transferSessionId = null;

    public ?int $transferDestinationTableId = null;

    // Counter Tab modal state
    public bool $showCounterTabModal = false;

    public string $counterCustomerName = '';

    // Void Round state
    public ?int $voidingOrderId = null;

    public string $voidReason = '';

    // Checkout modal state
    public bool $showCheckoutModal = false;

    public string $paymentMethod = 'cash';

    public string $amountTendered = '';

    public string $paymentReference = '';

    public ?string $flashBanner = null;

    public function mount(): void
    {
        $firstOpenTab = Tab::query()
            ->where('status', TabStatus::Open->value)
            ->latest('id')
            ->first();

        $this->selectedTabId = $firstOpenTab?->id;
    }

    public function selectCategory(?int $categoryId = null): void
    {
        $this->selectedCategoryId = $categoryId;
    }

    public function selectTab(int $tabId): void
    {
        if ($this->selectedTabId !== $tabId) {
            $this->selectedTabId = $tabId;
            $this->cart = [];
            $this->voidingOrderId = null;
            $this->resetErrorBag();
        }
    }

    public function openWalkInModal(int $tableId): void
    {
        $table = BilliardTable::query()->findOrFail($tableId);
        $this->walkInTableId = $table->id;
        $this->walkInCustomerName = "{$table->name} Guest";
        $this->walkInNotes = '';
        $this->resetErrorBag();
    }

    public function closeWalkInModal(): void
    {
        $this->walkInTableId = null;
        $this->walkInCustomerName = '';
        $this->walkInNotes = '';
    }

    public function startWalkIn(TableSessionService $sessionService): void
    {
        if ($this->walkInTableId === null) {
            return;
        }

        $table = BilliardTable::query()->findOrFail($this->walkInTableId);
        $session = $sessionService->startSession(
            table: $table,
            staff: auth()->user(),
            customerName: $this->walkInCustomerName,
            notes: $this->walkInNotes !== '' ? $this->walkInNotes : null,
        );

        $this->selectedTabId = $session->tab?->id;
        $this->cart = [];
        $this->closeWalkInModal();
        $this->flashBanner = "Started live timer on {$table->name} ({$session->customer_name}).";
    }

    public function checkInReservation(int $reservationId, int $tableId, TableSessionService $sessionService): void
    {
        $reservation = Reservation::query()->findOrFail($reservationId);
        $table = BilliardTable::query()->findOrFail($tableId);

        $session = $sessionService->startSession(
            table: $table,
            staff: auth()->user(),
            customerName: $reservation->customer_name,
            reservation: $reservation,
        );

        $this->selectedTabId = $session->tab?->id;
        $this->cart = [];
        $this->flashBanner = "Checked in {$reservation->code} ({$reservation->customer_name}) on {$table->name}.";
    }

    public function openTransferModal(int $sessionId): void
    {
        $this->transferSessionId = $sessionId;
        $this->transferDestinationTableId = null;
        $this->resetErrorBag();
    }

    public function closeTransferModal(): void
    {
        $this->transferSessionId = null;
        $this->transferDestinationTableId = null;
    }

    public function confirmTransfer(TableSessionService $sessionService): void
    {
        if ($this->transferSessionId === null || $this->transferDestinationTableId === null) {
            throw ValidationException::withMessages([
                'destination_table_id' => 'Select a vacant destination table.',
            ]);
        }

        $session = TableSession::query()->findOrFail($this->transferSessionId);
        $destination = BilliardTable::query()->findOrFail($this->transferDestinationTableId);

        $updated = $sessionService->transferTable($session, $destination, auth()->user());
        $this->selectedTabId = $updated->tab?->id ?? $this->selectedTabId;
        $this->closeTransferModal();
        $this->flashBanner = "Transferred {$updated->customer_name} to {$destination->name} (new segment opened).";
    }

    public function stopTimer(int $sessionId, TableSessionService $sessionService): void
    {
        $session = TableSession::query()->findOrFail($sessionId);
        $stopped = $sessionService->stopSession($session, auth()->user());
        $this->selectedTabId = $stopped->tab?->id ?? $this->selectedTabId;
        $this->flashBanner = "Stopped timer for {$stopped->customer_name}. Ready for checkout.";
    }

    public function openCounterModal(): void
    {
        $this->showCounterTabModal = true;
        $this->counterCustomerName = '';
        $this->resetErrorBag();
    }

    public function createCounterTab(PosOrderService $posService): void
    {
        $tab = $posService->openCounterTab($this->counterCustomerName, auth()->user());
        $this->selectedTabId = $tab->id;
        $this->cart = [];
        $this->showCounterTabModal = false;
        $this->counterCustomerName = '';
        $this->flashBanner = "Opened Counter Tab {$tab->code} ({$tab->customer_name}).";
    }

    public function addToCart(int $menuItemId): void
    {
        $this->resetErrorBag('cart');

        if ($this->selectedTabId === null) {
            $firstTab = Tab::query()->where('status', TabStatus::Open->value)->latest('id')->first();
            if ($firstTab === null) {
                $this->showCounterTabModal = true;
                throw ValidationException::withMessages([
                    'cart' => 'Start a table timer or open a Counter Tab first before adding F&B items.',
                ]);
            }
            $this->selectedTabId = $firstTab->id;
        }

        $menuItem = MenuItem::query()->with('menuIngredients.inventoryItem')->findOrFail($menuItemId);

        if ($menuItem->isSoldOut()) {
            throw ValidationException::withMessages([
                'cart' => "{$menuItem->name} is currently Sold Out.",
            ]);
        }

        $currentQty = $this->cart[$menuItemId]['quantity'] ?? 0;
        $maxServings = $menuItem->availableServings();

        if ($maxServings !== null && ($currentQty + 1) > $maxServings) {
            throw ValidationException::withMessages([
                'cart' => "Only {$maxServings} serving(s) of {$menuItem->name} available in stock.",
            ]);
        }

        $this->cart[$menuItemId] = [
            'quantity' => $currentQty + 1,
            'notes' => $this->cart[$menuItemId]['notes'] ?? '',
        ];
    }

    public function incrementCartItem(int $menuItemId): void
    {
        $this->addToCart($menuItemId);
    }

    public function decrementCartItem(int $menuItemId): void
    {
        if (! isset($this->cart[$menuItemId])) {
            return;
        }

        $next = $this->cart[$menuItemId]['quantity'] - 1;
        if ($next <= 0) {
            unset($this->cart[$menuItemId]);
        } else {
            $this->cart[$menuItemId]['quantity'] = $next;
        }
    }

    public function clearCart(): void
    {
        $this->cart = [];
        $this->resetErrorBag('cart');
    }

    public function confirmDraftRound(PosOrderService $posService): void
    {
        if ($this->selectedTabId === null) {
            throw ValidationException::withMessages(['cart' => 'Select or open a tab first.']);
        }

        $tab = Tab::query()->findOrFail($this->selectedTabId);
        $lines = [];

        foreach ($this->cart as $menuItemId => $entry) {
            $lines[] = [
                'menu_item_id' => (int) $menuItemId,
                'quantity' => (int) $entry['quantity'],
                'notes' => $entry['notes'] ?? null,
            ];
        }

        $order = $posService->confirmRound($tab, $lines, auth()->user());
        $this->cart = [];
        $this->flashBanner = "Confirmed Round #{$order->round_no} on {$tab->customer_name} (stock deducted).";
    }

    public function promptVoidOrder(int $orderId): void
    {
        $this->voidingOrderId = $orderId;
        $this->voidReason = '';
        $this->resetErrorBag('void_reason');
    }

    public function cancelVoidPrompt(): void
    {
        $this->voidingOrderId = null;
        $this->voidReason = '';
    }

    public function confirmVoidOrder(PosOrderService $posService): void
    {
        if ($this->voidingOrderId === null) {
            return;
        }

        $order = Order::query()->with('tab')->findOrFail($this->voidingOrderId);
        $posService->voidOrder($order, auth()->user(), $this->voidReason);
        $roundNo = $order->round_no;
        $this->cancelVoidPrompt();
        $this->flashBanner = "Voided Round #{$roundNo} and restored ingredient stock.";
    }

    public function openCheckoutForTab(int $tabId, BillingService $billingService): void
    {
        $this->selectTab($tabId);
        $tab = Tab::query()->findOrFail($tabId);
        $preview = $billingService->preview($tab);

        $this->paymentMethod = PaymentMethod::Cash->value;
        $this->amountTendered = number_format($preview['total_due'], 2, '.', '');
        $this->paymentReference = '';
        $this->showCheckoutModal = true;
        $this->resetErrorBag();
    }

    public function setQuickCash(float $amount): void
    {
        $this->paymentMethod = PaymentMethod::Cash->value;
        $this->amountTendered = number_format($amount, 2, '.', '');
    }

    public function completeCheckout(BillingService $billingService): void
    {
        if ($this->selectedTabId === null) {
            return;
        }

        $tab = Tab::query()->findOrFail($this->selectedTabId);
        $method = PaymentMethod::from($this->paymentMethod);

        $receipt = $billingService->checkout(
            tab: $tab,
            paymentMethod: $method,
            amountTendered: (float) $this->amountTendered,
            paymentReference: $this->paymentReference,
            cashier: auth()->user(),
        );

        $this->showCheckoutModal = false;
        $this->cart = [];
        $this->selectedTabId = Tab::query()->where('status', TabStatus::Open->value)->latest('id')->value('id');

        $this->redirect(route('cashier.receipts.show', $receipt), navigate: true);
    }

    /**
     * @return array<string, mixed>
     */
    public function with(TableMatrixService $matrixService, BillingService $billingService): array
    {
        $matrixService->releaseExpiredHolds();
        $shiftDate = Shift::today();
        $currentSlotHour = $matrixService->currentSlotHour();

        $tables = BilliardTable::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->with(['activeSegment.session.segments.table', 'activeSegment.session.tab.orders.items', 'activeSegment.session.reservation'])
            ->get();

        // Check stopped-unbilled sessions so Cashier never loses track of them
        $stoppedSessions = TableSession::query()
            ->where('status', SessionStatus::Stopped->value)
            ->with(['segments.table', 'tab.orders.items', 'reservation'])
            ->latest('ended_at')
            ->get();

        // Reservations for current slot hour (for 1-click check-in badge on vacant tables)
        $currentSlotReservations = $currentSlotHour === null
            ? collect()
            : ReservationSlot::query()
                ->with('reservation.session')
                ->whereDate('shift_date', $shiftDate->toDateString())
                ->where('slot_hour', $currentSlotHour)
                ->whereNull('released_at')
                ->get()
                ->keyBy('billiard_table_id');

        $categories = MenuCategory::query()->orderBy('sort_order')->get();

        $menuItems = MenuItem::query()
            ->with(['category', 'menuIngredients.inventoryItem'])
            ->where('is_active', true)
            ->when($this->selectedCategoryId !== null, fn ($q) => $q->where('menu_category_id', $this->selectedCategoryId))
            ->when(trim($this->menuSearch) !== '', function ($q) {
                $term = '%'.trim($this->menuSearch).'%';
                $q->where(function ($sub) use ($term) {
                    $sub->where('name', 'like', $term)
                        ->orWhere('description', 'like', $term);
                });
            })
            ->orderBy('menu_category_id')
            ->orderBy('sort_order')
            ->get();

        $openTabs = Tab::query()
            ->where('status', TabStatus::Open->value)
            ->with(['tableSession.segments.table', 'tableSession.reservation', 'orders.items'])
            ->orderByRaw("CASE WHEN type = 'table' THEN 0 ELSE 1 END")
            ->latest('id')
            ->get();

        $selectedTab = $this->selectedTabId
            ? $openTabs->firstWhere('id', $this->selectedTabId)
            : $openTabs->first();

        if ($selectedTab !== null && $this->selectedTabId !== $selectedTab->id) {
            $this->selectedTabId = $selectedTab->id;
        }

        $cartItems = [];
        $cartSubtotal = 0.0;
        if ($this->cart !== []) {
            $cartLookup = MenuItem::query()->whereIn('id', array_keys($this->cart))->get()->keyBy('id');
            foreach ($this->cart as $itemId => $entry) {
                $mi = $cartLookup->get($itemId);
                if ($mi !== null) {
                    $lineTotal = round((float) $mi->price * $entry['quantity'], 2);
                    $cartSubtotal += $lineTotal;
                    $cartItems[] = [
                        'id' => $mi->id,
                        'name' => $mi->name,
                        'unit_price' => (float) $mi->price,
                        'quantity' => $entry['quantity'],
                        'line_total' => $lineTotal,
                        'notes' => $entry['notes'] ?? '',
                    ];
                }
            }
        }

        $billingPreview = $selectedTab ? $billingService->preview($selectedTab) : null;

        $vacantTables = $tables->filter(fn (BilliardTable $t) => $t->activeSegment === null)->values();

        return [
            'shiftDate' => $shiftDate,
            'currentSlotHour' => $currentSlotHour,
            'tables' => $tables,
            'vacantTables' => $vacantTables,
            'stoppedSessions' => $stoppedSessions,
            'currentSlotReservations' => $currentSlotReservations,
            'categories' => $categories,
            'menuItems' => $menuItems,
            'openTabs' => $openTabs,
            'selectedTab' => $selectedTab,
            'cartItems' => $cartItems,
            'cartSubtotal' => round($cartSubtotal, 2),
            'billingPreview' => $billingPreview,
        ];
    }
}; ?>

<div
    wire:poll.5s
    x-data="{
        nowUnix: Math.floor(Date.now() / 1000),
        init() {
            setInterval(() => { this.nowUnix = Math.floor(Date.now() / 1000) }, 1000);
        },
        formatDuration(startUnix) {
            const diff = Math.max(0, this.nowUnix - startUnix);
            const hrs = String(Math.floor(diff / 3600)).padStart(2, '0');
            const mins = String(Math.floor((diff % 3600) / 60)).padStart(2, '0');
            const secs = String(diff % 60).padStart(2, '0');
            return `${hrs}:${mins}:${secs}`;
        },
        formatLiveAmount(startUnix, hourlyRate, closedAmount) {
            const diff = Math.max(0, this.nowUnix - startUnix);
            const mins = diff === 0 ? 0 : Math.ceil(diff / 60);
            const segAmt = Math.round(mins * (hourlyRate / 60) * 100) / 100;
            const total = (closedAmount + segAmt).toFixed(2);
            return '₱' + Number(total).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }
    }"
    class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8"
>
    @if ($flashBanner)
        <div class="mb-5 flex items-center justify-between gap-4 rounded-lg border border-pine/30 bg-white px-4 py-3 text-sm text-forest shadow-sm">
            <div class="flex items-center gap-2.5">
                <span class="inline-block h-2.5 w-2.5 rounded-full bg-selected"></span>
                <span class="font-medium">{{ $flashBanner }}</span>
            </div>
            <button type="button" wire:click="$set('flashBanner', null)" class="text-xs font-medium text-charcoal/50 hover:text-charcoal">Dismiss</button>
        </div>
    @endif

    @error('table')
        <div class="mb-5 rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>
    @enderror

    <!-- SECTION 1: LIVE 5-TABLE FLOOR DECK -->
    <section>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="text-lg font-semibold tracking-tight text-forest">Billiard Floor — Live Timers</h1>
                <p class="text-xs text-charcoal/60">
                    Per-minute prorating (`minutes × rate / 60`) · Zero segment erasures on table transfer
                </p>
            </div>
            <div class="flex items-center gap-2">
                <a href="{{ route('cashier.matrix') }}" wire:navigate class="inline-flex items-center gap-1.5 rounded-lg border border-sage bg-white px-3 py-1.5 text-xs font-medium text-charcoal shadow-sm transition hover:border-pine hover:text-forest">
                    View Full 3 PM – 1 AM Matrix & Queue →
                </a>
            </div>
        </div>

        <div class="mt-3.5 grid gap-3.5 sm:grid-cols-2 lg:grid-cols-5">
            @foreach ($tables as $table)
                @php
                    $activeSeg = $table->activeSegment;
                    $activeSession = $activeSeg?->session;
                    $slotRes = $currentSlotReservations->get($table->id)?->reservation;
                    $closedSegsTotal = 0.0;
                    if ($activeSession) {
                        foreach ($activeSession->segments as $seg) {
                            if ($seg->ended_at !== null) {
                                $closedSegsTotal += (float) $seg->amount;
                            }
                        }
                    }
                    $fnbSub = $activeSession?->tab?->fnbSubtotal() ?? 0.0;
                @endphp

                <div @class([
                    'flex flex-col justify-between rounded-lg border p-4 transition',
                    'border-forest bg-white shadow-sm ring-1 ring-forest/10' => $activeSession !== null,
                    'border-sage bg-white shadow-sm' => $activeSession === null,
                ])>
                    <div>
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <div class="flex items-center gap-1.5">
                                    <span class="text-sm font-semibold text-charcoal">{{ $table->name }}</span>
                                    <span @class([
                                        'rounded px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide',
                                        'bg-amber/25 text-charcoal' => $table->type->value === 'vip',
                                        'bg-surface text-charcoal/70' => $table->type->value === 'standard',
                                    ])>{{ $table->type->label() }}</span>
                                </div>
                                <div class="mt-0.5 text-xs tabular-nums text-charcoal/60">₱{{ number_format((float) $table->hourly_rate, 2) }}/hr</div>
                            </div>

                            @if ($activeSession)
                                <span class="inline-flex items-center gap-1 rounded-full bg-forest px-2 py-0.5 text-[11px] font-medium text-white">
                                    <span class="h-1.5 w-1.5 rounded-full bg-lime"></span>
                                    Playing
                                </span>
                            @elseif ($slotRes)
                                <span class="inline-flex items-center gap-1 rounded-full border border-sage bg-surface px-2 py-0.5 text-[11px] font-medium text-forest">
                                    Reserved
                                </span>
                            @else
                                <span class="inline-flex items-center gap-1 rounded-full border border-sage bg-canvas px-2 py-0.5 text-[11px] font-medium text-charcoal/65">
                                    <span class="h-1.5 w-1.5 rounded-full bg-lime"></span>
                                    Vacant
                                </span>
                            @endif
                        </div>

                        @if ($activeSession && $activeSeg)
                            <div class="mt-3 rounded-lg border border-sage bg-surface/60 px-3 py-2.5">
                                <div class="truncate text-xs font-medium text-charcoal">{{ $activeSession->customer_name }}</div>
                                @if ($activeSession->reservation)
                                    <div class="text-[11px] font-medium text-pine">{{ $activeSession->reservation->code }}</div>
                                @endif

                                <div
                                    class="mt-1.5 text-2xl font-semibold tracking-tight tabular-nums text-forest"
                                    x-text="formatDuration({{ $activeSeg->started_at->timestamp }})"
                                >00:00:00</div>

                                <div class="mt-1 flex items-baseline justify-between text-xs">
                                    <span class="text-charcoal/60">Table fee</span>
                                    <span
                                        class="font-semibold tabular-nums text-charcoal"
                                        x-text="formatLiveAmount({{ $activeSeg->started_at->timestamp }}, {{ (float) $activeSeg->hourly_rate }}, {{ round($closedSegsTotal, 2) }})"
                                    >₱0.00</span>
                                </div>

                                @if ($fnbSub > 0)
                                    <div class="mt-0.5 flex items-baseline justify-between text-xs">
                                        <span class="text-charcoal/60">F&B tab</span>
                                        <span class="font-medium tabular-nums text-charcoal">₱{{ number_format($fnbSub, 2) }}</span>
                                    </div>
                                @endif

                                @if ($activeSession->segments->count() > 1)
                                    <div class="mt-2 border-t border-sage pt-1.5 text-[11px] text-charcoal/65">
                                        {{ $activeSession->segments->count() }} segments (transferred)
                                    </div>
                                @endif
                            </div>
                        @elseif ($slotRes)
                            <div class="mt-3 rounded-lg border border-sage bg-surface/70 p-2.5 text-xs">
                                <div class="font-semibold text-forest">{{ $slotRes->code }}</div>
                                <div class="truncate text-charcoal/80">{{ $slotRes->customer_name }}</div>
                                <div class="mt-0.5 text-[11px] text-charcoal/60">{{ $slotRes->status->label() }}</div>
                            </div>
                        @else
                            <div class="mt-4 py-4 text-center text-xs text-charcoal/45">
                                Ready for walk-in play
                            </div>
                        @endif
                    </div>

                    <div class="mt-3 space-y-1.5">
                        @if ($activeSession)
                            <div class="grid grid-cols-2 gap-1.5">
                                @if ($activeSession->tab)
                                    <button
                                        type="button"
                                        wire:click="selectTab({{ $activeSession->tab->id }})"
                                        @class([
                                            'rounded-lg border px-2.5 py-1.5 text-xs font-medium transition',
                                            'border-forest bg-forest text-white' => $selectedTabId === $activeSession->tab->id,
                                            'border-sage bg-surface text-charcoal hover:border-pine' => $selectedTabId !== $activeSession->tab->id,
                                        ])
                                    >
                                        F&B Tab
                                    </button>
                                @endif

                                <button
                                    type="button"
                                    wire:click="openTransferModal({{ $activeSession->id }})"
                                    class="rounded-lg border border-sage bg-white px-2.5 py-1.5 text-xs font-medium text-charcoal transition hover:border-pine hover:text-forest"
                                >
                                    Transfer
                                </button>
                            </div>

                            <div class="grid grid-cols-2 gap-1.5">
                                <button
                                    type="button"
                                    wire:click="stopTimer({{ $activeSession->id }})"
                                    class="rounded-lg border border-sage bg-white px-2.5 py-1.5 text-xs font-medium text-charcoal/80 transition hover:border-amber hover:bg-amber/15"
                                >
                                    Stop Timer
                                </button>

                                @if ($activeSession->tab)
                                    <button
                                        type="button"
                                        wire:click="openCheckoutForTab({{ $activeSession->tab->id }})"
                                        class="rounded-lg bg-pine px-2.5 py-1.5 text-xs font-medium text-white transition hover:bg-forest"
                                    >
                                        Checkout
                                    </button>
                                @endif
                            </div>
                        @elseif ($slotRes && $slotRes->status === ReservationStatus::Confirmed && $slotRes->session === null)
                            <button
                                type="button"
                                wire:click="checkInReservation({{ $slotRes->id }}, {{ $table->id }})"
                                class="w-full rounded-lg bg-forest px-3 py-2 text-xs font-medium text-white transition hover:bg-pine"
                            >
                                Check In & Start Timer
                            </button>
                        @elseif ($slotRes)
                            <div class="rounded-lg border border-sage bg-canvas px-2.5 py-1.5 text-center text-[11px] text-charcoal/60">
                                Locked for current slot
                            </div>
                        @else
                            <button
                                type="button"
                                wire:click="openWalkInModal({{ $table->id }})"
                                class="w-full rounded-lg bg-forest px-3 py-2 text-xs font-medium text-white shadow-sm transition hover:bg-pine"
                            >
                                + Start Walk-In
                            </button>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>

        @if ($stoppedSessions->isNotEmpty())
            <div class="mt-4 rounded-lg border border-amber bg-amber/15 p-3.5">
                <div class="text-xs font-semibold uppercase tracking-wide text-charcoal">Stopped Sessions Awaiting Settlement</div>
                <div class="mt-2 flex flex-wrap gap-2">
                    @foreach ($stoppedSessions as $stopped)
                        @if ($stopped->tab && $stopped->tab->status === TabStatus::Open)
                            <div class="flex items-center gap-3 rounded-lg border border-sage bg-white px-3 py-2 text-xs shadow-sm">
                                <div>
                                    <span class="font-semibold text-charcoal">{{ $stopped->customer_name }}</span>
                                    <span class="ml-1.5 tabular-nums text-charcoal/65">
                                        Table ₱{{ number_format($stopped->runningTableSubtotal(), 2) }}
                                        + F&B ₱{{ number_format($stopped->tab->fnbSubtotal(), 2) }}
                                    </span>
                                </div>
                                <button
                                    type="button"
                                    wire:click="openCheckoutForTab({{ $stopped->tab->id }})"
                                    class="rounded-md bg-forest px-2.5 py-1 text-xs font-medium text-white hover:bg-pine"
                                >
                                    Settle Bill
                                </button>
                            </div>
                        @endif
                    @endforeach
                </div>
            </div>
        @endif
    </section>

    <!-- SECTION 2: SPLIT-SCREEN F&B POS + UNIFIED OPEN TAB -->
    <section class="mt-8 grid items-start gap-6 lg:grid-cols-12">
        <!-- LEFT: MENU & LIVE STOCK AVAILABILITY -->
        <div class="lg:col-span-7">
            <div class="rounded-lg border border-sage bg-surface p-4 sm:p-5">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h2 class="text-base font-semibold text-forest">Food, Café & Bar Menu</h2>
                        <p class="text-xs text-charcoal/60">Auto Sold-Out from kitchen stock · Live bottle/can counts on bar drinks</p>
                    </div>

                    <div class="w-full sm:w-60">
                        <input
                            type="search"
                            wire:model.live.debounce.200ms="menuSearch"
                            placeholder="Search menu..."
                            class="w-full rounded-lg border-sage bg-white px-3 py-1.5 text-sm text-charcoal placeholder:text-charcoal/40 focus:border-pine focus:ring-pine"
                        >
                    </div>
                </div>

                <!-- Category Filter Pills -->
                <div class="mt-3.5 flex gap-1.5 overflow-x-auto pb-1">
                    <button
                        type="button"
                        wire:click="selectCategory(null)"
                        @class([
                            'whitespace-nowrap rounded-lg px-3 py-1.5 text-xs font-medium transition',
                            'bg-forest text-white shadow-sm' => $selectedCategoryId === null,
                            'border border-sage bg-white text-charcoal/80 hover:border-pine' => $selectedCategoryId !== null,
                        ])
                    >
                        All Items
                    </button>
                    @foreach ($categories as $category)
                        <button
                            type="button"
                            wire:click="selectCategory({{ $category->id }})"
                            @class([
                                'whitespace-nowrap rounded-lg px-3 py-1.5 text-xs font-medium transition',
                                'bg-forest text-white shadow-sm' => $selectedCategoryId === $category->id,
                                'border border-sage bg-white text-charcoal/80 hover:border-pine' => $selectedCategoryId !== $category->id,
                            ])
                        >
                            {{ $category->name }}
                        </button>
                    @endforeach
                </div>

                @error('cart')
                    <div class="mt-3 rounded-lg border border-red-300 bg-red-50 px-3.5 py-2.5 text-xs font-medium text-red-800">
                        {{ $message }}
                    </div>
                @enderror

                <!-- Menu Grid -->
                <div class="mt-4 grid gap-3 sm:grid-cols-2">
                    @forelse ($menuItems as $item)
                        @php
                            $soldOut = $item->isSoldOut();
                            $servings = $item->availableServings();
                            $isBar = $item->category->station === Station::Bar;
                            $inCartQty = $cart[$item->id]['quantity'] ?? 0;
                            $depletedNames = $soldOut ? $item->depletedIngredientNames() : [];
                        @endphp

                        <button
                            type="button"
                            wire:click="addToCart({{ $item->id }})"
                            @disabled($soldOut)
                            @class([
                                'group relative flex flex-col justify-between rounded-lg border p-3.5 text-left transition',
                                'border-sage bg-white shadow-sm hover:border-forest' => ! $soldOut,
                                'cursor-not-allowed border-sage/70 bg-canvas/60 opacity-65' => $soldOut,
                            ])
                        >
                            <div class="w-full">
                                <div class="flex items-start justify-between gap-2">
                                    <span class="text-sm font-semibold text-charcoal group-hover:text-forest">{{ $item->name }}</span>
                                    <span class="shrink-0 text-sm font-semibold tabular-nums text-forest">₱{{ number_format((float) $item->price, 2) }}</span>
                                </div>

                                @if ($item->description)
                                    <p class="mt-1 line-clamp-2 text-xs leading-relaxed text-charcoal/60">{{ $item->description }}</p>
                                @endif
                            </div>

                            <div class="mt-3 flex w-full items-center justify-between gap-2 border-t border-sage/60 pt-2">
                                <span class="text-[11px] font-medium text-charcoal/55">
                                    {{ $item->category->name }}
                                </span>

                                <div class="flex items-center gap-1.5">
                                    @if ($inCartQty > 0)
                                        <span class="rounded bg-forest px-1.5 py-0.5 text-[11px] font-semibold tabular-nums text-white">
                                            {{ $inCartQty }} in round
                                        </span>
                                    @endif

                                    @if ($soldOut)
                                        <span class="rounded-full bg-red-100 px-2 py-0.5 text-[11px] font-semibold text-red-800" title="{{ implode(', ', $depletedNames) }}">
                                            Sold Out
                                        </span>
                                    @elseif ($isBar && $servings !== null)
                                        <span @class([
                                            'rounded-full px-2 py-0.5 text-[11px] font-semibold tabular-nums',
                                            'bg-amber/30 text-charcoal' => $servings <= 6,
                                            'bg-surface text-selected' => $servings > 6,
                                        ])>
                                            {{ $servings }} left
                                        </span>
                                    @else
                                        <span class="inline-flex items-center gap-1 text-[11px] font-medium text-selected">
                                            <span class="h-1.5 w-1.5 rounded-full bg-lime"></span>
                                            Available
                                        </span>
                                    @endif
                                </div>
                            </div>

                            @if ($soldOut && $depletedNames !== [])
                                <div class="mt-1 text-[10px] text-red-700/80">
                                    Low: {{ implode(', ', $depletedNames) }}
                                </div>
                            @endif
                        </button>
                    @empty
                        <div class="col-span-full rounded-lg border border-sage bg-white p-8 text-center text-sm text-charcoal/55">
                            No menu items match your filter.
                        </div>
                    @endforelse
                </div>
            </div>
        </div>

        <!-- RIGHT: UNIFIED OPEN TAB & BILLING -->
        <div class="lg:sticky lg:top-20 lg:col-span-5">
            <div class="rounded-lg border border-sage bg-surface p-4 sm:p-5">
                <div class="flex items-center justify-between gap-2">
                    <div>
                        <h2 class="text-base font-semibold text-forest">Unified Open Tab</h2>
                        <p class="text-xs text-charcoal/60">Table play + F&B rounds on one bill</p>
                    </div>
                    <button
                        type="button"
                        wire:click="openCounterModal"
                        class="rounded-lg border border-sage bg-white px-3 py-1.5 text-xs font-medium text-forest shadow-sm transition hover:border-pine"
                    >
                        + Counter Tab
                    </button>
                </div>

                <!-- Open Tab Selector -->
                @if ($openTabs->isNotEmpty())
                    <div class="mt-3 flex gap-1.5 overflow-x-auto pb-1">
                        @foreach ($openTabs as $tabItem)
                            <button
                                type="button"
                                wire:click="selectTab({{ $tabItem->id }})"
                                @class([
                                    'whitespace-nowrap rounded-lg px-3 py-1.5 text-xs font-medium transition',
                                    'bg-forest text-white shadow-sm' => $selectedTab?->id === $tabItem->id,
                                    'border border-sage bg-white text-charcoal hover:border-pine' => $selectedTab?->id !== $tabItem->id,
                                ])
                            >
                                {{ $tabItem->customer_name }}
                                <span class="opacity-70">({{ $tabItem->type->value === 'table' ? 'Table' : 'Counter' }})</span>
                            </button>
                        @endforeach
                    </div>
                @endif

                @if ($selectedTab && $billingPreview)
                    <div class="mt-4 space-y-4">
                        <!-- Tab Header Card -->
                        <div class="rounded-lg border border-sage bg-white p-3.5 shadow-sm">
                            <div class="flex items-start justify-between gap-2">
                                <div>
                                    <div class="text-sm font-semibold text-charcoal">{{ $selectedTab->customer_name }}</div>
                                    <div class="text-xs tabular-nums text-charcoal/55">{{ $selectedTab->code }} · {{ $selectedTab->type->label() }}</div>
                                </div>
                                @if ($selectedTab->tableSession)
                                    <span class="rounded-full border border-sage bg-surface px-2.5 py-0.5 text-[11px] font-medium text-forest">
                                        {{ $selectedTab->tableSession->status->label() }}
                                    </span>
                                @endif
                            </div>

                            @if ($selectedTab->tableSession && $selectedTab->tableSession->segments->isNotEmpty())
                                <div class="mt-3 space-y-1 border-t border-sage pt-2.5 text-xs">
                                    <div class="font-medium text-charcoal/70">Billiard Segments</div>
                                    @foreach ($selectedTab->tableSession->segments as $segIdx => $seg)
                                        <div class="flex items-center justify-between gap-2 tabular-nums text-charcoal/80">
                                            <span>
                                                Seg {{ $segIdx + 1 }}: {{ $seg->table?->name }}
                                                @if ($seg->ended_at === null)
                                                    <span class="text-selected font-medium">(live)</span>
                                                @else
                                                    ({{ $seg->minutes }}m)
                                                @endif
                                            </span>
                                            <span class="font-medium">₱{{ number_format($seg->liveAmount(), 2) }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </div>

                        <!-- Draft Round Builder -->
                        <div class="rounded-lg border border-sage bg-white p-3.5 shadow-sm">
                            <div class="flex items-center justify-between">
                                <span class="text-xs font-semibold uppercase tracking-wide text-forest">New Order Round (Draft)</span>
                                @if ($cartItems !== [])
                                    <button type="button" wire:click="clearCart" class="text-xs text-charcoal/50 hover:text-red-700">Clear</button>
                                @endif
                            </div>

                            @if ($cartItems === [])
                                <p class="mt-2.5 text-xs text-charcoal/50">Tap any available dish or drink on the left to build a round.</p>
                            @else
                                <div class="mt-3 divide-y divide-sage">
                                    @foreach ($cartItems as $line)
                                        <div class="py-2.5 first:pt-0 last:pb-0">
                                            <div class="flex items-center justify-between gap-2">
                                                <div class="min-w-0">
                                                    <div class="truncate text-xs font-semibold text-charcoal">{{ $line['name'] }}</div>
                                                    <div class="text-[11px] tabular-nums text-charcoal/55">₱{{ number_format($line['unit_price'], 2) }} each</div>
                                                </div>

                                                <div class="flex items-center gap-2">
                                                    <div class="inline-flex items-center rounded-lg border border-sage bg-canvas">
                                                        <button type="button" wire:click="decrementCartItem({{ $line['id'] }})" class="px-2 py-0.5 text-xs font-semibold text-charcoal hover:text-forest">−</button>
                                                        <span class="px-2 text-xs font-semibold tabular-nums">{{ $line['quantity'] }}</span>
                                                        <button type="button" wire:click="incrementCartItem({{ $line['id'] }})" class="px-2 py-0.5 text-xs font-semibold text-charcoal hover:text-forest">+</button>
                                                    </div>
                                                    <span class="w-16 text-right text-xs font-semibold tabular-nums text-charcoal">₱{{ number_format($line['line_total'], 2) }}</span>
                                                </div>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>

                                <div class="mt-3 flex items-center justify-between border-t border-sage pt-3">
                                    <span class="text-xs font-medium text-charcoal/70">Draft Round Subtotal</span>
                                    <span class="text-sm font-semibold tabular-nums text-forest">₱{{ number_format($cartSubtotal, 2) }}</span>
                                </div>

                                <button
                                    type="button"
                                    wire:click="confirmDraftRound"
                                    class="mt-3 w-full rounded-lg bg-forest px-4 py-2.5 text-xs font-semibold text-white shadow-sm transition hover:bg-pine"
                                >
                                    Confirm Round & Deduct Stock
                                </button>
                            @endif
                        </div>

                        <!-- Confirmed Rounds History -->
                        @if ($selectedTab->orders->isNotEmpty())
                            <div class="rounded-lg border border-sage bg-white p-3.5 shadow-sm">
                                <div class="text-xs font-semibold uppercase tracking-wide text-charcoal/65">Order Rounds History</div>

                                <div class="mt-2.5 space-y-2.5">
                                    @foreach ($selectedTab->orders as $order)
                                        <div @class([
                                            'rounded-lg border p-2.5 text-xs',
                                            'border-sage bg-surface/40' => $order->status === OrderStatus::Confirmed,
                                            'border-sage/60 bg-canvas opacity-60' => $order->status === OrderStatus::Void,
                                        ])>
                                            <div class="flex items-center justify-between">
                                                <span class="font-semibold text-charcoal">
                                                    Round #{{ $order->round_no }}
                                                    @if ($order->confirmed_at)
                                                        <span class="font-normal text-charcoal/55">· {{ $order->confirmed_at->format('g:i A') }}</span>
                                                    @endif
                                                </span>

                                                @if ($order->status === OrderStatus::Void)
                                                    <span class="rounded bg-red-100 px-1.5 py-0.5 text-[10px] font-semibold text-red-800">Voided</span>
                                                @else
                                                    <button
                                                        type="button"
                                                        wire:click="promptVoidOrder({{ $order->id }})"
                                                        class="text-[11px] font-medium text-red-700 hover:underline"
                                                    >
                                                        Void Round
                                                    </button>
                                                @endif
                                            </div>

                                            <ul class="mt-1.5 space-y-1 text-charcoal/80">
                                                @foreach ($order->items as $oi)
                                                    <li class="flex items-center justify-between gap-2 tabular-nums">
                                                        <span>
                                                            {{ $oi->quantity }}× {{ $oi->name }}
                                                            @if ($oi->kitchen_status)
                                                                <span class="ml-1 rounded bg-white px-1.5 py-0.5 text-[10px] text-charcoal/65 border border-sage">
                                                                    {{ $oi->kitchen_status->label() }}
                                                                </span>
                                                            @endif
                                                        </span>
                                                        <span>₱{{ number_format((float) $oi->line_total, 2) }}</span>
                                                    </li>
                                                @endforeach
                                            </ul>

                                            @if ($order->status === OrderStatus::Void && $order->void_reason)
                                                <div class="mt-1 text-[11px] text-red-700">Reason: {{ $order->void_reason }}</div>
                                            @endif

                                            @if ($voidingOrderId === $order->id)
                                                <div class="mt-2.5 space-y-2 border-t border-sage pt-2">
                                                    <input
                                                        type="text"
                                                        wire:model="voidReason"
                                                        placeholder="Reason for voiding (restores stock)..."
                                                        class="w-full rounded-lg border-sage bg-white px-2.5 py-1.5 text-xs"
                                                    >
                                                    @error('void_reason')
                                                        <div class="text-[11px] text-red-700">{{ $message }}</div>
                                                    @enderror
                                                    <div class="flex justify-end gap-1.5">
                                                        <button type="button" wire:click="cancelVoidPrompt" class="rounded-md border border-sage bg-white px-2.5 py-1 text-xs">Cancel</button>
                                                        <button type="button" wire:click="confirmVoidOrder" class="rounded-md bg-red-700 px-2.5 py-1 text-xs font-medium text-white">Confirm Void</button>
                                                    </div>
                                                </div>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        <!-- Running Totals & Checkout Button -->
                        <div class="rounded-lg border border-forest/25 bg-white p-4 shadow-sm">
                            <div class="space-y-1.5 text-xs">
                                <div class="flex justify-between tabular-nums text-charcoal/75">
                                    <span>Billiard Table Subtotal</span>
                                    <span>₱{{ number_format($billingPreview['table_subtotal'], 2) }}</span>
                                </div>
                                <div class="flex justify-between tabular-nums text-charcoal/75">
                                    <span>Food & Beverage Subtotal</span>
                                    <span>₱{{ number_format($billingPreview['fnb_subtotal'], 2) }}</span>
                                </div>
                                @if ($billingPreview['prepayment_deduction'] > 0)
                                    <div class="flex justify-between tabular-nums font-medium text-selected">
                                        <span>Less: Verified GCash Prepayment</span>
                                        <span>−₱{{ number_format($billingPreview['prepayment_deduction'], 2) }}</span>
                                    </div>
                                @endif
                                <div class="flex items-baseline justify-between border-t border-sage pt-2.5 text-base font-semibold tabular-nums text-forest">
                                    <span>Total Due</span>
                                    <span>₱{{ number_format($billingPreview['total_due'], 2) }}</span>
                                </div>
                            </div>

                            <button
                                type="button"
                                wire:click="openCheckoutForTab({{ $selectedTab->id }})"
                                class="mt-3.5 w-full rounded-lg bg-forest px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-pine"
                            >
                                Checkout & Issue Official Receipt
                            </button>
                        </div>
                    </div>
                @else
                    <div class="mt-4 rounded-lg border border-sage bg-white p-6 text-center">
                        <p class="text-sm font-medium text-charcoal">No open tab selected</p>
                        <p class="mt-1 text-xs text-charcoal/60">Start a Walk-In timer on any billiard table above, or open a standalone Counter Tab for dine-in/bar guests.</p>
                        <button
                            type="button"
                            wire:click="openCounterModal"
                            class="mt-4 inline-flex items-center rounded-lg bg-forest px-4 py-2 text-xs font-semibold text-white hover:bg-pine"
                        >
                            + Open Counter Tab
                        </button>
                    </div>
                @endif
            </div>
        </div>
    </section>

    <!-- MODAL 1: START WALK-IN TIMER -->
    @if ($walkInTableId !== null)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-charcoal/40 p-4">
            <div class="w-full max-w-md rounded-lg border border-sage bg-canvas p-6 shadow-sm">
                <h3 class="text-base font-semibold text-forest">Start Walk-In Table Timer</h3>
                <p class="mt-1 text-xs text-charcoal/60">Opens a live prorated timer and a linked Table Tab for F&B orders.</p>

                <form wire:submit="startWalkIn" class="mt-4 space-y-4">
                    <div>
                        <x-input-label for="walkin_customer" value="Customer / Group Name" />
                        <x-text-input id="walkin_customer" wire:model="walkInCustomerName" type="text" class="mt-1 block w-full text-sm" required autofocus />
                    </div>

                    <div>
                        <x-input-label for="walkin_notes" value="Notes (optional)" />
                        <x-text-input id="walkin_notes" wire:model="walkInNotes" type="text" class="mt-1 block w-full text-sm" placeholder="e.g. Cue rental, 4 players" />
                    </div>

                    <div class="flex justify-end gap-2 pt-2">
                        <x-secondary-button wire:click="closeWalkInModal">Cancel</x-secondary-button>
                        <x-primary-button>Start Timer</x-primary-button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL 2: TRANSFER TABLE (SESSION SEGMENTS) -->
    @if ($transferSessionId !== null)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-charcoal/40 p-4">
            <div class="w-full max-w-md rounded-lg border border-sage bg-canvas p-6 shadow-sm">
                <h3 class="text-base font-semibold text-forest">Transfer Active Table Session</h3>
                <p class="mt-1 text-xs text-charcoal/60">
                    Closes the current segment at its snapshotted rate and immediately opens a new segment on the destination table (zero erasures).
                </p>

                <form wire:submit="confirmTransfer" class="mt-4 space-y-4">
                    <div>
                        <x-input-label value="Select Vacant Destination Table" />
                        <div class="mt-2 space-y-2">
                            @forelse ($vacantTables as $vTable)
                                <label class="flex cursor-pointer items-center justify-between rounded-lg border border-sage bg-white px-3.5 py-2.5 text-sm hover:border-pine">
                                    <span class="flex items-center gap-2">
                                        <input type="radio" wire:model="transferDestinationTableId" value="{{ $vTable->id }}" class="text-forest focus:ring-pine">
                                        <span class="font-medium text-charcoal">{{ $vTable->name }}</span>
                                        <span class="text-xs text-charcoal/60">({{ $vTable->type->label() }})</span>
                                    </span>
                                    <span class="text-xs font-semibold tabular-nums text-forest">₱{{ number_format((float) $vTable->hourly_rate, 2) }}/hr</span>
                                </label>
                            @empty
                                <p class="rounded-lg border border-sage bg-surface p-3 text-xs text-charcoal/70">No vacant tables are currently available.</p>
                            @endforelse
                        </div>
                        <x-input-error :messages="$errors->get('destination_table_id')" class="mt-2" />
                    </div>

                    <div class="flex justify-end gap-2 pt-2">
                        <x-secondary-button wire:click="closeTransferModal">Cancel</x-secondary-button>
                        @if ($vacantTables->isNotEmpty())
                            <x-primary-button>Confirm Transfer</x-primary-button>
                        @endif
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL 3: NEW STANDALONE COUNTER TAB -->
    @if ($showCounterTabModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-charcoal/40 p-4">
            <div class="w-full max-w-md rounded-lg border border-sage bg-canvas p-6 shadow-sm">
                <h3 class="text-base font-semibold text-forest">Open Standalone Counter Tab</h3>
                <p class="mt-1 text-xs text-charcoal/60">For walk-in diners, coffee orders, or bar guests without a billiard table.</p>

                <form wire:submit="createCounterTab" class="mt-4 space-y-4">
                    <div>
                        <x-input-label for="counter_name" value="Customer Name / Counter Label" />
                        <x-text-input id="counter_name" wire:model="counterCustomerName" type="text" class="mt-1 block w-full text-sm" placeholder="e.g. Counter #1 — Maria" required autofocus />
                        <x-input-error :messages="$errors->get('customer_name')" class="mt-2" />
                    </div>

                    <div class="flex justify-end gap-2 pt-2">
                        <x-secondary-button wire:click="$set('showCounterTabModal', false)">Cancel</x-secondary-button>
                        <x-primary-button>Open Tab</x-primary-button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL 4: COMBINED CHECKOUT & OFFICIAL RECEIPT -->
    @if ($showCheckoutModal && $selectedTab && $billingPreview)
        <div class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-charcoal/40 p-4">
            <div class="my-8 w-full max-w-lg rounded-lg border border-sage bg-canvas p-6 shadow-sm">
                <div class="flex items-start justify-between">
                    <div>
                        <h3 class="text-lg font-semibold text-forest">Combined Checkout — {{ $selectedTab->customer_name }}</h3>
                        <p class="text-xs text-charcoal/60">{{ $selectedTab->code }} · Stops any active timer and issues Official Receipt</p>
                    </div>
                    <button type="button" wire:click="$set('showCheckoutModal', false)" class="text-sm text-charcoal/50 hover:text-charcoal">✕</button>
                </div>

                @error('tab')
                    <div class="mt-3 rounded-lg border border-red-300 bg-red-50 px-3 py-2 text-xs text-red-800">{{ $message }}</div>
                @enderror

                <div class="mt-4 max-h-56 space-y-2 overflow-y-auto rounded-lg border border-sage bg-white p-3.5 text-xs">
                    @foreach ($billingPreview['segments'] as $segLine)
                        <div class="flex justify-between gap-2 tabular-nums">
                            <span class="text-charcoal">{{ $segLine['description'] }}</span>
                            <span class="font-medium text-charcoal">₱{{ number_format($segLine['amount'], 2) }}</span>
                        </div>
                    @endforeach

                    @foreach ($billingPreview['fnb_lines'] as $fLine)
                        <div class="flex justify-between gap-2 tabular-nums">
                            <span class="text-charcoal/85">{{ $fLine['quantity'] }}× {{ $fLine['description'] }}</span>
                            <span class="font-medium text-charcoal">₱{{ number_format($fLine['amount'], 2) }}</span>
                        </div>
                    @endforeach

                    @if ($billingPreview['prepayment_deduction'] > 0)
                        <div class="flex justify-between gap-2 border-t border-sage pt-2 font-medium tabular-nums text-selected">
                            <span>Less: Verified GCash Reservation Prepayment</span>
                            <span>−₱{{ number_format($billingPreview['prepayment_deduction'], 2) }}</span>
                        </div>
                    @endif
                </div>

                <div class="mt-3 flex items-baseline justify-between rounded-lg border border-sage bg-surface px-4 py-3">
                    <span class="text-sm font-semibold text-charcoal">Total Amount Due</span>
                    <span class="text-xl font-bold tabular-nums text-forest">₱{{ number_format($billingPreview['total_due'], 2) }}</span>
                </div>

                <form wire:submit="completeCheckout" class="mt-4 space-y-4">
                    <div>
                        <x-input-label value="Payment Method" />
                        <div class="mt-1.5 grid grid-cols-2 gap-2 sm:grid-cols-4">
                            @foreach (PaymentMethod::cases() as $pm)
                                <button
                                    type="button"
                                    wire:click="$set('paymentMethod', '{{ $pm->value }}')"
                                    @class([
                                        'rounded-lg border px-3 py-2 text-xs font-semibold transition',
                                        'border-forest bg-forest text-white' => $paymentMethod === $pm->value,
                                        'border-sage bg-white text-charcoal hover:border-pine' => $paymentMethod !== $pm->value,
                                    ])
                                >
                                    {{ $pm->label() }}
                                </button>
                            @endforeach
                        </div>
                    </div>

                    @if ($paymentMethod === 'cash')
                        <div>
                            <div class="flex items-center justify-between">
                                <x-input-label for="tendered" value="Cash Tendered (₱)" />
                                <div class="flex gap-1">
                                    @foreach (array_unique([$billingPreview['total_due'], 500, 1000, 2000]) as $preset)
                                        @if ($preset >= $billingPreview['total_due'])
                                            <button
                                                type="button"
                                                wire:click="setQuickCash({{ $preset }})"
                                                class="rounded border border-sage bg-white px-2 py-0.5 text-[11px] font-medium tabular-nums hover:border-pine"
                                            >
                                                {{ $preset == $billingPreview['total_due'] ? 'Exact' : '₱'.number_format($preset, 0) }}
                                            </button>
                                        @endif
                                    @endforeach
                                </div>
                            </div>
                            <x-text-input id="tendered" wire:model.live="amountTendered" type="number" step="0.01" min="0" class="mt-1.5 block w-full text-sm tabular-nums" required />
                            <x-input-error :messages="$errors->get('amount_tendered')" class="mt-1.5" />

                            @php
                                $liveChange = max(0, round(((float) $amountTendered) - $billingPreview['total_due'], 2));
                            @endphp
                            <div class="mt-2 flex justify-between text-xs font-semibold tabular-nums text-pine">
                                <span>Change Due</span>
                                <span>₱{{ number_format($liveChange, 2) }}</span>
                            </div>
                        </div>
                    @else
                        <div>
                            <x-input-label for="pay_ref" value="Transaction / Reference Number" />
                            <x-text-input id="pay_ref" wire:model="paymentReference" type="text" class="mt-1.5 block w-full text-sm" placeholder="Enter GCash / Bank / QR reference..." required />
                            <x-input-error :messages="$errors->get('payment_reference')" class="mt-1.5" />
                        </div>
                    @endif

                    <div class="flex justify-end gap-2 border-t border-sage pt-4">
                        <x-secondary-button wire:click="$set('showCheckoutModal', false)">Cancel</x-secondary-button>
                        <x-primary-button>Complete Payment & Issue OR</x-primary-button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
