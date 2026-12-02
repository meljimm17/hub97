<?php

namespace Tests\Feature;

use App\Enums\KitchenStatus;
use App\Enums\StockMovementType;
use App\Models\InventoryItem;
use App\Models\MenuItem;
use App\Models\StockMovement;
use App\Models\SupplyReceiving;
use App\Models\User;
use App\Services\PosOrderService;
use Carbon\CarbonImmutable;
use Database\Seeders\BilliardTableSeeder;
use Database\Seeders\MenuAndInventorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

class KitchenPhase3Test extends TestCase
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

    public function test_kitchen_routes_enforce_role_access_and_have_no_sold_out_toggle(): void
    {
        $kitchen = User::factory()->kitchenChief()->create();
        $owner = User::factory()->owner()->create();
        $cashier = User::factory()->cashier()->create();

        $this->actingAs($kitchen)->get('/kitchen/display')->assertOk()->assertDontSee('Mark Sold Out');
        $this->actingAs($kitchen)->get('/kitchen/stock')->assertOk()->assertDontSee('Mark Sold Out');

        $this->actingAs($owner)->get('/kitchen/display')->assertOk();
        $this->actingAs($owner)->get('/kitchen/stock')->assertOk();

        $this->actingAs($cashier)->get('/kitchen/display')->assertForbidden();
        $this->actingAs($cashier)->get('/kitchen/stock')->assertForbidden();
    }

    public function test_kitchen_display_queue_serves_items_and_whole_rounds(): void
    {
        $cashier = User::factory()->cashier()->create();
        $kitchen = User::factory()->kitchenChief()->create();
        $posService = app(PosOrderService::class);

        $tab = $posService->openCounterTab('Table 1 · Jimm', $cashier);
        $chicken = MenuItem::query()->where('name', 'Buttered Chicken')->firstOrFail();
        $wings = MenuItem::query()->where('name', 'Chicken Wings')->firstOrFail();
        $beer = MenuItem::query()->where('name', 'San Miguel Pale Pilsen')->firstOrFail();

        $order = $posService->confirmRound($tab, [
            ['menu_item_id' => $chicken->id, 'quantity' => 1],
            ['menu_item_id' => $wings->id, 'quantity' => 2],
            ['menu_item_id' => $beer->id, 'quantity' => 2], // Bar item — should NOT appear on kitchen display
        ], $cashier);

        $this->actingAs($kitchen);

        $board = Volt::test('kitchen.display-board')
            ->assertSee('Buttered Chicken')
            ->assertSee('Chicken Wings')
            ->assertDontSee('San Miguel Pale Pilsen');

        $chickenOrderItem = $order->items()->where('name', 'Buttered Chicken')->firstOrFail();
        $wingsOrderItem = $order->items()->where('name', 'Chicken Wings')->firstOrFail();

        // Prepare single dish first (unlocks Serve), then mark served
        $board->call('markItemPrepared', $chickenOrderItem->id)->assertHasNoErrors();
        $this->assertNotNull($chickenOrderItem->fresh()->prepared_at);

        $board->call('markItemServed', $chickenOrderItem->id)->assertHasNoErrors();
        $this->assertSame(KitchenStatus::Served, $chickenOrderItem->fresh()->kitchen_status);
        $this->assertNotNull($chickenOrderItem->fresh()->served_at);
        $this->assertSame(KitchenStatus::Preparing, $wingsOrderItem->fresh()->kitchen_status);

        // Cashier POS sees Ready-to-Serve notification and can acknowledge pickup
        $this->actingAs($cashier);
        $pos = Volt::test('cashier.pos-board')
            ->assertSee('Food Ready to Serve')
            ->assertSee('Buttered Chicken')
            ->call('acknowledgeKitchenPickup', $chickenOrderItem->id)
            ->assertHasNoErrors();
        $this->assertNotNull($chickenOrderItem->fresh()->picked_up_at);

        // Prepare & Serve remaining dishes in the round
        $this->actingAs($kitchen);
        $board->call('markOrderPrepared', $order->id)->assertHasNoErrors();
        $board->call('markOrderServed', $order->id)->assertHasNoErrors();
        $this->assertSame(KitchenStatus::Served, $wingsOrderItem->fresh()->kitchen_status);
    }

    public function test_supply_receiving_restocks_ingredients_and_auto_restores_sold_out_dish(): void
    {
        $cashier = User::factory()->cashier()->create();
        $kitchen = User::factory()->kitchenChief()->create();
        $posService = app(PosOrderService::class);

        $steak = MenuItem::query()->where('name', 'Meltique Steak')->firstOrFail();
        $ribeye = InventoryItem::query()->where('name', 'Meltique Beef Ribeye (200g)')->firstOrFail();

        // Deplete all 5 Meltique Beef Ribeye steaks via POS
        $tab = $posService->openCounterTab('Steak Guest', $cashier);
        $posService->confirmRound($tab, [
            ['menu_item_id' => $steak->id, 'quantity' => 5],
        ], $cashier);

        $this->assertSame('0.000', $ribeye->fresh()->stock_qty);
        $this->assertTrue(MenuItem::query()->with('menuIngredients.inventoryItem')->findOrFail($steak->id)->isSoldOut());

        // Kitchen Chief receives 10 new ribeye steaks purchased by Owner
        $this->actingAs($kitchen);
        Volt::test('kitchen.stock-board')
            ->call('submitReceiving', [
                ['inventory_item_id' => $ribeye->id, 'quantity' => 10, 'unit_cost' => 255.00],
            ], 'S&R Membership', 'Morning meat delivery')
            ->assertHasNoErrors();

        $this->assertSame('10.000', $ribeye->fresh()->stock_qty);
        $this->assertSame('255.00', $ribeye->fresh()->unit_cost);
        $this->assertFalse(MenuItem::query()->with('menuIngredients.inventoryItem')->findOrFail($steak->id)->isSoldOut());

        $receiving = SupplyReceiving::query()->firstOrFail();
        $this->assertMatchesRegularExpression('/^RCV-\d{8}-\d{4}$/', $receiving->receiving_no);
        $this->assertTrue(
            StockMovement::query()
                ->where('inventory_item_id', $ribeye->id)
                ->where('type', StockMovementType::Receiving->value)
                ->where('reference_id', $receiving->id)
                ->exists()
        );
    }

    public function test_kitchen_chief_can_restock_wings_by_pieces_and_register_new_raw_ingredient(): void
    {
        $kitchen = User::factory()->kitchenChief()->create();
        $this->actingAs($kitchen);

        $wingsInv = InventoryItem::query()->where('name', 'Chicken Wings')->firstOrFail();
        $this->assertSame('pcs', $wingsInv->unit);
        $this->assertSame('60.000', $wingsInv->stock_qty);

        // Restock 100 pcs of Chicken Wings
        $board = Volt::test('kitchen.stock-board')
            ->call('submitReceiving', [
                ['inventory_item_id' => $wingsInv->id, 'quantity' => 100],
            ], 'Poultry Supplier', '100 pcs fresh wings')
            ->assertHasNoErrors();

        $this->assertSame('160.000', $wingsInv->fresh()->stock_qty);

        // Register a new raw ingredient (e.g. Beef Short Plate in kg)
        $board->call('createRawIngredient', 'Beef Short Plate', 'kg', 4.500, 1.000, '420.00')
            ->assertHasNoErrors();

        $shortPlate = InventoryItem::query()->where('name', 'Beef Short Plate')->firstOrFail();
        $this->assertSame('kg', $shortPlate->unit);
        $this->assertSame('4.500', $shortPlate->stock_qty);
    }

    public function test_preparing_order_on_tab_from_previous_shift_still_shows_on_kitchen_display(): void
    {
        $cashier = User::factory()->cashier()->create();
        $kitchen = User::factory()->kitchenChief()->create();
        $posService = app(PosOrderService::class);

        // Tab opened on previous shift (e.g. 2:00 AM before 6:00 AM rollover)
        $yesterdayMorning = CarbonImmutable::parse('2026-12-02 02:00:00', 'Asia/Manila');
        $tab = $posService->openCounterTab('Maria', $cashier, $yesterdayMorning);
        $this->assertSame('2026-12-01', $tab->shift_date->toDateString());

        // Order placed later at 12:04 PM on Dec 2
        $wings = MenuItem::query()->where('name', 'Chicken Wings')->firstOrFail();
        $posService->confirmRound($tab, [
            ['menu_item_id' => $wings->id, 'quantity' => 1],
        ], $cashier, CarbonImmutable::parse('2026-12-02 12:04:00', 'Asia/Manila'));

        $this->actingAs($kitchen);

        Volt::test('kitchen.display-board')
            ->assertSee('Maria')
            ->assertSee('Chicken Wings');
    }
}
