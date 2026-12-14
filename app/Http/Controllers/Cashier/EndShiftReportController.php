<?php

namespace App\Http\Controllers\Cashier;

use App\Enums\Station;
use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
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
        $staffName = $request->user()?->name ?? 'Cashier / Barista';

        $barRows = collect($report['inventory_rows'])
            ->filter(fn (array $row): bool => $row['item']->station === Station::Bar)
            ->values();

        $restockItems = $barRows->filter(function (array $row): bool {
            /** @var InventoryItem $inv */
            $inv = $row['item'];

            return $inv->isLowStock() || $inv->isOutOfStock() || $inv->isExpired() || $inv->isExpiringSoon();
        })->values();

        $pdf = (new PdfDocument)
            ->header(
                'Hub 97 — END OF SHIFT REPORT (Cashier / Barista)',
                "Shift Date: {$report['shift_date']} | Prepared by: {$staffName} | Generated: {$now->format('M j, Y g:i A')}"
            )
            ->sectionTitle('Today\'s Shift Sales Summary (3:00 PM - 1:00 AM)')
            ->keyValueGrid([
                ['label' => 'Official Receipts Issued', 'value' => (string) $report['receipt_count']],
                ['label' => 'Billiard Table Sales', 'value' => 'PHP '.number_format($report['table_sales'], 2)],
                ['label' => 'Food & Beverage Sales', 'value' => 'PHP '.number_format($report['fnb_sales'], 2)],
                ['label' => 'Verified Prepayments Applied', 'value' => 'PHP '.number_format($report['prepayments_applied'], 2)],
                ['label' => 'Net Collected', 'value' => 'PHP '.number_format($report['net_collected'], 2)],
                ['label' => 'Bar Items Needing Restock', 'value' => $restockItems->count().' item(s)'],
            ])
            ->table(
                ['Payment Method', 'Amount Collected'],
                [
                    ['Cash', 'PHP '.number_format($report['by_method']['cash'], 2)],
                    ['GCash', 'PHP '.number_format($report['by_method']['gcash'], 2)],
                    ['Bank Transfer', 'PHP '.number_format($report['by_method']['bank_transfer'], 2)],
                    ['QR Payment', 'PHP '.number_format($report['by_method']['qr'], 2)],
                ],
                [315.0, 200.0],
                ['L', 'R']
            );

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
            $restockTableRows[] = ['All Bar & Cafe items are above minimum stock.', '[OK]', '-', '-', '-'];
        }

        $pdf->sectionTitle('*** RESTOCK NEEDED — LOW STOCK & ALERTS (BAR & CAFE: '.$restockItems->count().' ITEM(S)) ***')
            ->table(
                ['Product / Ingredient', 'Priority Status', 'On Hand', 'Min Alert', 'Suggested Restock'],
                $restockTableRows,
                [185.0, 95.0, 75.0, 75.0, 85.0],
                ['L', 'L', 'R', 'R', 'R']
            );

        // Full Bar & Cafe Inventory Summary
        $allBarTableRows = [];
        foreach ($barRows as $row) {
            /** @var InventoryItem $inv */
            $inv = $row['item'];
            $meta = $inv->statusMeta();
            $flag = $inv->isLowStock() ? ' [RESTOCK]' : '';
            $allBarTableRows[] = [
                $inv->name.$flag,
                $meta['label'],
                rtrim(rtrim(number_format((float) $row['deducted'], 3, '.', ','), '0'), '.').' '.$inv->unit,
                rtrim(rtrim(number_format((float) $row['received'], 3, '.', ','), '0'), '.').' '.$inv->unit,
                $inv->formattedQty().' '.$inv->unit,
            ];
        }

        $pdf->sectionTitle('Bar & Cafe Shift Stock Summary ('.$barRows->count().' item(s))')
            ->table(
                ['Item', 'Status', 'Used Today', 'Restocked', 'Remaining'],
                $allBarTableRows,
                [195.0, 85.0, 78.0, 78.0, 79.0],
                ['L', 'L', 'R', 'R', 'R']
            );

        $filename = "hub97-cashier-end-shift-report-{$date}.pdf";

        return response($pdf->toBinary(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }
}
