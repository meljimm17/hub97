<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReceiptLineType;
use App\Enums\ReservationStatus;
use App\Enums\SessionStatus;
use App\Enums\TabStatus;
use App\Models\Receipt;
use App\Models\Tab;
use App\Models\User;
use App\Support\Shift;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BillingService
{
    public function __construct(
        private readonly TableSessionService $sessionService,
    ) {}

    /**
     * Compute live or stopped billing preview for an open Tab.
     *
     * @return array{
     *     table_subtotal: float,
     *     fnb_subtotal: float,
     *     gross_total: float,
     *     prepayment_deduction: float,
     *     total_due: float,
     *     segments: list<array{description: string, minutes: int, hourly_rate: float, amount: float, is_live: bool}>,
     *     fnb_lines: list<array{description: string, quantity: int, unit_price: float, amount: float}>
     * }
     */
    public function preview(Tab $tab, ?DateTimeInterface $asOf = null): array
    {
        $asOf = CarbonImmutable::instance($asOf ?? Carbon::now())->setTimezone(config('app.timezone'));
        $tab->loadMissing(['tableSession.segments.table', 'tableSession.reservation', 'orders.items']);

        $segmentsOut = [];
        $tableSubtotal = 0.0;

        if ($tab->tableSession !== null) {
            foreach ($tab->tableSession->segments as $idx => $segment) {
                $minutes = $segment->liveMinutes($asOf);
                $amount = $segment->liveAmount($asOf);
                $tableSubtotal += $amount;
                $tableName = $segment->table?->name ?? 'Table';
                $typeLabel = $segment->table?->type?->label() ?? '';

                $segmentsOut[] = [
                    'description' => sprintf(
                        'Seg %d · %s (%s) — %d min @ ₱%s/hr',
                        $idx + 1,
                        $tableName,
                        $typeLabel,
                        $minutes,
                        number_format((float) $segment->hourly_rate, 2)
                    ),
                    'minutes' => $minutes,
                    'hourly_rate' => (float) $segment->hourly_rate,
                    'amount' => $amount,
                    'is_live' => $segment->ended_at === null,
                ];
            }
        }

        $tableSubtotal = round($tableSubtotal, 2);
        $fnbLines = [];
        $fnbSubtotal = 0.0;
        $paidRoundsTotal = 0.0;

        foreach ($tab->orders->where('status', OrderStatus::Confirmed) as $order) {
            $roundSum = 0.0;
            foreach ($order->items as $item) {
                $fnbSubtotal += (float) $item->line_total;
                $roundSum += (float) $item->line_total;
                $fnbLines[] = [
                    'description' => "[R{$order->round_no}] {$item->name}".($order->is_paid ? ' (Paid)' : ''),
                    'quantity' => $item->quantity,
                    'unit_price' => (float) $item->unit_price,
                    'amount' => (float) $item->line_total,
                ];
            }
            $bucketDisc = round((float) ($order->bucket_discount ?? 0), 2);
            if ($bucketDisc > 0) {
                $bucketCount = max(1, (int) ($order->bucket_count ?? 1));
                $fnbSubtotal -= $bucketDisc;
                $roundSum -= $bucketDisc;
                $fnbLines[] = [
                    'description' => "[R{$order->round_no}] Bucket (6 pcs) — Bucket Discount",
                    'quantity' => $bucketCount,
                    'unit_price' => round(-$bucketDisc / $bucketCount, 2),
                    'amount' => -$bucketDisc,
                ];
            }
            if ($order->is_paid) {
                $paidRoundsTotal += max(0.0, round($roundSum, 2));
            }
        }

        $fnbSubtotal = round($fnbSubtotal, 2);
        $gross = round($tableSubtotal + $fnbSubtotal, 2);
        $verifiedPrepay = $tab->verifiedPrepayment();
        $appliedPrepay = min($gross, $verifiedPrepay);
        $paidRoundsDeduction = round(min(max(0.0, $gross - $appliedPrepay), $paidRoundsTotal), 2);
        $totalDue = max(0.0, round($gross - $appliedPrepay - $paidRoundsDeduction, 2));

        return [
            'table_subtotal' => $tableSubtotal,
            'fnb_subtotal' => $fnbSubtotal,
            'gross_total' => $gross,
            'prepayment_deduction' => round($appliedPrepay, 2),
            'paid_rounds_deduction' => $paidRoundsDeduction,
            'total_due' => $totalDue,
            'segments' => $segmentsOut,
            'fnb_lines' => $fnbLines,
        ];
    }

    /**
     * Finalize billing on an open Tab: stops active session if running, records payment (single or split), and issues Official Receipt.
     *
     * @param  list<array{method: string, amount: float|int|string, reference?: string|null, payer?: string|null}>  $splitPayments
     */
    public function checkout(
        Tab $tab,
        PaymentMethod $paymentMethod,
        float $amountTendered,
        ?string $paymentReference,
        User $cashier,
        ?DateTimeInterface $now = null,
        array $splitPayments = [],
    ): Receipt {
        $now = CarbonImmutable::instance($now ?? Carbon::now())->setTimezone(config('app.timezone'));

        return DB::transaction(function () use ($tab, $paymentMethod, $amountTendered, $paymentReference, $cashier, $now, $splitPayments): Receipt {
            /** @var Tab $lockedTab */
            $lockedTab = Tab::query()->with(['tableSession.reservation', 'orders.items'])->lockForUpdate()->findOrFail($tab->id);

            if ($lockedTab->status !== TabStatus::Open) {
                throw ValidationException::withMessages(['tab' => 'This tab has already been settled.']);
            }

            $session = $lockedTab->tableSession;
            if ($session !== null && $session->status === SessionStatus::Active) {
                $session = $this->sessionService->stopSession($session, $cashier, $now);
                $lockedTab->setRelation('tableSession', $session);
            }

            $lockedTab->load(['tableSession.segments.table', 'tableSession.reservation', 'orders.items']);
            $breakdown = $this->preview($lockedTab, $now);

            if ($breakdown['gross_total'] <= 0 && empty($breakdown['segments']) && empty($breakdown['fnb_lines'])) {
                throw ValidationException::withMessages(['tab' => 'Cannot issue a receipt for an empty tab with zero table time and zero orders.']);
            }

            $balanceDue = $breakdown['total_due'];
            $normalizedSplits = [];

            if ($splitPayments !== []) {
                $tendered = 0.0;
                $hasCashLeg = false;
                $primaryMethod = $paymentMethod;
                $largestLeg = -1.0;
                $refs = [];

                foreach ($splitPayments as $idx => $leg) {
                    $payerNo = $idx + 1;
                    $legAmt = round((float) ($leg['amount'] ?? 0), 2);
                    if ($legAmt <= 0) {
                        throw ValidationException::withMessages([
                            'amount_tendered' => "Payer #{$payerNo} has no payment amount. Enter a positive amount for every split payer or remove unused rows.",
                        ]);
                    }
                    $legMethod = PaymentMethod::from((string) ($leg['method'] ?? 'cash'));
                    $legRef = isset($leg['reference']) && trim((string) $leg['reference']) !== '' ? trim((string) $leg['reference']) : null;
                    $legPayer = isset($leg['payer']) && trim((string) $leg['payer']) !== '' ? trim((string) $leg['payer']) : null;

                    if ($legMethod->requiresReference() && $legRef === null) {
                        throw ValidationException::withMessages([
                            'payment_reference' => "Enter the {$legMethod->label()} reference number for Payer #{$payerNo}.",
                        ]);
                    }

                    if ($legMethod === PaymentMethod::Cash) {
                        $hasCashLeg = true;
                    }
                    if ($legAmt > $largestLeg) {
                        $largestLeg = $legAmt;
                        $primaryMethod = $legMethod;
                    }
                    if ($legRef !== null) {
                        $refs[] = "{$legMethod->label()}: {$legRef}";
                    }

                    $tendered = round($tendered + $legAmt, 2);
                    $normalizedSplits[] = [
                        'method' => $legMethod->value,
                        'label' => $legMethod->label(),
                        'amount' => $legAmt,
                        'reference' => $legRef,
                        'payer' => $legPayer,
                    ];
                }

                if (count($normalizedSplits) < 2) {
                    throw ValidationException::withMessages([
                        'amount_tendered' => 'Split payment requires at least 2 payers with positive amounts.',
                    ]);
                }

                if ($tendered + 1e-9 < $balanceDue) {
                    throw ValidationException::withMessages([
                        'amount_tendered' => 'Split payments total (₱'.number_format($tendered, 2).') is less than balance due (₱'.number_format($balanceDue, 2).').',
                    ]);
                }

                $paymentMethod = $primaryMethod;
                $ref = $refs !== [] ? implode(' | ', $refs) : null;
                $changeDue = $hasCashLeg ? max(0.0, round($tendered - $balanceDue, 2)) : 0.0;
            } else {
                $tendered = $paymentMethod === PaymentMethod::Cash
                    ? round($amountTendered, 2)
                    : ($amountTendered > 0 ? round($amountTendered, 2) : $balanceDue);

                if ($tendered + 1e-9 < $balanceDue) {
                    throw ValidationException::withMessages([
                        'amount_tendered' => 'Amount tendered (₱'.number_format($tendered, 2).') is less than balance due (₱'.number_format($balanceDue, 2).').',
                    ]);
                }

                $ref = $paymentReference !== null && trim($paymentReference) !== '' ? trim($paymentReference) : null;
                if ($paymentMethod->requiresReference() && $balanceDue > 0 && $ref === null) {
                    throw ValidationException::withMessages([
                        'payment_reference' => "Enter the {$paymentMethod->label()} reference number.",
                    ]);
                }

                $changeDue = $paymentMethod === PaymentMethod::Cash
                    ? max(0.0, round($tendered - $balanceDue, 2))
                    : 0.0;
            }

            $receiptTotalPaid = max(0.0, round($breakdown['gross_total'] - $breakdown['prepayment_deduction'], 2));
            $totalAmountTendered = round($tendered + $breakdown['paid_rounds_deduction'], 2);

            $shiftDate = Shift::dateFor($now)->toDateString();
            $reservation = $session?->reservation;

            $receipt = Receipt::query()->create([
                'receipt_no' => Receipt::generateNumber($shiftDate),
                'tab_id' => $lockedTab->id,
                'table_session_id' => $session?->id,
                'reservation_id' => $reservation?->id,
                'customer_name' => $lockedTab->customer_name,
                'shift_date' => $shiftDate,
                'table_subtotal' => $breakdown['table_subtotal'],
                'fnb_subtotal' => $breakdown['fnb_subtotal'],
                'prepayment_deduction' => $breakdown['prepayment_deduction'],
                'total_due' => $receiptTotalPaid,
                'amount_tendered' => $totalAmountTendered,
                'change_due' => $changeDue,
                'payment_method' => $paymentMethod,
                'payment_reference' => $ref,
                'split_payments' => $normalizedSplits !== [] ? $normalizedSplits : null,
                'cashier_id' => $cashier->id,
                'paid_at' => $now,
            ]);

            foreach ($breakdown['segments'] as $segLine) {
                $receipt->lines()->create([
                    'line_type' => ReceiptLineType::TableSegment,
                    'description' => $segLine['description'],
                    'quantity' => max(1, $segLine['minutes']),
                    'unit_price' => round($segLine['hourly_rate'] / 60, 2),
                    'amount' => $segLine['amount'],
                ]);
            }

            foreach ($breakdown['fnb_lines'] as $fnbLine) {
                $receipt->lines()->create([
                    'line_type' => ReceiptLineType::Fnb,
                    'description' => $fnbLine['description'],
                    'quantity' => $fnbLine['quantity'],
                    'unit_price' => $fnbLine['unit_price'],
                    'amount' => $fnbLine['amount'],
                ]);
            }

            if ($breakdown['prepayment_deduction'] > 0 && $reservation !== null) {
                $receipt->lines()->create([
                    'line_type' => ReceiptLineType::Prepayment,
                    'description' => "Less: Verified Reservation Payment ({$reservation->code})",
                    'quantity' => 1,
                    'unit_price' => -$breakdown['prepayment_deduction'],
                    'amount' => -$breakdown['prepayment_deduction'],
                ]);
            }

            if ($breakdown['paid_rounds_deduction'] > 0) {
                $receipt->lines()->create([
                    'line_type' => ReceiptLineType::Prepayment,
                    'description' => 'Less: Already-Paid Order Rounds',
                    'quantity' => 1,
                    'unit_price' => -$breakdown['paid_rounds_deduction'],
                    'amount' => -$breakdown['paid_rounds_deduction'],
                ]);
            }

            $lockedTab->update([
                'status' => TabStatus::Closed,
                'closed_at' => $now,
            ]);

            if ($session !== null) {
                $session->update(['status' => SessionStatus::Billed]);
            }

            if ($reservation !== null && $reservation->status === ReservationStatus::Confirmed) {
                $reservation->update(['status' => ReservationStatus::Completed]);
            }

            return $receipt->load(['lines', 'cashier', 'tab', 'tableSession.segments.table']);
        });
    }
}
