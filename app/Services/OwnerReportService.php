<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Enums\Station;
use App\Enums\StockMovementType;
use App\Models\InventoryCount;
use App\Models\InventoryItem;
use App\Models\Receipt;
use App\Models\ShiftClosing;
use App\Models\StockMovement;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class OwnerReportService
{
    /**
     * Consolidated shopping list grouped by Bar and Kitchen for items at or below min_qty (AGENTS.md §7.14).
     *
     * @return array{bar: Collection<int, InventoryItem>, kitchen: Collection<int, InventoryItem>}
     */
    public function shoppingList(): array
    {
        $lowItems = InventoryItem::query()
            ->where('is_archived', false)
            ->whereColumn('stock_qty', '<=', 'min_qty')
            ->orderBy('station')
            ->orderBy('name')
            ->get();

        return [
            'bar' => $lowItems->where('station', Station::Bar)->values(),
            'kitchen' => $lowItems->where('station', Station::Kitchen)->values(),
        ];
    }

    /**
     * Build the 1:00 AM combined sales-vs-inventory closing report for a shift date (AGENTS.md §7.15).
     *
     * @return array<string, mixed>
     */
    public function closingReport(DateTimeInterface|string $shiftDate): array
    {
        $dateStr = CarbonImmutable::parse($shiftDate, config('app.timezone'))->toDateString();

        $receipts = Receipt::query()
            ->whereDate('shift_date', $dateStr)
            ->get();

        $tableSales = round((float) $receipts->sum('table_subtotal'), 2);
        $fnbSales = round((float) $receipts->sum('fnb_subtotal'), 2);
        $prepayments = round((float) $receipts->sum('prepayment_deduction'), 2);
        $netCollected = round((float) $receipts->sum('total_due'), 2);

        $byMethod = [
            PaymentMethod::Cash->value => round((float) $receipts->where('payment_method', PaymentMethod::Cash)->sum('total_due'), 2),
            PaymentMethod::Gcash->value => round((float) $receipts->where('payment_method', PaymentMethod::Gcash)->sum('total_due'), 2),
            PaymentMethod::BankTransfer->value => round((float) $receipts->where('payment_method', PaymentMethod::BankTransfer)->sum('total_due'), 2),
            PaymentMethod::Qr->value => round((float) $receipts->where('payment_method', PaymentMethod::Qr)->sum('total_due'), 2),
        ];

        $movements = StockMovement::query()
            ->whereDate('shift_date', $dateStr)
            ->get()
            ->groupBy('inventory_item_id');

        $counts = InventoryCount::query()
            ->whereDate('shift_date', $dateStr)
            ->get()
            ->keyBy('inventory_item_id');

        $inventoryRows = InventoryItem::query()
            ->where('is_archived', false)
            ->orderBy('station')
            ->orderBy('name')
            ->get()
            ->map(function (InventoryItem $item) use ($movements, $counts) {
                $itemMoves = $movements->get($item->id, collect());
                $deducted = round(abs((float) $itemMoves->where('type', StockMovementType::OrderDeduction)->sum('quantity')), 3);
                $restored = round((float) $itemMoves->where('type', StockMovementType::VoidRestore)->sum('quantity'), 3);
                $received = round((float) $itemMoves->where('type', StockMovementType::Receiving)->sum('quantity'), 3);
                $count = $counts->get($item->id);

                return [
                    'item' => $item,
                    'deducted' => $deducted,
                    'restored' => $restored,
                    'received' => $received,
                    'expected_qty' => (float) $item->stock_qty,
                    'counted_qty' => $count ? (float) $count->counted_qty : null,
                    'variance' => $count ? (float) $count->variance : null,
                ];
            });

        $closing = ShiftClosing::query()->with('closer')->whereDate('shift_date', $dateStr)->first();

        return [
            'shift_date' => $dateStr,
            'receipt_count' => $receipts->count(),
            'table_sales' => $tableSales,
            'fnb_sales' => $fnbSales,
            'prepayments_applied' => $prepayments,
            'net_collected' => $netCollected,
            'by_method' => $byMethod,
            'inventory_rows' => $inventoryRows,
            'closing' => $closing,
        ];
    }

    /**
     * Save 1:00 AM physical spot-check counts & variance, optionally adjusting stock_qty with a stock_movements row.
     *
     * @param  array<int|string, float|int|string|null>  $countedByItemId
     */
    public function saveSpotChecks(
        DateTimeInterface|string $shiftDate,
        array $countedByItemId,
        User $owner,
        bool $syncStockToCount = false,
        ?DateTimeInterface $now = null,
    ): int {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));
        $dateStr = CarbonImmutable::parse($shiftDate, config('app.timezone'))->toDateString();

        return DB::transaction(function () use ($dateStr, $countedByItemId, $owner, $syncStockToCount): int {
            $saved = 0;

            foreach ($countedByItemId as $itemId => $rawCounted) {
                if ($rawCounted === null || $rawCounted === '') {
                    continue;
                }

                /** @var InventoryItem|null $item */
                $item = InventoryItem::query()->lockForUpdate()->find((int) $itemId);
                if ($item === null) {
                    continue;
                }

                $expected = round((float) $item->stock_qty, 3);
                $counted = max(0.0, round((float) $rawCounted, 3));
                $variance = round($counted - $expected, 3);

                InventoryCount::query()->updateOrCreate(
                    [
                        'shift_date' => $dateStr,
                        'inventory_item_id' => $item->id,
                    ],
                    [
                        'expected_qty' => $expected,
                        'counted_qty' => $counted,
                        'variance' => $variance,
                        'counted_by' => $owner->id,
                    ]
                );

                if ($syncStockToCount && abs($variance) > 1e-6) {
                    $item->update(['stock_qty' => $counted]);

                    StockMovement::query()->create([
                        'inventory_item_id' => $item->id,
                        'type' => StockMovementType::SpotCheck,
                        'quantity' => $variance,
                        'balance_after' => $counted,
                        'shift_date' => $dateStr,
                        'user_id' => $owner->id,
                        'notes' => "1:00 AM spot-check variance ({$dateStr})",
                    ]);
                }

                $saved++;
            }

            return $saved;
        });
    }

    /**
     * Lock & record the 1:00 AM Shift Closing summary row.
     */
    public function closeShift(
        DateTimeInterface|string $shiftDate,
        User $owner,
        ?string $notes = null,
        ?DateTimeInterface $now = null,
    ): ShiftClosing {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));
        $report = $this->closingReport($shiftDate);

        return ShiftClosing::query()->updateOrCreate(
            ['shift_date' => $report['shift_date']],
            [
                'table_sales' => $report['table_sales'],
                'fnb_sales' => $report['fnb_sales'],
                'cash_total' => $report['by_method'][PaymentMethod::Cash->value],
                'gcash_total' => $report['by_method'][PaymentMethod::Gcash->value],
                'bank_transfer_total' => $report['by_method'][PaymentMethod::BankTransfer->value],
                'qr_total' => $report['by_method'][PaymentMethod::Qr->value],
                'prepayments_applied' => $report['prepayments_applied'],
                'closed_by' => $owner->id,
                'closed_at' => $now,
                'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
            ]
        );
    }
}
