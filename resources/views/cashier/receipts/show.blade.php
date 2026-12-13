<x-app-layout>
    <x-slot name="title">{{ $receipt->receipt_no }} · Official Receipt</x-slot>

    <div class="mx-auto max-w-xl px-4 py-8 sm:px-6">
        <div class="no-print mb-5 flex items-center justify-between gap-3">
            <a href="{{ route('cashier.pos') }}" wire:navigate class="inline-flex items-center gap-1.5 rounded-lg border border-sage bg-white px-3.5 py-2 text-xs font-medium text-charcoal shadow-sm hover:border-pine">
                ← Back to Cashier POS
            </a>

            <div class="flex items-center gap-2">
                <form method="POST" action="{{ route('cashier.receipts.additional-order', $receipt) }}">
                    @csrf
                    <button
                        type="submit"
                        class="rounded-lg border border-pine bg-surface px-3.5 py-2 text-xs font-semibold text-forest shadow-sm hover:bg-pine/10"
                    >
                        + Additional Order
                    </button>
                </form>
                <a href="{{ route('cashier.receipts.index') }}" wire:navigate class="rounded-lg border border-sage bg-white px-3.5 py-2 text-xs font-medium text-charcoal shadow-sm hover:border-pine">
                    All Shift Receipts
                </a>
                <button
                    type="button"
                    onclick="window.print()"
                    class="rounded-lg bg-forest px-4 py-2 text-xs font-semibold text-white shadow-sm hover:bg-pine"
                >
                    Print Official Receipt
                </button>
            </div>
        </div>

        <!-- Printable Official Receipt Sheet -->
        <div class="rounded-lg border border-sage bg-white p-6 shadow-sm sm:p-8">
            <div class="border-b border-sage pb-5 text-center">
                <div class="mx-auto flex h-10 w-10 items-center justify-center rounded-full bg-forest text-sm font-bold text-white">97</div>
                <h1 class="mt-2.5 text-xl font-semibold tracking-tight text-forest">Hub 97</h1>
                <p class="text-xs text-charcoal/60">Billiards · Café · Restobar</p>
                <p class="mt-2 inline-block rounded border border-sage bg-surface px-2.5 py-0.5 text-xs font-semibold tracking-wide text-charcoal">
                    OFFICIAL RECEIPT · {{ $receipt->receipt_no }}
                </p>
            </div>

            <div class="mt-4 grid grid-cols-2 gap-y-1.5 border-b border-sage pb-4 text-xs">
                <div class="text-charcoal/60">Customer / Tab</div>
                <div class="text-right font-medium text-charcoal">{{ $receipt->customer_name }}</div>

                <div class="text-charcoal/60">Tab Reference</div>
                <div class="text-right tabular-nums text-charcoal">{{ $receipt->tab?->code ?? '—' }}</div>

                @if ($receipt->reservation)
                    <div class="text-charcoal/60">Reservation ID</div>
                    <div class="text-right font-medium tabular-nums text-forest">{{ $receipt->reservation->code }}</div>
                @endif

                <div class="text-charcoal/60">Shift Date</div>
                <div class="text-right tabular-nums text-charcoal">{{ $receipt->shift_date->format('M j, Y') }}</div>

                <div class="text-charcoal/60">Paid At</div>
                <div class="text-right tabular-nums text-charcoal">{{ $receipt->paid_at->format('M j, Y · g:i A') }}</div>

                <div class="text-charcoal/60">Cashier</div>
                <div class="text-right text-charcoal">{{ $receipt->cashier?->name ?? 'Staff' }}</div>
            </div>

            <!-- Itemized Lines -->
            <div class="mt-4">
                <table class="w-full text-xs">
                    <thead>
                        <tr class="border-b border-sage text-charcoal/60">
                            <th class="pb-2 text-left font-medium">Item / Segment</th>
                            <th class="pb-2 text-right font-medium">Qty</th>
                            <th class="pb-2 text-right font-medium">Amount</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-sage/60">
                        @foreach ($receipt->lines as $line)
                            <tr>
                                <td class="py-2.5 pr-3 text-charcoal">
                                    <div class="font-medium">{{ $line->description }}</div>
                                    <div class="text-[11px] text-charcoal/55">{{ $line->line_type->label() }}</div>
                                </td>
                                <td class="py-2.5 text-right tabular-nums text-charcoal/75">
                                    @if ($line->line_type->value === 'table_segment')
                                        {{ (int) $line->quantity }}m
                                    @elseif ($line->line_type->value === 'prepayment')
                                        1
                                    @else
                                        {{ (int) $line->quantity }}
                                    @endif
                                </td>
                                <td @class([
                                    'py-2.5 text-right font-medium tabular-nums',
                                    'text-selected' => (float) $line->amount < 0,
                                    'text-charcoal' => (float) $line->amount >= 0,
                                ])>
                                    {{ (float) $line->amount < 0 ? '−₱'.number_format(abs((float) $line->amount), 2) : '₱'.number_format((float) $line->amount, 2) }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <!-- Totals Footer -->
            <div class="mt-4 space-y-1.5 border-t border-sage pt-4 text-xs tabular-nums">
                <div class="flex justify-between text-charcoal/75">
                    <span>Billiard Table Subtotal</span>
                    <span>₱{{ number_format((float) $receipt->table_subtotal, 2) }}</span>
                </div>
                <div class="flex justify-between text-charcoal/75">
                    <span>Food & Beverage Subtotal</span>
                    <span>₱{{ number_format((float) $receipt->fnb_subtotal, 2) }}</span>
                </div>
                @if ((float) $receipt->prepayment_deduction > 0)
                    <div class="flex justify-between font-medium text-selected">
                        <span>Less: Verified GCash Prepayment</span>
                        <span>−₱{{ number_format((float) $receipt->prepayment_deduction, 2) }}</span>
                    </div>
                @endif

                <div class="flex items-baseline justify-between border-t border-sage pt-2.5 text-base font-bold text-forest">
                    <span>Total Paid</span>
                    <span>₱{{ number_format((float) $receipt->total_due, 2) }}</span>
                </div>
                @php
                    $advanceRoundsPaid = abs((float) $receipt->lines->firstWhere('description', 'Less: Already-Paid Order Rounds')?->amount ?? 0);
                @endphp
                @if ($advanceRoundsPaid > 0)
                    <div class="flex justify-between text-charcoal/70">
                        <span>Paid in Advance (Marked Rounds)</span>
                        <span>₱{{ number_format($advanceRoundsPaid, 2) }}</span>
                    </div>
                    <div class="flex justify-between text-charcoal/70">
                        <span>Paid at Checkout</span>
                        <span>₱{{ number_format(max(0, (float) $receipt->total_due - $advanceRoundsPaid), 2) }}</span>
                    </div>
                @endif

                <div class="mt-2 space-y-1 border-t border-sage/60 pt-2.5 text-charcoal/70">
                    @if (! empty($receipt->split_payments))
                        <div class="mb-1.5 font-semibold text-charcoal">Split Payment Breakdown</div>
                        @foreach ($receipt->split_payments as $leg)
                            <div class="flex justify-between">
                                <span>
                                    {{ $leg['payer'] ?? 'Payer' }}
                                    · {{ \App\Enums\PaymentMethod::tryFrom((string) ($leg['method'] ?? 'cash'))?->label() ?? ucfirst((string) ($leg['method'] ?? 'cash')) }}
                                    @if (! empty($leg['reference']))
                                        <span class="text-charcoal/50">({{ $leg['reference'] }})</span>
                                    @endif
                                </span>
                                <span class="font-medium text-charcoal">₱{{ number_format((float) ($leg['amount'] ?? 0), 2) }}</span>
                            </div>
                        @endforeach
                        <div class="border-t border-sage/40 pt-1"></div>
                    @endif
                    <div class="flex justify-between">
                        <span>Payment Method</span>
                        <span class="font-medium text-charcoal">{{ $receipt->payment_method->label() }}</span>
                    </div>
                    @if ($receipt->payment_reference)
                        <div class="flex justify-between">
                            <span>Reference No.</span>
                            <span class="font-medium text-charcoal">{{ $receipt->payment_reference }}</span>
                        </div>
                    @endif
                    <div class="flex justify-between">
                        <span>Amount Tendered</span>
                        <span>₱{{ number_format((float) $receipt->amount_tendered, 2) }}</span>
                    </div>
                    @if ($receipt->payment_method->value === 'cash')
                        <div class="flex justify-between font-semibold text-pine">
                            <span>Change</span>
                            <span>₱{{ number_format((float) $receipt->change_due, 2) }}</span>
                        </div>
                    @endif
                </div>
            </div>

            <div class="mt-6 border-t border-sage pt-4 text-center text-[11px] text-charcoal/50">
                Thank you for playing and dining at Hub 97 · Open daily 3:00 PM – 1:00 AM
            </div>
        </div>
    </div>
</x-app-layout>
