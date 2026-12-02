<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use App\Services\OwnerReportService;
use App\Support\PdfDocument;
use App\Support\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ReportController extends Controller
{
    public function index(): View
    {
        return view('owner.reports');
    }

    /**
     * Download filtered 1:00 AM Sales & Inventory Closing Report as PDF.
     */
    public function closingPdf(Request $request, OwnerReportService $reportService): Response
    {
        $date = $request->query('date')
            ? CarbonImmutable::parse((string) $request->query('date'), config('app.timezone'))->toDateString()
            : Shift::today()->toDateString();

        $section = in_array($request->query('section'), ['all', 'sales', 'inventory'], true)
            ? (string) $request->query('section')
            : 'all';

        $report = $reportService->closingReport($date);

        $sectionLabels = [
            'all' => 'Full Report (Sales + Inventory)',
            'sales' => 'Sales Summary Only',
            'inventory' => 'Inventory & Spot-Check Only',
        ];

        $pdf = (new PdfDocument)
            ->header(
                'Hub 97 — Shift Closing Report',
                "Shift Date: {$report['shift_date']} | Filter: {$sectionLabels[$section]}"
            );

        if ($section === 'all' || $section === 'sales') {
            $pdf->sectionTitle('Sales Summary (3:00 PM - 1:00 AM)')
                ->keyValueGrid([
                    ['label' => 'Official Receipts Issued', 'value' => (string) $report['receipt_count']],
                    ['label' => 'Billiard Table Sales', 'value' => 'PHP '.number_format($report['table_sales'], 2)],
                    ['label' => 'Food & Beverage Sales', 'value' => 'PHP '.number_format($report['fnb_sales'], 2)],
                    ['label' => 'Verified Prepayments Applied', 'value' => 'PHP '.number_format($report['prepayments_applied'], 2)],
                    ['label' => 'Net Collected', 'value' => 'PHP '.number_format($report['net_collected'], 2)],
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
        }

        if ($section === 'all' || $section === 'inventory') {
            $rows = [];
            foreach ($report['inventory_rows'] as $row) {
                /** @var InventoryItem $inv */
                $inv = $row['item'];
                $rows[] = [
                    $inv->name.' ('.$inv->station->label().')',
                    (string) $row['deducted'],
                    (string) $row['received'],
                    $inv->formattedQty().' '.$inv->unit,
                    $row['counted_qty'] !== null ? (string) $row['counted_qty'] : '-',
                    $row['variance'] !== null ? (string) $row['variance'] : '-',
                ];
            }

            $pdf->sectionTitle('Inventory Reconciliation & 1:00 AM Spot-Check')
                ->table(
                    ['Item (Station)', 'Deducted', 'Received', 'Expected', 'Counted', 'Variance'],
                    $rows,
                    [195.0, 60.0, 60.0, 80.0, 60.0, 60.0],
                    ['L', 'R', 'R', 'R', 'R', 'R']
                );
        }

        $filename = "hub97-closing-report-{$date}-{$section}.pdf";

        return response($pdf->toBinary(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    /**
     * Download filtered Tomorrow's Shopping List (Low-Stock Raw Materials) as PDF.
     */
    public function shoppingListPdf(Request $request): Response
    {
        $station = in_array($request->query('station'), ['all', 'kitchen', 'bar'], true)
            ? (string) $request->query('station')
            : 'all';

        $level = in_array($request->query('level'), ['all', 'out', 'low_only'], true)
            ? (string) $request->query('level')
            : 'all';

        $items = InventoryItem::query()
            ->where('is_archived', false)
            ->whereColumn('stock_qty', '<=', 'min_qty')
            ->when($station !== 'all', fn ($q) => $q->where('station', $station))
            ->when($level === 'out', fn ($q) => $q->where('stock_qty', '<=', 0))
            ->when($level === 'low_only', fn ($q) => $q->where('stock_qty', '>', 0))
            ->orderBy('station')
            ->orderBy('name')
            ->get();

        $tomorrow = Shift::today()->addDay()->format('M j, Y');
        $stationLabel = match ($station) {
            'kitchen' => 'Kitchen Raw Materials Only',
            'bar' => 'Bar & Cafe Only',
            default => 'All Stations (Kitchen + Bar)',
        };
        $levelLabel = match ($level) {
            'out' => 'Out of Stock Only (0)',
            'low_only' => 'Low Stock Above Zero',
            default => 'All Low & Out of Stock',
        };

        $rows = [];
        $estimatedTotal = 0.0;

        foreach ($items as $inv) {
            $targetQty = max((float) $inv->min_qty * 2, (float) $inv->min_qty + 1);
            $suggestedBuy = max(1.0, round($targetQty - (float) $inv->stock_qty, 3));
            $estCost = $inv->unit_cost !== null ? round($suggestedBuy * (float) $inv->unit_cost, 2) : null;
            if ($estCost !== null) {
                $estimatedTotal += $estCost;
            }

            $rows[] = [
                $inv->name,
                $inv->station->label(),
                $inv->formattedQty().' '.$inv->unit,
                $inv->formattedQty((string) $inv->min_qty).' '.$inv->unit,
                rtrim(rtrim(number_format($suggestedBuy, 3, '.', ','), '0'), '.').' '.$inv->unit,
                $estCost !== null ? 'PHP '.number_format($estCost, 2) : '-',
            ];
        }

        $pdf = (new PdfDocument)
            ->header(
                "Hub 97 — Tomorrow's Restock Shopping List ({$tomorrow})",
                "Station: {$stationLabel} | Filter: {$levelLabel}"
            )
            ->sectionTitle('Items Needed to Buy ('.$items->count().' item(s))')
            ->table(
                ['Raw Material / Item', 'Station', 'On Hand', 'Min Alert', 'Suggested Buy', 'Est. Cost'],
                $rows,
                [175.0, 60.0, 70.0, 65.0, 75.0, 70.0],
                ['L', 'L', 'R', 'R', 'R', 'R']
            );

        if ($estimatedTotal > 0) {
            $pdf->keyValueGrid([
                ['label' => 'Estimated Total Restock Budget', 'value' => 'PHP '.number_format($estimatedTotal, 2)],
            ]);
        }

        $filename = "hub97-shopping-list-{$station}-{$level}.pdf";

        return response($pdf->toBinary(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }
}
