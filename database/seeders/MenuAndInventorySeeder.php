<?php

namespace Database\Seeders;

use App\Enums\Station;
use App\Enums\StockMovementType;
use App\Models\InventoryItem;
use App\Models\MenuCategory;
use App\Models\MenuIngredient;
use App\Models\MenuItem;
use App\Models\StockMovement;
use App\Support\Shift;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class MenuAndInventorySeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $shiftDate = Shift::today()->toDateString();

            // Migrate legacy Phase 2 names to raw-ingredient names/units if present (idempotent, non-destructive)
            $renames = [
                'Whole Chicken Cut' => ['name' => 'Whole Chicken', 'unit' => 'kg'],
                'Chicken Wings Pack' => ['name' => 'Chicken Wings', 'unit' => 'pcs', 'stock_qty' => 60.000, 'min_qty' => 18.000, 'unit_cost' => 14.00],
                'Butter & Garlic Glaze' => ['name' => 'Butter', 'unit' => 'g'],
                'Pork Maskara (Sisig Mix)' => ['name' => 'Pork Maskara (Sisig)', 'unit' => 'kg'],
                'Beef Burger Patty' => ['name' => 'Beef Chuck / Brisket', 'unit' => 'kg', 'stock_qty' => 5.000, 'min_qty' => 1.500, 'unit_cost' => 390.00],
                'Steamed Jasmine Rice' => ['name' => 'Uncooked Jasmine Rice', 'unit' => 'kg', 'stock_qty' => 25.000, 'min_qty' => 5.000, 'unit_cost' => 58.00],
                'Crispy Pork Chicharon Pack' => ['name' => 'Crispy Pork Chicharon', 'unit' => 'kg', 'stock_qty' => 3.000, 'min_qty' => 0.800, 'unit_cost' => 360.00],
            ];

            foreach ($renames as $oldName => $newData) {
                $old = InventoryItem::query()->where('name', $oldName)->first();
                if ($old !== null && ! InventoryItem::query()->where('name', $newData['name'])->exists()) {
                    $old->update($newData);
                }
            }

            $inventoryBlueprint = [
                // Kitchen raw ingredients (pcs, kg, g, ml, L)
                ['name' => 'Whole Chicken', 'station' => Station::Kitchen, 'category_tags' => ['Chicken'], 'unit' => 'kg', 'stock_qty' => 8.000, 'min_qty' => 2.000, 'unit_cost' => 210.00],
                ['name' => 'Chicken Wings', 'station' => Station::Kitchen, 'category_tags' => ['Chicken'], 'unit' => 'pcs', 'stock_qty' => 60.000, 'min_qty' => 18.000, 'unit_cost' => 14.00],
                ['name' => 'Butter', 'station' => Station::Kitchen, 'category_tags' => ['Chicken', 'Beef', 'Pulutan & Rice Meals'], 'unit' => 'g', 'stock_qty' => 1500.000, 'min_qty' => 300.000, 'unit_cost' => 0.45],
                ['name' => 'Fresh Bangus / Tanigue', 'station' => Station::Kitchen, 'category_tags' => ['Fish'], 'unit' => 'pcs', 'stock_qty' => 12.000, 'min_qty' => 4.000, 'unit_cost' => 140.00],
                ['name' => 'Tuna Kinilaw Fillet', 'station' => Station::Kitchen, 'category_tags' => ['Fish'], 'unit' => 'kg', 'stock_qty' => 3.500, 'min_qty' => 1.000, 'unit_cost' => 380.00],
                ['name' => 'Pork Liempo Belly', 'station' => Station::Kitchen, 'category_tags' => ['Pork', 'Pulutan & Rice Meals'], 'unit' => 'kg', 'stock_qty' => 7.000, 'min_qty' => 2.000, 'unit_cost' => 310.00],
                ['name' => 'Lumpiang Shanghai Roll', 'station' => Station::Kitchen, 'category_tags' => ['Pulutan & Rice Meals'], 'unit' => 'pcs', 'stock_qty' => 80.000, 'min_qty' => 20.000, 'unit_cost' => 9.00],
                ['name' => 'Meltique Beef Ribeye (200g)', 'station' => Station::Kitchen, 'category_tags' => ['Beef'], 'unit' => 'pcs', 'stock_qty' => 5.000, 'min_qty' => 3.000, 'unit_cost' => 260.00],
                ['name' => 'Beef Chuck / Brisket', 'station' => Station::Kitchen, 'category_tags' => ['Beef'], 'unit' => 'kg', 'stock_qty' => 5.000, 'min_qty' => 1.500, 'unit_cost' => 390.00],
                ['name' => 'Mixed Highland Vegetables', 'station' => Station::Kitchen, 'category_tags' => ['Vegetables'], 'unit' => 'kg', 'stock_qty' => 5.000, 'min_qty' => 1.500, 'unit_cost' => 120.00],
                ['name' => 'Pork Maskara (Sisig)', 'station' => Station::Kitchen, 'category_tags' => ['Pork', 'Pulutan & Rice Meals'], 'unit' => 'kg', 'stock_qty' => 4.500, 'min_qty' => 1.500, 'unit_cost' => 280.00],
                ['name' => 'Fresh Egg', 'station' => Station::Kitchen, 'category_tags' => ['Pulutan & Rice Meals'], 'unit' => 'pcs', 'stock_qty' => 48.000, 'min_qty' => 12.000, 'unit_cost' => 9.00],
                ['name' => 'Uncooked Jasmine Rice', 'station' => Station::Kitchen, 'category_tags' => ['Pulutan & Rice Meals'], 'unit' => 'kg', 'stock_qty' => 25.000, 'min_qty' => 5.000, 'unit_cost' => 58.00],
                ['name' => 'Garlic & Onion', 'station' => Station::Kitchen, 'category_tags' => ['Chicken', 'Fish', 'Pork', 'Beef', 'Soup', 'Vegetables', 'Pulutan', 'Value Meals'], 'unit' => 'kg', 'stock_qty' => 3.000, 'min_qty' => 0.800, 'unit_cost' => 140.00],
                ['name' => 'Crispy Pork Chicharon', 'station' => Station::Kitchen, 'category_tags' => ['Pulutan', 'Value Meals'], 'unit' => 'kg', 'stock_qty' => 3.000, 'min_qty' => 0.800, 'unit_cost' => 360.00],
                ['name' => 'French Fries Pack', 'station' => Station::Kitchen, 'category_tags' => ['Pulutan'], 'unit' => 'kg', 'stock_qty' => 6.000, 'min_qty' => 1.500, 'unit_cost' => 145.00],
                ['name' => 'Cheese Sauce & Sticks', 'station' => Station::Kitchen, 'category_tags' => ['Pulutan'], 'unit' => 'kg', 'stock_qty' => 4.000, 'min_qty' => 1.000, 'unit_cost' => 220.00],
                ['name' => 'Nacho Chips & Toppings', 'station' => Station::Kitchen, 'category_tags' => ['Pulutan'], 'unit' => 'pack', 'stock_qty' => 15.000, 'min_qty' => 4.000, 'unit_cost' => 120.00],
                ['name' => 'Kropek & Crispy Snacks', 'station' => Station::Kitchen, 'category_tags' => ['Pulutan'], 'unit' => 'pack', 'stock_qty' => 20.000, 'min_qty' => 5.000, 'unit_cost' => 45.00],
                ['name' => 'Squid / Calamares', 'station' => Station::Kitchen, 'category_tags' => ['Pulutan', 'Fish'], 'unit' => 'kg', 'stock_qty' => 4.000, 'min_qty' => 1.000, 'unit_cost' => 340.00],
                ['name' => 'Chicharon Bulaklak & Tengga', 'station' => Station::Kitchen, 'category_tags' => ['Pulutan', 'Pork'], 'unit' => 'kg', 'stock_qty' => 4.500, 'min_qty' => 1.000, 'unit_cost' => 290.00],
                ['name' => 'Pancit Noodles (Bihon / Canton)', 'station' => Station::Kitchen, 'category_tags' => ['Pork'], 'unit' => 'kg', 'stock_qty' => 5.000, 'min_qty' => 1.500, 'unit_cost' => 110.00],
                ['name' => 'Beef Shank (Bulalo)', 'station' => Station::Kitchen, 'category_tags' => ['Soup', 'Beef'], 'unit' => 'kg', 'stock_qty' => 6.000, 'min_qty' => 1.500, 'unit_cost' => 380.00],
                ['name' => 'Tuna Panga & Belly Cut', 'station' => Station::Kitchen, 'category_tags' => ['Fish'], 'unit' => 'pcs', 'stock_qty' => 10.000, 'min_qty' => 3.000, 'unit_cost' => 290.00],

                // Whisky / Scotch / Bourbon Bar Bottles
                ['name' => 'Chivas Regal Bottle', 'station' => Station::Bar, 'category_tags' => ['Whisky / Scotch / Bourbon'], 'unit' => 'bottle', 'stock_qty' => 6.000, 'min_qty' => 2.000, 'unit_cost' => 1850.00],
                ['name' => 'Johnnie Walker Black Bottle', 'station' => Station::Bar, 'category_tags' => ['Whisky / Scotch / Bourbon'], 'unit' => 'bottle', 'stock_qty' => 6.000, 'min_qty' => 2.000, 'unit_cost' => 1900.00],
                ['name' => 'Jack Daniel\'s No. 7 Bottle', 'station' => Station::Bar, 'category_tags' => ['Whisky / Scotch / Bourbon'], 'unit' => 'bottle', 'stock_qty' => 6.000, 'min_qty' => 2.000, 'unit_cost' => 1800.00],
                ['name' => 'Johnnie Walker Double Black Bottle', 'station' => Station::Bar, 'category_tags' => ['Whisky / Scotch / Bourbon'], 'unit' => 'bottle', 'stock_qty' => 4.000, 'min_qty' => 1.000, 'unit_cost' => 2200.00],
                ['name' => 'Jack Daniel\'s Honey Bottle', 'station' => Station::Bar, 'category_tags' => ['Whisky / Scotch / Bourbon'], 'unit' => 'bottle', 'stock_qty' => 4.000, 'min_qty' => 1.000, 'unit_cost' => 2100.00],
                ['name' => 'Johnnie Walker Red Bottle', 'station' => Station::Bar, 'category_tags' => ['Whisky / Scotch / Bourbon'], 'unit' => 'bottle', 'stock_qty' => 8.000, 'min_qty' => 2.000, 'unit_cost' => 950.00],
                ['name' => 'The Singleton 12YO Bottle', 'station' => Station::Bar, 'category_tags' => ['Whisky / Scotch / Bourbon'], 'unit' => 'bottle', 'stock_qty' => 4.000, 'min_qty' => 1.000, 'unit_cost' => 2800.00],

                // Bar & Cafe stock (with optional per-shot add-on price & qty)
                ['name' => 'Arabica Espresso Beans', 'station' => Station::Bar, 'category_tags' => ['Coffee & Non-Alcoholic'], 'unit' => 'g', 'stock_qty' => 2000.000, 'min_qty' => 400.000, 'unit_cost' => 1.10, 'addon_price' => 30.00, 'addon_qty' => 18.000],
                ['name' => 'Fresh Whole Milk', 'station' => Station::Bar, 'category_tags' => ['Coffee & Non-Alcoholic'], 'unit' => 'ml', 'stock_qty' => 6000.000, 'min_qty' => 1500.000, 'unit_cost' => 0.11, 'addon_price' => 25.00, 'addon_qty' => 60.000],
                ['name' => 'Caramel & Condensed Syrup', 'station' => Station::Bar, 'category_tags' => ['Coffee & Non-Alcoholic'], 'unit' => 'ml', 'stock_qty' => 2500.000, 'min_qty' => 500.000, 'unit_cost' => 0.25, 'addon_price' => 25.00, 'addon_qty' => 15.000],
                ['name' => 'Fresh Ripe Mango Pulp', 'station' => Station::Bar, 'category_tags' => ['Coffee & Non-Alcoholic'], 'unit' => 'pcs', 'stock_qty' => 20.000, 'min_qty' => 6.000, 'unit_cost' => 35.00],
                ['name' => 'Coca-Cola Regular Can', 'station' => Station::Bar, 'category_tags' => ['Coffee & Non-Alcoholic'], 'unit' => 'can', 'stock_qty' => 36.000, 'min_qty' => 12.000, 'unit_cost' => 32.00],
                ['name' => 'Sprite Lemon-Lime Can', 'station' => Station::Bar, 'category_tags' => ['Coffee & Non-Alcoholic'], 'unit' => 'can', 'stock_qty' => 24.000, 'min_qty' => 10.000, 'unit_cost' => 32.00],
                ['name' => 'San Miguel Pale Pilsen Can', 'station' => Station::Bar, 'category_tags' => ['Alcoholic Drinks'], 'unit' => 'can', 'stock_qty' => 48.000, 'min_qty' => 12.000, 'unit_cost' => 52.00],
                ['name' => 'San Miguel Light Bottle', 'station' => Station::Bar, 'category_tags' => ['Alcoholic Drinks'], 'unit' => 'bottle', 'stock_qty' => 36.000, 'min_qty' => 12.000, 'unit_cost' => 55.00],
                ['name' => 'Red Horse Stallion Bottle', 'station' => Station::Bar, 'category_tags' => ['Alcoholic Drinks'], 'unit' => 'bottle', 'stock_qty' => 36.000, 'min_qty' => 12.000, 'unit_cost' => 56.00],
                ['name' => 'San Mig Flavored Apple Bottle', 'station' => Station::Bar, 'category_tags' => ['Alcoholic Drinks'], 'unit' => 'bottle', 'stock_qty' => 36.000, 'min_qty' => 12.000, 'unit_cost' => 55.00],
                ['name' => 'Heineken Silver Premium Can', 'station' => Station::Bar, 'category_tags' => ['Alcoholic Drinks'], 'unit' => 'can', 'stock_qty' => 18.000, 'min_qty' => 6.000, 'unit_cost' => 78.00],
                ['name' => 'White Rum & Citrus Mix', 'station' => Station::Bar, 'category_tags' => ['Alcoholic Drinks', 'One Shot Drinks'], 'unit' => 'ml', 'stock_qty' => 3000.000, 'min_qty' => 750.000, 'unit_cost' => 0.45, 'addon_price' => 90.00, 'addon_qty' => 30.000],
                ['name' => 'Jose Cuervo Gold Tequila', 'station' => Station::Bar, 'category_tags' => ['Alcoholic Drinks', 'One Shot Drinks'], 'unit' => 'ml', 'stock_qty' => 1500.000, 'min_qty' => 350.000, 'unit_cost' => 1.60, 'addon_price' => 120.00, 'addon_qty' => 30.000],
                ['name' => 'Alfonso I Light Brandy Bottle', 'station' => Station::Bar, 'category_tags' => ['Alcoholic Drinks', 'One Shot Drinks'], 'unit' => 'bottle', 'stock_qty' => 8.000, 'min_qty' => 3.000, 'unit_cost' => 390.00],

                // Billiard Equipment & Operational Supplies
                ['name' => 'Cue Stick', 'station' => Station::Bar, 'item_type' => 'equipment', 'unit' => 'pcs', 'stock_qty' => 12.000, 'min_qty' => 4.000, 'unit_cost' => 1200.00],
                ['name' => 'Cue Ball', 'station' => Station::Bar, 'item_type' => 'equipment', 'unit' => 'pcs', 'stock_qty' => 6.000, 'min_qty' => 2.000, 'unit_cost' => 450.00],
                ['name' => 'Finger Sleeve', 'station' => Station::Bar, 'item_type' => 'equipment', 'unit' => 'pcs', 'stock_qty' => 15.000, 'min_qty' => 5.000, 'unit_cost' => 80.00],
                ['name' => 'Cue Tip Shaper', 'station' => Station::Bar, 'item_type' => 'equipment', 'unit' => 'pcs', 'stock_qty' => 4.000, 'min_qty' => 1.000, 'unit_cost' => 220.00],
                ['name' => 'Tissue', 'station' => Station::Bar, 'item_type' => 'supply', 'unit' => 'pack', 'stock_qty' => 30.000, 'min_qty' => 8.000, 'unit_cost' => 35.00],
            ];

            $inventoryByName = [];
            foreach ($inventoryBlueprint as $invData) {
                $existing = InventoryItem::query()->where('name', $invData['name'])->first();

                if ($existing === null) {
                    $item = InventoryItem::query()->create($invData);

                    StockMovement::query()->create([
                        'inventory_item_id' => $item->id,
                        'type' => StockMovementType::InitialSeed,
                        'quantity' => $invData['stock_qty'],
                        'balance_after' => $invData['stock_qty'],
                        'shift_date' => $shiftDate,
                        'notes' => 'Seeded opening inventory',
                    ]);
                } else {
                    $existing->update([
                        'station' => $invData['station'],
                        'item_type' => $invData['item_type'] ?? 'ingredient',
                        'category_tags' => $invData['category_tags'] ?? null,
                        'unit' => $invData['unit'],
                        'min_qty' => $invData['min_qty'],
                        'unit_cost' => $invData['unit_cost'],
                        'addon_price' => $invData['addon_price'] ?? $existing->addon_price,
                        'addon_qty' => $invData['addon_qty'] ?? $existing->addon_qty,
                    ]);
                    $item = $existing;
                }

                $inventoryByName[$item->name] = $item;
            }

            $catalog = [
                [
                    'name' => 'Chicken',
                    'station' => Station::Kitchen,
                    'sort_order' => 1,
                    'items' => [
                        ['name' => 'Buttered Chicken', 'price' => 290.00, 'description' => 'Crispy chicken tossed in rich garlic butter sauce.', 'recipe' => ['Whole Chicken' => 0.450, 'Butter' => 45.000, 'Garlic & Onion' => 0.030]],
                        ['name' => 'Adobo', 'price' => 350.00, 'description' => 'Classic braised chicken adobo in soy, vinegar, and garlic.', 'recipe' => ['Whole Chicken' => 0.500, 'Garlic & Onion' => 0.040]],
                        ['name' => 'Cordon Bleu', 'price' => 350.00, 'description' => 'Breaded stuffed chicken breast with ham and cheese.', 'recipe' => ['Whole Chicken' => 0.400, 'Cheese Sauce & Sticks' => 0.100]],
                        ['name' => 'Chicken Wings', 'price' => 320.00, 'description' => 'Garlic / Teriyaki / Buffalo / Honey glazed wings.', 'recipe' => ['Chicken Wings' => 6.000, 'Butter' => 30.000]],
                    ],
                ],
                [
                    'name' => 'Fish',
                    'station' => Station::Kitchen,
                    'sort_order' => 2,
                    'items' => [
                        ['name' => 'Grilled Tuna Panga', 'price' => 600.00, 'description' => 'Charcoal-grilled tuna collar with soy-calamansi dip.', 'recipe' => ['Tuna Panga & Belly Cut' => 1.000, 'Garlic & Onion' => 0.040]],
                        ['name' => 'Grilled Tuna Belly', 'price' => 900.00, 'description' => 'Premium marinated grilled tuna belly.', 'recipe' => ['Tuna Panga & Belly Cut' => 1.000, 'Butter' => 20.000]],
                        ['name' => 'Sweet & Sour Fish', 'price' => 400.00, 'description' => 'Crispy fish fillet in tangy sweet & sour sauce.', 'recipe' => ['Fresh Bangus / Tanigue' => 1.000, 'Mixed Highland Vegetables' => 0.100]],
                        ['name' => 'Kinilaw na Malasugue', 'price' => 420.00, 'description' => 'Fresh blue marlin ceviche in spiced cane vinegar and ginger.', 'recipe' => ['Tuna Kinilaw Fillet' => 0.300, 'Garlic & Onion' => 0.040]],
                    ],
                ],
                [
                    'name' => 'Pork',
                    'station' => Station::Kitchen,
                    'sort_order' => 3,
                    'items' => [
                        ['name' => 'Grilled Pork Belly', 'price' => 310.00, 'description' => 'Smoky marinated pork liempo sliced for the table.', 'recipe' => ['Pork Liempo Belly' => 0.350]],
                        ['name' => 'Pork Lumpia Shanghai', 'price' => 400.00, 'description' => 'Crisp Lumpiang Shanghai platter with sweet chili dip.', 'recipe' => ['Lumpiang Shanghai Roll' => 12.000]],
                        ['name' => 'Bihon', 'price' => 360.00, 'description' => 'Stir-fried pancit bihon with pork and vegetables.', 'recipe' => ['Pancit Noodles (Bihon / Canton)' => 0.300, 'Pork Liempo Belly' => 0.150, 'Mixed Highland Vegetables' => 0.150]],
                        ['name' => 'Pancit Canton Guisado', 'price' => 360.00, 'description' => 'Savory pancit canton guisado for sharing.', 'recipe' => ['Pancit Noodles (Bihon / Canton)' => 0.300, 'Pork Liempo Belly' => 0.150, 'Mixed Highland Vegetables' => 0.150]],
                        ['name' => 'Lechon Kawali', 'price' => 470.00, 'description' => 'Crispy deep-fried pork belly served with lechon sauce.', 'recipe' => ['Pork Liempo Belly' => 0.500]],
                    ],
                ],
                [
                    'name' => 'Beef',
                    'station' => Station::Kitchen,
                    'sort_order' => 4,
                    'items' => [
                        ['name' => 'Morique Steak', 'price' => 850.00, 'description' => 'Signature seared marbled beef steak with garlic butter.', 'recipe' => ['Meltique Beef Ribeye (200g)' => 1.000, 'Butter' => 30.000]],
                        ['name' => 'Meltique Steak', 'price' => 520.00, 'description' => 'Seared 200g marbled ribeye steak with garlic butter.', 'recipe' => ['Meltique Beef Ribeye (200g)' => 1.000, 'Butter' => 25.000]],
                    ],
                ],
                [
                    'name' => 'Soup',
                    'station' => Station::Kitchen,
                    'sort_order' => 5,
                    'items' => [
                        ['name' => 'Pork Sinigang', 'price' => 470.00, 'description' => 'Tamarind-simmered pork belly soup with highland vegetables.', 'recipe' => ['Pork Liempo Belly' => 0.400, 'Mixed Highland Vegetables' => 0.250]],
                        ['name' => 'Bulalo', 'price' => 560.00, 'description' => 'Slow-simmered beef shank bone marrow soup with corn & greens.', 'recipe' => ['Beef Shank (Bulalo)' => 0.600, 'Mixed Highland Vegetables' => 0.250]],
                    ],
                ],
                [
                    'name' => 'Vegetables',
                    'station' => Station::Kitchen,
                    'sort_order' => 6,
                    'items' => [
                        ['name' => 'Pinakbet', 'price' => 360.00, 'description' => 'Sautéed garden vegetables with savory pork cracklings.', 'recipe' => ['Mixed Highland Vegetables' => 0.350, 'Pork Liempo Belly' => 0.100]],
                        ['name' => 'Ginisang String Beans', 'price' => 360.00, 'description' => 'Garlicky sautéed string beans with savory pork bits.', 'recipe' => ['Mixed Highland Vegetables' => 0.350, 'Garlic & Onion' => 0.030]],
                        ['name' => 'Chopsuey', 'price' => 360.00, 'description' => 'Crisp highland vegetables stir-fried in savory glaze.', 'recipe' => ['Mixed Highland Vegetables' => 0.400]],
                    ],
                ],
                [
                    'name' => 'Pulutan',
                    'station' => Station::Kitchen,
                    'sort_order' => 7,
                    'items' => [
                        ['name' => 'Plain Fries', 'price' => 140.00, 'description' => 'Golden crispy salted fries.', 'recipe' => ['French Fries Pack' => 0.250]],
                        ['name' => 'Cheese Fries', 'price' => 160.00, 'description' => 'Crispy fries drizzled with warm cheese sauce.', 'recipe' => ['French Fries Pack' => 0.250, 'Cheese Sauce & Sticks' => 0.080]],
                        ['name' => 'Barbecue', 'price' => 160.00, 'description' => 'Charcoal-grilled sweet-savory pork barbecue skewers.', 'recipe' => ['Pork Liempo Belly' => 0.200]],
                        ['name' => 'Sisig (Solo)', 'price' => 180.00, 'description' => 'Sizzling chopped pork sisig solo serving.', 'recipe' => ['Pork Maskara (Sisig)' => 0.200, 'Fresh Egg' => 1.000]],
                        ['name' => 'Kropek', 'price' => 150.00, 'description' => 'Crunchy prawn crackers with spiced vinegar dip.', 'recipe' => ['Kropek & Crispy Snacks' => 1.000]],
                        ['name' => 'Cheese Stick', 'price' => 150.00, 'description' => 'Crispy golden cheese sticks with dip.', 'recipe' => ['Cheese Sauce & Sticks' => 0.200]],
                        ['name' => 'Chippy Sinagang', 'price' => 120.00, 'description' => 'Classic crispy corn chips pulutan.', 'recipe' => ['Kropek & Crispy Snacks' => 1.000]],
                        ['name' => 'Nachos', 'price' => 350.00, 'description' => 'Loaded nacho platter with beef, cheese, and salsa.', 'recipe' => ['Nacho Chips & Toppings' => 1.000, 'Cheese Sauce & Sticks' => 0.150]],
                        ['name' => 'Chicharon Bulaklak', 'price' => 320.00, 'description' => 'Deep-fried crispy ruffled pork fat with spiced vinegar.', 'recipe' => ['Chicharon Bulaklak & Tengga' => 0.300]],
                        ['name' => 'Sisig (Platter)', 'price' => 320.00, 'description' => 'Sizzling pork sisig platter for sharing.', 'recipe' => ['Pork Maskara (Sisig)' => 0.350, 'Fresh Egg' => 1.000, 'Garlic & Onion' => 0.030]],
                        ['name' => 'Crispy Tengga', 'price' => 240.00, 'description' => 'Crunchy spiced pork ears pulutan.', 'recipe' => ['Chicharon Bulaklak & Tengga' => 0.250]],
                        ['name' => 'Calamares', 'price' => 360.00, 'description' => 'Crispy battered squid rings with garlic mayo.', 'recipe' => ['Squid / Calamares' => 0.300]],
                        ['name' => 'Chicken Skin', 'price' => 320.00, 'description' => 'Crunchy spiced fried chicken skin.', 'recipe' => ['Whole Chicken' => 0.350]],
                    ],
                ],
                [
                    'name' => 'Value Meals',
                    'station' => Station::Kitchen,
                    'sort_order' => 8,
                    'items' => [
                        ['name' => 'Sisig with Rice', 'price' => 149.00, 'description' => 'Sizzling chopped pork sisig with steamed jasmine rice.', 'recipe' => ['Pork Maskara (Sisig)' => 0.180, 'Fresh Egg' => 1.000, 'Uncooked Jasmine Rice' => 0.150, 'Garlic & Onion' => 0.020]],
                        ['name' => '1 pc Chicken with Rice', 'price' => 149.00, 'description' => '1-piece crispy fried chicken with gravy and jasmine rice.', 'recipe' => ['Whole Chicken' => 0.220, 'Uncooked Jasmine Rice' => 0.150]],
                        ['name' => '1 pc Burger Steak with Rice', 'price' => 149.00, 'description' => 'Seared beef burger patty in mushroom gravy with jasmine rice.', 'recipe' => ['Beef Chuck / Brisket' => 0.160, 'Uncooked Jasmine Rice' => 0.150]],
                    ],
                ],
                [
                    'name' => 'Coffee & Non-Alcoholic',
                    'station' => Station::Bar,
                    'sort_order' => 9,
                    'items' => [
                        ['name' => 'Brewed Coffee', 'price' => 95.00, 'drink_temp' => 'hot', 'description' => 'Freshly pulled double-shot hot or iced Americano.', 'recipe' => ['Arabica Espresso Beans' => 18.000]],
                        ['name' => 'Iced Spanish Latte', 'price' => 145.00, 'drink_temp' => 'cold', 'description' => 'Espresso over cold milk and sweetened condensed cream.', 'recipe' => ['Arabica Espresso Beans' => 18.000, 'Fresh Whole Milk' => 180.000, 'Caramel & Condensed Syrup' => 30.000]],
                        ['name' => 'Caramel Frappe', 'price' => 165.00, 'drink_temp' => 'cold', 'description' => 'Ice-blended espresso frappe drizzled with caramel.', 'recipe' => ['Arabica Espresso Beans' => 18.000, 'Fresh Whole Milk' => 160.000, 'Caramel & Condensed Syrup' => 45.000]],
                        ['name' => 'Fresh Mango Shake', 'price' => 140.00, 'drink_temp' => 'cold', 'description' => 'Blended sweet Philippine mango fruit shake.', 'recipe' => ['Fresh Ripe Mango Pulp' => 1.000, 'Fresh Whole Milk' => 80.000]],
                        ['name' => 'Coke Can', 'price' => 65.00, 'drink_temp' => 'cold', 'description' => 'Ice-cold 320ml Coca-Cola can.', 'recipe' => ['Coca-Cola Regular Can' => 1.000]],
                        ['name' => 'Sprite Can', 'price' => 65.00, 'drink_temp' => 'cold', 'description' => 'Ice-cold 320ml Sprite lemon-lime can.', 'recipe' => ['Sprite Lemon-Lime Can' => 1.000]],
                    ],
                ],
                [
                    'name' => 'Alcoholic Drinks',
                    'station' => Station::Bar,
                    'sort_order' => 10,
                    'items' => [
                        ['name' => 'Mojito Pitcher', 'price' => 390.00, 'drink_temp' => 'cold', 'description' => '1.5L sharing pitcher of white rum, lime, and mint.', 'recipe' => ['White Rum & Citrus Mix' => 300.000]],
                        ['name' => 'San Miguel Pale Pilsen', 'price' => 90.00, 'drink_temp' => 'cold', 'is_bucket_eligible' => true, 'bucket_discount' => 15.00, 'description' => 'Chilled 330ml Pale Pilsen can.', 'recipe' => ['San Miguel Pale Pilsen Can' => 1.000]],
                        ['name' => 'San Miguel Light', 'price' => 95.00, 'drink_temp' => 'cold', 'is_bucket_eligible' => true, 'bucket_discount' => 20.00, 'description' => 'Chilled 330ml San Miguel Light bottle.', 'recipe' => ['San Miguel Light Bottle' => 1.000]],
                        ['name' => 'Red Horse Stallion', 'price' => 95.00, 'drink_temp' => 'cold', 'is_bucket_eligible' => true, 'bucket_discount' => 20.00, 'description' => 'Chilled 330ml Red Horse Stallion bottle.', 'recipe' => ['Red Horse Stallion Bottle' => 1.000]],
                        ['name' => 'San Mig Flavored Apple', 'price' => 95.00, 'drink_temp' => 'cold', 'is_bucket_eligible' => true, 'bucket_discount' => 20.00, 'description' => 'Chilled 330ml San Mig Apple flavored beer.', 'recipe' => ['San Mig Flavored Apple Bottle' => 1.000]],
                        ['name' => 'Heineken Premium Can', 'price' => 135.00, 'drink_temp' => 'cold', 'is_bucket_eligible' => true, 'bucket_discount' => 20.00, 'description' => 'Imported chilled Heineken Silver can.', 'recipe' => ['Heineken Silver Premium Can' => 1.000]],
                        ['name' => 'Classic Margarita', 'price' => 195.00, 'drink_temp' => 'cold', 'description' => 'Tequila, lime citrus, and salt rim cocktail.', 'recipe' => ['Jose Cuervo Gold Tequila' => 45.000, 'White Rum & Citrus Mix' => 45.000]],
                        ['name' => 'Tequila Shot', 'price' => 130.00, 'drink_temp' => 'cold', 'description' => '45ml chilled Jose Cuervo Gold shot with lime.', 'recipe' => ['Jose Cuervo Gold Tequila' => 45.000]],
                        ['name' => 'Alfonso Light Bottle', 'price' => 750.00, 'description' => 'Full 1L bottle of Alfonso I Light brandy for the table.', 'recipe' => ['Alfonso I Light Brandy Bottle' => 1.000]],
                    ],
                ],
                [
                    'name' => 'One Shot Drinks',
                    'station' => Station::Bar,
                    'sort_order' => 11,
                    'items' => [
                        ['name' => 'Tequila 1-Shot (30ml)', 'price' => 120.00, 'drink_temp' => 'cold', 'description' => 'Single 30ml Jose Cuervo Gold shot served with lime & salt.', 'recipe' => ['Jose Cuervo Gold Tequila' => 30.000]],
                        ['name' => 'White Rum 1-Shot (30ml)', 'price' => 90.00, 'drink_temp' => 'cold', 'description' => 'Single 30ml white rum & citrus shot.', 'recipe' => ['White Rum & Citrus Mix' => 30.000]],
                    ],
                ],
                [
                    'name' => 'Whisky / Scotch / Bourbon',
                    'station' => Station::Bar,
                    'sort_order' => 12,
                    'items' => [
                        ['name' => 'Chivas Regal Blended Scotch Whisky (750ml)', 'price' => 2875.00, 'description' => '12-Year Blended Scotch Whisky.', 'recipe' => ['Chivas Regal Bottle' => 1.000]],
                        ['name' => 'Chivas Regal Blended Scotch Whisky (1L)', 'price' => 3371.00, 'description' => '12-Year Blended Scotch Whisky 1L bottle.', 'recipe' => ['Chivas Regal Bottle' => 1.000]],
                        ['name' => 'Johnnie Walker Black Label (750ml)', 'price' => 2915.00, 'description' => 'Iconic blended Scotch whisky.', 'recipe' => ['Johnnie Walker Black Bottle' => 1.000]],
                        ['name' => 'Johnnie Walker Black Label (1L)', 'price' => 3190.00, 'description' => 'Iconic blended Scotch whisky 1L bottle.', 'recipe' => ['Johnnie Walker Black Bottle' => 1.000]],
                        ['name' => 'Jack Daniel\'s Old No. 7 Tennessee Whiskey (700ml)', 'price' => 2745.00, 'description' => 'Classic Tennessee whiskey.', 'recipe' => ['Jack Daniel\'s No. 7 Bottle' => 1.000]],
                        ['name' => 'Jack Daniel\'s Old No. 7 Tennessee Whiskey (1L)', 'price' => 3590.00, 'description' => 'Classic Tennessee whiskey 1L bottle.', 'recipe' => ['Jack Daniel\'s No. 7 Bottle' => 1.000]],
                        ['name' => 'Johnnie Walker Double Black Label (750ml)', 'price' => 3200.00, 'description' => 'Intense smoky blended Scotch whisky.', 'recipe' => ['Johnnie Walker Double Black Bottle' => 1.000]],
                        ['name' => 'Johnnie Walker Double Black Label (1L)', 'price' => 3558.00, 'description' => 'Intense smoky blended Scotch whisky 1L bottle.', 'recipe' => ['Johnnie Walker Double Black Bottle' => 1.000]],
                        ['name' => 'Jack Daniel\'s Tennessee Honey Whiskey', 'price' => 3200.00, 'description' => 'Smooth honey-infused Tennessee whiskey.', 'recipe' => ['Jack Daniel\'s Honey Bottle' => 1.000]],
                        ['name' => 'Johnnie Walker Red Label', 'price' => 1535.00, 'description' => 'Vibrant blended Scotch whisky.', 'recipe' => ['Johnnie Walker Red Bottle' => 1.000]],
                        ['name' => 'The Singleton 12 Year Old Single Malt Scotch Whisky', 'price' => 4199.00, 'description' => 'Rich and smooth 12-Year Single Malt Scotch.', 'recipe' => ['The Singleton 12YO Bottle' => 1.000]],
                    ],
                ],
            ];

            foreach ($catalog as $catData) {
                $category = MenuCategory::query()->updateOrCreate(
                    ['name' => $catData['name']],
                    [
                        'station' => $catData['station'],
                        'sort_order' => $catData['sort_order'],
                    ]
                );

                foreach ($catData['items'] as $idx => $itemData) {
                    $menuItem = MenuItem::query()->updateOrCreate(
                        [
                            'menu_category_id' => $category->id,
                            'name' => $itemData['name'],
                        ],
                        [
                            'price' => $itemData['price'],
                            'description' => $itemData['description'],
                            'drink_temp' => $itemData['drink_temp'] ?? null,
                            'is_active' => true,
                            'is_bucket_eligible' => $itemData['is_bucket_eligible'] ?? false,
                            'bucket_discount' => $itemData['bucket_discount'] ?? 0.00,
                            'sort_order' => $idx + 1,
                        ]
                    );

                    foreach ($itemData['recipe'] as $invName => $qty) {
                        $invItem = $inventoryByName[$invName];

                        MenuIngredient::query()->updateOrCreate(
                            [
                                'menu_item_id' => $menuItem->id,
                                'inventory_item_id' => $invItem->id,
                            ],
                            ['quantity' => $qty]
                        );
                    }
                }
            }
        });
    }
}
