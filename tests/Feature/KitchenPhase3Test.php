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

        // Mark single dish served
        $board->call('markItemServed', $chickenOrderItem->id)->assertHasNoErrors();
        $this->assertSame(KitchenStatus::Served, $chickenOrderItem->fresh()->kitchen_status);
        $this->assertNotNull($chickenOrderItem->fresh()->served_at);
        $this->assertSame(KitchenStatus::Preparing, $wingsOrderItem->fresh()->kitchen_status);

        // Serve remaining dishes in the round with Serve All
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
}
