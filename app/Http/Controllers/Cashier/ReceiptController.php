<?php

namespace App\Http\Controllers\Cashier;

use App\Enums\PaymentMethod;
use App\Enums\TabStatus;
use App\Enums\TabType;
use App\Http\Controllers\Controller;
use App\Models\Receipt;
use App\Models\Tab;
use App\Services\PosOrderService;
use App\Support\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ReceiptController extends Controller
{
    public function index(Request $request): View
    {
        $showAll = $request->query('scope') === 'all' || ($request->filled('q') && ! $request->filled('date'));
        $selectedDate = $request->filled('date')
            ? CarbonImmutable::parse((string) $request->query('date'), config('app.timezone'))->startOfDay()
            : Shift::today();

        $search = trim((string) $request->query('q', ''));

        $receiptsQuery = Receipt::query()
            ->with(['cashier', 'tab', 'tableSession'])
            ->when(! $showAll, fn ($q) => $q->whereDate('shift_date', $selectedDate->toDateString()))
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($sub) use ($search) {
                    $sub->where('receipt_no', 'like', "%{$search}%")
                        ->orWhere('customer_name', 'like', "%{$search}%")
                        ->orWhere('payment_reference', 'like', "%{$search}%");
                });
            })
            ->latest('paid_at')
            ->latest('id');

        $receipts = $receiptsQuery->get();

        $summaryReceipts = $showAll
            ? $receipts
            : Receipt::query()
                ->whereDate('shift_date', $selectedDate->toDateString())
                ->get();

        $byMethod = [];
        foreach (PaymentMethod::cases() as $method) {
            $byMethod[$method->value] = [
                'label' => $method->label(),
                'total' => round((float) $summaryReceipts->where('payment_method', $method)->sum('total_due'), 2),
                'count' => $summaryReceipts->where('payment_method', $method)->count(),
            ];
        }

        return view('cashier.receipts.index', [
            'shiftDate' => $selectedDate,
            'showAll' => $showAll,
            'search' => $search,
            'receipts' => $receipts,
            'summary' => [
                'count' => $summaryReceipts->count(),
                'table_sales' => round((float) $summaryReceipts->sum('table_subtotal'), 2),
                'fnb_sales' => round((float) $summaryReceipts->sum('fnb_subtotal'), 2),
                'prepayments' => round((float) $summaryReceipts->sum('prepayment_deduction'), 2),
                'net_collected' => round((float) $summaryReceipts->sum('total_due'), 2),
                'by_method' => $byMethod,
            ],
        ]);
    }

    public function show(Receipt $receipt): View
    {
        $receipt->load([
            'lines',
            'cashier',
            'tab',
            'reservation',
            'tableSession.segments.table',
        ]);

        return view('cashier.receipts.show', [
            'receipt' => $receipt,
        ]);
    }

    public function additionalOrder(Request $request, Receipt $receipt, PosOrderService $posService): RedirectResponse
    {
        $label = trim($receipt->customer_name).' (Add-On)';

        $existing = Tab::query()
            ->where('type', TabType::Counter->value)
            ->where('status', TabStatus::Open->value)
            ->whereRaw('LOWER(TRIM(customer_name)) = ?', [strtolower($label)])
            ->first();

        $tab = $existing ?? $posService->openCounterTab($label, $request->user());

        return redirect()
            ->route('cashier.pos', ['tab' => $tab->id])
            ->with('status', "Opened follow-up order tab for {$receipt->customer_name} ({$receipt->receipt_no}).");
    }
}
