<?php

namespace Database\Seeders;

use App\Enums\KitchenStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReceiptLineType;
use App\Enums\SessionStatus;
use App\Enums\StockMovementType;
use App\Enums\TabStatus;
use App\Enums\TabType;
use App\Models\BilliardTable;
use App\Models\InventoryItem;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Receipt;
use App\Models\ReceiptLine;
use App\Models\SessionSegment;
use App\Models\StockMovement;
use App\Models\Tab;
use App\Models\TableSession;
use App\Models\User;
use App\Support\Shift;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PitchDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (MenuItem::query()->doesntExist() || BilliardTable::query()->doesntExist()) {
            $this->call([
                StaffSeeder::class,
                BilliardTableSeeder::class,
                MenuAndInventorySeeder::class,
                SettingsSeeder::class,
            ]);
        }

        $today = Shift::today();
        $shiftDate = $today->toDateString();
        $tz = config('app.timezone');

        // Idempotency guard: skip if already seeded for today's shift
        if (Tab::query()->whereDate('shift_date', $shiftDate)->where('customer_name', 'Carlo Mendoza')->exists()) {
            $this->command?->info("PitchDemoSeeder already seeded for shift {$shiftDate}. Skipping.");

            return;
        }

        $cashier = User::query()->where('username', 'cashier')->first()
            ?? User::query()->where('username', 'admin')->firstOrFail();
        $kitchen = User::query()->where('username', 'kitchen')->first() ?? $cashier;

        $tables = BilliardTable::query()->orderBy('sort_order')->get()->keyBy('name');
        $menu = MenuItem::query()->with(['category', 'menuIngredients.inventoryItem'])->get()->keyBy('name');

        $demoTransactions = [
            [
                'customer' => 'Carlo Mendoza',
                'type' => TabType::Table,
                'segments' => [
                    ['table' => 'Table 1', 'start_min_offset' => 10, 'duration_min' => 120],
                ],
                'method' => PaymentMethod::Cash,
                'reference' => null,
                'split_legs' => null,
                'items' => [
                    'San Miguel Light' => 6, // 6-drink Bucket Discount (-₱20.00)
                    'Sisig (Platter)' => 1,
                    'Cheese Fries' => 1,
                ],
            ],
            [
                'customer' => 'Bianca Villanueva',
                'type' => TabType::Table,
                'segments' => [
                    ['table' => 'VIP 1', 'start_min_offset' => 25, 'duration_min' => 120],
                ],
                'method' => PaymentMethod::Gcash,
                'reference' => 'GC9081726354',
                'split_legs' => null,
                'items' => [
                    'Morique Steak' => 1,
                    'Calamares' => 1,
                    'Mojito Pitcher' => 1,
                    'Iced Spanish Latte' => 2,
                ],
            ],
            [
                'customer' => 'Miguel & Friends',
                'type' => TabType::Table,
                'segments' => [
                    ['table' => 'Table 2', 'start_min_offset' => 40, 'duration_min' => 60],
                    ['table' => 'VIP 2', 'start_min_offset' => 100, 'duration_min' => 60],
                ],
                'method' => PaymentMethod::Cash,
                'reference' => null,
                'split_legs' => [
                    ['method' => 'cash', 'payer' => 'Miguel', 'ratio' => 0.5, 'reference' => null],
                    ['method' => 'gcash', 'payer' => 'Paolo', 'ratio' => 0.5, 'reference' => 'GC5544332211'],
                ],
                'items' => [
                    'Red Horse Stallion' => 6, // 6-drink Bucket Discount (-₱20.00)
                    'Nachos' => 1,
                    'Lechon Kawali' => 1,
                    'Tequila 1-Shot (30ml)' => 2,
                ],
            ],
            [
                'customer' => 'Angela Ramos',
                'type' => TabType::Table,
                'segments' => [
                    ['table' => 'Table 3', 'start_min_offset' => 60, 'duration_min' => 60],
                ],
                'method' => PaymentMethod::Qr,
                'reference' => 'QR7788991122',
                'split_legs' => null,
                'items' => [
                    'Grilled Tuna Panga' => 1,
                    'Sisig with Rice' => 2,
                    'Caramel Frappe' => 2,
                ],
            ],
            [
                'customer' => 'Dennis Chua',
                'type' => TabType::Counter,
                'segments' => [],
                'method' => PaymentMethod::BankTransfer,
                'reference' => 'BDO4455667788',
                'split_legs' => null,
                'items' => [
                    'Chicharon Bulaklak' => 1,
                    'Fresh Mango Shake' => 2,
                    'Brewed Coffee' => 1,
                ],
            ],
        ];

        $shiftOpen = Shift::opensAt($today);

        DB::transaction(function () use ($demoTransactions, $tables, $menu, $cashier, $kitchen, $shiftDate, $shiftOpen): void {
            foreach ($demoTransactions as $tx) {
                $firstStart = $shiftOpen->addMinutes($tx['segments'][0]['start_min_offset'] ?? 75);
                $lastEnd = $firstStart->addMinutes(45);

                $session = null;
                $tableSubtotal = 0.0;
                $segmentReceiptLines = [];

                if ($tx['type'] === TabType::Table && $tx['segments'] !== []) {
                    $lastSegDef = $tx['segments'][count($tx['segments']) - 1];
                    $lastEnd = $shiftOpen->addMinutes($lastSegDef['start_min_offset'] + $lastSegDef['duration_min']);

                    $session = TableSession::query()->create([
                        'customer_name' => $tx['customer'],
                        'shift_date' => $shiftDate,
                        'status' => SessionStatus::Billed,
                        'is_open_time' => false,
                        'started_at' => $firstStart,
                        'scheduled_end_at' => $lastEnd,
                        'ended_at' => $lastEnd,
                        'opened_by' => $cashier->id,
                        'closed_by' => $cashier->id,
                        'notes' => 'Pitch demo completed session',
                    ]);

                    foreach ($tx['segments'] as $idx => $segDef) {
                        /** @var BilliardTable|null $table */
                        $table = $tables->get($segDef['table']);
                        if ($table === null) {
                            continue;
                        }

                        $segStart = $shiftOpen->addMinutes($segDef['start_min_offset']);
                        $segEnd = $segStart->addMinutes($segDef['duration_min']);
                        $rate = $table->rateForTime($segStart);
                        $minutes = (int) $segDef['duration_min'];
                        $amount = SessionSegment::calculateAmount($minutes, $rate);
                        $tableSubtotal += $amount;

                        SessionSegment::query()->create([
                            'table_session_id' => $session->id,
                            'billiard_table_id' => $table->id,
                            'hourly_rate' => $rate,
                            'started_at' => $segStart,
                            'ended_at' => $segEnd,
                            'minutes' => $minutes,
                            'amount' => $amount,
                        ]);

                        $segmentReceiptLines[] = [
                            'description' => sprintf(
                                'Seg %d · %s (%s) — %d min @ ₱%s/hr',
                                $idx + 1,
                                $table->name,
                                $table->type->label(),
                                $minutes,
                                number_format($rate, 2)
                            ),
                            'quantity' => $minutes,
                            'unit_price' => round($rate / 60, 4),
                            'amount' => $amount,
                        ];
                    }
                }

                $tab = Tab::query()->create([
                    'code' => Tab::generateCode($shiftDate),
                    'type' => $tx['type'],
                    'table_session_id' => $session?->id,
                    'customer_name' => $tx['customer'],
                    'shift_date' => $shiftDate,
                    'status' => TabStatus::Closed,
                    'opened_by' => $cashier->id,
                    'closed_at' => $lastEnd,
                ]);

                // Build Order + OrderItems + Bucket Discount + Stock Deductions
                $bucketUnits = [];
                $rawOrderSubtotal = 0.0;
                $orderItemsPayload = [];

                foreach ($tx['items'] as $itemName => $qty) {
                    /** @var MenuItem|null $mi */
                    $mi = $menu->get($itemName);
                    if ($mi === null) {
                        continue;
                    }

                    $unitPrice = (float) $mi->price;
                    $lineTotal = round($unitPrice * $qty, 2);
                    $rawOrderSubtotal += $lineTotal;

                    if ($mi->is_bucket_eligible && (float) $mi->bucket_discount > 0) {
                        for ($i = 0; $i < $qty; $i++) {
                            $bucketUnits[] = (float) $mi->bucket_discount;
                        }
                    }

                    $orderItemsPayload[] = [
                        'menu_item' => $mi,
                        'qty' => $qty,
                        'unit_price' => $unitPrice,
                        'line_total' => $lineTotal,
                    ];
                }

                rsort($bucketUnits);
                $bucketCount = intdiv(count($bucketUnits), 6);
                $bucketDiscount = 0.0;
                for ($b = 0; $b < $bucketCount; $b++) {
                    $group = array_slice($bucketUnits, $b * 6, 6);
                    $bucketDiscount += (float) min($group);
                }
                $bucketDiscount = round($bucketDiscount, 2);
                $fnbSubtotal = round($rawOrderSubtotal - $bucketDiscount, 2);

                $order = Order::query()->create([
                    'tab_id' => $tab->id,
                    'round_no' => 1,
                    'status' => OrderStatus::Confirmed,
                    'bucket_count' => $bucketCount,
                    'bucket_discount' => $bucketDiscount,
                    'confirmed_by' => $cashier->id,
                    'confirmed_at' => $firstStart->addMinutes(5),
                ]);

                $fnbReceiptLines = [];
                foreach ($orderItemsPayload as $row) {
                    /** @var MenuItem $mi */
                    $mi = $row['menu_item'];
                    $qty = $row['qty'];

                    OrderItem::query()->create([
                        'order_id' => $order->id,
                        'menu_item_id' => $mi->id,
                        'name' => $mi->name,
                        'station' => $mi->category->station,
                        'quantity' => $qty,
                        'unit_price' => $row['unit_price'],
                        'line_total' => $row['line_total'],
                        'kitchen_status' => KitchenStatus::Served,
                        'prepared_at' => $firstStart->addMinutes(12),
                        'served_at' => $firstStart->addMinutes(18),
                        'picked_up_at' => $firstStart->addMinutes(19),
                    ]);

                    $fnbReceiptLines[] = [
                        'description' => "[R1] {$mi->name}",
                        'quantity' => $qty,
                        'unit_price' => $row['unit_price'],
                        'amount' => $row['line_total'],
                    ];

                    // Deduct recipe ingredients via stock_movements
                    foreach ($mi->menuIngredients as $ing) {
                        $inv = $ing->inventoryItem;
                        if ($inv === null) {
                            continue;
                        }
                        $deduct = round((float) $ing->quantity * $qty, 3);
                        $newBal = max(0.0, round((float) $inv->stock_qty - $deduct, 3));
                        $inv->update(['stock_qty' => $newBal]);

                        StockMovement::query()->create([
                            'inventory_item_id' => $inv->id,
                            'type' => StockMovementType::OrderDeduction,
                            'quantity' => -$deduct,
                            'balance_after' => $newBal,
                            'reference_type' => Order::class,
                            'reference_id' => $order->id,
                            'shift_date' => $shiftDate,
                            'user_id' => $cashier->id,
                            'notes' => "POS Round #1 ({$tx['customer']})",
                        ]);
                    }
                }

                if ($bucketDiscount > 0) {
                    $fnbReceiptLines[] = [
                        'description' => '[R1] Bucket (6 pcs) — Bucket Discount',
                        'quantity' => $bucketCount,
                        'unit_price' => round(-$bucketDiscount / max(1, $bucketCount), 2),
                        'amount' => -$bucketDiscount,
                    ];
                }

                $tableSubtotal = round($tableSubtotal, 2);
                $totalDue = round($tableSubtotal + $fnbSubtotal, 2);

                $splitPayments = null;
                if ($tx['split_legs'] !== null) {
                    $leg1Amt = round($totalDue * $tx['split_legs'][0]['ratio'], 2);
                    $leg2Amt = round($totalDue - $leg1Amt, 2);
                    $splitPayments = [
                        [
                            'method' => $tx['split_legs'][0]['method'],
                            'amount' => $leg1Amt,
                            'reference' => $tx['split_legs'][0]['reference'],
                            'payer' => $tx['split_legs'][0]['payer'],
                        ],
                        [
                            'method' => $tx['split_legs'][1]['method'],
                            'amount' => $leg2Amt,
                            'reference' => $tx['split_legs'][1]['reference'],
                            'payer' => $tx['split_legs'][1]['payer'],
                        ],
                    ];
                }

                $receipt = Receipt::query()->create([
                    'receipt_no' => Receipt::generateNumber($shiftDate),
                    'tab_id' => $tab->id,
                    'table_session_id' => $session?->id,
                    'shift_date' => $shiftDate,
                    'customer_name' => $tx['customer'],
                    'table_subtotal' => $tableSubtotal,
                    'fnb_subtotal' => $fnbSubtotal,
                    'prepayment_deduction' => 0.00,
                    'total_due' => $totalDue,
                    'payment_method' => $tx['method'],
                    'payment_reference' => $tx['reference'],
                    'amount_tendered' => $totalDue,
                    'change_due' => 0.00,
                    'split_payments' => $splitPayments,
                    'cashier_id' => $cashier->id,
                    'paid_at' => $lastEnd,
                ]);

                foreach ($segmentReceiptLines as $line) {
                    ReceiptLine::query()->create([
                        'receipt_id' => $receipt->id,
                        'line_type' => ReceiptLineType::TableSegment,
                        'description' => $line['description'],
                        'quantity' => $line['quantity'],
                        'unit_price' => $line['unit_price'],
                        'amount' => $line['amount'],
                    ]);
                }

                foreach ($fnbReceiptLines as $line) {
                    ReceiptLine::query()->create([
                        'receipt_id' => $receipt->id,
                        'line_type' => ReceiptLineType::Fnb,
                        'description' => $line['description'],
                        'quantity' => $line['quantity'],
                        'unit_price' => $line['unit_price'],
                        'amount' => $line['amount'],
                    ]);
                }
            }

            // Bring 3 Bar + 3 Kitchen items to realistic Low Stock levels (via proper stock_movements)
            $lowStockTargets = [
                // Bar items
                ['name' => 'San Miguel Light Bottle', 'target' => 8.000, 'type' => StockMovementType::Adjustment, 'note' => 'High evening bar volume (pitch demo low stock)'],
                ['name' => 'Fresh Whole Milk', 'target' => 900.000, 'type' => StockMovementType::EmployeeUse, 'note' => 'Staff iced coffee & milk shift usage'],
                ['name' => 'Heineken Silver Premium Can', 'target' => 4.000, 'type' => StockMovementType::Damaged, 'note' => '2 dented/leaking cans removed from chiller'],
                // Kitchen items
                ['name' => 'Meltique Beef Ribeye (200g)', 'target' => 2.000, 'type' => StockMovementType::Adjustment, 'note' => 'High dinner steak orders (pitch demo low stock)'],
                ['name' => 'Pork Maskara (Sisig)', 'target' => 1.100, 'type' => StockMovementType::EmployeeUse, 'note' => 'Staff meal preparation'],
                ['name' => 'Tuna Panga & Belly Cut', 'target' => 2.000, 'type' => StockMovementType::Adjustment, 'note' => 'Dinner grill demand (pitch demo low stock)'],
            ];

            foreach ($lowStockTargets as $cfg) {
                $inv = InventoryItem::query()->where('name', $cfg['name'])->first();
                if ($inv === null) {
                    continue;
                }

                $current = (float) $inv->stock_qty;
                if ($current > $cfg['target']) {
                    $delta = round($cfg['target'] - $current, 3);
                    $inv->update(['stock_qty' => $cfg['target']]);

                    StockMovement::query()->create([
                        'inventory_item_id' => $inv->id,
                        'type' => $cfg['type'],
                        'quantity' => $delta,
                        'balance_after' => $cfg['target'],
                        'shift_date' => $shiftDate,
                        'user_id' => $inv->station->value === 'kitchen' ? $kitchen->id : $cashier->id,
                        'notes' => $cfg['note'],
                    ]);
                }
            }
        });

        $this->command?->info("PitchDemoSeeder completed for shift {$shiftDate}: 5 completed receipts + 6 low-stock alerts seeded.");
    }
}
