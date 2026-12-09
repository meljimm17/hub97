<?php

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Enums\ReservationStatus;
use App\Mail\ReservationConfirmedMail;
use App\Models\BilliardTable;
use App\Models\InventoryItem;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Reservation;
use App\Models\Setting;
use App\Models\ShiftClosing;
use App\Models\User;
use App\Services\BillingService;
use App\Services\PosOrderService;
use App\Support\Shift;
use Database\Seeders\BilliardTableSeeder;
use Database\Seeders\MenuAndInventorySeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\TestCase;

class Phase4ReservationAndOwnerTest extends TestCase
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

    public function test_public_four_step_reservation_flow_and_owner_verification_with_email(): void
    {
        Storage::fake('payment-proofs');
        Mail::fake();

        $this->get('/')->assertOk()->assertSee('Reserve Table')->assertSee('My Reservation');
        $this->get('/about')->assertOk()->assertSee('Hub 97');
        $this->get('/terms')->assertOk()->assertSee('Terms and Conditions');
        $this->get('/reserve')->assertOk()->assertSeeVolt('public.reservation-flow');
        $this->get('/my-reservations')->assertOk()->assertSeeVolt('public.my-reservations');

        $table1 = BilliardTable::query()->where('name', 'Table 1')->firstOrFail();
        $vip1 = BilliardTable::query()->where('name', 'VIP 1')->firstOrFail();
        $tomorrow = Shift::today()->addDay()->toDateString();

        // Step 1 -> Step 2: Hold slots across two tables for 15 minutes
        $flow = Volt::test('public.reservation-flow')
            ->call('continueToDetails', [
                ['billiard_table_id' => $table1->id, 'shift_date' => $tomorrow, 'slot_hour' => 19],
                ['billiard_table_id' => $vip1->id, 'shift_date' => $tomorrow, 'slot_hour' => 20],
            ])
            ->assertHasNoErrors()
            ->assertSet('step', 2);

        $reservation = Reservation::query()->firstOrFail();
        $this->assertSame(ReservationStatus::Held, $reservation->status);
        $this->assertNotNull($reservation->hold_expires_at);
        $this->assertSame('400.00', $reservation->total_amount);

        // Refreshing in Step 2 stays in Step 2
        Volt::test('public.reservation-flow')->assertSet('step', 2)->assertSet('reservationId', $reservation->id);

        // Step 2 -> Step 3: Enter customer details
        $flow->set('customerName', 'Clarisse Mendoza')
            ->set('customerMobile', '09171112233')
            ->set('customerEmail', 'clarisse@gmail.com')
            ->call('submitDetails')
            ->assertHasNoErrors()
            ->assertSet('step', 3);

        // Refreshing in Step 3 stays in Step 3
        Volt::test('public.reservation-flow')->assertSet('step', 3)->assertSet('reservationId', $reservation->id);

        // Step 3 -> Step 4: Upload private GCash screenshot
        $file = UploadedFile::fake()->image('gcash-receipt.jpg', 600, 900);
        $flow->set('gcashReference', '9012345678901')
            ->set('paymentScreenshot', $file)
            ->call('submitPayment')
            ->assertHasNoErrors()
            ->assertSet('step', 4);

        // Refreshing in Step 4 stays in Step 4
        Volt::test('public.reservation-flow')->assertSet('step', 4)->assertSet('reservationId', $reservation->id);

        $reservation->refresh();
        $this->assertSame(ReservationStatus::PendingVerification, $reservation->status);
        $this->assertNull($reservation->hold_expires_at);
        $this->assertNotNull($reservation->payment_proof_path);
        Storage::disk('payment-proofs')->assertExists($reservation->payment_proof_path);

        // Public /my-reservations lookup works
        Volt::test('public.my-reservations')
            ->set('code', $reservation->code)
            ->set('contact', 'clarisse@gmail.com')
            ->call('search')
            ->assertSee($reservation->code)
            ->assertSee('Pending Verification');

        // Private proof route is strictly Owner-only
        $cashier = User::factory()->cashier()->create();
        $owner = User::factory()->owner()->create();

        $this->get(route('owner.reservations.proof', $reservation))->assertRedirect('/login');
        $this->actingAs($cashier)->get(route('owner.reservations.proof', $reservation))->assertForbidden();
        $this->actingAs($owner)->get(route('owner.reservations.proof', $reservation))->assertOk();

        // Owner confirms reservation & email is sent
        $this->actingAs($owner);
        Volt::test('owner.reservations-board')
            ->call('confirmReservation', $reservation->id)
            ->assertHasNoErrors();

        $this->assertSame(ReservationStatus::Confirmed, $reservation->fresh()->status);
        $this->assertSame('400.00', $reservation->fresh()->prepaid_amount);

        Mail::assertSent(ReservationConfirmedMail::class, function (ReservationConfirmedMail $mail) use ($reservation) {
            return $mail->hasTo('clarisse@gmail.com') && $mail->reservation->id === $reservation->id;
        });
    }

    public function test_owner_rejects_pending_reservation_and_releases_slots(): void
    {
        Storage::fake('payment-proofs');
        $owner = User::factory()->owner()->create();
        $table2 = BilliardTable::query()->where('name', 'Table 2')->firstOrFail();
        $tomorrow = Shift::today()->addDay()->toDateString();

        $flow = Volt::test('public.reservation-flow')
            ->call('continueToDetails', [
                ['billiard_table_id' => $table2->id, 'shift_date' => $tomorrow, 'slot_hour' => 18],
            ])
            ->set('customerName', 'Fake Ref')
            ->set('customerMobile', '09170001111')
            ->set('customerEmail', 'fake@example.com')
            ->call('submitDetails')
            ->set('gcashReference', '0000')
            ->set('paymentScreenshot', UploadedFile::fake()->image('fake.png'))
            ->call('submitPayment');

        $res = Reservation::query()->firstOrFail();

        $this->actingAs($owner);
        Volt::test('owner.reservations-board')
            ->call('promptReject', $res->id)
            ->set('rejectReason', 'Reference not found in GCash')
            ->call('confirmReject')
            ->assertHasNoErrors();

        $this->assertSame(ReservationStatus::Rejected, $res->fresh()->status);
        $this->assertNotNull($res->slots()->firstOrFail()->released_at);
    }

    public function test_owner_closing_report_spot_check_and_shopping_list(): void
    {
        $owner = User::factory()->owner()->create();
        $cashier = User::factory()->cashier()->create();
        $posService = app(PosOrderService::class);
        $billingService = app(BillingService::class);

        $tab = $posService->openCounterTab('Closing Test Guest', $cashier);
        $steak = MenuItem::query()->where('name', 'Meltique Steak')->firstOrFail();
        $ribeye = InventoryItem::query()->where('name', 'Meltique Beef Ribeye (200g)')->firstOrFail();

        // Sell 3 Meltique Steaks (stock 5 -> 2 <= min_qty 3 => appears in Kitchen shopping list)
        $posService->confirmRound($tab, [['menu_item_id' => $steak->id, 'quantity' => 3]], $cashier);
        $billingService->checkout($tab, PaymentMethod::Cash, 2000.00, null, $cashier);

        $this->actingAs($owner);
        $this->get('/owner/dashboard')
            ->assertOk()
            ->assertSee('Business Overview')
            ->assertSee('7-Day Revenue Trend')
            ->assertSee('Top-Selling Items (7 Days)');

        $this->get('/owner/reports')->assertOk()->assertSee('Closing Report');

        $reports = Volt::test('owner.reports-board')
            ->assertSee('Meltique Beef Ribeye (200g)')
            ->set("spotCounts.{$ribeye->id}", '1')
            ->set('syncStockToCount', true)
            ->call('saveSpotCheck')
            ->assertHasNoErrors()
            ->set('closingNotes', 'All cash tallied')
            ->call('closeShift')
            ->assertHasNoErrors();

        $this->assertSame('1.000', $ribeye->fresh()->stock_qty);
        $this->assertSame(1, ShiftClosing::query()->count());
        $this->assertSame('1560.00', ShiftClosing::query()->firstOrFail()->fnb_sales);
    }

    public function test_owner_management_crud_adds_beef_sisig_recipe_and_updates_settings_and_staff(): void
    {
        $owner = User::factory()->owner()->create();
        $this->actingAs($owner);

        $pulutanCat = MenuCategory::query()->where('name', 'Pulutan & Rice Meals')->firstOrFail();
        $beef = InventoryItem::query()->where('name', 'Beef Chuck / Brisket')->firstOrFail();
        $egg = InventoryItem::query()->where('name', 'Fresh Egg')->firstOrFail();

        $manage = Volt::test('owner.management-board')
            ->set('menuCategoryId', $pulutanCat->id)
            ->set('menuName', 'Beef Sisig')
            ->set('menuPrice', '245')
            ->set('recipeRows', [
                ['inventory_item_id' => $beef->id, 'quantity' => '0.100'],
                ['inventory_item_id' => $egg->id, 'quantity' => '1'],
            ])
            ->call('saveMenuItem')
            ->assertHasNoErrors();

        $beefSisig = MenuItem::query()->where('name', 'Beef Sisig')->firstOrFail();
        $this->assertCount(2, $beefSisig->menuIngredients);
        $this->assertSame(48, $beefSisig->availableServings()); // min(floor(5/0.1)=50, floor(48/1)=48) = 48

        // GCash Settings
        $manage->set('gcashAccountName', 'Hub 97 Official')
            ->set('gcashAccountNumber', '0917 888 9797')
            ->call('saveGcashSettings')
            ->assertHasNoErrors();

        $this->assertSame('Hub 97 Official', Setting::getValue('gcash_account_name'));

        // Staff account creation
        $manage->set('staffName', 'New Cashier')
            ->set('staffUsername', 'cashier2')
            ->set('staffEmail', 'cashier2@hub97.test')
            ->set('staffRole', 'cashier')
            ->set('staffPassword', 'secret123')
            ->call('createStaffUser')
            ->assertHasNoErrors();

        $this->assertTrue(User::query()->where('username', 'cashier2')->exists());
    }

    public function test_owner_can_download_filtered_closing_and_shopping_list_pdfs(): void
    {
        $owner = User::factory()->owner()->create();
        $cashier = User::factory()->cashier()->create();

        // Non-owner blocked
        $this->actingAs($cashier)->get('/owner/reports/closing-pdf')->assertForbidden();
        $this->actingAs($cashier)->get('/owner/reports/shopping-list-pdf')->assertForbidden();

        // Force one Kitchen item low and one Bar item out-of-stock
        InventoryItem::query()->where('name', 'Meltique Beef Ribeye (200g)')->update(['stock_qty' => 1.000]);
        InventoryItem::query()->where('name', 'Heineken Silver Premium Can')->update(['stock_qty' => 0.000]);

        $this->actingAs($owner);

        foreach (['all', 'sales', 'inventory'] as $section) {
            $res = $this->get('/owner/reports/closing-pdf?date='.Shift::today()->toDateString().'&section='.$section);
            $res->assertOk()->assertHeader('content-type', 'application/pdf');
            $this->assertStringStartsWith('%PDF-1.4', (string) $res->getContent());
        }

        // Kitchen-only shopping list includes Meltique Beef Ribeye, excludes Heineken
        $kitchenPdf = $this->get('/owner/reports/shopping-list-pdf?station=kitchen&level=all');
        $kitchenPdf->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-1.4', (string) $kitchenPdf->getContent());
        $this->assertStringContainsString('Meltique Beef Ribeye', (string) $kitchenPdf->getContent());
        $this->assertStringNotContainsString('Heineken Silver', (string) $kitchenPdf->getContent());

        // Out-of-stock-only shopping list includes Heineken, excludes Meltique Beef Ribeye (qty=1)
        $outPdf = $this->get('/owner/reports/shopping-list-pdf?station=all&level=out');
        $outPdf->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringContainsString('Heineken Silver', (string) $outPdf->getContent());
        $this->assertStringNotContainsString('Meltique Beef Ribeye', (string) $outPdf->getContent());
    }

    public function test_owner_audit_logs_and_archive_restore_controls(): void
    {
        $owner = User::factory()->owner()->create();
        $cashier = User::factory()->cashier()->create();

        $this->actingAs($cashier)->get('/owner/audit-logs')->assertForbidden();

        $this->actingAs($owner);

        $steak = MenuItem::query()->where('name', 'Meltique Steak')->firstOrFail();
        $ribeye = InventoryItem::query()->where('name', 'Meltique Beef Ribeye (200g)')->firstOrFail();

        $manage = Volt::test('owner.management-board')
            ->call('toggleArchiveMenuItem', $steak->id)
            ->assertHasNoErrors()
            ->call('toggleArchiveInventoryItem', $ribeye->id)
            ->assertHasNoErrors();

        $this->assertTrue($steak->fresh()->is_archived);
        $this->assertTrue($ribeye->fresh()->is_archived);
        $this->assertTrue($steak->fresh()->isSoldOut());

        // Restore both items
        $manage->call('toggleArchiveMenuItem', $steak->id)
            ->call('toggleArchiveInventoryItem', $ribeye->id)
            ->assertHasNoErrors();

        $this->assertFalse($steak->fresh()->is_archived);
        $this->assertFalse($ribeye->fresh()->is_archived);

        $this->get('/owner/audit-logs')
            ->assertOk()
            ->assertSee('Operational Trail')
            ->assertSee('Meltique Steak');

        // Expiry status & dashboard alert + clickable KPI tooltips
        $ribeye->update(['expires_at' => now()->subDay()->toDateString()]);
        $this->assertTrue($ribeye->fresh()->isExpired());
        $this->assertSame('Expired', $ribeye->fresh()->statusMeta()['label']);

        $this->get('/owner/dashboard')
            ->assertOk()
            ->assertSee('Pending Payments Verification')
            ->assertSee('Inventory Expiry Status')
            ->assertSee('Shift Revenue')
            ->assertSee('Floor Occupancy')
            ->assertSee('Payment Approval')
            ->assertSee('Stock &amp; Freshness', false)
            ->assertSee('Inventory &amp; Expiry Alerts', false)
            ->assertSee('Expired');
    }

    public function test_owner_can_configure_payment_qr_channels_and_customers_see_them_on_step_3(): void
    {
        Storage::fake('public');

        $owner = User::factory()->owner()->create();
        $this->actingAs($owner);

        $qrFile = UploadedFile::fake()->image('maribank-qr.png', 400, 400);

        $manage = Volt::test('owner.management-board')
            ->set('paymentQrUploads.1', $qrFile)
            ->call('savePaymentChannel', 1)
            ->assertHasNoErrors()
            ->set('newChannelLabel', 'Maya')
            ->set('newChannelAccountName', 'Hub 97 Maya')
            ->set('newChannelAccountNumber', '0918 222 3344')
            ->call('addPaymentChannel')
            ->assertHasNoErrors();

        $channels = Setting::paymentChannels();
        $this->assertCount(3, $channels);
        $this->assertNotNull($channels[1]['qr_path']);
        Storage::disk('public')->assertExists($channels[1]['qr_path']);

        // Customer on Step 3 sees GCash, MariBank (with QR), and Maya
        auth()->logout();
        $table = BilliardTable::query()->firstOrFail();
        $tomorrow = Shift::today()->addDay()->toDateString();

        $flow = Volt::test('public.reservation-flow')
            ->call('continueToDetails', [
                ['billiard_table_id' => $table->id, 'shift_date' => $tomorrow, 'slot_hour' => 16],
            ])
            ->set('customerName', 'QR Customer')
            ->set('customerMobile', '09171112233')
            ->set('customerEmail', 'qr@gmail.com')
            ->call('submitDetails')
            ->assertSet('step', 3)
            ->assertSee('GCash')
            ->assertSee('MariBank')
            ->assertSee('Maya')
            ->assertSee('Scan with MariBank');
    }

    public function test_ph_mobile_gmail_and_duplicate_counter_tab_validation_errors(): void
    {
        $table = BilliardTable::query()->firstOrFail();
        $tomorrow = Shift::today()->addDay()->toDateString();

        // Non-PH phone & non-@gmail.com rejected on /reserve Step 2
        Volt::test('public.reservation-flow')
            ->call('continueToDetails', [
                ['billiard_table_id' => $table->id, 'shift_date' => $tomorrow, 'slot_hour' => 17],
            ])
            ->set('customerName', 'Juan Dela Cruz')
            ->set('customerMobile', '12345')
            ->set('customerEmail', 'juan@yahoo.com')
            ->call('submitDetails')
            ->assertHasErrors(['customerMobile', 'customerEmail'])
            ->assertSet('step', 2);

        // Duplicate open Counter Tab rejected on POS
        $cashier = User::factory()->cashier()->create();
        $this->actingAs($cashier);

        Volt::test('cashier.pos-board')
            ->call('createCounterTabQuick', 'Marco Reyes')
            ->assertHasNoErrors()
            ->call('createCounterTabQuick', 'marco reyes')
            ->assertHasErrors(['customer_name']);
    }
}
