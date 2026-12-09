<?php

namespace App\Services;

use App\Enums\KitchenStatus;
use App\Enums\OrderStatus;
use App\Enums\Station;
use App\Enums\StockMovementType;
use App\Models\InventoryItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\StockMovement;
use App\Models\SupplyReceiving;
use App\Models\User;
use App\Support\Shift;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class KitchenService
{
    /**
     * Step 1 on Kitchen Display: Mark a dish as actively being prepared (unlocks Serve).
     */
    public function markItemPrepared(OrderItem $item, ?DateTimeInterface $now = null): OrderItem
    {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));

        return DB::transaction(function () use ($item, $now): OrderItem {
            /** @var OrderItem $lockedItem */
            $lockedItem = OrderItem::query()->with('order')->lockForUpdate()->findOrFail($item->id);

            if ($lockedItem->station !== Station::Kitchen) {
                throw ValidationException::withMessages(['order_item' => 'Only kitchen items can be prepared from the kitchen display.']);
            }

            if ($lockedItem->order->status !== OrderStatus::Confirmed) {
                throw ValidationException::withMessages(['order_item' => 'Cannot prepare an item from a voided or unconfirmed order.']);
            }

            if ($lockedItem->prepared_at === null) {
                $lockedItem->update(['prepared_at' => $now]);
            }

            return $lockedItem->fresh();
        });
    }

    /**
     * Mark all kitchen items in an order round as actively being prepared (unlocks Serve All).
     */
    public function markOrderPrepared(Order $order, ?DateTimeInterface $now = null): int
    {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));

        return DB::transaction(function () use ($order, $now): int {
            /** @var Order $lockedOrder */
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($lockedOrder->status !== OrderStatus::Confirmed) {
                throw ValidationException::withMessages(['order' => 'Only confirmed order rounds can be prepared.']);
            }

            return OrderItem::query()
                ->where('order_id', $lockedOrder->id)
                ->where('station', Station::Kitchen->value)
                ->where('kitchen_status', KitchenStatus::Preparing->value)
                ->whereNull('prepared_at')
                ->update([
                    'prepared_at' => $now,
                    'updated_at' => $now,
                ]);
        });
    }

    /**
     * Step 2 on Kitchen Display: Mark a confirmed kitchen order item as Served (notifies Cashier).
     */
    public function markItemServed(OrderItem $item, ?DateTimeInterface $now = null): OrderItem
    {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));

        return DB::transaction(function () use ($item, $now): OrderItem {
            /** @var OrderItem $lockedItem */
            $lockedItem = OrderItem::query()->with('order')->lockForUpdate()->findOrFail($item->id);

            if ($lockedItem->station !== Station::Kitchen) {
                throw ValidationException::withMessages(['order_item' => 'Only kitchen items can be served from the kitchen display.']);
            }

            if ($lockedItem->order->status !== OrderStatus::Confirmed) {
                throw ValidationException::withMessages(['order_item' => 'Cannot serve an item from a voided or unconfirmed order.']);
            }

            if ($lockedItem->kitchen_status === KitchenStatus::Served) {
                return $lockedItem;
            }

            $lockedItem->update([
                'prepared_at' => $lockedItem->prepared_at ?? $now,
                'kitchen_status' => KitchenStatus::Served,
                'served_at' => $now,
            ]);

            return $lockedItem->fresh();
        });
    }

    /**
     * Mark all remaining preparing kitchen items in an order round as Served (notifies Cashier).
     */
    public function markOrderServed(Order $order, ?DateTimeInterface $now = null): int
    {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));

        return DB::transaction(function () use ($order, $now): int {
            /** @var Order $lockedOrder */
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($lockedOrder->status !== OrderStatus::Confirmed) {
                throw ValidationException::withMessages(['order' => 'Only confirmed order rounds can be marked served.']);
            }

            return OrderItem::query()
                ->where('order_id', $lockedOrder->id)
                ->where('station', Station::Kitchen->value)
                ->where('kitchen_status', KitchenStatus::Preparing->value)
                ->update([
                    'prepared_at' => DB::raw('COALESCE(prepared_at, CURRENT_TIMESTAMP)'),
                    'kitchen_status' => KitchenStatus::Served->value,
                    'served_at' => $now,
                    'updated_at' => $now,
                ]);
        });
    }

    /**
     * Cashier acknowledges that a served kitchen dish has been picked up / delivered to the table.
     */
    public function acknowledgePickup(OrderItem $item, ?DateTimeInterface $now = null): OrderItem
    {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));

        $item->update(['picked_up_at' => $now]);

        return $item->fresh();
    }

    /**
     * Log replenishment supplies received by the Kitchen Chief and update inventory + stock_movements atomically.
     *
     * @param  list<array{inventory_item_id: int, quantity: float|int|string, unit_cost?: float|int|string|null}>  $lines
     */
    public function receiveSupplies(
        User $staff,
        array $lines,
        ?string $supplier = null,
        ?string $notes = null,
        ?DateTimeInterface $now = null,
    ): SupplyReceiving {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));

        $cleanLines = [];
        foreach ($lines as $line) {
            $itemId = (int) ($line['inventory_item_id'] ?? 0);
            $qty = round((float) ($line['quantity'] ?? 0), 3);
            $cost = isset($line['unit_cost']) && $line['unit_cost'] !== '' && $line['unit_cost'] !== null
                ? round((float) $line['unit_cost'], 2)
                : null;

            if ($itemId > 0 && $qty > 0) {
                if (isset($cleanLines[$itemId])) {
                    $cleanLines[$itemId]['quantity'] = round($cleanLines[$itemId]['quantity'] + $qty, 3);
                    if ($cost !== null) {
                        $cleanLines[$itemId]['unit_cost'] = $cost;
                    }
                } else {
                    $cleanLines[$itemId] = [
                        'inventory_item_id' => $itemId,
                        'quantity' => $qty,
                        'unit_cost' => $cost,
                    ];
                }
            }
        }

        if ($cleanLines === []) {
            throw ValidationException::withMessages([
                'lines' => 'Add at least one ingredient with a quantity greater than zero.',
            ]);
        }

        return DB::transaction(function () use ($staff, $cleanLines, $supplier, $notes, $now): SupplyReceiving {
            $shiftDate = Shift::dateFor($now)->toDateString();

            $ids = array_keys($cleanLines);
            sort($ids);

            $lockedInventory = InventoryItem::query()
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($ids as $invId) {
                if (! $lockedInventory->has($invId)) {
                    throw ValidationException::withMessages(['lines' => 'One of the selected inventory items no longer exists.']);
                }
            }

            $receiving = SupplyReceiving::query()->create([
                'receiving_no' => SupplyReceiving::generateNumber($shiftDate),
                'shift_date' => $shiftDate,
                'received_by' => $staff->id,
                'supplier' => $supplier !== null && trim($supplier) !== '' ? trim($supplier) : null,
                'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
                'received_at' => $now,
            ]);

            foreach ($cleanLines as $line) {
                /** @var InventoryItem $inv */
                $inv = $lockedInventory->get($line['inventory_item_id']);
                $newBalance = round((float) $inv->stock_qty + $line['quantity'], 3);

                $updateData = ['stock_qty' => $newBalance];
                if ($line['unit_cost'] !== null) {
                    $updateData['unit_cost'] = $line['unit_cost'];
                }

                $inv->update($updateData);

                $receiving->items()->create([
                    'inventory_item_id' => $inv->id,
                    'quantity' => $line['quantity'],
                    'unit_cost' => $line['unit_cost'],
                ]);

                StockMovement::query()->create([
                    'inventory_item_id' => $inv->id,
                    'type' => StockMovementType::Receiving,
                    'quantity' => $line['quantity'],
                    'balance_after' => $newBalance,
                    'reference_type' => $receiving->getMorphClass(),
                    'reference_id' => $receiving->id,
                    'shift_date' => $shiftDate,
                    'user_id' => $staff->id,
                    'notes' => $receiving->supplier
                        ? "{$receiving->receiving_no} from {$receiving->supplier}"
                        : $receiving->receiving_no,
                ]);
            }

            return $receiving->load(['items.inventoryItem', 'receiver']);
        });
    }

    /**
     * Register a new raw kitchen ingredient (e.g., Chicken Wings in pcs, Beef Chuck in kg, Fresh Egg in pcs).
     */
    /**
     * @param  list<string>  $categoryTags
     */
    public function createRawIngredient(
        User $staff,
        string $name,
        string $unit,
        float $initialQty,
        float $minQty,
        ?float $unitCost = null,
        ?DateTimeInterface $now = null,
        array $categoryTags = [],
    ): InventoryItem {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));
        $cleanName = trim($name);

        if ($cleanName === '') {
            throw ValidationException::withMessages(['name' => 'Enter the raw ingredient name.']);
        }

        if (InventoryItem::query()->whereRaw('LOWER(name) = ?', [strtolower($cleanName)])->exists()) {
            throw ValidationException::withMessages(['name' => "Raw ingredient \"{$cleanName}\" already exists."]);
        }

        $cleanTags = array_values(array_unique(array_filter(array_map('trim', $categoryTags), fn (string $t): bool => $t !== '')));

        return DB::transaction(function () use ($staff, $cleanName, $unit, $initialQty, $minQty, $unitCost, $now, $cleanTags): InventoryItem {
            $qty = max(0.0, round($initialQty, 3));
            $min = max(0.0, round($minQty, 3));

            $item = InventoryItem::query()->create([
                'name' => $cleanName,
                'station' => Station::Kitchen,
                'category_tags' => $cleanTags !== [] ? $cleanTags : null,
                'unit' => $unit,
                'stock_qty' => $qty,
                'min_qty' => $min,
                'unit_cost' => $unitCost,
            ]);

            if ($qty > 0) {
                $shiftDate = Shift::dateFor($now)->toDateString();
                $receiving = SupplyReceiving::query()->create([
                    'receiving_no' => SupplyReceiving::generateNumber($shiftDate),
                    'shift_date' => $shiftDate,
                    'received_by' => $staff->id,
                    'supplier' => 'Initial Raw Stock',
                    'received_at' => $now,
                ]);

                $receiving->items()->create([
                    'inventory_item_id' => $item->id,
                    'quantity' => $qty,
                    'unit_cost' => $unitCost,
                ]);

                StockMovement::query()->create([
                    'inventory_item_id' => $item->id,
                    'type' => StockMovementType::Receiving,
                    'quantity' => $qty,
                    'balance_after' => $qty,
                    'reference_type' => $receiving->getMorphClass(),
                    'reference_id' => $receiving->id,
                    'shift_date' => $shiftDate,
                    'user_id' => $staff->id,
                    'notes' => "{$receiving->receiving_no} · New raw ingredient",
                ]);
            }

            return $item;
        });
    }
}
