<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\ReservationStatus;
use App\Enums\SessionStatus;
use App\Enums\TabStatus;
use App\Enums\WaitingListStatus;
use App\Models\BilliardTable;
use App\Models\InventoryItem;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Receipt;
use App\Models\Reservation;
use App\Models\Tab;
use App\Models\TableSession;
use App\Models\User;
use App\Models\WaitingListEntry;
use App\Services\TableSessionService;
use Database\Seeders\BilliardTableSeeder;
use Database\Seeders\MenuAndInventorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Livewire\Volt\Volt;
use Tests\TestCase;

class CashierVoltBoardsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([
            BilliardTableSeeder::class,
            MenuAndInventorySeeder::class,
        ]);
    }

    public function test_pos_board_livewire_workflow_walkin_transfer_order_void_and_checkout(): void
    {
        $cashier = User::factory()->cashier()->create();
        $this->actingAs($cashier);

        $table1 = BilliardTable::query()->where('name', 'Table 1')->firstOrFail();
        $vip2 = BilliardTable::query()->where('name', 'VIP 2')->firstOrFail();
        $wings = MenuItem::query()->where('name', 'Chicken Wings')->firstOrFail();
        $latte = MenuItem::query()->where('name', 'Iced Spanish Latte')->firstOrFail();

        $board = Volt::test('cashier.pos-board');

        // 1. Start Walk-In on Table 1
        $board->call('openWalkInModal', $table1->id)
            ->set('walkInCustomerName', 'Carlo & Friends')
            ->call('startWalkIn')
            ->assertHasNoErrors();

        $session = TableSession::query()->firstOrFail();
        $this->assertSame('Carlo & Friends', $session->customer_name);

        // 2. Transfer from Table 1 to VIP 2
        $this->travel(15)->minutes();
        $board->call('openTransferModal', $session->id)
            ->set('transferDestinationTableId', $vip2->id)
            ->call('confirmTransfer')
            ->assertHasNoErrors();

        $this->assertSame(2, $session->fresh()->segments()->count());

        // 3. Add items to draft round & confirm
        $board->call('addToCart', $wings->id)
            ->call('incrementCartItem', $wings->id)
            ->call('addToCart', $latte->id)
            ->call('confirmDraftRound')
            ->assertHasNoErrors();

        $order = Order::query()->firstOrFail();
        $this->assertSame(OrderStatus::Confirmed, $order->status);
        $this->assertCount(2, $order->items);

        // 4. Add a second round, then void Round #1
        $board->call('addToCart', $latte->id)
            ->call('confirmDraftRound')
            ->assertHasNoErrors();

        $board->call('promptVoidOrder', $order->id)
            ->set('voidReason', 'Duplicate kitchen entry')
            ->call('confirmVoidOrder')
            ->assertHasNoErrors();

        $this->assertSame(OrderStatus::Void, $order->fresh()->status);

        // 5. Checkout via GCash with reference
        $this->travel(10)->minutes();
        $tab = Tab::query()->findOrFail($session->tab->id);

        $board->call('openCheckoutForTab', $tab->id)
            ->set('paymentMethod', 'gcash')
            ->set('paymentReference', 'GCASH-99887766')
            ->call('completeCheckout')
            ->assertHasNoErrors();

        $receipt = Receipt::query()->firstOrFail();
        $board->assertRedirect(route('cashier.receipts.show', $receipt));
        $this->assertSame(TabStatus::Closed, $tab->fresh()->status);
    }

    public function test_pos_board_standalone_counter_tab_workflow(): void
    {
        $cashier = User::factory()->cashier()->create();
        $this->actingAs($cashier);

        $coffee = MenuItem::query()->where('name', 'Brewed Coffee')->firstOrFail();

        $board = Volt::test('cashier.pos-board')
            ->call('openCounterModal')
            ->set('counterCustomerName', 'Takeout Counter #2')
            ->call('createCounterTab')
            ->assertHasNoErrors();

        $tab = Tab::query()->where('customer_name', 'Takeout Counter #2')->firstOrFail();

        $board->call('addToCart', $coffee->id)
            ->call('confirmDraftRound')
            ->call('openCheckoutForTab', $tab->id)
            ->call('setQuickCash', 500)
            ->call('completeCheckout')
            ->assertHasNoErrors();

        $receipt = Receipt::query()->where('tab_id', $tab->id)->firstOrFail();
        $this->assertSame('95.00', $receipt->total_due);
        $this->assertSame('405.00', $receipt->change_due);
    }

    public function test_matrix_board_and_stock_board_livewire_actions(): void
    {
        $cashier = User::factory()->cashier()->create();
        $this->actingAs($cashier);

        $table3 = BilliardTable::query()->where('name', 'Table 3')->firstOrFail();

        $matrix = Volt::test('cashier.matrix-board')
            ->call('nextDay')
            ->call('toggleSlot', $table3->id, 19)
            ->call('toggleSlot', $table3->id, 20)
            ->set('resCustomerName', 'Phone Caller Lea')
            ->set('resCustomerMobile', '09175554444')
            ->call('createWalkInReservation')
            ->assertHasNoErrors();

        $res = Reservation::query()->where('customer_name', 'Phone Caller Lea')->firstOrFail();
        $this->assertSame(ReservationStatus::Confirmed, $res->status);
        $this->assertCount(2, $res->slots);

        $matrix->call('cancelReservation', $res->id)->assertHasNoErrors();
        $this->assertSame(ReservationStatus::Cancelled, $res->fresh()->status);

        // Waiting list add & seat
        $matrix->set('waitCustomerName', 'Team Cue Masters')
            ->set('waitPartySize', 5)
            ->set('waitPreferredType', 'standard')
            ->call('addToWaitingList')
            ->assertHasNoErrors();

        $entry = WaitingListEntry::query()->where('customer_name', 'Team Cue Masters')->firstOrFail();
        $matrix->set("seatTableChoice.{$entry->id}", $table3->id)
            ->call('seatWaitingEntry', $entry->id)
            ->assertRedirect(route('cashier.pos'));

        $this->assertSame(WaitingListStatus::Seated, $entry->fresh()->status);

        // Stock board filters
        Volt::test('cashier.stock-board')
            ->set('stationFilter', 'bar')
            ->assertSee('San Miguel Pale Pilsen Can')
            ->set('stationFilter', 'kitchen')
            ->assertSee('Meltique Beef Ribeye (200g)')
            ->set('lowStockOnly', true)
            ->assertOk();
    }

    public function test_instant_alpine_quick_submit_entrypoints_work_in_single_round_trip(): void
    {
        $cashier = User::factory()->cashier()->create();
        $this->actingAs($cashier);

        $table2 = BilliardTable::query()->where('name', 'Table 2')->firstOrFail();
        $vip1 = BilliardTable::query()->where('name', 'VIP 1')->firstOrFail();
        $sisig = MenuItem::query()->where('name', 'Sisig with Rice')->firstOrFail();

        $board = Volt::test('cashier.pos-board')
            ->call('startWalkInQuick', $table2->id, 'Quick Walk-In', 'VIP wait')
            ->assertHasNoErrors();

        $session = TableSession::query()->where('customer_name', 'Quick Walk-In')->firstOrFail();

        $this->travel(12)->minutes();
        $board->call('confirmTransferQuick', $session->id, $vip1->id)
            ->assertHasNoErrors()
            ->call('submitDraftRound', [$sisig->id => 2])
            ->assertHasNoErrors();

        $order = Order::query()->firstOrFail();
        $this->assertSame(2, $order->items->first()->quantity);

        $board->call('completeCheckoutQuick', $session->tab->id, 'cash', 1000.00, '')
            ->assertHasNoErrors();

        $this->assertSame(TabStatus::Closed, $session->tab->fresh()->status);
    }

    public function test_exact_cash_checkout_succeeds_even_after_live_timer_crosses_next_minute(): void
    {
        $cashier = User::factory()->cashier()->create();
        $this->actingAs($cashier);

        $table1 = BilliardTable::query()->where('name', 'Table 1')->firstOrFail();

        $board = Volt::test('cashier.pos-board')
            ->call('startWalkInQuick', $table1->id, 'Exact Cash Guest', '')
            ->assertHasNoErrors();

        $session = TableSession::query()->where('customer_name', 'Exact Cash Guest')->firstOrFail();

        // Advance 2 minutes after modal would have opened, and pass stale 0.00 with isExact=true
        $this->travel(2)->minutes();

        $board->call('completeCheckoutQuick', $session->tab->id, 'cash', 0.00, '', true)
            ->assertHasNoErrors();

        $receipt = Receipt::query()->where('tab_id', $session->tab->id)->firstOrFail();
        $this->assertSame('0.00', $receipt->change_due);
        $this->assertSame($receipt->total_due, $receipt->amount_tendered);
    }

    public function test_pos_and_matrix_pages_work_across_repeated_requests_with_file_cache_serialization(): void
    {
        config(['cache.default' => 'file']);
        Cache::flush();

        $cashier = User::factory()->cashier()->create();

        // Request 1 populates file cache; Request 2 unserializes from file cache with serializable_classes=false
        $this->actingAs($cashier)->get('/cashier/pos')->assertOk();
        $this->actingAs($cashier)->get('/cashier/pos')->assertOk();

        $this->actingAs($cashier)->get('/cashier/matrix')->assertOk();
        $this->actingAs($cashier)->get('/cashier/matrix')->assertOk();

        Cache::flush();
    }

    public function test_barista_can_add_ml_ingredient_create_coffee_recipe_and_auto_deduct_on_pos_order(): void
    {
        $cashier = User::factory()->cashier()->create();
        $this->actingAs($cashier);

        $beans = InventoryItem::query()->where('name', 'Arabica Espresso Beans')->firstOrFail();
        $milk = InventoryItem::query()->where('name', 'Fresh Whole Milk')->firstOrFail();
        $beansBefore = (float) $beans->stock_qty;
        $milkBefore = (float) $milk->stock_qty;

        $stockBoard = Volt::test('cashier.stock-board')
            ->set('newIngName', 'Vanilla Syrup')
            ->set('newIngUnit', 'ml')
            ->set('newIngQty', '750')
            ->set('newIngMin', '150')
            ->call('createBarIngredient')
            ->assertHasNoErrors();

        $syrup = InventoryItem::query()->where('name', 'Vanilla Syrup')->firstOrFail();
        $this->assertSame('ml', $syrup->unit);
        $this->assertSame('750.000', $syrup->stock_qty);

        $barCat = MenuCategory::query()->where('name', 'Coffee & Non-Alcoholic')->firstOrFail();

        $stockBoard
            ->set('drinkCategoryId', $barCat->id)
            ->set('drinkName', 'Iced Vanilla Latte')
            ->set('drinkPrice', '155')
            ->set('recipeRows', [
                ['inventory_item_id' => $beans->id, 'quantity' => '18'],
                ['inventory_item_id' => $milk->id, 'quantity' => '180'],
                ['inventory_item_id' => $syrup->id, 'quantity' => '15'],
            ])
            ->call('saveCoffeeRecipe')
            ->assertHasNoErrors();

        $alcoholicCat = MenuCategory::query()->where('name', 'Alcoholic Drinks')->firstOrFail();

        $stockBoard
            ->set('drinkCategoryId', $alcoholicCat->id)
            ->set('drinkName', 'Craft Lager Bottle')
            ->set('drinkPrice', '160')
            ->set('recipeRows', [])
            ->call('saveCoffeeRecipe')
            ->assertHasNoErrors();

        $craftLager = MenuItem::query()->where('name', 'Craft Lager Bottle')->firstOrFail();
        $this->assertCount(0, $craftLager->menuIngredients);

        $latte = MenuItem::query()->where('name', 'Iced Vanilla Latte')->firstOrFail();

        // Order 1 Iced Vanilla Latte in POS -> deducts 18g beans, 180ml milk, 15ml syrup
        $pos = Volt::test('cashier.pos-board')
            ->call('createCounterTabQuick', 'Barista Guest')
            ->call('submitDraftRound', [$latte->id => 1])
            ->assertHasNoErrors();

        $this->assertEqualsWithDelta($beansBefore - 18.0, (float) $beans->fresh()->stock_qty, 0.001);
        $this->assertEqualsWithDelta($milkBefore - 180.0, (float) $milk->fresh()->stock_qty, 0.001);
        $this->assertEqualsWithDelta(735.0, (float) $syrup->fresh()->stock_qty, 0.001);
    }

    public function test_fixed_walk_in_auto_completes_and_switches_to_open_time_with_prorated_consumed_fee(): void
    {
        $cashier = User::factory()->cashier()->create();
        $this->actingAs($cashier);

        $table1 = BilliardTable::query()->where('name', 'Table 1')->firstOrFail();
        $table2 = BilliardTable::query()->where('name', 'Table 2')->firstOrFail();
        $sessionService = app(TableSessionService::class);

        // 1) Start fixed 1-hour walk-in at 8:00 PM on Table 1 (₱150/hr)
        $tStart = Carbon::today(config('app.timezone'))->setTime(20, 0);
        $session = $sessionService->startSession($table1, $cashier, 'Walk-In 8PM', now: $tStart);

        $this->assertFalse($session->is_open_time);
        $this->assertSame('21:00', $session->scheduled_end_at?->format('H:i'));

        // At 8:20 PM, customer switches to Open Time -> live timer starts from 8:00 PM (20 mins = ₱50.00)
        $tSwitch = $tStart->copy()->addMinutes(20);
        $opened = $sessionService->switchToOpenTime($session);
        $this->assertTrue($opened->is_open_time);
        $this->assertNull($opened->scheduled_end_at);

        $stopped = $sessionService->stopSession($opened, $cashier, now: $tSwitch);
        $this->assertSame(20, $stopped->segments->first()->minutes);
        $this->assertSame('50.00', $stopped->segments->first()->amount);

        // 2) Fixed walk-in at 6:12 PM on Table 2 auto-frees table at 7:12 PM
        $tFixed = Carbon::today(config('app.timezone'))->setTime(18, 12);
        $fixedSession = $sessionService->startSession($table2, $cashier, 'Walk-In 612', now: $tFixed);
        $this->assertSame(0, $sessionService->autoCompleteExpiredFixedSessions($tFixed->copy()->addMinutes(59)));
        $this->assertSame(1, $sessionService->autoCompleteExpiredFixedSessions($tFixed->copy()->addHour()));
        $this->assertSame(SessionStatus::Stopped, $fixedSession->fresh()->status);
        $this->assertNull($fixedSession->fresh()->activeSegment);
    }
}
