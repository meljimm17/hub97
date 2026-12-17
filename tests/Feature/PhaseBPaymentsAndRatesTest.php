<?php

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Enums\ReservationStatus;
use App\Enums\TabStatus;
use App\Models\BilliardTable;
use App\Models\MenuItem;
use App\Models\Receipt;
use App\Models\Reservation;
use App\Models\Tab;
use App\Models\User;
use App\Services\BillingService;
use App\Services\PosOrderService;
use App\Services\TableSessionService;
use Carbon\CarbonImmutable;
use Database\Seeders\BilliardTableSeeder;
use Database\Seeders\MenuAndInventorySeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\TestCase;

class PhaseBPaymentsAndRatesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([
            BilliardTableSeeder::class,
            MenuAndInventorySeeder::class,
            SettingsSeeder::class,
        ]);
    }

    public function test_time_based_table_pricing_applies_base_before_7pm_and_peak_from_7pm(): void
    {
        $table1 = BilliardTable::query()->where('name', 'Table 1')->firstOrFail();
        $vip1 = BilliardTable::query()->where('name', 'VIP 1')->firstOrFail();

        $this->assertSame(150.00, $table1->rateForHour(15));
        $this->assertSame(150.00, $table1->rateForHour(18));
        $this->assertSame(200.00, $table1->rateForHour(19));
        $this->assertSame(200.00, $table1->rateForHour(24));
        $this->assertSame(250.00, $vip1->rateForHour(19));

        $daytime = CarbonImmutable::parse('2026-12-12 16:00:00', config('app.timezone'));
        $evening = CarbonImmutable::parse('2026-12-12 20:00:00', config('app.timezone'));
        $afterMidnight = CarbonImmutable::parse('2026-12-13 00:30:00', config('app.timezone'));

        $this->assertSame(150.00, $table1->rateForTime($daytime));
        $this->assertSame(200.00, $table1->rateForTime($evening));
        $this->assertSame(200.00, $table1->rateForTime($afterMidnight));

        $cashier = User::factory()->cashier()->create();
        $sessionService = app(TableSessionService::class);
        $session = $sessionService->startSession($table1, $cashier, 'Peak Guest', now: $evening);

        $this->assertSame('200.00', $session->segments()->firstOrFail()->hourly_rate);
    }

    public function test_reservation_downpayment_saves_partial_prepayment_and_owner_preserves_it(): void
    {
        Storage::fake('payment-proofs');

        $table1 = BilliardTable::query()->where('name', 'Table 1')->firstOrFail();
        $tomorrow = CarbonImmutable::tomorrow(config('app.timezone'))->toDateString();

        $flow = Volt::test('public.reservation-flow')
            ->call('continueToDetails', [
                ['billiard_table_id' => $table1->id, 'shift_date' => $tomorrow, 'slot_hour' => 19],
                ['billiard_table_id' => $table1->id, 'shift_date' => $tomorrow, 'slot_hour' => 20],
            ])
            ->assertHasNoErrors()
            ->set('customerName', 'Marco Reyes')
            ->set('customerMobile', '09171234567')
            ->set('customerEmail', 'marco@gmail.com')
            ->call('submitDetails')
            ->assertHasNoErrors()
            ->set('isDownpayment', true)
            ->set('downpaymentAmount', '150.00')
            ->set('gcashReference', '1234567890123')
            ->set('paymentScreenshot', UploadedFile::fake()->image('dp.jpg', 400, 600))
            ->call('submitPayment')
            ->assertHasNoErrors()
            ->assertSet('step', 4);

        $reservation = Reservation::query()->firstOrFail();
        $this->assertSame('400.00', $reservation->total_amount);
        $this->assertSame('150.00', $reservation->prepaid_amount);
        $this->assertSame(ReservationStatus::PendingVerification, $reservation->status);

        $owner = User::factory()->owner()->create();
        $this->actingAs($owner);

        Volt::test('owner.reservations-board')
            ->call('inspectReservation', $reservation->id)
            ->assertSee('Partial (Downpayment)')
            ->assertSee('Paid (Downpayment)')
            ->assertSee('Remaining Balance')
            ->call('confirmReservation', $reservation->id)
            ->assertHasNoErrors();

        $reservation->refresh();
        $this->assertSame(ReservationStatus::Confirmed, $reservation->status);
        $this->assertSame('150.00', $reservation->prepaid_amount);
    }

    public function test_individual_order_mark_paid_deducts_from_checkout_total_due(): void
    {
        $cashier = User::factory()->cashier()->create();
        $this->actingAs($cashier);

        $posService = app(PosOrderService::class);
        $billingService = app(BillingService::class);

        $tab = $posService->openCounterTab('Advance Payer', $cashier);
        $wings = MenuItem::query()->where('name', 'Chicken Wings')->firstOrFail();
        $beer = MenuItem::query()->where('name', 'San Miguel Pale Pilsen')->firstOrFail();

        $order1 = $posService->confirmRound($tab, [
            ['menu_item_id' => $wings->id, 'quantity' => 1],
        ], $cashier);

        $order2 = $posService->confirmRound($tab, [
            ['menu_item_id' => $beer->id, 'quantity' => 1],
        ], $cashier);

        Volt::test('cashier.pos-board')
            ->call('markOrderPaid', $order1->id)
            ->assertHasNoErrors();

        $order1->refresh();
        $this->assertTrue($order1->is_paid);
        $this->assertNotNull($order1->paid_at);

        $preview = $billingService->preview($tab->fresh());
        $expectedPaidDeduction = round((float) $order1->subtotal(), 2);
        $expectedDue = round((float) $order2->subtotal(), 2);

        $this->assertSame($expectedPaidDeduction, $preview['paid_rounds_deduction']);
        $this->assertSame($expectedDue, $preview['total_due']);

        $receipt = $billingService->checkout($tab->fresh(), PaymentMethod::Cash, $expectedDue, null, $cashier);
        $combinedTotal = round((float) $order1->subtotal() + (float) $order2->subtotal(), 2);
        $this->assertSame(number_format($combinedTotal, 2, '.', ''), $receipt->total_due);
    }

    public function test_split_payment_checkout_and_additional_order_after_payment(): void
    {
        $cashier = User::factory()->cashier()->create();
        $this->actingAs($cashier);

        $posService = app(PosOrderService::class);
        $tab = $posService->openCounterTab('Group Table', $cashier);
        $wings = MenuItem::query()->where('name', 'Chicken Wings')->firstOrFail();

        $order = $posService->confirmRound($tab, [
            ['menu_item_id' => $wings->id, 'quantity' => 1],
        ], $cashier);

        $total = (float) $order->subtotal();
        $half = round($total / 2, 2);
        $rest = round($total - $half, 2);

        // Zero / blank 2nd payer leg is rejected
        Volt::test('cashier.pos-board')
            ->call('selectTab', $tab->id)
            ->call('completeCheckoutQuick', $tab->id, 'cash', $total, '', false, [
                ['payer' => 'Payer 1', 'method' => 'cash', 'amount' => (string) $total, 'reference' => ''],
                ['payer' => '', 'method' => 'cash', 'amount' => '0', 'reference' => ''],
            ])
            ->assertHasErrors(['amount_tendered']);

        Volt::test('cashier.pos-board')
            ->call('selectTab', $tab->id)
            ->call('completeCheckoutQuick', $tab->id, 'cash', $total, '', false, [
                ['payer' => 'Payer 1', 'method' => 'cash', 'amount' => (string) $half, 'reference' => ''],
                ['payer' => 'Payer 2', 'method' => 'gcash', 'amount' => (string) $rest, 'reference' => 'GCASH-9911'],
            ])
            ->assertHasNoErrors();

        $receipt = Receipt::query()->firstOrFail();
        $this->assertIsArray($receipt->split_payments);
        $this->assertCount(2, $receipt->split_payments);
        $this->assertSame('GCASH-9911', $receipt->split_payments[1]['reference']);

        $this->get(route('cashier.receipts.show', $receipt))
            ->assertOk()
            ->assertSee('Split Payment Breakdown')
            ->assertSee('GCASH-9911')
            ->assertSee('+ Additional Order');

        $response = $this->post(route('cashier.receipts.additional-order', $receipt));
        $addOnTab = Tab::query()
            ->where('status', TabStatus::Open->value)
            ->where('customer_name', 'Group Table (Add-On)')
            ->firstOrFail();

        $response->assertRedirect(route('cashier.pos', ['tab' => $addOnTab->id]));
    }

    public function test_active_session_can_transfer_to_any_vacant_table_at_any_time(): void
    {
        $cashier = User::factory()->cashier()->create();
        $this->actingAs($cashier);

        $table1 = BilliardTable::query()->where('name', 'Table 1')->firstOrFail();
        $table2 = BilliardTable::query()->where('name', 'Table 2')->firstOrFail();
        $sessionService = app(TableSessionService::class);

        $tStart = CarbonImmutable::today(config('app.timezone'))->setTime(19, 0);
        $session = $sessionService->startSession($table1, $cashier, 'Transfer Guest', now: $tStart);

        // Even with a reservation slot on destination table at the same hour, transfer succeeds as long as table is vacant
        $reservation = Reservation::query()->create([
            'code' => 'H97-TRNSFR',
            'customer_name' => 'Future Guest',
            'customer_mobile' => '09170000001',
            'customer_email' => 'future@gmail.com',
            'shift_date' => $tStart->toDateString(),
            'status' => ReservationStatus::Confirmed,
            'total_amount' => 200,
            'prepaid_amount' => 200,
        ]);
        $reservation->slots()->create([
            'billiard_table_id' => $table2->id,
            'shift_date' => $tStart->toDateString(),
            'slot_hour' => 19,
            'rate' => 200,
        ]);

        $transferred = $sessionService->transferTable($session, $table2, $cashier, now: $tStart->addMinutes(10));
        $this->assertSame($table2->id, $transferred->activeSegment?->billiard_table_id);
    }

    public function test_cashier_can_inspect_and_verify_reservations_and_view_proof(): void
    {
        Storage::fake('payment-proofs');

        $table1 = BilliardTable::query()->where('name', 'Table 1')->firstOrFail();
        $tomorrow = CarbonImmutable::tomorrow(config('app.timezone'))->toDateString();

        Volt::test('public.reservation-flow')
            ->call('continueToDetails', [
                ['billiard_table_id' => $table1->id, 'shift_date' => $tomorrow, 'slot_hour' => 19],
            ])
            ->set('customerName', 'Lara Bautista')
            ->set('customerMobile', '09178889900')
            ->set('customerEmail', 'lara@gmail.com')
            ->call('submitDetails')
            ->set('gcashReference', '8888777766665')
            ->set('paymentScreenshot', UploadedFile::fake()->image('proof.jpg', 400, 600))
            ->call('submitPayment')
            ->assertHasNoErrors();

        $reservation = Reservation::query()->firstOrFail();

        $cashier = User::factory()->cashier()->create();
        $this->actingAs($cashier);

        $this->get(route('cashier.reservations'))->assertOk();
        $this->get(route('cashier.reservations.proof', $reservation))->assertOk();
        $this->get(route('owner.reservations.proof', $reservation))->assertForbidden();

        Volt::test('owner.reservations-board')
            ->call('inspectReservation', $reservation->id)
            ->assertSee($reservation->code)
            ->call('confirmReservation', $reservation->id)
            ->assertHasNoErrors();

        $this->assertSame(ReservationStatus::Confirmed, $reservation->fresh()->status);
    }

    public function test_fixed_six_drink_bucket_discount_rules_receipts_and_inventory(): void
    {
        $cashier = User::factory()->cashier()->create();
        $this->actingAs($cashier);

        $posService = app(PosOrderService::class);
        $billingService = app(BillingService::class);

        $sml = MenuItem::query()->where('name', 'San Miguel Light')->firstOrFail(); // ₱95, disc ₱20
        $redHorse = MenuItem::query()->where('name', 'Red Horse Stallion')->firstOrFail(); // ₱95, disc ₱20
        $pale = MenuItem::query()->where('name', 'San Miguel Pale Pilsen')->firstOrFail(); // ₱90, disc ₱15

        $smlBottle = $sml->menuIngredients()->firstOrFail()->inventoryItem;
        $stockBefore = (float) $smlBottle->stock_qty;

        // 1) 1-5 drinks -> ₱0.00 discount
        $tab1 = $posService->openCounterTab('Five Bottles', $cashier);
        $o5 = $posService->confirmRound($tab1, [['menu_item_id' => $sml->id, 'quantity' => 5]], $cashier);
        $this->assertSame(0, $o5->bucket_count);
        $this->assertSame('0.00', $o5->bucket_discount);
        $this->assertSame(475.00, $o5->subtotal());

        // 2) Exact 6 × ₱95 (mixed 4 + 2) -> ₱20.00 discount, net ₱550.00, all 6 bottles deducted
        $tab2 = $posService->openCounterTab('Six 95s', $cashier);
        $o6 = $posService->confirmRound($tab2, [
            ['menu_item_id' => $sml->id, 'quantity' => 4],
            ['menu_item_id' => $redHorse->id, 'quantity' => 2],
        ], $cashier);
        $this->assertSame(1, $o6->bucket_count);
        $this->assertSame('20.00', $o6->bucket_discount);
        $this->assertSame(550.00, $o6->subtotal());
        $this->assertEqualsWithDelta($stockBefore - 5 - 4, (float) $smlBottle->fresh()->stock_qty, 0.001);

        // Receipt prints regular lines + Bucket Discount line + net ₱550.00
        $receipt = $billingService->checkout($tab2->fresh(), PaymentMethod::Cash, 550.00, null, $cashier);
        $this->assertSame('550.00', $receipt->fnb_subtotal);
        $this->assertSame('550.00', $receipt->total_due);
        $this->get(route('cashier.receipts.show', $receipt))
            ->assertOk()
            ->assertSee('Bucket (6 pcs) — Bucket Discount')
            ->assertSee('−₱20.00');

        // 3) 8 × ₱95 -> only 1 bucket (₱20.00), remaining 2 at regular ₱95 = ₱740.00
        $tab3 = $posService->openCounterTab('Eight 95s', $cashier);
        $o8 = $posService->confirmRound($tab3, [['menu_item_id' => $redHorse->id, 'quantity' => 8]], $cashier);
        $this->assertSame(1, $o8->bucket_count);
        $this->assertSame('20.00', $o8->bucket_discount);
        $this->assertSame(740.00, $o8->subtotal());

        // 4) Mixed different prices (3 × ₱95 + 3 × ₱90) -> 0 buckets, ₱0.00 discount, net ₱555.00
        $tab4 = $posService->openCounterTab('Mixed Different Prices', $cashier);
        $oMixDiff = $posService->confirmRound($tab4, [
            ['menu_item_id' => $sml->id, 'quantity' => 3],
            ['menu_item_id' => $pale->id, 'quantity' => 3],
        ], $cashier);
        $this->assertSame(0, $oMixDiff->bucket_count);
        $this->assertSame('0.00', $oMixDiff->bucket_discount);
        $this->assertSame(555.00, $oMixDiff->subtotal());

        // 4b) Mixed same price (3 × San Miguel Light ₱95 + 3 × Red Horse ₱95) -> 1 bucket, ₱20.00 discount, net ₱550.00
        $tab4b = $posService->openCounterTab('Mixed Same Price Bucket', $cashier);
        $oMixSame = $posService->confirmRound($tab4b, [
            ['menu_item_id' => $sml->id, 'quantity' => 3],
            ['menu_item_id' => $redHorse->id, 'quantity' => 3],
        ], $cashier);
        $this->assertSame(1, $oMixSame->bucket_count);
        $this->assertSame('20.00', $oMixSame->bucket_discount);
        $this->assertSame(550.00, $oMixSame->subtotal());

        // 5) Voiding restores all 3 + 3 bottles
        $smlStockBeforeVoid = (float) $smlBottle->fresh()->stock_qty;
        $posService->voidOrder($oMixDiff, $cashier, 'Customer cancelled');
        $this->assertEqualsWithDelta($smlStockBeforeVoid + 3, (float) $smlBottle->fresh()->stock_qty, 0.001);
    }

    public function test_input_validation_rejects_numbers_in_person_names_excess_ph_mobile_and_negative_values(): void
    {
        $table1 = BilliardTable::query()->where('name', 'Table 1')->firstOrFail();
        $tomorrow = CarbonImmutable::tomorrow(config('app.timezone'))->toDateString();

        // Person name with numbers & over-length PH phone rejected
        Volt::test('public.reservation-flow')
            ->call('continueToDetails', [
                ['billiard_table_id' => $table1->id, 'shift_date' => $tomorrow, 'slot_hour' => 16],
            ])
            ->set('customerName', 'Juan 123')
            ->set('customerMobile', '09171234567890')
            ->set('customerEmail', 'juan@gmail.com')
            ->call('submitDetails')
            ->assertHasErrors(['customerName', 'customerMobile']);

        // Owner Menu & Inventory reject pure numbers and negative values
        $owner = User::factory()->owner()->create();
        $this->actingAs($owner);

        Volt::test('owner.management-board')
            ->set('menuName', '12345')
            ->set('menuPrice', '-50')
            ->call('saveMenuItem')
            ->assertHasErrors(['menuName', 'menuPrice']);

        Volt::test('owner.management-board')
            ->set('invName', '99999')
            ->set('invStockQty', '-5')
            ->set('invMinQty', '-1')
            ->call('createInventoryItem')
            ->assertHasErrors(['invName', 'invStockQty', 'invMinQty']);

        // Short / invalid GCash reference number rejected on Step 3
        Storage::fake('payment-proofs');
        Volt::test('public.reservation-flow')
            ->call('continueToDetails', [
                ['billiard_table_id' => $table1->id, 'shift_date' => $tomorrow, 'slot_hour' => 17],
            ])
            ->set('customerName', 'Juan Dela Cruz')
            ->set('customerMobile', '09171234567')
            ->set('customerEmail', 'juan@gmail.com')
            ->call('submitDetails')
            ->set('gcashReference', 'abc')
            ->set('paymentScreenshot', UploadedFile::fake()->image('proof.jpg', 400, 600))
            ->call('submitPayment')
            ->assertHasErrors(['gcashReference']);
    }

    public function test_cashier_and_kitchen_can_generate_end_of_shift_pdf_reports_with_role_guards(): void
    {
        $cashier = User::factory()->cashier()->create();
        $kitchen = User::factory()->kitchenChief()->create();
        $owner = User::factory()->owner()->create();

        // Cashier can generate Cashier End of Shift PDF, blocked from Kitchen PDF
        $this->actingAs($cashier)
            ->get(route('cashier.end-shift-report'))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->actingAs($cashier)
            ->get(route('kitchen.end-shift-report'))
            ->assertForbidden();

        // Kitchen Chief can generate Kitchen End of Shift PDF, blocked from Cashier PDF
        $this->actingAs($kitchen)
            ->get(route('kitchen.end-shift-report'))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->actingAs($kitchen)
            ->get(route('cashier.end-shift-report'))
            ->assertForbidden();

        // Owner can generate both
        $this->actingAs($owner)->get(route('cashier.end-shift-report'))->assertOk();
        $this->actingAs($owner)->get(route('kitchen.end-shift-report'))->assertOk();
    }
}
