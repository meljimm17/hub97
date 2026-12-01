<?php

namespace App\Http\Controllers\Cashier;

use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Models\Receipt;
use App\Support\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class ReceiptController extends Controller
{
    public function index(Request $request): View
    {
        $selectedDate = $request->query('date')
            ? CarbonImmutable::parse((string) $request->query('date'), config('app.timezone'))->startOfDay()
            : Shift::today();

        $search = trim((string) $request->query('q', ''));

        $receiptsQuery = Receipt::query()
            ->with(['cashier', 'tab', 'tableSession'])
            ->whereDate('shift_date', $selectedDate->toDateString())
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

        $allShiftReceipts = Receipt::query()
            ->whereDate('shift_date', $selectedDate->toDateString())
            ->get();

        $byMethod = [];
        foreach (PaymentMethod::cases() as $method) {
            $byMethod[$method->value] = [
                'label' => $method->label(),
                'total' => round((float) $allShiftReceipts->where('payment_method', $method)->sum('total_due'), 2),
                'count' => $allShiftReceipts->where('payment_method', $method)->count(),
            ];
        }

        return view('cashier.receipts.index', [
            'shiftDate' => $selectedDate,
            'search' => $search,
            'receipts' => $receipts,
            'summary' => [
                'count' => $allShiftReceipts->count(),
                'table_sales' => round((float) $allShiftReceipts->sum('table_subtotal'), 2),
                'fnb_sales' => round((float) $allShiftReceipts->sum('fnb_subtotal'), 2),
                'prepayments' => round((float) $allShiftReceipts->sum('prepayment_deduction'), 2),
                'net_collected' => round((float) $allShiftReceipts->sum('total_due'), 2),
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
}
