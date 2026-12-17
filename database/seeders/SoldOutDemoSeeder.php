<?php

namespace Database\Seeders;

use App\Enums\StockMovementType;
use App\Models\InventoryItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Shift;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SoldOutDemoSeeder extends Seeder
{
    public function run(): void
    {
        $shiftDate = Shift::today()->toDateString();
        $cashier = User::query()->where('username', 'cashier')->first()
            ?? User::query()->where('username', 'admin')->first();
        $kitchen = User::query()->where('username', 'kitchen')->first() ?? $cashier;

        $targets = [
            // Kitchen: 2 Sold-Out dishes (1 main ingredient each)
            [
                'name' => 'Chicken Wings',
                'target' => 0.000,
                'note' => 'Sold out during peak dinner service (demo Auto Sold-Out for Chicken Wings)',
            ],
            [
                'name' => 'Squid / Calamares',
                'target' => 0.000,
                'note' => 'Sold out during peak dinner service (demo Auto Sold-Out for Calamares)',
            ],
            // Bar: 1 bottled drink Sold-Out
            [
                'name' => 'San Mig Flavored Apple Bottle',
                'target' => 0.000,
                'note' => 'Last bottles sold out (demo Auto Sold-Out for San Mig Flavored Apple)',
            ],
            // Bar/Café: 1 coffee Sold-Out via 1 ingredient (Caramel Frappe needs 45ml; 35ml leaves Iced Spanish Latte & Brewed Coffee available)
            [
                'name' => 'Caramel & Condensed Syrup',
                'target' => 35.000,
                'note' => 'Low syrup remaining (demo Auto Sold-Out for Caramel Frappe)',
            ],
        ];

        DB::transaction(function () use ($targets, $shiftDate, $cashier, $kitchen): void {
            foreach ($targets as $cfg) {
                $inv = InventoryItem::query()->where('name', $cfg['name'])->first();
                if ($inv === null) {
                    continue;
                }

                $current = (float) $inv->stock_qty;
                $target = (float) $cfg['target'];

                if (abs($current - $target) < 0.0005) {
                    continue;
                }

                $delta = round($target - $current, 3);
                $inv->update(['stock_qty' => $target]);

                StockMovement::query()->create([
                    'inventory_item_id' => $inv->id,
                    'type' => StockMovementType::Adjustment,
                    'quantity' => $delta,
                    'balance_after' => $target,
                    'shift_date' => $shiftDate,
                    'user_id' => $inv->station->value === 'kitchen' ? $kitchen?->id : $cashier?->id,
                    'notes' => $cfg['note'],
                ]);
            }
        });

        $this->command?->info('SoldOutDemoSeeder applied: Chicken Wings, Calamares, San Mig Flavored Apple, and Caramel Frappe are now Auto Sold Out.');
    }
}
