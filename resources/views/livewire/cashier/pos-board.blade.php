<?php

use App\Enums\KitchenStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReservationStatus;
use App\Enums\SessionStatus;
use App\Enums\Station;
use App\Enums\TabStatus;
use App\Models\AuditLog;
use App\Models\BilliardTable;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Reservation;
use App\Models\ReservationSlot;
use App\Models\Tab;
use App\Models\TableSession;
use App\Services\BillingService;
use App\Services\KitchenService;
use App\Services\PosOrderService;
use App\Services\TableMatrixService;
use App\Services\TableSessionService;
use App\Support\Shift;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

new class extends Component
{
    public function boot(): void
    {
        abort_unless(auth()->user()?->hasRole('cashier', 'owner'), 403);
    }

    public ?int $selectedCategoryId = null;

    public string $menuSearch = '';

    public ?int $selectedTabId = null;

    /**
     * Server-side fallback cart (used by Livewire Volt tests); UI uses instant 0ms Alpine cart + submitDraftRound().
     *
     * @var array<int, array{quantity: int, notes: string}>
     */
    public array $cart = [];

    public ?int $walkInTableId = null;

    public string $walkInCustomerName = '';

    public string $walkInNotes = '';

    public ?int $transferSessionId = null;

    public ?int $transferDestinationTableId = null;

    public bool $showCounterTabModal = false;

    public string $counterCustomerName = '';

    public ?int $voidingOrderId = null;

    public string $voidReason = '';

    public bool $showCheckoutModal = false;

    public string $paymentMethod = 'cash';

    public string $amountTendered = '';

    public string $paymentReference = '';

    public ?string $flashBanner = null;

    public function mount(): void
    {
        $requestedTabId = request()->integer('tab');
        if ($requestedTabId > 0) {
            $exists = Tab::query()
                ->whereKey($requestedTabId)
                ->where('status', TabStatus::Open->value)
                ->exists();
            if ($exists) {
                $this->selectedTabId = $requestedTabId;

                return;
            }
        }

        $this->selectedTabId = Tab::query()
            ->where('status', TabStatus::Open->value)
            ->latest('id')
            ->value('id');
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

    // Instant Alpine submit entrypoints (single round-trip per DB mutation)
    public function startWalkInQuick(
        int $tableId,
        string $customerName,
        string $notes,
        TableSessionService $sessionService,
        int $fixedHours = 1,
        bool $isOpenTime = false,
    ): void {
        $table = BilliardTable::query()->findOrFail($tableId);
        $session = $sessionService->startSession(
            table: $table,
            staff: auth()->user(),
            customerName: $customerName,
            notes: trim($notes) !== '' ? trim($notes) : null,
            fixedHours: $fixedHours,
            isOpenTime: $isOpenTime,
        );

        $this->selectedTabId = $session->tab?->id;
        $this->cart = [];
        $this->walkInTableId = null;
        $this->flashBanner = $isOpenTime
            ? "Started Open Time timer on {$table->name} ({$session->customer_name})."
            : "Started {$fixedHours}hr walk-in on {$table->name} (ends {$session->scheduled_end_at?->format('g:i A')}).";
    }

    public function switchToOpenTime(int $sessionId, TableSessionService $sessionService): void
    {
        $session = TableSession::query()->findOrFail($sessionId);
        $updated = $sessionService->switchToOpenTime($session);
        $this->flashBanner = "Switched {$updated->customer_name} to Open Time — live timer now active from {$updated->started_at->format('g:i A')}.";
    }

    public function extendSession(int $sessionId, TableSessionService $sessionService, int $hours = 1): void
    {
        $session = TableSession::query()->findOrFail($sessionId);
        $updated = $sessionService->extendSession($session, $hours);
        $this->flashBanner = "Extended {$updated->customer_name} by {$hours} hr — ends at {$updated->scheduled_end_at?->format('g:i A')}.";
    }

    public function confirmTransferQuick(int $sessionId, int $destinationTableId, TableSessionService $sessionService): void
    {
        if ($destinationTableId <= 0) {
            throw ValidationException::withMessages([
                'destination_table_id' => 'Select a vacant destination table.',
            ]);
        }

        $session = TableSession::query()->findOrFail($sessionId);
        $destination = BilliardTable::query()->findOrFail($destinationTableId);

        $updated = $sessionService->transferTable($session, $destination, auth()->user());
        $this->selectedTabId = $updated->tab?->id ?? $this->selectedTabId;
        $this->transferSessionId = null;
        $this->dispatch('table-transferred');
        $this->flashBanner = "Transferred {$updated->customer_name} to {$destination->name} (new segment opened).";
    }

    public function createCounterTabQuick(string $customerName, PosOrderService $posService): void
    {
        $tab = $posService->openCounterTab($customerName, auth()->user());
        $this->selectedTabId = $tab->id;
        $this->cart = [];
        $this->showCounterTabModal = false;
        $this->dispatch('counter-tab-opened');
        $this->flashBanner = "Opened Counter Tab {$tab->code} ({$tab->customer_name}).";
    }

    /**
     * @param  array<int|string, mixed>  $quantitiesOrLines
     */
    public function submitDraftRound(array $quantitiesOrLines, PosOrderService $posService): void
    {
        if ($this->selectedTabId === null) {
            throw ValidationException::withMessages(['cart' => 'Start a table timer or open a Counter Tab first.']);
        }

        $tab = Tab::query()->findOrFail($this->selectedTabId);
        $lines = [];
        foreach ($quantitiesOrLines as $key => $val) {
            if (is_array($val) && isset($val['menu_item_id'])) {
                $qty = (int) ($val['quantity'] ?? 0);
                if ($qty > 0) {
                    $lines[] = [
                        'menu_item_id' => (int) $val['menu_item_id'],
                        'quantity' => $qty,
                        'notes' => $val['notes'] ?? null,
                        'customizations' => $val['customizations'] ?? null,
                    ];
                }
            } elseif ((int) $val > 0) {
                $lines[] = [
                    'menu_item_id' => (int) $key,
                    'quantity' => (int) $val,
                ];
            }
        }

        $order = $posService->confirmRound($tab, $lines, auth()->user());
        $this->cart = [];
        $this->dispatch('round-confirmed');
        $this->flashBanner = "Confirmed Round #{$order->round_no} on {$tab->customer_name} (stock deducted).";
    }

    public function confirmVoidQuick(int $orderId, string $reason, PosOrderService $posService): void
    {
        $order = Order::query()->with('tab')->findOrFail($orderId);
        $posService->voidOrder($order, auth()->user(), $reason);
        $this->voidingOrderId = null;
        $this->voidReason = '';
        $this->dispatch('void-completed');
        $this->flashBanner = "Voided Round #{$order->round_no} and restored ingredient stock.";
    }

    public function markOrderPaid(int $orderId): void
    {
        $order = Order::query()->with('tab')->findOrFail($orderId);

        if ($order->status !== OrderStatus::Confirmed || $order->tab?->status !== TabStatus::Open) {
            return;
        }

        $nextPaid = ! $order->is_paid;
        $order->update([
            'is_paid' => $nextPaid,
            'paid_at' => $nextPaid ? now() : null,
            'paid_method' => $nextPaid ? PaymentMethod::Cash->value : null,
        ]);

        AuditLog::record('POS', $nextPaid ? 'order_marked_paid' : 'order_marked_unpaid', "Round #{$order->round_no} on {$order->tab->code} marked ".($nextPaid ? 'Paid' : 'Unpaid').'.', $order);

        $this->flashBanner = $nextPaid
            ? "Round #{$order->round_no} marked as Paid."
            : "Round #{$order->round_no} unmarked as Paid.";
    }

    /**
     * @param  list<array{method: string, amount: float|int|string, reference?: string|null, payer?: string|null}>  $splitPayments
     */
    public function completeCheckoutQuick(
        int $tabId,
        string $methodValue,
        float $tendered,
        string $reference,
        BillingService $billingService,
        bool $isExact = false,
        array $splitPayments = [],
    ): void {
        try {
            $tab = Tab::query()->findOrFail($tabId);
            $method = PaymentMethod::from($methodValue);

            if ($splitPayments === [] && $isExact && $method === PaymentMethod::Cash) {
                $preview = $billingService->preview($tab);
                $tendered = $preview['total_due'];
            }

            if ($splitPayments === [] && $method === PaymentMethod::Cash && $tendered <= 0) {
                $preview ??= $billingService->preview($tab);
                if ($preview['total_due'] > 0) {
                    throw ValidationException::withMessages([
                        'amount_tendered' => 'Please enter the cash amount tendered.',
                    ]);
                }
            }

            $receipt = $billingService->checkout(
                tab: $tab,
                paymentMethod: $method,
                amountTendered: $tendered,
                paymentReference: $reference,
                cashier: auth()->user(),
                splitPayments: $splitPayments,
            );

            $this->showCheckoutModal = false;
            $this->cart = [];
            $this->selectedTabId = Tab::query()->where('status', TabStatus::Open->value)->latest('id')->value('id');

            $this->redirect(route('cashier.receipts.show', $receipt), navigate: true);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            $this->addError('checkout_error', 'Unable to complete payment. Please check the amount tendered and try again.');
        }
    }

    // Backwards-compatible methods for Volt tests & fallback actions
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
        if ($this->walkInTableId !== null) {
            $this->startWalkInQuick($this->walkInTableId, $this->walkInCustomerName, $this->walkInNotes, $sessionService);
        }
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
            throw ValidationException::withMessages(['destination_table_id' => 'Select a vacant destination table.']);
        }

        $this->confirmTransferQuick($this->transferSessionId, $this->transferDestinationTableId, $sessionService);
    }

    public function stopTimer(int $sessionId, TableSessionService $sessionService): void
    {
        $session = TableSession::query()->findOrFail($sessionId);
        $stopped = $sessionService->stopSession($session, auth()->user());
        $this->selectedTabId = $stopped->tab?->id ?? $this->selectedTabId;
        $this->flashBanner = "Stopped timer for {$stopped->customer_name}. Ready for checkout.";
    }

    public function acknowledgeKitchenPickup(int $orderItemId, KitchenService $kitchenService): void
    {
        $item = OrderItem::query()->findOrFail($orderItemId);
        $kitchenService->acknowledgePickup($item);
    }

    public function acknowledgeAllPickups(KitchenService $kitchenService): void
    {
        $items = OrderItem::query()
            ->where('station', Station::Kitchen->value)
            ->where('kitchen_status', KitchenStatus::Served->value)
            ->whereNull('picked_up_at')
            ->whereHas('order', fn ($q) => $q->where('status', OrderStatus::Confirmed->value)
                ->whereHas('tab', fn ($tq) => $tq->where('status', TabStatus::Open->value)))
            ->get();

        foreach ($items as $item) {
            $kitchenService->acknowledgePickup($item);
        }
    }

    public function acknowledgeTabPickups(int $tabId, KitchenService $kitchenService): void
    {
        $items = OrderItem::query()
            ->where('station', Station::Kitchen->value)
            ->where('kitchen_status', KitchenStatus::Served->value)
            ->whereNull('picked_up_at')
            ->whereHas('order', fn ($q) => $q->where('tab_id', $tabId)
                ->where('status', OrderStatus::Confirmed->value))
            ->get();

        foreach ($items as $item) {
            $kitchenService->acknowledgePickup($item);
        }

        $this->flashBanner = 'Marked tab dishes as Picked Up.';
    }

    public function prepareBarItem(int $orderItemId, PosOrderService $posService): void
    {
        $item = OrderItem::query()->findOrFail($orderItemId);
        $updated = $posService->markBarItemPrepared($item);
        $this->flashBanner = "Started preparing {$updated->quantity}× {$updated->name} (Bar). Serve is now unlocked.";
    }

    public function serveBarItem(int $orderItemId, PosOrderService $posService): void
    {
        $item = OrderItem::query()->findOrFail($orderItemId);
        $updated = $posService->markBarItemServed($item);
        $this->flashBanner = "Marked {$updated->quantity}× {$updated->name} (Bar) as Served.";
    }

    public function openCounterModal(): void
    {
        $this->showCounterTabModal = true;
        $this->counterCustomerName = '';
        $this->resetErrorBag();
    }

    public function createCounterTab(PosOrderService $posService): void
    {
        $this->createCounterTabQuick($this->counterCustomerName, $posService);
    }

    public function addToCart(int $menuItemId): void
    {
        $this->resetErrorBag('cart');

        if ($this->selectedTabId === null) {
            $firstTab = Tab::query()->where('status', TabStatus::Open->value)->latest('id')->first();
            if ($firstTab === null) {
                $this->showCounterTabModal = true;
                throw ValidationException::withMessages(['cart' => 'Start a table timer or open a Counter Tab first.']);
            }
            $this->selectedTabId = $firstTab->id;
        }

        $menuItem = MenuItem::query()->with('menuIngredients.inventoryItem')->findOrFail($menuItemId);

        if ($menuItem->isSoldOut()) {
            throw ValidationException::withMessages(['cart' => "{$menuItem->name} is currently Sold Out."]);
        }

        $currentQty = $this->cart[$menuItemId]['quantity'] ?? 0;
        $maxServings = $menuItem->availableServings();

        if ($maxServings !== null && ($currentQty + 1) > $maxServings) {
            throw ValidationException::withMessages(['cart' => "Only {$maxServings} serving(s) available."]);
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
        if ($this->cart[$menuItemId]['quantity'] <= 1) {
            unset($this->cart[$menuItemId]);
        } else {
            $this->cart[$menuItemId]['quantity']--;
        }
    }

    public function clearCart(): void
    {
        $this->cart = [];
        $this->resetErrorBag('cart');
    }

    public function confirmDraftRound(PosOrderService $posService): void
    {
        $quantities = [];
        foreach ($this->cart as $id => $entry) {
            $quantities[$id] = $entry['quantity'];
        }
        $this->submitDraftRound($quantities, $posService);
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
        if ($this->voidingOrderId !== null) {
            $this->confirmVoidQuick($this->voidingOrderId, $this->voidReason, $posService);
        }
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
        $this->dispatch('checkout-opened', totalDue: $preview['total_due']);
    }

    public function setQuickCash(float $amount): void
    {
        $this->paymentMethod = PaymentMethod::Cash->value;
        $this->amountTendered = number_format($amount, 2, '.', '');
    }

    public function completeCheckout(BillingService $billingService): void
    {
        if ($this->selectedTabId !== null) {
            $this->completeCheckoutQuick(
                $this->selectedTabId,
                $this->paymentMethod,
                (float) $this->amountTendered,
                $this->paymentReference,
                $billingService,
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function with(TableMatrixService $matrixService, BillingService $billingService, TableSessionService $sessionService): array
    {
        $matrixService->releaseExpiredHoldsThrottled();
        $sessionService->autoCompleteExpiredFixedSessions();
        $sessionService->activateDueReservations(actor: auth()->user());
        $shiftDate = Shift::today();
        $currentSlotHour = $matrixService->currentSlotHour();

        // Cached plain arrays + hydrate() (safe with Laravel 13 serializable_classes => false)
        $tableRows = Cache::remember('hub97:active_tables_v2', 30, fn () => BilliardTable::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get()
            ->map(fn (BilliardTable $t) => $t->getAttributes())
            ->all()
        );
        $tables = BilliardTable::hydrate($tableRows);
        $tablesById = $tables->keyBy('id');

        $categoryRows = Cache::remember('hub97:menu_categories_v2', 120, fn () => MenuCategory::query()
            ->orderBy('sort_order')
            ->get()
            ->map(fn (MenuCategory $c) => $c->getAttributes())
            ->all()
        );
        $categories = MenuCategory::hydrate($categoryRows);
        $categoriesById = $categories->keyBy('id');

        // Single eager-loaded Open Tabs query — derives active table sessions & stopped sessions in memory!
        $openTabs = Tab::query()
            ->where('status', TabStatus::Open->value)
            ->with(['tableSession.segments', 'tableSession.reservation', 'orders.items'])
            ->orderByRaw("CASE WHEN type = 'table' THEN 0 ELSE 1 END")
            ->latest('id')
            ->get();

        $activeByTableId = [];
        $stoppedSessions = collect();

        foreach ($openTabs as $tab) {
            $session = $tab->tableSession;
            if ($session !== null) {
                $session->setRelation('tab', $tab);
                foreach ($session->segments as $seg) {
                    $seg->setRelation('table', $tablesById->get($seg->billiard_table_id));
                    if ($seg->ended_at === null && $session->status === SessionStatus::Active) {
                        $activeByTableId[$seg->billiard_table_id] = [
                            'segment' => $seg,
                            'session' => $session,
                        ];
                    }
                }
                if ($session->status === SessionStatus::Stopped) {
                    $stoppedSessions->push($session);
                }
            }
        }

        $currentSlotReservations = $currentSlotHour === null
            ? collect()
            : ReservationSlot::query()
                ->with('reservation.session')
                ->whereDate('shift_date', $shiftDate->toDateString())
                ->where('slot_hour', $currentSlotHour)
                ->whereNull('released_at')
                ->get()
                ->keyBy('billiard_table_id');

        $menuItems = MenuItem::query()
            ->with(['menuIngredients.inventoryItem'])
            ->where('is_active', true)
            ->where('is_archived', false)
            ->orderBy('menu_category_id')
            ->orderBy('sort_order')
            ->get()
            ->each(fn (MenuItem $item) => $item->setRelation('category', $categoriesById->get($item->menu_category_id)));

        $selectedTab = $this->selectedTabId
            ? $openTabs->firstWhere('id', $this->selectedTabId)
            : $openTabs->first();

        if ($selectedTab !== null && $this->selectedTabId !== $selectedTab->id) {
            $this->selectedTabId = $selectedTab->id;
        }

        $billingPreview = $selectedTab ? $billingService->preview($selectedTab) : null;
        $vacantTables = $tables->filter(fn (BilliardTable $t) => ! isset($activeByTableId[$t->id]))->values();

        // Compact catalog map for instant 0ms client-side cart & filtering
        $catalogJs = [];
        foreach ($menuItems as $mi) {
            $catalogJs[$mi->id] = [
                'id' => $mi->id,
                'name' => $mi->name,
                'price' => (float) $mi->price,
                'catId' => $mi->menu_category_id,
                'catName' => $mi->category?->name ?? '',
                'station' => $mi->category?->station->value ?? 'kitchen',
                'temp' => $mi->drink_temp,
                'bucketEligible' => (bool) $mi->is_bucket_eligible,
                'bucketDiscount' => (float) ($mi->bucket_discount ?? 0),
                'ingredients' => $mi->menuIngredients->map(fn ($r) => [
                    'id' => $r->inventory_item_id,
                    'name' => $r->inventoryItem?->name ?? 'Ingredient',
                    'qty' => (float) $r->quantity,
                    'unit' => $r->inventoryItem?->unit ?? '',
                ])->values()->all(),
                'search' => strtolower($mi->name.' '.($mi->description ?? '').' '.($mi->category?->name ?? '')),
                'soldOut' => $mi->isSoldOut(),
                'max' => $mi->availableServings(),
            ];
        }

        $addonShots = \App\Models\InventoryItem::query()
            ->where('is_archived', false)
            ->whereNotNull('addon_price')
            ->where('addon_price', '>', 0)
            ->orderBy('name')
            ->get()
            ->map(fn ($inv) => [
                'id' => $inv->id,
                'name' => $inv->name,
                'unit' => $inv->unit,
                'price' => (float) $inv->addon_price,
                'deduct' => (float) ($inv->addon_qty ?? 1),
                'stock' => (float) $inv->stock_qty,
                'tags' => array_values(array_map('strval', $inv->category_tags ?? [])),
            ])
            ->values()
            ->all();

        $readyToServeItems = OrderItem::query()
            ->with(['order.tab.tableSession.segments.table'])
            ->where('station', Station::Kitchen->value)
            ->where('kitchen_status', KitchenStatus::Served->value)
            ->whereNull('picked_up_at')
            ->whereHas('order', fn ($q) => $q->where('status', OrderStatus::Confirmed->value)
                ->whereHas('tab', fn ($tq) => $tq->where('status', TabStatus::Open->value)))
            ->orderBy('served_at')
            ->get();

        $barPendingItems = OrderItem::query()
            ->with(['order.tab.tableSession.segments.table'])
            ->where('station', Station::Bar->value)
            ->whereNull('served_at')
            ->whereHas('order', fn ($q) => $q->where('status', OrderStatus::Confirmed->value)
                ->whereHas('tab', fn ($tq) => $tq->where('status', TabStatus::Open->value)))
            ->orderBy('id')
            ->get();

        $upcomingConflictByTableId = [];
        $nowManila = \Carbon\CarbonImmutable::now(config('app.timezone'));
        $shiftClose = Shift::closesAt($shiftDate);
        foreach ($activeByTableId as $tId => $pair) {
            $sess = $pair['session'];
            $tbl = $tablesById->get($tId);
            if ($tbl !== null && ! $sess->is_open_time) {
                $conflictSlot = $sessionService->findConflictingReservationSlot(
                    table: $tbl,
                    excludedReservationId: $sess->reservation_id,
                    windowStart: $nowManila,
                    windowEnd: $shiftClose,
                );
                if ($conflictSlot !== null && $conflictSlot->reservation !== null) {
                    $upcomingConflictByTableId[$tId] = [
                        'label' => Shift::slotLabel((int) $conflictSlot->slot_hour),
                        'code' => $conflictSlot->reservation->code,
                        'customer' => $conflictSlot->reservation->customer_name,
                    ];
                }
            }
        }

        $pendingVerificationCount = Reservation::query()
            ->where('status', ReservationStatus::PendingVerification->value)
            ->count();

        return [
            'shiftDate' => $shiftDate,
            'tables' => $tables,
            'activeByTableId' => $activeByTableId,
            'upcomingConflictByTableId' => $upcomingConflictByTableId,
            'pendingVerificationCount' => $pendingVerificationCount,
            'vacantTables' => $vacantTables,
            'stoppedSessions' => $stoppedSessions,
            'currentSlotReservations' => $currentSlotReservations,
            'categories' => $categories,
            'menuItems' => $menuItems,
            'catalogJs' => $catalogJs,
            'addonShots' => $addonShots,
            'openTabs' => $openTabs,
            'selectedTab' => $selectedTab,
            'billingPreview' => $billingPreview,
            'readyToServeItems' => $readyToServeItems,
            'barPendingItems' => $barPendingItems,
        ];
    }
}; ?>

<div
    wire:poll.5s.visible
    x-on:round-confirmed.window="draftCart = {}; draftCustomLines = []; cartNotice = ''; sessionStorage.removeItem('hub97_pos_draft')"
    x-on:void-completed.window="voidOrderId = null; voidReasonText = ''"
    x-on:checkout-opened.window="payMethod = 'cash'; isExact = true; tenderedAmt = Number($event.detail.totalDue).toFixed(2); payRef = ''; isSplit = false; splitLegs = [{ method: 'cash', amount: '', reference: '', payer: '' }, { method: 'gcash', amount: '', reference: '', payer: '' }]"
    x-data="{
        nowUnix: Math.floor(Date.now() / 1000),
        primaryTab: 'all',
        activeCat: null,
        bucketPriceFilter: null,
        tempFilter: 'all',
        searchQuery: '',
        catalog: {},
        addonShots: @js($addonShots),
        selectedTabId: @entangle('selectedTabId'),
        draftCart: {},
        draftCustomLines: [],
        cartNotice: '',

        // Drink customization & 1-shot modal
        customizeModal: false,
        customItemId: null,
        customRemoved: [],
        customAddons: {},
        customIce: false,

        // Instant 0ms modals
        walkInModal: false,
        walkInTableId: null,
        walkInTableName: '',
        walkInGuest: '',
        walkInNote: '',
        walkInDuration: '1',

        transferModal: false,
        transferSessionId: null,
        transferDestId: null,

        counterModal: @entangle('showCounterTabModal'),
        counterName: '',

        voidOrderId: null,
        voidReasonText: '',

        checkoutModal: @entangle('showCheckoutModal'),
        payMethod: 'cash',
        isExact: true,
        tenderedAmt: '0.00',
        payRef: '',
        isSplit: false,
        splitLegs: [
            { method: 'cash', amount: '', reference: '', payer: '' },
            { method: 'gcash', amount: '', reference: '', payer: '' },
        ],

        init() {
            this.syncCatalog();
            try {
                const saved = sessionStorage.getItem('hub97_pos_draft');
                if (saved) this.draftCart = JSON.parse(saved) || {};
            } catch (e) {}
            this.$watch('draftCart', (val) => {
                try { sessionStorage.setItem('hub97_pos_draft', JSON.stringify(val || {})); } catch (e) {}
            });
            setInterval(() => { this.nowUnix = Math.floor(Date.now() / 1000) }, 1000);
        },
        syncCatalog() {
            const el = document.getElementById('pos-catalog-data');
            if (el) {
                try { this.catalog = JSON.parse(el.textContent || '{}'); } catch (e) {}
            }
        },
        bucketPriceOptions() {
            const prices = new Set();
            for (const item of Object.values(this.catalog)) {
                if (item.bucketEligible) prices.add(Number(item.price));
            }
            return Array.from(prices).sort((a, b) => a - b);
        },
        activeBucketPrice() {
            if (this.bucketPriceFilter !== null) return Number(this.bucketPriceFilter);
            for (const [id, qty] of Object.entries(this.draftCart)) {
                if (qty > 0 && this.catalog[id]?.bucketEligible) {
                    return Number(this.catalog[id].price);
                }
            }
            return null;
        },
        matchesFilter(itemId) {
            const item = this.catalog[itemId];
            if (!item) return true;
            if (this.primaryTab === 'kitchen' && item.station !== 'kitchen') return false;
            if (this.primaryTab === 'bar' && item.station !== 'bar') return false;
            if (this.primaryTab === 'bucket') {
                if (!item.bucketEligible) return false;
                const bp = this.activeBucketPrice();
                if (bp !== null && Number(item.price) !== bp) return false;
            } else if (this.activeCat !== null && Number(item.catId) !== Number(this.activeCat)) {
                return false;
            }
            if (this.tempFilter !== 'all' && item.temp !== this.tempFilter) return false;
            if (this.searchQuery.trim() !== '' && !item.search.includes(this.searchQuery.trim().toLowerCase())) return false;
            return true;
        },
        tapItem(itemId) {
            this.cartNotice = '';
            if (! this.selectedTabId) {
                this.counterModal = true;
                this.cartNotice = 'Start a Walk-In table timer or open a Counter Tab first.';
                return;
            }
            const item = this.catalog[itemId];
            if (!item || item.soldOut) return;

            // Bar non-bucket drinks open the 1-shot & ingredient customization modal
            if (item.station === 'bar' && !item.bucketEligible) {
                this.openCustomize(itemId);
                return;
            }

            const current = this.draftCart[itemId] || 0;
            if (item.max !== null && (current + 1) > item.max) {
                this.cartNotice = `Only ${item.max} serving(s) of ${item.name} available in stock.`;
                return;
            }
            this.draftCart = { ...this.draftCart, [itemId]: current + 1 };
        },
        openCustomize(itemId) {
            this.customItemId = itemId;
            this.customRemoved = [];
            this.customAddons = {};
            this.customIce = false;
            this.customizeModal = true;
        },
        toggleRemoveIng(ingId) {
            if (this.customRemoved.includes(ingId)) {
                this.customRemoved = this.customRemoved.filter(id => id !== ingId);
            } else {
                this.customRemoved = [...this.customRemoved, ingId];
            }
        },
        incAddon(addonId) {
            const cur = this.customAddons[addonId] || 0;
            this.customAddons = { ...this.customAddons, [addonId]: cur + 1 };
        },
        decAddon(addonId) {
            const cur = this.customAddons[addonId] || 0;
            const next = { ...this.customAddons };
            if (cur <= 1) delete next[addonId];
            else next[addonId] = cur - 1;
            this.customAddons = next;
        },
        filteredAddonShots() {
            const item = this.catalog[this.customItemId];
            if (!item) return [];
            const cat = (item.catName || '').toLowerCase();
            const isCoffeeOrNonAlc = cat.includes('coffee') || cat.includes('non-alcoholic');
            if (isCoffeeOrNonAlc) {
                return (this.addonShots || []).filter(s => {
                    const tags = (s.tags || []).map(t => t.toLowerCase());
                    const isCoffeeTag = tags.length === 0 || tags.some(t => t.includes('coffee') || t.includes('non-alcoholic'));
                    const isShotOrMilk = /shot|espresso|milk/i.test(s.name || '');
                    return isCoffeeTag && isShotOrMilk;
                });
            }
            const isAlcoholic = cat.includes('alcohol') || cat.includes('one shot');
            if (isAlcoholic) {
                return (this.addonShots || []).filter(s => {
                    const tags = (s.tags || []).map(t => t.toLowerCase());
                    return tags.length === 0 || tags.some(t => t.includes('alcohol') || t.includes('one shot'));
                });
            }
            return this.addonShots || [];
        },
        confirmCustomize() {
            const item = this.catalog[this.customItemId];
            if (!item) return;

            const addonsList = [];
            const summary = [];
            let extraPrice = 0;

            if (this.customRemoved.length > 0) {
                for (const rId of this.customRemoved) {
                    const found = (item.ingredients || []).find(i => i.id === rId);
                    if (found) summary.push('No ' + found.name);
                }
            }

            for (const [aId, qty] of Object.entries(this.customAddons)) {
                if (qty > 0) {
                    const shot = this.addonShots.find(s => s.id === Number(aId));
                    if (shot) {
                        extraPrice += shot.price * qty;
                        addonsList.push({ inventory_item_id: shot.id, qty: qty });
                        summary.push('+' + qty + 'x ' + shot.name);
                    }
                }
            }

            if (this.customIce) summary.push('+Ice');

            const unitPrice = Math.round((item.price + extraPrice) * 100) / 100;
            this.draftCustomLines.push({
                uid: Date.now() + '-' + Math.random().toString(36).slice(2, 6),
                id: item.id,
                name: item.name,
                price: unitPrice,
                qty: 1,
                summary: summary.join(', '),
                customizations: {
                    removed: [...this.customRemoved],
                    addons: addonsList,
                    ice: this.customIce,
                },
            });
            this.customizeModal = false;
        },
        decItem(itemId) {
            this.cartNotice = '';
            const current = this.draftCart[itemId] || 0;
            const next = { ...this.draftCart };
            if (current <= 1) {
                delete next[itemId];
            } else {
                next[itemId] = current - 1;
            }
            this.draftCart = next;
        },
        decCustomLine(uid) {
            const idx = this.draftCustomLines.findIndex(l => l.uid === uid);
            if (idx === -1) return;
            if (this.draftCustomLines[idx].qty <= 1) {
                this.draftCustomLines.splice(idx, 1);
            } else {
                this.draftCustomLines[idx].qty -= 1;
            }
        },
        incCustomLine(uid) {
            const idx = this.draftCustomLines.findIndex(l => l.uid === uid);
            if (idx !== -1) {
                this.draftCustomLines[idx].qty += 1;
            }
        },
        removeDraftLine(line) {
            if (line.uid) {
                this.draftCustomLines = this.draftCustomLines.filter(l => l.uid !== line.uid);
            } else {
                const next = { ...this.draftCart };
                delete next[line.id];
                this.draftCart = next;
            }
            this.cartNotice = '';
        },
        draftLines() {
            const std = Object.entries(this.draftCart)
                .filter(([id, qty]) => qty > 0 && this.catalog[id])
                .map(([id, qty]) => ({
                    uid: null,
                    id: Number(id),
                    name: this.catalog[id].name,
                    price: this.catalog[id].price,
                    qty: qty,
                    summary: '',
                    bucketEligible: !!this.catalog[id].bucketEligible,
                    bucketDiscount: Number(this.catalog[id].bucketDiscount || 0),
                    total: Math.round(this.catalog[id].price * qty * 100) / 100,
                    customizations: null,
                }));

            const cust = this.draftCustomLines.map(l => ({
                uid: l.uid,
                id: l.id,
                name: l.name,
                price: l.price,
                qty: l.qty,
                summary: l.summary,
                bucketEligible: false,
                total: Math.round(l.price * l.qty * 100) / 100,
                customizations: l.customizations,
            }));

            return [...std, ...cust];
        },
        bucketUnitsByPrice() {
            const byPrice = {};
            for (const l of this.draftLines()) {
                if (!l.bucketEligible) continue;
                const priceKey = Number(l.price || 0).toFixed(2);
                const disc = Math.max(0, Number(l.bucketDiscount || 0));
                if (!byPrice[priceKey]) byPrice[priceKey] = [];
                for (let i = 0; i < l.qty; i++) {
                    byPrice[priceKey].push(disc);
                }
            }
            return byPrice;
        },
        bucketGroups() {
            const groups = [];
            for (const [priceKey, units] of Object.entries(this.bucketUnitsByPrice())) {
                const count = Math.floor(units.length / 6);
                if (count <= 0) continue;
                let disc = 0;
                for (let g = 0; g < count; g++) {
                    const slice = units.slice(g * 6, g * 6 + 6);
                    disc += Math.min(...slice);
                }
                const numPrice = Number(priceKey);
                const priceLabel = Number.isInteger(numPrice) ? ('₱' + numPrice) : this.formatPeso(numPrice);
                groups.push({
                    priceKey,
                    priceLabel,
                    count,
                    discount: Math.round(disc * 100) / 100,
                });
            }
            return groups;
        },
        bucketCount() {
            return this.bucketGroups().reduce((s, g) => s + g.count, 0);
        },
        bucketDiscountAmount() {
            return Math.round(this.bucketGroups().reduce((s, g) => s + g.discount, 0) * 100) / 100;
        },
        draftSubtotal() {
            const raw = this.draftLines().reduce((sum, l) => sum + l.total, 0);
            return Math.max(0, Math.round((raw - this.bucketDiscountAmount()) * 100) / 100);
        },
        draftPayload() {
            return this.draftLines().map(l => ({
                menu_item_id: l.id,
                quantity: l.qty,
                customizations: l.customizations,
            }));
        },
        openWalkIn(tableId, tableName) {
            this.walkInTableId = tableId;
            this.walkInTableName = tableName;
            this.walkInGuest = `${tableName} Guest`;
            this.walkInNote = '';
            this.walkInDuration = '1';
            this.walkInModal = true;
        },
        openTransfer(sessionId, defaultDestId = null) {
            this.transferSessionId = sessionId;
            this.transferDestId = defaultDestId ? String(defaultDestId) : null;
            this.transferModal = true;
        },
        openCheckoutInstant(totalDue) {
            this.payMethod = 'cash';
            this.isExact = true;
            this.tenderedAmt = Number(totalDue).toFixed(2);
            this.payRef = '';
            this.checkoutModal = true;
        },
        formatPeso(val) {
            return '₱' + Number(val || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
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
            return this.formatPeso(closedAmount + segAmt);
        }
    }"
    x-effect="syncCatalog()"
    class="mx-auto max-w-7xl px-4 pb-24 pt-6 sm:px-6 lg:px-8 lg:pb-6"
>
    <script type="application/json" id="pos-catalog-data">@json($catalogJs)</script>
    <x-flash-banner :message="$flashBanner" type="success" />

    @if ($pendingVerificationCount > 0)
        <div class="mb-5 rounded-lg border border-amber bg-amber/15 px-4 py-3 shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-2.5">
                    <span class="inline-flex h-6 min-w-6 items-center justify-center rounded-full bg-forest px-2 text-xs font-bold tabular-nums text-white">
                        {{ $pendingVerificationCount }}
                    </span>
                    <div>
                        <h2 class="text-sm font-semibold text-forest">
                            Pending Online Payment Verification ({{ $pendingVerificationCount }})
                        </h2>
                        <p class="text-xs text-charcoal/75">
                            Online reservation proof(s) waiting for review so the table can be confirmed.
                        </p>
                    </div>
                </div>
                <a
                    href="{{ route('cashier.reservations') }}"
                    wire:navigate.hover
                    class="inline-flex items-center gap-1.5 rounded-lg bg-forest px-3.5 py-1.5 text-xs font-semibold text-white transition hover:bg-pine"
                >
                    Inspect &amp; Verify →
                </a>
            </div>
        </div>
    @endif

    @if ($readyToServeItems->isNotEmpty())
        <div class="mb-5 rounded-lg border-2 border-selected bg-selected/10 p-4 shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-2.5">
                    <span class="inline-block h-3 w-3 animate-pulse rounded-full bg-selected"></span>
                    <div>
                        <h2 class="text-sm font-semibold text-forest">Food Ready to Serve ({{ $readyToServeItems->count() }})</h2>
                        <p class="text-xs text-charcoal/75">Kitchen marked these dishes ready at the pass. Tap Picked Up once delivered to the table.</p>
                    </div>
                </div>
                <button
                    type="button"
                    wire:click="acknowledgeAllPickups"
                    class="rounded-lg bg-forest px-3 py-1.5 text-xs font-semibold text-white transition hover:bg-pine"
                >
                    Mark All Picked Up
                </button>
            </div>

            <div class="mt-3 flex flex-wrap gap-2">
                @foreach ($readyToServeItems as $ready)
                    @php
                        $rTab = $ready->order?->tab;
                        $rSeg = $rTab?->tableSession?->segments?->sortByDesc('id')->first();
                        $rTarget = $rSeg?->table?->name ? "{$rSeg->table->name} · {$rTab->customer_name}" : ($rTab?->customer_name ?? 'Counter');
                    @endphp
                    <div class="flex items-center gap-2.5 rounded-lg border border-selected/40 bg-white px-3 py-2 text-xs shadow-xs">
                        <div>
                            <span class="font-bold text-forest">{{ $ready->quantity }}× {{ $ready->name }}</span>
                            <span class="ml-1 text-charcoal/70">→ {{ $rTarget }}</span>
                            @if ($ready->served_at)
                                <span class="ml-1 text-[10px] tabular-nums text-charcoal/50">({{ $ready->served_at->format('g:i A') }})</span>
                            @endif
                        </div>
                        <button
                            type="button"
                            wire:click="acknowledgeKitchenPickup({{ $ready->id }})"
                            class="rounded-md bg-selected px-2.5 py-1 text-[11px] font-semibold text-white transition hover:bg-forest"
                        >
                            Picked Up ✓
                        </button>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    @if ($barPendingItems->isNotEmpty())
        <div class="mb-5 rounded-lg border border-amber bg-amber/15 p-4 shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 class="text-sm font-semibold text-forest">Bar &amp; Coffee Queue ({{ $barPendingItems->count() }})</h2>
                    <p class="text-xs text-charcoal/70">Prepare drinks or espresso first to unlock Serve.</p>
                </div>
            </div>

            <div class="mt-3 flex flex-wrap gap-2.5">
                @foreach ($barPendingItems as $barItem)
                    @php
                        $bTab = $barItem->order?->tab;
                        $bSeg = $bTab?->tableSession?->segments?->sortByDesc('id')->first();
                        $bTarget = $bSeg?->table?->name ? "{$bSeg->table->name} · {$bTab->customer_name}" : ($bTab?->customer_name ?? 'Counter');
                        $barPrepared = $barItem->prepared_at !== null;
                    @endphp
                    <div class="flex items-center gap-3 rounded-lg border border-sage bg-white px-3 py-2 text-xs shadow-xs">
                        <div>
                            <div class="font-semibold text-charcoal">{{ $barItem->quantity }}× {{ $barItem->name }}</div>
                            <div class="text-[11px] text-charcoal/60">{{ $bTarget }}</div>
                        </div>

                        <div class="flex items-center gap-1.5">
                            @if (! $barPrepared)
                                <button
                                    type="button"
                                    wire:click="prepareBarItem({{ $barItem->id }})"
                                    class="rounded-md border border-amber bg-amber/25 px-2.5 py-1 text-[11px] font-semibold text-charcoal transition hover:bg-amber"
                                >
                                    Prepare
                                </button>
                            @else
                                <span class="rounded-md border border-selected/30 bg-selected/15 px-2 py-1 text-[10px] font-semibold text-selected">
                                    Preparing ✓
                                </span>
                            @endif

                            <button
                                type="button"
                                wire:click="serveBarItem({{ $barItem->id }})"
                                @disabled(! $barPrepared)
                                @class([
                                    'inline-flex items-center gap-1 rounded-md px-2.5 py-1 text-[11px] font-semibold transition',
                                    'bg-forest text-white hover:bg-pine' => $barPrepared,
                                    'cursor-not-allowed border border-sage bg-canvas text-charcoal/40' => ! $barPrepared,
                                ])
                            >
                                @if (! $barPrepared)
                                    <svg class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M16 11V7a4 4 0 00-8 0v4M5 11h14a2 2 0 012 2v7a2 2 0 01-2 2H5a2 2 0 01-2-2v-7a2 2 0 012-2z" /></svg>
                                @endif
                                <span>Serve</span>
                            </button>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    @error('table')
        <div class="mb-5 rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>
    @enderror

    @error('session')
        <div class="mb-5 rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>
    @enderror

    <!-- SECTION 1: LIVE 5-TABLE FLOOR DECK -->
    <section>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="text-lg font-semibold tracking-tight text-forest">Billiard Floor — Live Timers</h1>
                <p class="text-xs text-charcoal/60">
                    Per-minute prorating (minutes × rate / 60) · Zero segment erasures on table transfer
                </p>
            </div>
            <div class="flex items-center gap-2">
                <button
                    type="button"
                    wire:click="$refresh"
                    wire:loading.attr="disabled"
                    class="inline-flex items-center gap-1.5 rounded-lg border border-sage bg-white px-3 py-1.5 text-xs font-medium text-charcoal shadow-sm transition hover:border-pine hover:text-forest disabled:opacity-50"
                >
                    <span wire:loading.remove wire:target="$refresh">↻ Refresh</span>
                    <span wire:loading wire:target="$refresh">Syncing…</span>
                </button>
                <a href="{{ route('cashier.matrix') }}" wire:navigate.hover class="inline-flex items-center gap-1.5 rounded-lg border border-sage bg-white px-3 py-1.5 text-xs font-medium text-charcoal shadow-sm transition hover:border-pine hover:text-forest">
                    View Full 3 PM – 1 AM Matrix & Queue →
                </a>
            </div>
        </div>

        <div class="mt-3.5 grid gap-3.5 sm:grid-cols-2 md:grid-cols-3 xl:grid-cols-5">
            @foreach ($tables as $table)
                @php
                    $activePair = $activeByTableId[$table->id] ?? null;
                    $activeSeg = $activePair['segment'] ?? null;
                    $activeSession = $activePair['session'] ?? null;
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
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-1.5">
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
                                <span class="inline-flex shrink-0 items-center gap-1 whitespace-nowrap rounded-full bg-forest px-2 py-0.5 text-[11px] font-medium text-white">
                                    <span class="h-1.5 w-1.5 rounded-full bg-lime"></span>
                                    Playing
                                </span>
                            @elseif ($slotRes)
                                <span class="inline-flex shrink-0 items-center gap-1 whitespace-nowrap rounded-full border border-sage bg-surface px-2 py-0.5 text-[11px] font-medium text-forest">
                                    Reserved
                                </span>
                            @else
                                <span class="inline-flex shrink-0 items-center gap-1 whitespace-nowrap rounded-full border border-sage bg-canvas px-2 py-0.5 text-[11px] font-medium text-charcoal/65">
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

                                @if ($activeSession->is_open_time)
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
                                @else
                                    @php
                                        $closedSegsMinutes = 0;
                                        foreach ($activeSession->segments as $seg) {
                                            if ($seg->ended_at !== null) {
                                                $closedSegsMinutes += (int) $seg->minutes;
                                            }
                                        }
                                        $sessionStart = $activeSession->started_at ?? $activeSeg->started_at;
                                        $sessionEnd = $activeSession->scheduled_end_at ?? $sessionStart->addHour();
                                        $totalFixedMinutes = max(60, (int) round($sessionStart->diffInSeconds($sessionEnd) / 60));
                                        $remainingFixedMinutes = max(0, $totalFixedMinutes - $closedSegsMinutes);
                                        $fixedFee = round($closedSegsTotal + ($remainingFixedMinutes * ((float) $activeSeg->hourly_rate / 60)), 2);
                                    @endphp
                                    <div class="mt-1.5 text-sm font-semibold tabular-nums text-forest">
                                        {{ $sessionStart->format('g:i A') }} – {{ $sessionEnd->format('g:i A') }}
                                    </div>
                                    <div class="mt-0.5 text-[11px] text-charcoal/60">
                                        Auto-available at {{ $sessionEnd->format('g:i A') }}
                                    </div>

                                    <div class="mt-1.5 flex items-baseline justify-between text-xs">
                                        <span class="text-charcoal/60">Fixed fee</span>
                                        <span class="font-semibold tabular-nums text-charcoal">₱{{ number_format($fixedFee, 2) }}</span>
                                    </div>

                                    @if (isset($upcomingConflictByTableId[$table->id]))
                                        @php $upConf = $upcomingConflictByTableId[$table->id]; @endphp
                                        <div class="mt-1.5 rounded border border-amber bg-amber/20 px-2 py-1 text-[10px] font-medium text-charcoal">
                                            Next booked: {{ $upConf['label'] }} ({{ $upConf['code'] }})
                                        </div>
                                    @endif
                                @endif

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
                                        @click="if (selectedTabId !== {{ $activeSession->tab->id }}) { draftCart = {}; $wire.selectTab({{ $activeSession->tab->id }}); } document.getElementById('fnb-pos-section')?.scrollIntoView({ behavior: 'smooth', block: 'start' });"
                                        @class([
                                            'touch-manipulation rounded-lg border px-2.5 py-2 text-xs font-medium transition',
                                            'border-forest bg-forest text-white' => $selectedTabId === $activeSession->tab->id,
                                            'border-sage bg-surface text-charcoal hover:border-pine' => $selectedTabId !== $activeSession->tab->id,
                                        ])
                                    >
                                        {{ $selectedTabId === $activeSession->tab->id ? 'F&B Tab ↓' : 'F&B Tab' }}
                                    </button>
                                @endif

                                <button
                                    type="button"
                                    @click="openTransfer({{ $activeSession->id }}, {{ $vacantTables->first()?->id ?? 'null' }})"
                                    class="touch-manipulation rounded-lg border border-sage bg-white px-2.5 py-2 text-xs font-medium text-charcoal transition hover:border-pine hover:text-forest"
                                >
                                    Transfer
                                </button>
                            </div>

                            <div class="grid grid-cols-2 gap-1.5">
                                <button
                                    type="button"
                                    wire:click="stopTimer({{ $activeSession->id }})"
                                    wire:loading.attr="disabled"
                                    class="touch-manipulation rounded-lg border border-sage bg-white px-2.5 py-2 text-xs font-medium text-charcoal/80 transition hover:border-amber hover:bg-amber/15 disabled:opacity-50"
                                >
                                    <span wire:loading.remove wire:target="stopTimer({{ $activeSession->id }})">Stop Timer</span>
                                    <span wire:loading wire:target="stopTimer({{ $activeSession->id }})">Stopping…</span>
                                </button>

                                @if (! $activeSession->is_open_time)
                                    <button
                                        type="button"
                                        wire:click="extendSession({{ $activeSession->id }})"
                                        wire:loading.attr="disabled"
                                        class="touch-manipulation rounded-lg border border-forest bg-white px-2.5 py-2 text-xs font-medium text-forest transition hover:bg-surface disabled:opacity-50"
                                    >
                                        <span wire:loading.remove wire:target="extendSession({{ $activeSession->id }})">+1 hr</span>
                                        <span wire:loading wire:target="extendSession({{ $activeSession->id }})">Extending…</span>
                                    </button>
                                @elseif ($activeSession->tab)
                                    @if ($selectedTab?->id === $activeSession->tab->id && $billingPreview)
                                        <button
                                            type="button"
                                            @click="openCheckoutInstant({{ $billingPreview['total_due'] }})"
                                            class="touch-manipulation rounded-lg bg-pine px-2.5 py-2 text-xs font-medium text-white transition hover:bg-forest"
                                        >
                                            Checkout
                                        </button>
                                    @else
                                        <button
                                            type="button"
                                            wire:click="openCheckoutForTab({{ $activeSession->tab->id }})"
                                            class="touch-manipulation rounded-lg bg-pine px-2.5 py-2 text-xs font-medium text-white transition hover:bg-forest"
                                        >
                                            Checkout
                                        </button>
                                    @endif
                                @endif
                            </div>

                            @if (! $activeSession->is_open_time)
                                <button
                                    type="button"
                                    wire:click="switchToOpenTime({{ $activeSession->id }})"
                                    wire:loading.attr="disabled"
                                    class="touch-manipulation w-full rounded-lg bg-forest px-2.5 py-2 text-xs font-medium text-white transition hover:bg-pine disabled:opacity-50"
                                >
                                    <span wire:loading.remove wire:target="switchToOpenTime({{ $activeSession->id }})">Open Time</span>
                                    <span wire:loading wire:target="switchToOpenTime({{ $activeSession->id }})">Switching…</span>
                                </button>
                            @endif
                        @elseif ($slotRes)
                            <div class="rounded-lg border border-sage bg-canvas px-2.5 py-1.5 text-center text-[11px] text-charcoal/60">
                                {{ $slotRes->status === ReservationStatus::Confirmed ? 'Auto-starts at slot time' : 'Locked for current slot' }}
                            </div>
                        @else
                            <button
                                type="button"
                                @click="openWalkIn({{ $table->id }}, '{{ addslashes($table->name) }}')"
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

    <!-- SECTION 2: SPLIT-SCREEN F&B POS + UNIFIED OPEN TAB (side-by-side on Tablet md+ & Desktop) -->
    <section id="fnb-pos-section" class="mt-8 grid scroll-mt-20 items-start gap-5 md:grid-cols-12">
        <!-- LEFT: MENU & LIVE STOCK AVAILABILITY (0ms instant category & search filtering) -->
        <div class="min-w-0 md:col-span-7">
            <div class="rounded-lg border border-sage bg-surface p-4 sm:p-5">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h2 class="text-base font-semibold text-forest">Food, Café & Bar Menu</h2>
                        <p class="text-xs text-charcoal/60">Auto Sold-Out from kitchen stock · Live bottle/can counts on bar drinks</p>
                    </div>

                    <div class="flex w-full items-center gap-2 sm:w-auto">
                        <input
                            type="search"
                            x-model="searchQuery"
                            placeholder="Search menu..."
                            class="w-full rounded-lg border-sage bg-white px-3 py-1.5 text-sm text-charcoal placeholder:text-charcoal/40 focus:border-pine focus:ring-pine sm:w-52"
                        >
                        <!-- Mobile (< 768px) Compact Subcategory Dropdown -->
                        <select
                            x-show="primaryTab !== 'bucket'"
                            x-model="activeCat"
                            class="w-40 shrink-0 rounded-lg border-sage bg-white px-2.5 py-1.5 text-xs font-medium text-charcoal focus:border-pine focus:ring-pine md:hidden"
                        >
                            <option value="">All Categories</option>
                            @foreach ($categories as $category)
                                <template x-if="primaryTab === 'all' || primaryTab === '{{ $category->station->value }}'">
                                    <option value="{{ $category->id }}">{{ $category->name }}</option>
                                </template>
                            @endforeach
                        </select>
                    </div>
                </div>

                @php
                    $posCounts = [
                        'all' => $menuItems->count(),
                        'kitchen' => $menuItems->filter(fn ($m) => $m->category?->station === Station::Kitchen)->count(),
                        'bar' => $menuItems->filter(fn ($m) => $m->category?->station === Station::Bar)->count(),
                        'bucket' => $menuItems->filter(fn ($m) => (bool) $m->is_bucket_eligible)->count(),
                    ];
                @endphp

                <!-- ROW 1: 4 Fixed Primary Tabs -->
                <div wire:ignore class="mt-3.5 flex flex-wrap gap-2">
                    @foreach ([
                        'all' => 'All Items',
                        'kitchen' => 'Kitchen',
                        'bar' => 'Bar & Café',
                        'bucket' => 'Bucket Eligible',
                    ] as $pKey => $pLabel)
                        <button
                            type="button"
                            wire:key="pos-primary-{{ $pKey }}"
                            @click="primaryTab = '{{ $pKey }}'; activeCat = null; bucketPriceFilter = null"
                            :class="primaryTab === '{{ $pKey }}' ? '!bg-[#1B4332] !text-white !border-[#1B4332]' : '!bg-[#FFFDF5] !text-[#1F2937] !border-[#D9D0B8] hover:!border-pine'"
                            class="touch-manipulation inline-flex items-center gap-1.5 whitespace-nowrap rounded-lg border px-3 py-1.5 text-xs font-semibold shadow-sm transition"
                        >
                            <x-menu-category-icon :type="$pKey" />
                            <span>{{ $pLabel }} ({{ $posCounts[$pKey] }})</span>
                        </button>
                    @endforeach
                </div>

                <!-- ROW 2: Desktop & Tablet (>= 768px) Single-Line Horizontal-Scroll Subcategory Strip -->
                <div
                    wire:ignore
                    x-cloak
                    x-show="primaryTab !== 'bucket'"
                    class="mt-2.5 hidden flex-nowrap items-center gap-2 overflow-x-auto pb-1 whitespace-nowrap md:flex"
                >
                    <button
                        type="button"
                        wire:key="pos-subcat-all"
                        @click="activeCat = null"
                        :class="(activeCat === null || activeCat === '') ? '!bg-[#1B4332] !text-white !border-[#1B4332]' : '!bg-[#FFFDF5] !text-[#1F2937] !border-[#D9D0B8] hover:!border-pine'"
                        class="touch-manipulation inline-flex shrink-0 items-center gap-1.5 rounded-lg border px-2.5 py-1 text-xs font-medium transition"
                    >
                        <x-menu-category-icon type="all" />
                        <span>All</span>
                    </button>
                    @foreach ($categories as $category)
                        <button
                            type="button"
                            wire:key="pos-cat-{{ $category->id }}"
                            x-show="primaryTab === 'all' || primaryTab === '{{ $category->station->value }}'"
                            @click="activeCat = {{ $category->id }}"
                            :class="Number(activeCat) === {{ $category->id }} ? '!bg-[#1B4332] !text-white !border-[#1B4332]' : '!bg-[#FFFDF5] !text-[#1F2937] !border-[#D9D0B8] hover:!border-pine'"
                            class="touch-manipulation inline-flex shrink-0 items-center gap-1.5 rounded-lg border px-2.5 py-1 text-xs font-medium transition"
                        >
                            <x-menu-category-icon :name="$category->name" />
                            <span>{{ $category->name }}</span>
                        </button>
                    @endforeach
                </div>

                <!-- Bucket Mix & Match Same-Price Filter -->
                <div wire:ignore x-cloak x-show="primaryTab === 'bucket'" class="mt-2.5 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-lime bg-lime/10 px-3 py-2 text-xs">
                    <div class="flex flex-wrap items-center gap-1.5">
                        <span class="font-semibold text-forest">Bucket Price:</span>
                        <button
                            type="button"
                            @click="bucketPriceFilter = null"
                            :style="activeBucketPrice() === null ? 'background-color:#1b4332;color:#ffffff;border-color:#1b4332;' : 'background-color:#ffffff;color:#1f2937;'"
                            :class="activeBucketPrice() === null ? '' : 'border border-sage hover:border-pine'"
                            class="rounded px-2.5 py-1 text-[11px] font-medium transition"
                        >
                            All
                        </button>
                        <template x-for="bp in bucketPriceOptions()" :key="bp">
                            <button
                                type="button"
                                @click="bucketPriceFilter = bp"
                                :style="activeBucketPrice() === bp ? 'background-color:#1b4332;color:#ffffff;border-color:#1b4332;' : 'background-color:#ffffff;color:#1f2937;'"
                                :class="activeBucketPrice() === bp ? '' : 'border border-sage hover:border-pine'"
                                class="rounded px-2.5 py-1 text-[11px] font-semibold tabular-nums transition"
                                x-text="formatPeso(bp)"
                            ></button>
                        </template>
                    </div>
                    <span class="text-[11px] font-medium text-forest">
                        Mix &amp; match any 6 same-price drinks · <strong x-text="(draftLines().filter(l => l.bucketEligible).reduce((s, l) => s + l.qty, 0) % 6) + ' / 6'"></strong>
                    </span>
                </div>

                <!-- Hot / Cold Drink Filter -->
                <div wire:ignore class="mt-2.5 flex flex-wrap items-center gap-1.5 text-[11px]">
                    <span class="font-medium text-charcoal/55">Drink Temp:</span>
                    @foreach (['all' => 'All', 'hot' => 'Hot Drinks', 'cold' => 'Cold Drinks'] as $tKey => $tLabel)
                        <button
                            type="button"
                            @click="tempFilter = '{{ $tKey }}'"
                            :class="tempFilter === '{{ $tKey }}' ? 'border-pine bg-pine/15 font-semibold text-forest' : 'border-sage bg-white text-charcoal/70 hover:border-pine'"
                            class="touch-manipulation rounded-full border px-2.5 py-0.5 transition"
                        >
                            {{ $tLabel }}
                        </button>
                    @endforeach
                </div>

                <div x-cloak x-show="cartNotice !== ''" x-text="cartNotice" class="mt-3 rounded-lg border border-amber bg-amber/20 px-3.5 py-2 text-xs font-medium text-charcoal"></div>

                @error('cart')
                    <div class="mt-3 rounded-lg border border-red-300 bg-red-50 px-3.5 py-2.5 text-xs font-medium text-red-800">
                        {{ $message }}
                    </div>
                @enderror

                <!-- Menu Grid -->
                <div class="mt-4 grid gap-3 sm:grid-cols-2 md:grid-cols-1 lg:grid-cols-2">
                    @foreach ($menuItems as $item)
                        @php
                            $soldOut = $item->isSoldOut();
                            $servings = $item->availableServings();
                            $isBar = $item->category->station === Station::Bar;
                            $depletedNames = $soldOut ? $item->depletedIngredientNames() : [];
                        @endphp

                        <button
                            type="button"
                            x-show="matchesFilter({{ $item->id }})"
                            @click="tapItem({{ $item->id }})"
                            @disabled($soldOut)
                            @class([
                                'group relative flex flex-col justify-between rounded-lg border p-3.5 text-left transition active:scale-[0.99]',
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
                    @endforeach
                </div>
            </div>
        </div>

        <!-- RIGHT: UNIFIED OPEN TAB & BILLING -->
        <div id="open-tab-panel" class="min-w-0 scroll-mt-20 md:sticky md:top-20 md:col-span-5 md:max-h-[calc(100vh-6rem)] md:overflow-y-auto">
            <div class="rounded-lg border border-sage bg-surface p-4 sm:p-5">
                <div class="flex items-center justify-between gap-2">
                    <div>
                        <h2 class="text-base font-semibold text-forest">Unified Open Tab</h2>
                        <p class="text-xs text-charcoal/60">Table play + F&B rounds on one bill</p>
                    </div>
                    <button
                        type="button"
                        @click="counterName = ''; counterModal = true"
                        class="rounded-lg border border-sage bg-white px-3 py-1.5 text-xs font-medium text-forest shadow-sm transition hover:border-pine"
                    >
                        + Counter Tab
                    </button>
                </div>

                @if ($openTabs->isNotEmpty())
                    <div class="mt-3 flex flex-wrap items-center gap-3 text-[11px] text-charcoal/70">
                        <span class="inline-flex items-center gap-1"><span class="h-2 w-2 rounded-full bg-amber"></span> In Queue</span>
                        <span class="inline-flex items-center gap-1"><span class="h-2 w-2 rounded-full bg-sky-500"></span> Preparing</span>
                        <span class="inline-flex items-center gap-1"><span class="h-2 w-2 rounded-full bg-selected"></span> Serving</span>
                        <span class="inline-flex items-center gap-1"><span class="h-2 w-2 rounded-full bg-forest"></span> Selected</span>
                    </div>

                    <div class="mt-2 flex gap-1.5 overflow-x-auto pb-1">
                        @foreach ($openTabs as $tabItem)
                            @php
                                $isSelectedTab = $selectedTab?->id === $tabItem->id;
                                $confirmedOrders = $tabItem->orders->where('status', OrderStatus::Confirmed);
                                $tabItems = $confirmedOrders->flatMap->items;
                                $hasReadyToServe = $tabItems->contains(fn ($i) => $i->kitchen_status === KitchenStatus::Served && $i->picked_up_at === null);
                                $hasPreparingStarted = $tabItems->contains(fn ($i) => $i->kitchen_status === KitchenStatus::Preparing && $i->prepared_at !== null);
                                $hasInQueue = $tabItems->contains(fn ($i) => $i->kitchen_status === KitchenStatus::Preparing && $i->prepared_at === null);

                                $liveState = $hasReadyToServe
                                    ? 'serving'
                                    : ($hasPreparingStarted
                                        ? 'preparing'
                                        : ($hasInQueue ? 'queue' : 'idle'));

                                $tabStatus = $isSelectedTab ? 'selected' : $liveState;
                            @endphp
                            <button
                                type="button"
                                @click="draftCart = {}; $wire.selectTab({{ $tabItem->id }})"
                                @class([
                                    'touch-manipulation inline-flex items-center gap-1.5 whitespace-nowrap rounded-lg px-3 py-1.5 text-xs font-medium transition',
                                    'bg-forest text-white shadow-sm' => $tabStatus === 'selected',
                                    'ring-2 ring-sky-400' => $isSelectedTab && $liveState === 'preparing',
                                    'ring-2 ring-amber' => $isSelectedTab && $liveState === 'queue',
                                    'ring-2 ring-lime' => $isSelectedTab && $liveState === 'serving',
                                    'border border-sky-300 bg-sky-50 text-sky-900 hover:border-sky-500' => $tabStatus === 'preparing',
                                    'border border-amber bg-amber/20 text-charcoal hover:border-pine' => $tabStatus === 'queue',
                                    'border border-selected/40 bg-lime/15 text-forest hover:border-selected' => $tabStatus === 'serving',
                                    'border border-sage bg-white text-charcoal hover:border-pine' => $tabStatus === 'idle',
                                ])
                            >
                                @if ($liveState === 'preparing')
                                    <span class="h-2 w-2 rounded-full bg-sky-400"></span>
                                @elseif ($liveState === 'queue')
                                    <span class="h-2 w-2 rounded-full bg-amber"></span>
                                @elseif ($liveState === 'serving')
                                    <span class="h-2 w-2 rounded-full bg-lime"></span>
                                @endif
                                <span>{{ $tabItem->customer_name }}</span>
                                <span class="opacity-70">({{ $tabItem->type->value === 'table' ? 'Table' : 'Counter' }})</span>
                            </button>
                        @endforeach
                    </div>
                @endif

                @if ($selectedTab && $billingPreview)
                    @php
                        $selectedReadyCount = $selectedTab->orders
                            ->where('status', OrderStatus::Confirmed)
                            ->flatMap->items
                            ->where('station', Station::Kitchen->value)
                            ->where('kitchen_status', KitchenStatus::Served->value)
                            ->whereNull('picked_up_at')
                            ->count();
                    @endphp
                    <div class="mt-4 space-y-4">
                        <div class="rounded-lg border border-sage bg-white p-3.5 shadow-sm">
                            <div class="flex items-start justify-between gap-2">
                                <div>
                                    <div class="text-sm font-semibold text-charcoal">{{ $selectedTab->customer_name }}</div>
                                    <div class="text-xs tabular-nums text-charcoal/55">{{ $selectedTab->code }} · {{ $selectedTab->type->label() }}</div>
                                </div>
                                <div class="flex flex-wrap items-center gap-1.5">
                                    @if ($selectedReadyCount > 0)
                                        <button
                                            type="button"
                                            wire:click="acknowledgeTabPickups({{ $selectedTab->id }})"
                                            wire:loading.attr="disabled"
                                            wire:target="acknowledgeTabPickups"
                                            class="touch-manipulation inline-flex items-center gap-1 rounded-lg bg-selected px-2.5 py-1 text-[11px] font-semibold text-white shadow-xs transition hover:bg-forest disabled:opacity-50"
                                        >
                                            <span wire:loading.remove wire:target="acknowledgeTabPickups">Picked Up ✓ ({{ $selectedReadyCount }})</span>
                                            <span wire:loading wire:target="acknowledgeTabPickups">Saving…</span>
                                        </button>
                                    @endif
                                    @if ($selectedTab->tableSession)
                                        <span class="rounded-full border border-sage bg-surface px-2.5 py-0.5 text-[11px] font-medium text-forest">
                                            {{ $selectedTab->tableSession->status->label() }}
                                        </span>
                                    @endif
                                </div>
                            </div>

                            @if ($selectedTab->tableSession && $selectedTab->tableSession->segments->isNotEmpty())
                                <div class="mt-3 space-y-1 border-t border-sage pt-2.5 text-xs">
                                    <div class="font-medium text-charcoal/70">Billiard Segments</div>
                                    @foreach ($selectedTab->tableSession->segments as $segIdx => $seg)
                                        <div class="flex items-center justify-between gap-2 tabular-nums text-charcoal/80">
                                            <span>
                                                Seg {{ $segIdx + 1 }}: {{ $seg->table?->name }}
                                                @if ($seg->ended_at === null)
                                                    <span class="font-medium text-selected">(live)</span>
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

                        <!-- Instant 0ms Draft Round Builder -->
                        <div class="rounded-lg border border-sage bg-white p-3.5 shadow-sm">
                            <div class="flex items-center justify-between">
                                <span class="text-xs font-semibold uppercase tracking-wide text-forest">New Order Round (Draft)</span>
                                <button
                                    type="button"
                                    x-show="draftLines().length > 0"
                                    @click="draftCart = {}; draftCustomLines = []; cartNotice = ''"
                                    class="text-xs text-charcoal/50 hover:text-red-700"
                                >Clear</button>
                            </div>

                            <p x-show="draftLines().length === 0" class="mt-2.5 text-xs text-charcoal/50">
                                Tap any available dish or drink on the left to build a round instantaneously.
                            </p>

                            <div x-show="draftLines().length > 0">
                                <div class="mt-3 divide-y divide-sage">
                                    <template x-for="line in draftLines()" :key="line.uid || ('std-' + line.id)">
                                        <div class="py-2 first:pt-0 last:pb-0">
                                            <div class="flex items-center justify-between gap-2">
                                                <div class="min-w-0">
                                                    <div class="truncate text-xs font-semibold text-charcoal" x-text="line.name"></div>
                                                    <div class="text-[11px] tabular-nums text-charcoal/55" x-text="formatPeso(line.price) + ' each'"></div>
                                                    <div x-show="line.summary" class="text-[11px] font-medium text-pine" x-text="line.summary"></div>
                                                </div>

                                                <div class="flex items-center gap-2">
                                                    <div class="inline-flex items-center rounded-lg border border-sage bg-canvas">
                                                        <button type="button" @click="line.uid ? decCustomLine(line.uid) : decItem(line.id)" class="touch-manipulation px-3 py-1.5 text-xs font-semibold text-charcoal hover:text-forest">−</button>
                                                        <span class="px-2.5 text-xs font-semibold tabular-nums" x-text="line.qty"></span>
                                                        <button type="button" @click="line.uid ? incCustomLine(line.uid) : tapItem(line.id)" class="touch-manipulation px-3 py-1.5 text-xs font-semibold text-charcoal hover:text-forest">+</button>
                                                    </div>
                                                    <span class="w-16 text-right text-xs font-semibold tabular-nums text-charcoal" x-text="formatPeso(line.total)"></span>
                                                    <button
                                                        type="button"
                                                        @click="removeDraftLine(line)"
                                                        class="touch-manipulation rounded p-1 text-xs font-semibold text-charcoal/45 transition hover:bg-red-50 hover:text-red-700"
                                                        title="Remove item"
                                                        aria-label="Remove item"
                                                    >✕</button>
                                                </div>
                                            </div>
                                        </div>
                                    </template>
                                </div>

                                <div x-cloak x-show="bucketGroups().length > 0" class="mt-2.5 space-y-1.5">
                                    <template x-for="bg in bucketGroups()" :key="bg.priceKey">
                                        <div class="flex items-center justify-between rounded-lg border border-lime bg-lime/15 px-3 py-1.5 text-xs font-semibold text-forest">
                                            <span x-text="'Bucket (6 pcs · ' + bg.priceLabel + ') × ' + bg.count + ' · Bucket Discount'"></span>
                                            <span class="tabular-nums" x-text="'−' + formatPeso(bg.discount)"></span>
                                        </div>
                                    </template>
                                </div>

                                <div class="mt-3 flex items-center justify-between border-t border-sage pt-3">
                                    <span class="text-xs font-medium text-charcoal/70">Draft Round Subtotal</span>
                                    <span class="text-sm font-semibold tabular-nums text-forest" x-text="formatPeso(draftSubtotal())"></span>
                                </div>

                                <button
                                    type="button"
                                    @click="$wire.submitDraftRound(draftPayload())"
                                    wire:loading.attr="disabled"
                                    wire:target="submitDraftRound"
                                    class="mt-3 w-full rounded-lg bg-forest px-4 py-2.5 text-xs font-semibold text-white shadow-sm transition hover:bg-pine disabled:opacity-55"
                                >
                                    <span wire:loading.remove wire:target="submitDraftRound">Confirm Round & Deduct Stock</span>
                                    <span wire:loading wire:target="submitDraftRound">Confirming & deducting stock…</span>
                                </button>
                            </div>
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
                                                    <div class="flex items-center gap-2">
                                                        <button
                                                            type="button"
                                                            wire:click="markOrderPaid({{ $order->id }})"
                                                            @class([
                                                                'touch-manipulation rounded px-2 py-0.5 text-[10px] font-semibold transition',
                                                                'bg-selected text-white' => $order->is_paid,
                                                                'border border-sage bg-white text-charcoal hover:border-selected hover:text-forest' => ! $order->is_paid,
                                                            ])
                                                        >
                                                            {{ $order->is_paid ? 'Paid ✓' : 'Mark Paid' }}
                                                        </button>
                                                        <button
                                                            type="button"
                                                            @click="voidOrderId = {{ $order->id }}; voidReasonText = ''"
                                                            class="text-[11px] font-medium text-red-700 hover:underline"
                                                        >
                                                            Void Round
                                                        </button>
                                                    </div>
                                                @endif
                                            </div>

                                            <ul class="mt-1.5 space-y-1 text-charcoal/80">
                                                @foreach ($order->items as $oi)
                                                    <li class="flex items-center justify-between gap-2 tabular-nums">
                                                        <span>
                                                            {{ $oi->quantity }}× {{ $oi->name }}
                                                            @if ($oi->kitchen_status)
                                                                <span class="ml-1 rounded border border-sage bg-white px-1.5 py-0.5 text-[10px] text-charcoal/65">
                                                                    {{ $oi->kitchen_status->label() }}
                                                                </span>
                                                            @elseif ($oi->station === Station::Bar)
                                                                <span class="ml-1 rounded border border-sage bg-white px-1.5 py-0.5 text-[10px] text-charcoal/65">
                                                                    {{ $oi->served_at ? 'Served ✓' : ($oi->prepared_at ? 'Preparing' : 'Bar Queue') }}
                                                                </span>
                                                            @endif
                                                        </span>
                                                        <span>₱{{ number_format((float) $oi->line_total, 2) }}</span>
                                                    </li>
                                                @endforeach
                                            </ul>

                                            @if ((float) ($order->bucket_discount ?? 0) > 0)
                                                <div class="mt-1.5 flex items-center justify-between rounded border border-lime bg-lime/15 px-2 py-1 text-[11px] font-semibold tabular-nums text-forest">
                                                    <span>Bucket (6 pcs) × {{ max(1, (int) $order->bucket_count) }} · Bucket Discount</span>
                                                    <span>−₱{{ number_format((float) $order->bucket_discount, 2) }}</span>
                                                </div>
                                            @endif

                                            @if ($order->status === OrderStatus::Void && $order->void_reason)
                                                <div class="mt-1 text-[11px] text-red-700">Reason: {{ $order->void_reason }}</div>
                                            @endif

                                            <div x-cloak x-show="voidOrderId === {{ $order->id }}" class="mt-2.5 space-y-2 border-t border-sage pt-2">
                                                <input
                                                    type="text"
                                                    x-model="voidReasonText"
                                                    placeholder="Reason for voiding (restores stock)..."
                                                    class="w-full rounded-lg border-sage bg-white px-2.5 py-1.5 text-xs"
                                                >
                                                @error('void_reason')
                                                    <div class="text-[11px] text-red-700">{{ $message }}</div>
                                                @enderror
                                                <div class="flex justify-end gap-1.5">
                                                    <button type="button" @click="voidOrderId = null" class="rounded-md border border-sage bg-white px-2.5 py-1 text-xs">Cancel</button>
                                                    <button
                                                        type="button"
                                                        @click="$wire.confirmVoidQuick({{ $order->id }}, voidReasonText)"
                                                        wire:loading.attr="disabled"
                                                        class="rounded-md bg-red-700 px-2.5 py-1 text-xs font-medium text-white disabled:opacity-50"
                                                    >Confirm Void</button>
                                                </div>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        <!-- Running Totals & Instant Checkout Trigger -->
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
                                    <div class="flex justify-between font-medium tabular-nums text-selected">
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
                                @click="openCheckoutInstant({{ $billingPreview['total_due'] }})"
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
                            @click="counterName = ''; counterModal = true"
                            class="mt-4 inline-flex items-center rounded-lg bg-forest px-4 py-2 text-xs font-semibold text-white hover:bg-pine"
                        >
                            + Open Counter Tab
                        </button>
                    </div>
                @endif
            </div>
        </div>
    </section>

    <!-- MODAL 1: INSTANT START WALK-IN TIMER -->
    <div x-cloak x-show="walkInModal" class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-charcoal/40 p-4">
        <div @click.outside="walkInModal = false" class="my-auto max-h-[90vh] w-full max-w-md overflow-y-auto rounded-lg border border-sage bg-canvas p-6 shadow-sm">
            <h3 class="text-base font-semibold text-forest">Start Walk-In — <span x-text="walkInTableName"></span></h3>
            <p class="mt-1 text-xs text-charcoal/60">Opens a live prorated timer and a linked Table Tab for F&B orders.</p>

            <form novalidate @submit.prevent="$wire.startWalkInQuick(walkInTableId, walkInGuest, walkInNote, walkInDuration === 'open' ? 1 : Number(walkInDuration), walkInDuration === 'open').then(() => { walkInModal = false })" class="mt-4 space-y-4">
                <div>
                    <x-input-label value="Customer / Group Name" />
                    <x-text-input x-model="walkInGuest" name="customer_name" type="text" class="mt-1 block w-full text-sm" />
                    <x-input-error :messages="$errors->get('customer_name')" class="mt-1.5" />
                </div>

                <div>
                    <x-input-label value="Play Mode / Duration" />
                    <select x-model="walkInDuration" class="mt-1 block w-full rounded-lg border-sage bg-white text-sm text-charcoal focus:border-pine focus:ring-pine">
                        <option value="1">1 Hour Fixed (Auto-available after 1 hr)</option>
                        <option value="2">2 Hours Fixed</option>
                        <option value="3">3 Hours Fixed</option>
                        <option value="open">Open Time (Live Timer)</option>
                    </select>
                </div>

                <div>
                    <x-input-label value="Notes (optional)" />
                    <x-text-input x-model="walkInNote" type="text" class="mt-1 block w-full text-sm" placeholder="e.g. Cue rental, 4 players" />
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <x-secondary-button @click="walkInModal = false">Cancel</x-secondary-button>
                    <x-primary-button wire:loading.attr="disabled" wire:target="startWalkInQuick">
                        <span wire:loading.remove wire:target="startWalkInQuick">Start Walk-In</span>
                        <span wire:loading wire:target="startWalkInQuick">Starting…</span>
                    </x-primary-button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL 2: INSTANT TRANSFER TABLE -->
    <div
        x-cloak
        x-show="transferModal"
        x-on:table-transferred.window="transferModal = false"
        class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-charcoal/40 p-4"
    >
        <div @click.outside="transferModal = false" class="my-auto max-h-[90vh] w-full max-w-md overflow-y-auto rounded-lg border border-sage bg-canvas p-6 shadow-sm">
            <h3 class="text-base font-semibold text-forest">Transfer Active Table Session</h3>
            <p class="mt-1 text-xs text-charcoal/60">
                Closes the current segment at its snapshotted rate and immediately opens a new segment on the destination table (zero erasures).
            </p>

            <form @submit.prevent="$wire.confirmTransferQuick(transferSessionId, Number(transferDestId || 0))" class="mt-4 space-y-4">
                <div>
                    <x-input-label value="Select Vacant Destination Table" />
                    <div class="mt-2 space-y-2">
                        @forelse ($vacantTables as $vTable)
                            <label class="flex cursor-pointer items-center justify-between rounded-lg border border-sage bg-white px-3.5 py-2.5 text-sm hover:border-pine">
                                <span class="flex items-center gap-2">
                                    <input type="radio" x-model="transferDestId" value="{{ $vTable->id }}" class="text-forest focus:ring-pine">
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
                    <x-input-error :messages="$errors->get('table')" class="mt-1" />
                    <x-input-error :messages="$errors->get('session')" class="mt-1" />
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <x-secondary-button @click="transferModal = false">Cancel</x-secondary-button>
                    @if ($vacantTables->isNotEmpty())
                        <x-primary-button wire:loading.attr="disabled" wire:target="confirmTransferQuick">
                            <span wire:loading.remove wire:target="confirmTransferQuick">Confirm Transfer</span>
                            <span wire:loading wire:target="confirmTransferQuick">Transferring…</span>
                        </x-primary-button>
                    @endif
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL 3: INSTANT COUNTER TAB -->
    <div
        x-cloak
        x-show="counterModal"
        x-data="{ submittingCounter: false }"
        x-on:counter-tab-opened.window="counterModal = false; counterName = ''; submittingCounter = false"
        class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-charcoal/40 p-4"
    >
        <div @click.outside="counterModal = false" class="my-auto max-h-[90vh] w-full max-w-md overflow-y-auto rounded-lg border border-sage bg-canvas p-6 shadow-sm">
            <h3 class="text-base font-semibold text-forest">Open Standalone Counter Tab</h3>
            <p class="mt-1 text-xs text-charcoal/60">For walk-in diners, coffee orders, or bar guests without a billiard table.</p>

            <form
                novalidate
                @submit.prevent="if (submittingCounter) return; submittingCounter = true; $wire.createCounterTabQuick(counterName).finally(() => { submittingCounter = false })"
                class="mt-4 space-y-4"
            >
                <div>
                    <x-input-label value="Customer Name / Counter Label" />
                    <x-text-input x-model="counterName" name="customer_name" type="text" class="mt-1 block w-full text-sm" placeholder="e.g. Counter #1 — Maria" />
                    <x-input-error :messages="$errors->get('customer_name')" class="mt-2" />
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <x-secondary-button @click="counterModal = false">Cancel</x-secondary-button>
                    <x-primary-button x-bind:disabled="submittingCounter" wire:loading.attr="disabled" wire:target="createCounterTabQuick">
                        <span x-show="!submittingCounter" wire:loading.remove wire:target="createCounterTabQuick">Open Tab</span>
                        <span x-cloak x-show="submittingCounter" wire:loading wire:target="createCounterTabQuick">Opening…</span>
                    </x-primary-button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL 4: INSTANT COMBINED CHECKOUT & OFFICIAL RECEIPT -->
    @if ($selectedTab && $billingPreview)
        <div x-cloak x-show="checkoutModal" class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-charcoal/40 p-4">
            <div @click.outside="checkoutModal = false" class="my-auto max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-lg border border-sage bg-canvas p-6 shadow-sm">
                <div class="flex items-start justify-between">
                    <div>
                        <h3 class="text-lg font-semibold text-forest">Combined Checkout — {{ $selectedTab->customer_name }}</h3>
                        <p class="text-xs text-charcoal/60">{{ $selectedTab->code }} · Stops any active timer and issues Official Receipt</p>
                    </div>
                    <button type="button" @click="checkoutModal = false" class="text-sm text-charcoal/50 hover:text-charcoal">✕</button>
                </div>

                @error('tab')
                    <div class="mt-3 rounded-lg border border-red-300 bg-red-50 px-3 py-2 text-xs text-red-800">{{ $message }}</div>
                @enderror
                @error('checkout_error')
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
                            <span>Less: Verified Reservation Payment</span>
                            <span>−₱{{ number_format($billingPreview['prepayment_deduction'], 2) }}</span>
                        </div>
                    @endif
                    @if (($billingPreview['paid_rounds_deduction'] ?? 0) > 0)
                        <div class="flex justify-between gap-2 border-t border-sage pt-2 font-medium tabular-nums text-selected">
                            <span>Less: Already-Paid Order Rounds</span>
                            <span>−₱{{ number_format($billingPreview['paid_rounds_deduction'], 2) }}</span>
                        </div>
                    @endif
                </div>

                <div class="mt-3 flex items-baseline justify-between rounded-lg border border-sage bg-surface px-4 py-3">
                    <span class="text-sm font-semibold text-charcoal">Total Amount Due</span>
                    <span class="text-xl font-bold tabular-nums text-forest">₱{{ number_format($billingPreview['total_due'], 2) }}</span>
                </div>

                <form @submit.prevent="$wire.completeCheckoutQuick({{ $selectedTab->id }}, payMethod, parseFloat(($refs.tenderedInput ? $refs.tenderedInput.value : tenderedAmt) || 0), payRef, isExact, isSplit ? splitLegs : [])" class="mt-4 space-y-4">
                    <div class="flex items-center justify-between rounded-lg border border-sage bg-white px-3 py-2">
                        <label class="flex cursor-pointer items-center gap-2 text-xs font-semibold text-forest">
                            <input type="checkbox" x-model="isSplit" class="rounded border-sage text-forest focus:ring-pine">
                            <span>Split Payment (Multiple People / Methods)</span>
                        </label>
                        <button
                            x-cloak
                            x-show="isSplit"
                            type="button"
                            @click="splitLegs.push({ method: 'cash', amount: '', reference: '', payer: '' })"
                            class="text-xs font-semibold text-pine hover:underline"
                        >+ Add Payer</button>
                    </div>

                    <div x-cloak x-show="isSplit" class="space-y-2.5">
                        <template x-for="(leg, idx) in splitLegs" :key="idx">
                            <div class="rounded-lg border border-sage bg-white p-2.5 text-xs space-y-2">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="font-semibold text-forest" x-text="'Payer #' + (idx + 1)"></span>
                                    <button
                                        x-show="splitLegs.length > 2"
                                        type="button"
                                        @click="splitLegs.splice(idx, 1)"
                                        class="text-red-700 hover:underline"
                                    >Remove</button>
                                </div>
                                <div class="grid grid-cols-3 gap-2">
                                    <select x-model="leg.method" class="rounded border-sage bg-canvas text-xs">
                                        @foreach (PaymentMethod::cases() as $pm)
                                            <option value="{{ $pm->value }}">{{ $pm->label() }}</option>
                                        @endforeach
                                    </select>
                                    <input type="number" step="0.01" min="0" x-model="leg.amount" placeholder="Amount ₱" class="rounded border-sage bg-white px-2 py-1 text-right text-xs tabular-nums">
                                    <input type="text" x-model="leg.payer" placeholder="Name (opt.)" class="rounded border-sage bg-white px-2 py-1 text-xs">
                                </div>
                                <div x-show="leg.method !== 'cash'">
                                    <input type="text" x-model="leg.reference" placeholder="Reference number..." class="w-full rounded border-sage bg-white px-2 py-1 text-xs">
                                </div>
                            </div>
                        </template>
                        <div class="flex justify-between rounded-lg bg-surface px-3 py-2 text-xs font-semibold tabular-nums">
                            <span>Split Total</span>
                            <span class="text-forest" x-text="formatPeso(splitLegs.reduce((s, l) => s + parseFloat(l.amount || 0), 0))"></span>
                        </div>
                        <x-input-error :messages="$errors->get('amount_tendered')" class="mt-1" />
                        <x-input-error :messages="$errors->get('payment_reference')" class="mt-1" />
                    </div>

                    <div x-show="!isSplit" class="space-y-4">
                    <div>
                        <x-input-label value="Payment Method" />
                        <div class="mt-1.5 grid grid-cols-2 gap-2 sm:grid-cols-4">
                            @foreach (PaymentMethod::cases() as $pm)
                                <button
                                    type="button"
                                    @click="payMethod = '{{ $pm->value }}'"
                                    :class="payMethod === '{{ $pm->value }}' ? 'border-forest bg-forest text-white' : 'border-sage bg-white text-charcoal hover:border-pine'"
                                    class="touch-manipulation rounded-lg border px-3 py-2 text-xs font-semibold transition"
                                >
                                    {{ $pm->label() }}
                                </button>
                            @endforeach
                        </div>
                    </div>

                    <div x-show="payMethod === 'cash'">
                        <div class="flex items-center justify-between">
                            <x-input-label value="Cash Tendered (₱)" />
                            <div class="flex gap-1">
                                @foreach (array_unique([$billingPreview['total_due'], 500, 1000, 2000]) as $preset)
                                    @if ($preset >= $billingPreview['total_due'])
                                        @php $isExactPreset = ($preset == $billingPreview['total_due']); @endphp
                                        <button
                                            type="button"
                                            @click="isExact = {{ $isExactPreset ? 'true' : 'false' }}; tenderedAmt = '{{ number_format($preset, 2, '.', '') }}'"
                                            class="touch-manipulation rounded border border-sage bg-white px-2 py-0.5 text-[11px] font-medium tabular-nums hover:border-pine"
                                        >
                                            {{ $isExactPreset ? 'Exact' : '₱'.number_format($preset, 0) }}
                                        </button>
                                    @endif
                                @endforeach
                            </div>
                        </div>
                        <x-text-input
                            x-ref="tenderedInput"
                            x-bind:value="tenderedAmt"
                            @input="isExact = false; tenderedAmt = $event.target.value"
                            type="number"
                            step="0.01"
                            min="0"
                            class="mt-1.5 block w-full text-sm tabular-nums"
                        />
                        <x-input-error :messages="$errors->get('amount_tendered')" class="mt-1.5" />

                        <div class="mt-2 flex justify-between text-xs font-semibold tabular-nums text-pine">
                            <span>Change Due</span>
                            <span x-text="isExact ? '₱0.00' : formatPeso(Math.max(0, (parseFloat(tenderedAmt || 0) - {{ $billingPreview['total_due'] }})))"></span>
                        </div>
                    </div>

                    <div x-cloak x-show="payMethod !== 'cash'">
                        <x-input-label value="Transaction / Reference Number" />
                        <x-text-input x-model="payRef" type="text" class="mt-1.5 block w-full text-sm" placeholder="Enter GCash / Bank / QR reference..." />
                        <x-input-error :messages="$errors->get('payment_reference')" class="mt-1.5" />
                    </div>
                    </div>

                    <div class="flex justify-end gap-2 border-t border-sage pt-4">
                        <x-secondary-button @click="checkoutModal = false">Cancel</x-secondary-button>
                        <x-primary-button wire:loading.attr="disabled" wire:target="completeCheckoutQuick">
                            <span wire:loading.remove wire:target="completeCheckoutQuick">Complete Payment & Issue OR</span>
                            <span wire:loading wire:target="completeCheckoutQuick">Issuing Receipt…</span>
                        </x-primary-button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- TABLET PORTRAIT & MOBILE QUICK-JUMP BAR -->
    <div
        x-cloak
        x-show="selectedTabId && draftLines().length > 0"
        class="no-print fixed inset-x-0 bottom-0 z-30 border-t border-sage bg-white/95 px-4 py-3 shadow-sm backdrop-blur md:hidden"
    >
        <div class="mx-auto flex max-w-2xl items-center justify-between gap-3">
            <div class="text-xs">
                <span class="font-semibold text-forest" x-text="draftLines().reduce((s, l) => s + l.qty, 0) + ' item(s) in draft'"></span>
                <span class="ml-2 font-bold tabular-nums text-charcoal" x-text="formatPeso(draftSubtotal())"></span>
            </div>
            <button
                type="button"
                @click="document.getElementById('open-tab-panel')?.scrollIntoView({ behavior: 'smooth', block: 'start' })"
                class="touch-manipulation rounded-lg bg-forest px-4 py-2 text-xs font-semibold text-white shadow-sm hover:bg-pine"
            >
                Review & Confirm ↓
            </button>
        </div>
    </div>

    <!-- MODAL 5: DRINK CUSTOMIZATION & 1-SHOT ADD-ON MODAL -->
    <div x-cloak x-show="customizeModal" class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-charcoal/45 p-4">
        <div @click.outside="customizeModal = false" class="my-auto max-h-[90vh] w-full max-w-md overflow-y-auto rounded-lg border border-sage bg-canvas p-5 shadow-md">
            <div class="flex items-start justify-between gap-2 border-b border-sage pb-3">
                <div>
                    <h3 class="text-base font-semibold text-forest" x-text="catalog[customItemId]?.name || 'Customize Drink'"></h3>
                    <p class="text-xs text-charcoal/60">
                        Base price: <span class="font-semibold tabular-nums text-forest" x-text="formatPeso(catalog[customItemId]?.price || 0)"></span>
                    </p>
                </div>
                <button type="button" @click="customizeModal = false" class="text-sm text-charcoal/50 hover:text-charcoal">✕</button>
            </div>

            <!-- Default Ingredients (Remove/Less at ₱0) -->
            <div x-show="(catalog[customItemId]?.ingredients || []).length > 0" class="mt-3">
                <div class="text-xs font-semibold uppercase tracking-wide text-charcoal/70">Default Ingredients (Check to Remove / Less · Free)</div>
                <div class="mt-2 flex flex-wrap gap-2">
                    <template x-for="ing in (catalog[customItemId]?.ingredients || [])" :key="ing.id">
                        <label class="inline-flex cursor-pointer items-center gap-1.5 rounded-lg border border-sage bg-white px-2.5 py-1.5 text-xs text-charcoal hover:border-pine">
                            <input
                                type="checkbox"
                                :checked="customRemoved.includes(ing.id)"
                                @change="toggleRemoveIng(ing.id)"
                                class="rounded border-sage text-forest focus:ring-pine"
                            >
                            <span>No <span x-text="ing.name"></span> (<span class="tabular-nums text-charcoal/55" x-text="ing.qty + ' ' + ing.unit"></span>)</span>
                        </label>
                    </template>
                </div>
            </div>

            <!-- Add 1-Shot / Extra Ingredients from Inventory -->
            <div x-show="filteredAddonShots().length > 0" class="mt-4 border-t border-sage pt-3">
                <div class="text-xs font-semibold uppercase tracking-wide text-forest">Add 1-Shot / Milk</div>
                <div class="mt-2 max-h-48 space-y-1.5 overflow-y-auto pr-1">
                    <template x-for="shot in filteredAddonShots()" :key="shot.id">
                        <div class="flex items-center justify-between gap-2 rounded-lg border border-sage bg-white px-3 py-2 text-xs">
                            <div class="min-w-0">
                                <div class="truncate font-medium text-charcoal" x-text="shot.name"></div>
                                <div class="text-[11px] tabular-nums text-charcoal/60">
                                    +<span x-text="formatPeso(shot.price)"></span> per <span x-text="shot.deduct + ' ' + shot.unit"></span>
                                </div>
                            </div>
                            <div class="inline-flex items-center rounded-lg border border-sage bg-canvas">
                                <button type="button" @click="decAddon(shot.id)" class="touch-manipulation px-2.5 py-1 font-semibold text-charcoal hover:text-forest">−</button>
                                <span class="px-2 font-semibold tabular-nums" x-text="customAddons[shot.id] || 0"></span>
                                <button type="button" @click="incAddon(shot.id)" class="touch-manipulation px-2.5 py-1 font-semibold text-charcoal hover:text-forest">+</button>
                            </div>
                        </div>
                    </template>
                </div>
            </div>

            <!-- Optional Ice -->
            <div class="mt-3 border-t border-sage pt-3">
                <label class="inline-flex cursor-pointer items-center gap-2 text-xs font-medium text-charcoal">
                    <input type="checkbox" x-model="customIce" class="rounded border-sage text-forest focus:ring-pine">
                    <span>Add Ice (+Ice)</span>
                </label>
            </div>

            <div class="mt-4 flex justify-end gap-2 border-t border-sage pt-3">
                <x-secondary-button @click="customizeModal = false">Cancel</x-secondary-button>
                <button
                    type="button"
                    @click="confirmCustomize()"
                    class="touch-manipulation rounded-lg bg-forest px-4 py-2 text-xs font-semibold text-white shadow-sm transition hover:bg-pine"
                >
                    Add to Tab
                </button>
            </div>
        </div>
    </div>
</div>
