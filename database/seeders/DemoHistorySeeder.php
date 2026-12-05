<?php

namespace Database\Seeders;

use App\Enums\PaymentMethod;
use App\Enums\ReservationSource;
use App\Enums\ReservationStatus;
use App\Enums\SessionStatus;
use App\Enums\TabStatus;
use App\Enums\TabType;
use App\Models\BilliardTable;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Receipt;
use App\Models\ReceiptLine;
use App\Models\Reservation;
use App\Models\ReservationSlot;
use App\Models\SessionSegment;
use App\Models\Tab;
use App\Models\TableSession;
use App\Models\User;
use App\Support\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DemoHistorySeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            StaffSeeder::class,
            BilliardTableSeeder::class,
            MenuAndInventorySeeder::class,
            SettingsSeeder::class,
        ]);

        $owner = User::query()->where('username', 'admin')->firstOrFail();
        $cashier = User::query()->where('username', 'cashier')->firstOrFail();
        $tables = BilliardTable::query()->orderBy('sort_order')->get()->keyBy('name');
        $menu = MenuItem::query()->with('category')->get()->keyBy('name');

        $today = Shift::today();
        $tz = config('app.timezone');

        // 14 formal customer transactions from November 2026 through the current shift
        $transactions = [
            [
                'shift_date' => '2026-11-05',
                'hour' => 17,
                'customer' => 'Rafael Mendoza',
                'table' => 'Table 1',
                'minutes' => 120,
                'method' => PaymentMethod::Cash,
                'items' => ['Buttered Chicken' => 1, 'Pale Pilsen Bottle' => 4, 'Iced Spanish Latte' => 2],
            ],
            [
                'shift_date' => '2026-11-12',
                'hour' => 19,
                'customer' => 'Clarisse Villanueva',
                'table' => 'VIP 1',
                'minutes' => 150,
                'method' => PaymentMethod::Gcash,
                'items' => ['Meltique Steak' => 2, 'Mojito Pitcher' => 1, 'Chicharong Bulaklak' => 1],
            ],
            [
                'shift_date' => '2026-11-18',
                'hour' => 20,
                'customer' => 'Marco Antonio Reyes',
                'table' => 'Table 2',
                'minutes' => 90,
                'method' => PaymentMethod::Qr,
                'items' => ['Chicken Wings' => 2, 'San Mig Light Bottle' => 5, 'Chopsuey Guisado' => 1],
            ],
            [
                'shift_date' => '2026-11-24',
                'hour' => 18,
                'customer' => 'Patricia Lim',
                'table' => 'Table 3',
                'minutes' => 120,
                'method' => PaymentMethod::BankTransfer,
                'items' => ['Grilled Fish' => 1, 'Sisig with Rice' => 2, 'Iced Americano' => 2],
            ],
            [
                'shift_date' => '2026-11-28',
                'hour' => 21,
                'customer' => 'Gabriel Santos',
                'table' => 'VIP 2',
                'minutes' => 180,
                'method' => PaymentMethod::Gcash,
                'items' => ['Crispy Pata' => 1, 'Heineken Silver Can' => 6, 'Lumpiang Shanghai' => 2],
            ],
            [
                'shift_date' => '2026-11-30',
                'hour' => 19,
                'customer' => 'Camille Navarro',
                'table' => 'Table 1',
                'minutes' => 60,
                'method' => PaymentMethod::Cash,
                'items' => ['Kinilaw' => 1, 'Caramel Macchiato' => 2, 'Buttered Vegetables' => 1],
            ],
            [
                'shift_date' => $today->subDays(5)->toDateString(),
                'hour' => 17,
                'customer' => 'Lorenzo Bautista',
                'table' => 'Table 2',
                'minutes' => 120,
                'method' => PaymentMethod::Cash,
                'items' => ['Grilled Pork' => 2, 'Pale Pilsen Bottle' => 4, 'Iced Matcha Latte' => 1],
            ],
            [
                'shift_date' => $today->subDays(4)->toDateString(),
                'hour' => 20,
                'customer' => 'Samantha Cruz',
                'table' => 'VIP 1',
                'minutes' => 120,
                'method' => PaymentMethod::Gcash,
                'items' => ['Beef Kare-Kare' => 1, 'Mojito Pitcher' => 1, 'Fresh Mango Shake' => 2],
            ],
            [
                'shift_date' => $today->subDays(3)->toDateString(),
                'hour' => 19,
                'customer' => 'Enrique Mercado',
                'table' => 'Table 3',
                'minutes' => 90,
                'method' => PaymentMethod::Qr,
                'items' => ['Fried Chicken' => 1, 'Sisig with Rice' => 2, 'San Mig Light Bottle' => 4],
            ],
            [
                'shift_date' => $today->subDays(2)->toDateString(),
                'hour' => 18,
                'customer' => 'Bianca Dela Rosa',
                'table' => 'VIP 2',
                'minutes' => 150,
                'method' => PaymentMethod::BankTransfer,
                'items' => ['Meltique Steak' => 1, 'Sweet & Sour Tilapia' => 1, 'Iced Spanish Latte' => 3],
            ],
            [
                'shift_date' => $today->subDays(1)->toDateString(),
                'hour' => 21,
                'customer' => 'Miguel Tan',
                'table' => 'Table 1',
                'minutes' => 120,
                'method' => PaymentMethod::Gcash,
                'items' => ['Chicken Wings' => 2, 'Pork Sisig Platter' => 1, 'Heineken Silver Can' => 4],
            ],
            [
                'shift_date' => $today->subDays(1)->toDateString(),
                'hour' => 16,
                'customer' => 'Sofia Alcaraz',
                'table' => null, // Counter diner tab
                'minutes' => 0,
                'method' => PaymentMethod::Cash,
                'items' => ['Buttered Chicken' => 1, 'Chopsuey Guisado' => 1, 'Iced Caramel Frappe' => 2],
            ],
            [
                'shift_date' => $today->toDateString(),
                'hour' => 15,
                'customer' => 'Daniel Soriano',
                'table' => 'Table 2',
                'minutes' => 120,
                'method' => PaymentMethod::Gcash,
                'items' => ['Sisig with Rice' => 2, 'Iced Spanish Latte' => 2, 'Pale Pilsen Bottle' => 3],
            ],
            [
                'shift_date' => $today->toDateString(),
                'hour' => 16,
                'customer' => 'Isabella Aquino',
                'table' => 'VIP 1',
                'minutes' => 90,
                'method' => PaymentMethod::Cash,
                'items' => ['Meltique Steak' => 1, 'Chicken Wings' => 1, 'Mojito Pitcher' => 1],
            ],
        ];

        DB::transaction(function () use ($transactions, $tables, $menu, $cashier, $tz): void {
            foreach ($transactions as $index => $tx) {
                $seq = str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT);
                $dateTag = str_replace('-', '', $tx['shift_date']);
                $receiptNo = "OR-{$dateTag}-9{$seq}";
                $tabCode = "TAB-{$dateTag}-9{$seq}";

                if (Receipt::query()->where('receipt_no', $receiptNo)->exists()) {
                    continue;
                }

                $startedAt = CarbonImmutable::parse($tx['shift_date'], $tz)->setTime($tx['hour'], 0);
                $endedAt = $startedAt->addMinutes(max(1, $tx['minutes']));

                $session = null;
                $tableSubtotal = 0.0;
                $table = $tx['table'] ? ($tables->get($tx['table']) ?? $tables->first()) : null;

                if ($table !== null && $tx['minutes'] > 0) {
                    $session = TableSession::query()->create([
                        'customer_name' => $tx['customer'],
                        'shift_date' => $tx['shift_date'],
                        'status' => SessionStatus::Billed,
                        'started_at' => $startedAt,
                        'ended_at' => $endedAt,
                        'opened_by' => $cashier->id,
                        'closed_by' => $cashier->id,
                    ]);

                    $rate = (float) $table->hourly_rate;
                    $tableSubtotal = round($tx['minutes'] * ($rate / 60), 2);

                    SessionSegment::query()->create([
                        'table_session_id' => $session->id,
                        'billiard_table_id' => $table->id,
                        'hourly_rate' => $rate,
                        'started_at' => $startedAt,
                        'ended_at' => $endedAt,
                        'minutes' => $tx['minutes'],
                        'amount' => $tableSubtotal,
                    ]);
                }

                $tab = Tab::query()->create([
                    'code' => $tabCode,
                    'type' => $session ? TabType::Table : TabType::Counter,
                    'table_session_id' => $session?->id,
                    'customer_name' => $tx['customer'],
                    'shift_date' => $tx['shift_date'],
                    'status' => TabStatus::Closed,
                    'opened_by' => $cashier->id,
                    'closed_at' => $endedAt,
                ]);

                $order = Order::query()->create([
                    'tab_id' => $tab->id,
                    'round_no' => 1,
                    'status' => 'confirmed',
                    'confirmed_at' => $startedAt->addMinutes(5),
                    'confirmed_by' => $cashier->id,
                ]);

                $fnbSubtotal = 0.0;
                $fnbLines = [];

                foreach ($tx['items'] as $itemName => $qty) {
                    /** @var MenuItem|null $menuItem */
                    $menuItem = $menu->get($itemName);
                    if (! $menuItem) {
                        continue;
                    }

                    $unitPrice = (float) $menuItem->price;
                    $lineTotal = round($unitPrice * $qty, 2);
                    $fnbSubtotal += $lineTotal;

                    OrderItem::query()->create([
                        'order_id' => $order->id,
                        'menu_item_id' => $menuItem->id,
                        'name' => $menuItem->name,
                        'station' => $menuItem->category->station->value,
                        'unit_price' => $unitPrice,
                        'quantity' => $qty,
                        'line_total' => $lineTotal,
                        'kitchen_status' => 'served',
                        'served_at' => $startedAt->addMinutes(20),
                    ]);

                    $fnbLines[] = [
                        'line_type' => 'fnb',
                        'description' => "{$qty}x {$menuItem->name}",
                        'quantity' => $qty,
                        'unit_price' => $unitPrice,
                        'amount' => $lineTotal,
                    ];
                }

                $totalDue = round($tableSubtotal + $fnbSubtotal, 2);

                $receipt = Receipt::query()->create([
                    'receipt_no' => $receiptNo,
                    'tab_id' => $tab->id,
                    'table_session_id' => $session?->id,
                    'customer_name' => $tx['customer'],
                    'shift_date' => $tx['shift_date'],
                    'table_subtotal' => $tableSubtotal,
                    'fnb_subtotal' => $fnbSubtotal,
                    'prepayment_deduction' => 0,
                    'total_due' => $totalDue,
                    'amount_tendered' => $totalDue,
                    'change_due' => 0,
                    'payment_method' => $tx['method']->value,
                    'payment_reference' => $tx['method'] === PaymentMethod::Cash ? null : 'REF-'.$dateTag.'-'.$seq,
                    'cashier_id' => $cashier->id,
                    'paid_at' => $endedAt,
                ]);

                if ($table !== null && $tableSubtotal > 0) {
                    ReceiptLine::query()->create([
                        'receipt_id' => $receipt->id,
                        'line_type' => 'table_segment',
                        'description' => "{$table->name} ({$tx['minutes']} mins @ ₱".number_format((float) $table->hourly_rate, 2).'/hr)',
                        'quantity' => $tx['minutes'],
                        'unit_price' => round((float) $table->hourly_rate / 60, 2),
                        'amount' => $tableSubtotal,
                    ]);
                }

                foreach ($fnbLines as $line) {
                    ReceiptLine::query()->create([
                        'receipt_id' => $receipt->id,
                        ...$line,
                    ]);
                }
            }
        });

        // Seed upcoming reservations with formal customer names
        $tomorrow = $today->addDay()->toDateString();
        $table1 = $tables->get('Table 1') ?? $tables->first();
        $vip1 = $tables->get('VIP 1') ?? $tables->last();

        if ($table1 && ! Reservation::query()->where('code', 'H97-DEM001')->exists()) {
            $res1 = Reservation::query()->create([
                'code' => 'H97-DEM001',
                'source' => ReservationSource::Online,
                'status' => ReservationStatus::Confirmed,
                'customer_name' => 'Carlo Magno',
                'customer_mobile' => '09178234561',
                'customer_email' => 'carlo.magno@example.com',
                'total_amount' => round((float) $table1->hourly_rate * 2, 2),
                'prepaid_amount' => round((float) $table1->hourly_rate * 2, 2),
                'gcash_reference' => '9026120600112',
                'verified_by' => $owner->id,
                'verified_at' => now(),
            ]);
            foreach ([19, 20] as $h) {
                ReservationSlot::query()->create([
                    'reservation_id' => $res1->id,
                    'billiard_table_id' => $table1->id,
                    'shift_date' => $tomorrow,
                    'slot_hour' => $h,
                    'rate' => $table1->hourly_rate,
                ]);
            }
        }

        if ($vip1 && ! Reservation::query()->where('code', 'H97-DEM002')->exists()) {
            $res2 = Reservation::query()->create([
                'code' => 'H97-DEM002',
                'source' => ReservationSource::Online,
                'status' => ReservationStatus::PendingVerification,
                'customer_name' => 'Andrea Mae Pascual',
                'customer_mobile' => '09184567892',
                'customer_email' => 'andrea.pascual@example.com',
                'total_amount' => round((float) $vip1->hourly_rate * 2, 2),
                'prepaid_amount' => 0,
                'gcash_reference' => '9026120600889',
            ]);
            foreach ([20, 21] as $h) {
                ReservationSlot::query()->create([
                    'reservation_id' => $res2->id,
                    'billiard_table_id' => $vip1->id,
                    'shift_date' => $tomorrow,
                    'slot_hour' => $h,
                    'rate' => $vip1->hourly_rate,
                ]);
            }
        }
    }
}
