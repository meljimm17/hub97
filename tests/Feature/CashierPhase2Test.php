<?php

namespace Tests\Feature;

use App\Enums\KitchenStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReservationSource;
use App\Enums\ReservationStatus;
use App\Enums\SessionStatus;
use App\Enums\StockMovementType;
use App\Enums\TabStatus;
use App\Enums\WaitingListStatus;
use App\Models\BilliardTable;
use App\Models\InventoryItem;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\WaitingListEntry;
use App\Services\BillingService;
use App\Services\PosOrderService;
use App\Services\TableMatrixService;
use App\Services\TableSessionService;
use Carbon\CarbonImmutable;
use Database\Seeders\BilliardTableSeeder;
use Database\Seeders\MenuAndInventorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CashierPhase2Test extends TestCase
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

    public function test_seeded_tables_and_all_eight_hub97_categories_exist(): void
    {
        $this->assertSame(5, BilliardTable::query()->count());
        $this->assertSame(12, MenuCategory::query()->count());
        $this->assertGreaterThanOrEqual(20, MenuItem::query()->count());

        $sanMiguel = MenuItem::query()->where('name', 'San Miguel Pale Pilsen')->firstOrFail();
        $this->assertSame(48, $sanMiguel->availableServings());
        $this->assertFalse($sanMiguel->isSoldOut());
    }

    public function test_matrix_overlap_lock_and_expired_hold_release(): void
    {
        $cashier = User::factory()->cashier()->create();
        $matrixService = app(TableMatrixService::class);
        $table1 = BilliardTable::query()->where('name', 'Table 1')->firstOrFail();

        $now = CarbonImmutable::parse('2026-12-05 16:10:00', 'Asia/Manila');

        $held = $matrixService->createReservation(
            slots: [
                ['billiard_table_id' => $table1->id, 'shift_date' => '2026-12-05', 'slot_hour' => 18],
            ],
            customerName: 'Ana Reyes',
            customerMobile: '09171234567',
            customerEmail: 'ana@example.com',
            source: ReservationSource::Online,
            status: ReservationStatus::Held,
            now: $now,
        );

        $this->assertMatchesRegularExpression('/^H97-[2-9A-HJ-NP-Z]{6}$/', $held->code);

        // Attempting to double-reserve the same slot fails
        try {
            $matrixService->createReservation(
                slots: [
                    ['billiard_table_id' => $table1->id, 'shift_date' => '2026-12-05', 'slot_hour' => 18],
                ],
                customerName: 'Second Caller',
                customerMobile: '09181112222',
                customerEmail: null,
                source: ReservationSource::WalkIn,
                status: ReservationStatus::Confirmed,
                actor: $cashier,
                now: $now->addMinutes(5),
            );
            $this->fail('Expected overlap ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('slots', $e->errors());
        }

        // After 16 minutes, the 15-minute hold expires and slot becomes reservable again
        $releasedCount = $matrixService->releaseExpiredHolds($now->addMinutes(16));
        $this->assertSame(1, $releasedCount);
        $this->assertSame(ReservationStatus::Expired, $held->fresh()->status);

        $walkInRes = $matrixService->createReservation(
            slots: [
                ['billiard_table_id' => $table1->id, 'shift_date' => '2026-12-05', 'slot_hour' => 18],
            ],
            customerName: 'Second Caller',
            customerMobile: '09181112222',
            customerEmail: null,
            source: ReservationSource::WalkIn,
            status: ReservationStatus::Confirmed,
            actor: $cashier,
            now: $now->addMinutes(16),
        );

        $this->assertSame(ReservationStatus::Confirmed, $walkInRes->status);

        // Matrix marks slot 15 (3-4 PM) closed at 4:10 PM, and slot 18 booked
        $matrix = $matrixService->buildMatrix('2026-12-05', $now->addMinutes(16));
        $this->assertSame('closed', $matrix['cells'][15][$table1->id]['state']);
        $this->assertSame('booked', $matrix['cells'][18][$table1->id]['state']);
    }

    public function test_walk_in_timer_prorating_and_table_transfer_segments_zero_erasures(): void
    {
        $cashier = User::factory()->cashier()->create();
        $sessionService = app(TableSessionService::class);

        $table1 = BilliardTable::query()->where('name', 'Table 1')->firstOrFail(); // 150/hr
        $vip1 = BilliardTable::query()->where('name', 'VIP 1')->firstOrFail(); // 250/hr

        $t0 = CarbonImmutable::parse('2026-12-05 17:00:00', 'Asia/Manila');
        $session = $sessionService->startSession($table1, $cashier, 'Marco Polo', now: $t0);

        $this->assertSame(SessionStatus::Active, $session->status);
        $this->assertNotNull($session->tab);

        // Play 20 minutes on Table 1 (20 * 150/60 = ₱50.00), then transfer to VIP 1
        $tTransfer = $t0->addMinutes(20);
        $session = $sessionService->transferTable($session, $vip1, $cashier, now: $tTransfer);

        $this->assertCount(2, $session->segments);
        $seg1 = $session->segments[0];
        $seg2 = $session->segments[1];

        $this->assertSame($table1->id, $seg1->billiard_table_id);
        $this->assertSame(20, $seg1->minutes);
        $this->assertSame('50.00', $seg1->amount);
        $this->assertNotNull($seg1->ended_at);

        $this->assertSame($vip1->id, $seg2->billiard_table_id);
        $this->assertNull($seg2->ended_at);

        // Play 30 minutes on VIP 1 (30 * 250/60 = ₱125.00), then stop
        $tStop = $tTransfer->addMinutes(30);
        $stopped = $sessionService->stopSession($session, $cashier, now: $tStop);

        $this->assertSame(SessionStatus::Stopped, $stopped->status);
        $this->assertCount(2, $stopped->segments);
        $this->assertSame(175.00, $stopped->runningTableSubtotal($tStop));
    }

    public function test_auto_sold_out_stock_deduction_and_void_restock(): void
    {
        $cashier = User::factory()->cashier()->create();
        $posService = app(PosOrderService::class);

        $tab = $posService->openCounterTab('Counter #1 — Walk-in Diner', $cashier);
        $steak = MenuItem::query()->where('name', 'Meltique Steak')->firstOrFail();
        $ribeye = InventoryItem::query()->where('name', 'Meltique Beef Ribeye (200g)')->firstOrFail();

        // Seeded stock is 5.000 pcs (1 per Meltique Steak)
        $this->assertSame(5, $steak->availableServings());
        $this->assertFalse($steak->isSoldOut());

        // Order all 5 Meltique Steaks
        $order = $posService->confirmRound($tab, [
            ['menu_item_id' => $steak->id, 'quantity' => 5],
        ], $cashier);

        $this->assertSame(OrderStatus::Confirmed, $order->status);
        $this->assertSame(KitchenStatus::Preparing, $order->items->first()->kitchen_status);

        $ribeye->refresh();
        $this->assertSame('0.000', $ribeye->stock_qty);

        // Reload dish with fresh ingredients — automatically Sold Out!
        $steakFresh = MenuItem::query()->with('menuIngredients.inventoryItem')->findOrFail($steak->id);
        $this->assertSame(0, $steakFresh->availableServings());
        $this->assertTrue($steakFresh->isSoldOut());

        // Ordering 1 more while Sold Out throws ValidationException
        try {
            $posService->confirmRound($tab, [
                ['menu_item_id' => $steak->id, 'quantity' => 1],
            ], $cashier);
            $this->fail('Expected stock ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cart', $e->errors());
        }

        // Voiding the round restores all 5 ribeye steaks and makes Meltique Steak Available again
        $posService->voidOrder($order, $cashier, 'Customer changed order');

        $this->assertSame('5.000', $ribeye->fresh()->stock_qty);
        $steakRestored = MenuItem::query()->with('menuIngredients.inventoryItem')->findOrFail($steak->id);
        $this->assertFalse($steakRestored->isSoldOut());
        $this->assertSame(5, $steakRestored->availableServings());

        $this->assertTrue(
            StockMovement::query()
                ->where('inventory_item_id', $ribeye->id)
                ->where('type', StockMovementType::OrderDeduction->value)
                ->exists()
        );
        $this->assertTrue(
            StockMovement::query()
                ->where('inventory_item_id', $ribeye->id)
                ->where('type', StockMovementType::VoidRestore->value)
                ->exists()
        );
    }

    public function test_combined_billing_deducts_verified_reservation_prepayment_and_issues_official_receipt(): void
    {
        $owner = User::factory()->owner()->create();
        $cashier = User::factory()->cashier()->create();

        $matrixService = app(TableMatrixService::class);
        $sessionService = app(TableSessionService::class);
        $posService = app(PosOrderService::class);
        $billingService = app(BillingService::class);

        $vip1 = BilliardTable::query()->where('name', 'VIP 1')->firstOrFail(); // 250/hr
        $t0 = CarbonImmutable::parse('2026-12-06 18:00:00', 'Asia/Manila');

        // Confirmed reservation with ₱250.00 verified GCash prepayment
        $reservation = $matrixService->createReservation(
            slots: [
                ['billiard_table_id' => $vip1->id, 'shift_date' => '2026-12-06', 'slot_hour' => 18],
            ],
            customerName: 'Paolo Santos',
            customerMobile: '09179998888',
            customerEmail: 'paolo@example.com',
            source: ReservationSource::Online,
            status: ReservationStatus::Confirmed,
            actor: $owner,
            prepaidAmount: 250.00,
            now: $t0->subHour(),
        );

        // Walk-in by a stranger during Paolo's reserved hour is blocked
        try {
            $sessionService->startSession($vip1, $cashier, 'Random Walk-In', now: $t0);
            $this->fail('Expected reservation lock ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('table', $e->errors());
        }

        // Checking in Paolo's confirmed reservation succeeds
        $session = $sessionService->startSession(
            table: $vip1,
            staff: $cashier,
            customerName: $reservation->customer_name,
            reservation: $reservation,
            now: $t0,
        );

        // Add 2 Buttered Chicken (2 × ₱320 = ₱640) + 2 San Miguel Pale Pilsen (2 × ₱90 = ₱180) => F&B = ₱820.00
        $chicken = MenuItem::query()->where('name', 'Buttered Chicken')->firstOrFail();
        $beer = MenuItem::query()->where('name', 'San Miguel Pale Pilsen')->firstOrFail();

        $posService->confirmRound($session->tab, [
            ['menu_item_id' => $chicken->id, 'quantity' => 2],
            ['menu_item_id' => $beer->id, 'quantity' => 2],
        ], $cashier, now: $t0->addMinutes(10));

        // Checkout after 60 minutes on VIP 1 (₱250.00 table + ₱820.00 F&B − ₱250.00 prepaid = ₱820.00 due)
        $tCheckout = $t0->addMinutes(60);
        $receipt = $billingService->checkout(
            tab: $session->tab,
            paymentMethod: PaymentMethod::Cash,
            amountTendered: 1000.00,
            paymentReference: null,
            cashier: $cashier,
            now: $tCheckout,
        );

        $this->assertSame('250.00', $receipt->table_subtotal);
        $this->assertSame('760.00', $receipt->fnb_subtotal);
        $this->assertSame('250.00', $receipt->prepayment_deduction);
        $this->assertSame('760.00', $receipt->total_due);
        $this->assertSame('240.00', $receipt->change_due);
        $this->assertSame(TabStatus::Closed, $session->tab->fresh()->status);
        $this->assertSame(SessionStatus::Billed, $session->fresh()->status);
        $this->assertSame(ReservationStatus::Completed, $reservation->fresh()->status);

        // Cashier MVC controller pages render cleanly
        $this->actingAs($cashier)->get('/cashier/pos')->assertOk();
        $this->actingAs($cashier)->get('/cashier/matrix')->assertOk();
        $this->actingAs($cashier)->get('/cashier/stock')->assertOk();
        $this->actingAs($cashier)->get('/cashier/receipts?date=2026-12-06')->assertOk()->assertSee($receipt->receipt_no);
        $this->actingAs($cashier)->get(route('cashier.receipts.show', $receipt))->assertOk()->assertSee($receipt->receipt_no);
    }

    public function test_waiting_list_party_can_be_seated_onto_vacant_table(): void
    {
        $cashier = User::factory()->cashier()->create();
        $sessionService = app(TableSessionService::class);
        $table2 = BilliardTable::query()->where('name', 'Table 2')->firstOrFail();

        $entry = WaitingListEntry::query()->create([
            'shift_date' => '2026-12-05',
            'customer_name' => 'Barkada Group',
            'party_size' => 4,
            'status' => WaitingListStatus::Waiting,
            'created_by' => $cashier->id,
        ]);

        $session = $sessionService->seatWaitingParty(
            entry: $entry,
            table: $table2,
            staff: $cashier,
            now: CarbonImmutable::parse('2026-12-05 19:00:00', 'Asia/Manila'),
        );

        $this->assertSame(WaitingListStatus::Seated, $entry->fresh()->status);
        $this->assertSame($session->id, $entry->fresh()->table_session_id);
    }

    public function test_confirmed_reservation_auto_activates_on_slot_time_and_blocks_extend_or_open_time_when_next_slot_booked(): void
    {
        $cashier = User::factory()->cashier()->create();
        $matrixService = app(TableMatrixService::class);
        $sessionService = app(TableSessionService::class);
        $table1 = BilliardTable::query()->where('name', 'Table 1')->firstOrFail();

        $beforeSlot = CarbonImmutable::parse('2026-12-05 16:30:00', 'Asia/Manila');

        // Confirmed reservation for 5:00 PM - 6:00 PM (slot 17)
        $res5pm = $matrixService->createReservation(
            slots: [
                ['billiard_table_id' => $table1->id, 'shift_date' => '2026-12-05', 'slot_hour' => 17],
            ],
            customerName: 'Player Five',
            customerMobile: '09171112222',
            customerEmail: null,
            source: ReservationSource::WalkIn,
            status: ReservationStatus::Confirmed,
            actor: $cashier,
            now: $beforeSlot,
        );

        // Confirmed reservation for 6:00 PM - 7:00 PM (slot 18) on the SAME table
        $res6pm = $matrixService->createReservation(
            slots: [
                ['billiard_table_id' => $table1->id, 'shift_date' => '2026-12-05', 'slot_hour' => 18],
            ],
            customerName: 'Player Six',
            customerMobile: '09173334444',
            customerEmail: null,
            source: ReservationSource::WalkIn,
            status: ReservationStatus::Confirmed,
            actor: $cashier,
            now: $beforeSlot,
        );

        // At 4:30 PM, nothing auto-activates yet
        $this->assertSame(0, $sessionService->activateDueReservations($beforeSlot, $cashier));
        $this->assertNull($res5pm->fresh()->session);

        // At 5:02 PM, 5:00 PM reservation auto-activates onto Live Timers without manual check-in
        $at502 = CarbonImmutable::parse('2026-12-05 17:02:00', 'Asia/Manila');
        $this->assertSame(1, $sessionService->activateDueReservations($at502, $cashier));

        $session = $res5pm->fresh()->session;
        $this->assertNotNull($session);
        $this->assertSame(SessionStatus::Active, $session->status);
        $this->assertFalse($session->is_open_time);
        $this->assertSame('18:00', $session->scheduled_end_at->setTimezone('Asia/Manila')->format('H:i'));

        // Extending +1 hr is BLOCKED because 6:00 PM - 7:00 PM is already booked by Player Six
        try {
            $sessionService->extendSession($session, 1, $at502);
            $this->fail('Expected ValidationException when extending into a booked slot.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('session', $e->errors());
        }

        // Switching to Open Time is ALSO BLOCKED because 6:00 PM - 7:00 PM is already booked
        try {
            $sessionService->switchToOpenTime($session, $at502);
            $this->fail('Expected ValidationException when switching to Open Time with upcoming reservation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('session', $e->errors());
        }

        // Once the 6:00 PM reservation is released, extending +1 hr and Open Time succeed
        $matrixService->releaseReservation($res6pm, ReservationStatus::Cancelled);

        $extended = $sessionService->extendSession($session, 1, $at502);
        $this->assertSame('19:00', $extended->scheduled_end_at->setTimezone('Asia/Manila')->format('H:i'));

        $openTime = $sessionService->switchToOpenTime($extended, $at502);
        $this->assertTrue($openTime->is_open_time);
        $this->assertNull($openTime->scheduled_end_at);
    }
}
