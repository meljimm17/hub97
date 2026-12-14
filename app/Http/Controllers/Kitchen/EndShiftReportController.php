<?php

namespace App\Http\Controllers\Kitchen;

use App\Enums\KitchenStatus;
use App\Enums\OrderStatus;
use App\Enums\Station;
use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use App\Models\OrderItem;
use App\Models\SupplyReceiving;
use App\Services\OwnerReportService;
use App\Support\PdfDocument;
use App\Support\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class EndShiftReportController extends Controller
{
    public function __invoke(Request $request, OwnerReportService $reportService): Response
    {
        $date = $request->query('date')
            ? CarbonImmutable::parse((string) $request->query('date'), config('app.timezone'))->toDateString()
            : Shift::today()->toDateString();

        $report = $reportService->closingReport($date);
        $now = CarbonImmutable::now(config('app.timezone'));
        $staffName = $request->user()?->name ?? 'Kitchen Chief';

        $kitchenRows = collect($report['inventory_rows'])
            ->filter(fn (array $row): bool => $row['item']->station === Station::Kitchen)
            ->values();

        $restockItems = $kitchenRows->filter(function (array $row): bool {
            /** @var InventoryItem $inv */
            $inv = $row['item'];

            return $inv->isLowStock() || $inv->isOutOfStock() || $inv->isExpired() || $inv->isExpiringSoon();
        })->values();

        $servedCount = OrderItem::query()
            ->where('station', Station::Kitchen->value)
            ->where('kitchen_status', KitchenStatus::Served->value)
            ->whereHas('order', fn ($q) => $q->where('status', OrderStatus::Confirmed->value)
                ->whereHas('tab', fn ($tq) => $tq->whereDate('shift_date', $date)))
            ->sum('quantity');

        $preparingCount = OrderItem::query()
            ->where('station', Station::Kitchen->value)
            ->where('kitchen_status', KitchenStatus::Preparing->value)
            ->whereHas('order', fn ($q) => $q->where('status', OrderStatus::Confirmed->value)
                ->whereHas('tab', fn ($tq) => $tq->whereDate('shift_date', $date)))
            ->sum('quantity');

        $receivingsCount = SupplyReceiving::query()
            ->whereDate('shift_date', $date)
            ->count();

        $pdf = (new PdfDocument)
            ->header(
                'Hub 97 — END OF SHIFT REPORT (Kitchen)',
                "Shift Date: {$report['shift_date']} | Prepared by: {$staffName} | Generated: {$now->format('M j, Y g:i A')}"
            )
            ->sectionTitle('Today\'s Kitchen Operations Summary (3:00 PM - 1:00 AM)')
            ->keyValueGrid([
                ['label' => 'Kitchen Dishes Served Today', 'value' => (string) ((int) $servedCount)],
                ['label' => 'Dishes Still Preparing', 'value' => (string) ((int) $preparingCount)],
                ['label' => 'Supply Deliveries Logged', 'value' => (string) $receivingsCount],
                ['label' => 'Total Active Kitchen Ingredients', 'value' => (string) $kitchenRows->count()],
                ['label' => 'Ingredients Needing Restock', 'value' => $restockItems->count().' item(s)'],
            ]);

        // Highlighted Restock Needed / Low Stock Section
        $restockTableRows = [];
        foreach ($restockItems as $row) {
            /** @var InventoryItem $inv */
            $inv = $row['item'];
            $meta = $inv->statusMeta();
            $targetQty = max((float) $inv->min_qty * 2, (float) $inv->min_qty + 1);
            $suggestedRestock = max(1.0, round($targetQty - (float) $inv->stock_qty, 3));

            $restockTableRows[] = [
                $inv->name,
                '['.strtoupper($meta['label']).']',
                $inv->formattedQty().' '.$inv->unit,
                $inv->formattedQty((string) $inv->min_qty).' '.$inv->unit,
                rtrim(rtrim(number_format($suggestedRestock, 3, '.', ','), '0'), '.').' '.$inv->unit,
            ];
        }

        if ($restockTableRows === []) {
            $restockTableRows[] = ['All Kitchen ingredients are above minimum stock.', '[OK]', '-', '-', '-'];
        }

        $pdf->sectionTitle('*** RESTOCK NEEDED — LOW STOCK & ALERTS (KITCHEN: '.$restockItems->count().' ITEM(S)) ***')
            ->table(
                ['Raw Ingredient', 'Priority Status', 'On Hand', 'Min Alert', 'Suggested Restock'],
                $restockTableRows,
                [185.0, 95.0, 75.0, 75.0, 85.0],
                ['L', 'L', 'R', 'R', 'R']
            );

        // Full Kitchen Ingredients Status
        $allKitchenTableRows = [];
        foreach ($kitchenRows as $row) {
            /** @var InventoryItem $inv */
            $inv = $row['item'];
            $meta = $inv->statusMeta();
            $flag = $inv->isLowStock() ? ' [RESTOCK]' : '';
            $allKitchenTableRows[] = [
                $inv->name.$flag,
                $meta['label'],
                rtrim(rtrim(number_format((float) $row['deducted'], 3, '.', ','), '0'), '.').' '.$inv->unit,
                rtrim(rtrim(number_format((float) $row['received'], 3, '.', ','), '0'), '.').' '.$inv->unit,
                $inv->formattedQty().' '.$inv->unit,
            ];
        }

        $pdf->sectionTitle('All Kitchen Raw Ingredients & Today\'s Usage ('.$kitchenRows->count().' item(s))')
            ->table(
                ['Raw Ingredient', 'Status', 'Used Today', 'Received', 'Remaining'],
                $allKitchenTableRows,
                [195.0, 85.0, 78.0, 78.0, 79.0],
                ['L', 'L', 'R', 'R', 'R']
            );

        $filename = "hub97-kitchen-end-shift-report-{$date}.pdf";

        return response($pdf->toBinary(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }
}
