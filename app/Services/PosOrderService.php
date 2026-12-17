<?php

namespace App\Services;

use App\Enums\KitchenStatus;
use App\Enums\OrderStatus;
use App\Enums\Station;
use App\Enums\StockMovementType;
use App\Enums\TabStatus;
use App\Enums\TabType;
use App\Models\InventoryItem;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\StockMovement;
use App\Models\Tab;
use App\Models\User;
use App\Support\Shift;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PosOrderService
{
    /**
     * Open a standalone Counter Tab for walk-in diners or bar guests (AGENTS.md §7.11).
     */
    public function openCounterTab(
        string $customerName,
        User $staff,
        ?DateTimeInterface $now = null,
    ): Tab {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));
        $shiftDate = Shift::dateFor($now)->toDateString();
        $name = trim($customerName);

        if ($name === '') {
            throw ValidationException::withMessages(['customer_name' => 'Enter a customer or counter label.']);
        }

        $duplicateExists = Tab::query()
            ->where('type', TabType::Counter->value)
            ->where('status', TabStatus::Open->value)
            ->whereRaw('LOWER(TRIM(customer_name)) = ?', [strtolower($name)])
            ->exists();

        if ($duplicateExists) {
            throw ValidationException::withMessages([
                'customer_name' => "An open Counter Tab for \"{$name}\" already exists on this shift.",
            ]);
        }

        return Tab::query()->create([
            'code' => Tab::generateCode($shiftDate),
            'type' => TabType::Counter,
            'customer_name' => $name,
            'shift_date' => $shiftDate,
            'status' => TabStatus::Open,
            'opened_by' => $staff->id,
        ]);
    }

    /**
     * Confirm an F&B round on an open Tab, deducting ingredient stock atomically (AGENTS.md §7.13).
     *
     * @param  list<array{menu_item_id: int, quantity: int, notes?: string|null}>  $lines
     */
    public function confirmRound(
        Tab $tab,
        array $lines,
        User $staff,
        ?DateTimeInterface $now = null,
    ): Order {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));

        $cleanLines = [];
        foreach ($lines as $line) {
            $qty = (int) ($line['quantity'] ?? 0);
            if ($qty > 0) {
                $cleanLines[] = [
                    'menu_item_id' => (int) $line['menu_item_id'],
                    'quantity' => $qty,
                    'notes' => isset($line['notes']) && trim((string) $line['notes']) !== '' ? trim((string) $line['notes']) : null,
                    'customizations' => isset($line['customizations']) && is_array($line['customizations']) ? $line['customizations'] : null,
                ];
            }
        }

        if ($cleanLines === []) {
            throw ValidationException::withMessages(['cart' => 'Add at least one item to confirm the round.']);
        }

        return DB::transaction(function () use ($tab, $cleanLines, $staff, $now): Order {
            /** @var Tab $lockedTab */
            $lockedTab = Tab::query()->lockForUpdate()->findOrFail($tab->id);

            if ($lockedTab->status !== TabStatus::Open) {
                throw ValidationException::withMessages(['tab' => 'This tab is already closed and cannot accept new orders.']);
            }

            $menuItemIds = collect($cleanLines)->pluck('menu_item_id')->unique()->values()->all();
            $menuItems = MenuItem::query()
                ->with(['category', 'menuIngredients'])
                ->whereIn('id', $menuItemIds)
                ->get()
                ->keyBy('id');

            // Collect any add-on inventory IDs referenced in customizations
            $addonInvIds = [];
            foreach ($cleanLines as $line) {
                foreach (($line['customizations']['addons'] ?? []) as $addon) {
                    $id = (int) ($addon['inventory_item_id'] ?? 0);
                    if ($id > 0) {
                        $addonInvIds[$id] = true;
                    }
                }
            }
            $addonInventory = $addonInvIds === []
                ? collect()
                : InventoryItem::query()->whereIn('id', array_keys($addonInvIds))->get()->keyBy('id');

            // Aggregate total required stock per inventory_item_id across all items & add-ons in the round
            $requiredByIngredient = [];
            $bucketDiscountsByPrice = [];
            foreach ($cleanLines as $line) {
                /** @var MenuItem|null $menuItem */
                $menuItem = $menuItems->get($line['menu_item_id']);
                if ($menuItem === null || ! $menuItem->is_active) {
                    throw ValidationException::withMessages(['cart' => 'One of the selected menu items is unavailable.']);
                }

                if ($menuItem->is_bucket_eligible) {
                    $priceKey = number_format((float) $menuItem->price, 2, '.', '');
                    $unitDiscount = max(0.0, (float) ($menuItem->bucket_discount ?? 0));
                    for ($i = 0; $i < $line['quantity']; $i++) {
                        $bucketDiscountsByPrice[$priceKey][] = $unitDiscount;
                    }
                }

                $removedIds = array_map('intval', $line['customizations']['removed'] ?? []);

                foreach ($menuItem->menuIngredients as $recipe) {
                    $invId = $recipe->inventory_item_id;
                    if (in_array($invId, $removedIds, true)) {
                        continue;
                    }
                    $requiredByIngredient[$invId] = ($requiredByIngredient[$invId] ?? 0.0) + ((float) $recipe->quantity * $line['quantity']);
                }

                foreach (($line['customizations']['addons'] ?? []) as $addon) {
                    $invId = (int) ($addon['inventory_item_id'] ?? 0);
                    $addonQty = max(0, (int) ($addon['qty'] ?? 0));
                    /** @var InventoryItem|null $addonInv */
                    $addonInv = $addonInventory->get($invId);
                    if ($addonInv !== null && $addonQty > 0) {
                        $perUnitDeduction = (float) ($addonInv->addon_qty ?? 1.0);
                        $requiredByIngredient[$invId] = ($requiredByIngredient[$invId] ?? 0.0) + ($perUnitDeduction * $addonQty * $line['quantity']);
                    }
                }
            }

            ksort($requiredByIngredient);
            $lockedInventory = $requiredByIngredient === []
                ? collect()
                : InventoryItem::query()
                    ->whereIn('id', array_keys($requiredByIngredient))
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

            foreach ($requiredByIngredient as $invId => $neededQty) {
                /** @var InventoryItem|null $inv */
                $inv = $lockedInventory->get($invId);
                if ($inv === null || (float) $inv->stock_qty + 1e-9 < $neededQty) {
                    $available = $inv ? $inv->formattedQty()." {$inv->unit}" : '0';
                    $itemName = $inv?->name ?? 'ingredient';

                    throw ValidationException::withMessages([
                        'cart' => "Insufficient stock for {$itemName} (need ".round($neededQty, 3).", have {$available}).",
                    ]);
                }
            }

            $nextRound = ((int) $lockedTab->orders()->max('round_no')) + 1;

            $bucketCount = 0;
            $totalBucketDiscount = 0.0;
            foreach ($bucketDiscountsByPrice as $tierUnits) {
                $tierBuckets = intdiv(count($tierUnits), 6);
                $bucketCount += $tierBuckets;
                for ($g = 0; $g < $tierBuckets; $g++) {
                    $group = array_slice($tierUnits, $g * 6, 6);
                    $totalBucketDiscount = round($totalBucketDiscount + min($group), 2);
                }
            }

            $order = $lockedTab->orders()->create([
                'round_no' => $nextRound,
                'bucket_count' => $bucketCount,
                'bucket_discount' => $totalBucketDiscount,
                'status' => OrderStatus::Confirmed,
                'confirmed_at' => $now,
                'confirmed_by' => $staff->id,
            ]);

            foreach ($cleanLines as $line) {
                /** @var MenuItem $menuItem */
                $menuItem = $menuItems->get($line['menu_item_id']);
                $station = $menuItem->category->station;
                $basePrice = (float) $menuItem->price;
                $addonExtra = 0.0;
                $customSummary = [];
                $storedAddons = [];
                $removedIds = array_map('intval', $line['customizations']['removed'] ?? []);

                if ($removedIds !== []) {
                    $removedNames = InventoryItem::query()->whereIn('id', $removedIds)->pluck('name')->all();
                    foreach ($removedNames as $rName) {
                        $customSummary[] = "No {$rName}";
                    }
                }

                foreach (($line['customizations']['addons'] ?? []) as $addon) {
                    $invId = (int) ($addon['inventory_item_id'] ?? 0);
                    $addonQty = max(0, (int) ($addon['qty'] ?? 0));
                    /** @var InventoryItem|null $addonInv */
                    $addonInv = $addonInventory->get($invId);
                    if ($addonInv !== null && $addonQty > 0) {
                        $unitAddonPrice = (float) ($addonInv->addon_price ?? 0);
                        $addonExtra += $unitAddonPrice * $addonQty;
                        $storedAddons[] = [
                            'inventory_item_id' => $invId,
                            'name' => $addonInv->name,
                            'qty' => $addonQty,
                            'deduct_per_unit' => (float) ($addonInv->addon_qty ?? 1.0),
                            'price' => $unitAddonPrice,
                        ];
                        $customSummary[] = "+{$addonQty}× {$addonInv->name}";
                    }
                }

                if (! empty($line['customizations']['ice'])) {
                    $customSummary[] = '+Ice';
                }

                $unitPrice = round($basePrice + $addonExtra, 2);
                $lineTotal = round($unitPrice * $line['quantity'], 2);

                $combinedNotes = trim(implode(' · ', array_filter([
                    $line['notes'],
                    $customSummary !== [] ? implode(', ', $customSummary) : null,
                ])));

                $storedCustomizations = ($removedIds !== [] || $storedAddons !== [] || ! empty($line['customizations']['ice']))
                    ? [
                        'removed' => $removedIds,
                        'addons' => $storedAddons,
                        'ice' => ! empty($line['customizations']['ice']),
                    ]
                    : null;

                $order->items()->create([
                    'menu_item_id' => $menuItem->id,
                    'name' => $menuItem->name,
                    'station' => $station,
                    'unit_price' => $unitPrice,
                    'quantity' => $line['quantity'],
                    'line_total' => $lineTotal,
                    'kitchen_status' => $station === Station::Kitchen ? KitchenStatus::Preparing : null,
                    'notes' => $combinedNotes !== '' ? $combinedNotes : null,
                    'customizations' => $storedCustomizations,
                ]);
            }

            $shiftDate = Shift::dateFor($now)->toDateString();

            foreach ($requiredByIngredient as $invId => $neededQty) {
                /** @var InventoryItem $inv */
                $inv = $lockedInventory->get($invId);
                $newBalance = round((float) $inv->stock_qty - $neededQty, 3);

                $inv->update(['stock_qty' => $newBalance]);

                StockMovement::query()->create([
                    'inventory_item_id' => $inv->id,
                    'type' => StockMovementType::OrderDeduction,
                    'quantity' => round(-$neededQty, 3),
                    'balance_after' => $newBalance,
                    'reference_type' => $order->getMorphClass(),
                    'reference_id' => $order->id,
                    'shift_date' => $shiftDate,
                    'user_id' => $staff->id,
                    'notes' => "Tab {$lockedTab->code} · Round #{$order->round_no}",
                ]);
            }

            return $order->load('items');
        });
    }

    /**
     * Void a confirmed order round and restore deducted stock atomically (AGENTS.md §7.13).
     */
    public function voidOrder(
        Order $order,
        User $staff,
        string $reason,
        ?DateTimeInterface $now = null,
    ): Order {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));
        $cleanReason = trim($reason);

        if ($cleanReason === '') {
            throw ValidationException::withMessages(['void_reason' => 'Provide a short reason for voiding this round.']);
        }

        return DB::transaction(function () use ($order, $staff, $cleanReason, $now): Order {
            /** @var Order $lockedOrder */
            $lockedOrder = Order::query()->with(['tab', 'items.menuItem.menuIngredients'])->lockForUpdate()->findOrFail($order->id);

            if ($lockedOrder->status !== OrderStatus::Confirmed) {
                throw ValidationException::withMessages(['order' => 'Only confirmed rounds can be voided.']);
            }

            if ($lockedOrder->tab->status !== TabStatus::Open) {
                throw ValidationException::withMessages(['order' => 'Cannot void a round on an already closed tab.']);
            }

            $restoreByIngredient = [];
            foreach ($lockedOrder->items as $orderItem) {
                $removedIds = array_map('intval', $orderItem->customizations['removed'] ?? []);
                $recipes = $orderItem->menuItem?->menuIngredients ?? collect();
                foreach ($recipes as $recipe) {
                    $invId = $recipe->inventory_item_id;
                    if (in_array($invId, $removedIds, true)) {
                        continue;
                    }
                    $restoreByIngredient[$invId] = ($restoreByIngredient[$invId] ?? 0.0) + ((float) $recipe->quantity * $orderItem->quantity);
                }

                foreach (($orderItem->customizations['addons'] ?? []) as $addon) {
                    $invId = (int) ($addon['inventory_item_id'] ?? 0);
                    $addonQty = max(0, (int) ($addon['qty'] ?? 0));
                    $deductPerUnit = (float) ($addon['deduct_per_unit'] ?? 1.0);
                    if ($invId > 0 && $addonQty > 0) {
                        $restoreByIngredient[$invId] = ($restoreByIngredient[$invId] ?? 0.0) + ($deductPerUnit * $addonQty * $orderItem->quantity);
                    }
                }
            }

            ksort($restoreByIngredient);
            $lockedInventory = $restoreByIngredient === []
                ? collect()
                : InventoryItem::query()
                    ->whereIn('id', array_keys($restoreByIngredient))
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

            $shiftDate = Shift::dateFor($now)->toDateString();

            foreach ($restoreByIngredient as $invId => $restoreQty) {
                /** @var InventoryItem|null $inv */
                $inv = $lockedInventory->get($invId);
                if ($inv === null) {
                    continue;
                }

                $newBalance = round((float) $inv->stock_qty + $restoreQty, 3);
                $inv->update(['stock_qty' => $newBalance]);

                StockMovement::query()->create([
                    'inventory_item_id' => $inv->id,
                    'type' => StockMovementType::VoidRestore,
                    'quantity' => round($restoreQty, 3),
                    'balance_after' => $newBalance,
                    'reference_type' => $lockedOrder->getMorphClass(),
                    'reference_id' => $lockedOrder->id,
                    'shift_date' => $shiftDate,
                    'user_id' => $staff->id,
                    'notes' => "Void Round #{$lockedOrder->round_no} ({$lockedOrder->tab->code}): {$cleanReason}",
                ]);
            }

            $lockedOrder->update([
                'status' => OrderStatus::Void,
                'voided_at' => $now,
                'voided_by' => $staff->id,
                'void_reason' => $cleanReason,
            ]);

            return $lockedOrder->fresh('items');
        });
    }

    /**
     * Barista Step 1: Mark a Bar / Coffee drink as actively being prepared (unlocks Serve).
     */
    public function markBarItemPrepared(OrderItem $item, ?DateTimeInterface $now = null): OrderItem
    {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));

        if ($item->station !== Station::Bar) {
            throw ValidationException::withMessages(['order_item' => 'Only Bar / Coffee items can be prepared here.']);
        }

        if ($item->prepared_at === null) {
            $item->update(['prepared_at' => $now]);
        }

        return $item->fresh();
    }

    /**
     * Barista Step 2: Mark a Bar / Coffee drink as Served.
     */
    public function markBarItemServed(OrderItem $item, ?DateTimeInterface $now = null): OrderItem
    {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));

        if ($item->station !== Station::Bar) {
            throw ValidationException::withMessages(['order_item' => 'Only Bar / Coffee items can be served here.']);
        }

        $item->update([
            'prepared_at' => $item->prepared_at ?? $now,
            'served_at' => $now,
            'picked_up_at' => $now,
        ]);

        return $item->fresh();
    }
}
