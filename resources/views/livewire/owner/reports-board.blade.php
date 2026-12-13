<?php

use App\Models\AuditLog;
use App\Services\OwnerReportService;
use App\Support\Shift;
use Livewire\Volt\Component;

new class extends Component
{
    public function boot(): void
    {
        abort_unless(auth()->user()?->hasRole('owner'), 403);
    }

    public string $shiftDate = '';

    /** @var array<int, string|float|null> */
    public array $spotCounts = [];

    public bool $syncStockToCount = false;

    public string $closingNotes = '';

    public ?string $flashBanner = null;

    public function mount(OwnerReportService $reportService): void
    {
        $this->shiftDate = Shift::today()->toDateString();
        $this->loadSpotCounts($reportService);
    }

    public function updatedShiftDate(OwnerReportService $reportService): void
    {
        $this->loadSpotCounts($reportService);
    }

    public function saveSpotCheck(OwnerReportService $reportService): void
    {
        $saved = $reportService->saveSpotChecks(
            $this->shiftDate,
            $this->spotCounts,
            auth()->user(),
            $this->syncStockToCount,
        );

        AuditLog::record('Reports', 'spot_check_saved', "Saved 1:00 AM physical spot-check for {$saved} item(s) on shift {$this->shiftDate}.");

        $this->loadSpotCounts($reportService);
        $this->flashBanner = "Saved 1:00 AM physical spot-check for {$saved} item(s).";
    }

    public function closeShift(OwnerReportService $reportService): void
    {
        $closing = $reportService->closeShift($this->shiftDate, auth()->user(), $this->closingNotes);

        AuditLog::record('Reports', 'shift_closed', "Closed shift {$closing->shift_date->format('Y-m-d')} (Table ₱{$closing->table_sales}, F&B ₱{$closing->fnb_sales}).", $closing);

        $this->flashBanner = "Closed shift {$closing->shift_date->format('M j, Y')} — Net Sales ₱".number_format((float) $closing->table_sales + (float) $closing->fnb_sales - (float) $closing->prepayments_applied, 2).'.';
    }

    private function loadSpotCounts(OwnerReportService $reportService): void
    {
        $report = $reportService->closingReport($this->shiftDate);
        $this->spotCounts = [];
        foreach ($report['inventory_rows'] as $row) {
            $id = $row['item']->id;
            $this->spotCounts[$id] = $row['counted_qty'] !== null ? (string) $row['counted_qty'] : '';
        }
        $this->closingNotes = $report['closing']?->notes ?? '';
    }

    /**
     * @return array<string, mixed>
     */
    public function with(OwnerReportService $reportService): array
    {
        $report = $reportService->closingReport($this->shiftDate);
        $shoppingList = $reportService->shoppingList();
        $now = \Carbon\CarbonImmutable::now(config('app.timezone'));
        $shiftClosingAt = \Carbon\CarbonImmutable::parse($this->shiftDate, config('app.timezone'))->addDay()->setTime(1, 0);
        $isBeforeOneAm = $now->lt($shiftClosingAt);

        return [
            'report' => $report,
            'shoppingList' => $shoppingList,
            'lowCount' => $shoppingList['bar']->count() + $shoppingList['kitchen']->count(),
            'isBeforeOneAm' => $isBeforeOneAm,
            'currentTimeFormatted' => $now->format('g:i A'),
        ];
    }
}; ?>

<div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
    <x-flash-banner :message="$flashBanner" type="success" />

    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h2 class="text-lg font-semibold tracking-tight text-forest">1:00 AM Sales-vs-Inventory Closing & Shopping List</h2>
            <p class="text-xs text-charcoal/60">Reconcile shift sales, spot-check raw materials, and lock the 1:00 AM shift closing</p>
        </div>

        <div class="flex items-center gap-2">
            <label class="text-xs font-medium text-charcoal/70">Shift Date</label>
            <input
                type="date"
                wire:model.live="shiftDate"
                class="rounded-lg border-sage bg-white px-3 py-1.5 text-xs text-charcoal focus:border-pine focus:ring-pine"
            >
        </div>
    </div>

    <div class="mt-5 grid gap-6 lg:grid-cols-12">
        <!-- Shift Sales Summary & Close Lock -->
        <div class="rounded-lg border border-sage bg-surface p-5 lg:col-span-4">
            <h3 class="text-base font-semibold text-forest">Shift Sales Summary</h3>
            <p class="text-xs text-charcoal/60">{{ $report['receipt_count'] }} receipt(s) · Net ₱{{ number_format($report['net_collected'], 2) }}</p>

            <div class="mt-4 space-y-2 rounded-lg border border-sage bg-white p-4 text-xs tabular-nums">
                <div class="flex justify-between">
                    <span class="text-charcoal/70">Billiard Table Sales</span>
                    <span class="font-semibold">₱{{ number_format($report['table_sales'], 2) }}</span>
                </div>
                <div class="flex justify-between">
                    <span class="text-charcoal/70">Food & Beverage Sales</span>
                    <span class="font-semibold">₱{{ number_format($report['fnb_sales'], 2) }}</span>
                </div>
                <div class="flex justify-between border-t border-sage pt-2">
                    <span class="text-charcoal/70">Cash</span>
                    <span class="font-semibold">₱{{ number_format($report['by_method']['cash'], 2) }}</span>
                </div>
                <div class="flex justify-between">
                    <span class="text-charcoal/70">GCash</span>
                    <span class="font-semibold">₱{{ number_format($report['by_method']['gcash'], 2) }}</span>
                </div>
                <div class="flex justify-between">
                    <span class="text-charcoal/70">Bank Transfer</span>
                    <span class="font-semibold">₱{{ number_format($report['by_method']['bank_transfer'], 2) }}</span>
                </div>
                <div class="flex justify-between">
                    <span class="text-charcoal/70">QR Payment</span>
                    <span class="font-semibold">₱{{ number_format($report['by_method']['qr'], 2) }}</span>
                </div>
                @if ($report['prepayments_applied'] > 0)
                    <div class="flex justify-between border-t border-sage pt-2 text-selected">
                        <span>Prepayments Applied</span>
                        <span class="font-semibold">₱{{ number_format($report['prepayments_applied'], 2) }}</span>
                    </div>
                @endif
            </div>

            <div class="mt-5 border-t border-sage pt-4">
                @if ($report['closing'])
                    <div class="rounded-lg border border-selected bg-selected/15 p-3 text-xs">
                        <div class="font-semibold text-selected">Shift Closed ✓</div>
                        <div class="mt-0.5 text-charcoal/75">
                            Closed by {{ $report['closing']->closer?->name }} at {{ $report['closing']->closed_at->format('M j, Y g:i A') }}
                        </div>
                    </div>
                @endif

                @if ($isBeforeOneAm)
                    <div class="mb-3 rounded-lg border border-amber bg-amber/20 p-3 text-xs text-charcoal">
                        <div class="font-semibold">Warning: Still Not 1:00 AM</div>
                        <p class="mt-0.5 text-charcoal/80">
                            It is currently <strong class="tabular-nums">{{ $currentTimeFormatted }}</strong> — shift closing is scheduled for <strong>1:00 AM</strong>. Closing now will finalize today's shift report early.
                        </p>
                    </div>
                @endif

                <form
                    x-data="{ confirmEarly: false }"
                    @submit.prevent="if ({{ $isBeforeOneAm ? 'true' : 'false' }} && !confirmEarly) { confirmEarly = true; return; } confirmEarly = false; $wire.closeShift()"
                    class="mt-3 space-y-2.5"
                >
                    <x-input-label value="1:00 AM Closing Notes (optional)" />
                    <x-text-input wire:model="closingNotes" type="text" class="block w-full text-xs" placeholder="e.g. Cash drawer balanced" />
                    <div x-cloak x-show="confirmEarly" class="rounded-lg border border-amber bg-amber/25 p-2.5 text-xs text-charcoal">
                        <div class="font-semibold">Confirm Early Shift Closing?</div>
                        <p class="mt-0.5 text-[11px] text-charcoal/80">It is still before 1:00 AM ({{ $currentTimeFormatted }}). Click <strong>Confirm Close Shift</strong> to proceed anyway.</p>
                        <div class="mt-2 flex gap-2">
                            <button type="button" @click="confirmEarly = false" class="rounded border border-sage bg-white px-2.5 py-1 text-[11px] font-medium text-charcoal">Cancel</button>
                            <button type="button" @click="confirmEarly = false; $wire.closeShift()" class="rounded bg-forest px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-pine">Confirm Close Shift</button>
                        </div>
                    </div>
                    <x-primary-button x-show="!confirmEarly" class="w-full text-xs">
                        {{ $report['closing'] ? 'Update 1:00 AM Shift Closing' : 'Close Shift (1:00 AM Report)' }}
                    </x-primary-button>
                </form>
            </div>
        </div>

        <!-- Consolidated Shopping List -->
        <div class="rounded-lg border border-sage bg-surface p-5 lg:col-span-8">
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="text-base font-semibold text-forest">Consolidated Shopping List (For Tomorrow)</h3>
                    <p class="text-xs text-charcoal/60">Auto-populated whenever `stock_qty ≤ min_qty`</p>
                </div>
                <span class="rounded-full border border-sage bg-white px-2.5 py-1 text-xs font-semibold tabular-nums text-charcoal">
                    {{ $lowCount }} item(s) to restock
                </span>
            </div>

            <div class="mt-4 grid gap-4 md:grid-cols-2">
                @foreach (['bar' => 'Bar Restock', 'kitchen' => 'Kitchen Raw Materials'] as $groupKey => $groupLabel)
                    <div class="rounded-lg border border-sage bg-white p-4">
                        <div class="flex items-center justify-between border-b border-sage pb-2">
                            <span class="text-xs font-semibold uppercase tracking-wide text-forest">{{ $groupLabel }}</span>
                            <span class="text-xs font-semibold tabular-nums text-charcoal/60">{{ $shoppingList[$groupKey]->count() }}</span>
                        </div>

                        @if ($shoppingList[$groupKey]->isEmpty())
                            <p class="py-4 text-center text-xs text-charcoal/50">All {{ $groupKey }} items are above minimum stock.</p>
                        @else
                            <ul class="mt-2.5 divide-y divide-sage/60 text-xs">
                                @foreach ($shoppingList[$groupKey] as $lowItem)
                                    <li class="flex items-center justify-between gap-2 py-2">
                                        <div>
                                            <div class="font-semibold text-charcoal">{{ $lowItem->name }}</div>
                                            <div class="text-[11px] tabular-nums text-charcoal/55">
                                                Min: {{ $lowItem->formattedQty((string) $lowItem->min_qty) }} {{ $lowItem->unit }}
                                            </div>
                                        </div>
                                        <span class="rounded-full bg-amber/30 px-2 py-0.5 font-semibold tabular-nums text-charcoal">
                                            {{ $lowItem->formattedQty() }} {{ $lowItem->unit }}
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    <!-- 1:00 AM Physical Spot-Check Table -->
    <div class="mt-6 rounded-lg border border-sage bg-white p-5 shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h3 class="text-base font-semibold text-forest">1:00 AM Inventory Reconciliation & Spot-Check</h3>
                <p class="text-xs text-charcoal/60">Compare shift deductions & receivings against physical count</p>
            </div>

            <div class="flex items-center gap-3">
                <label class="inline-flex items-center gap-2 text-xs text-charcoal/80">
                    <input type="checkbox" wire:model="syncStockToCount" class="rounded border-sage text-forest focus:ring-pine">
                    <span>Sync `stock_qty` to physical count</span>
                </label>
                <button
                    type="button"
                    wire:click="saveSpotCheck"
                    class="rounded-lg bg-forest px-4 py-2 text-xs font-semibold text-white hover:bg-pine"
                >
                    Save Spot Check
                </button>
            </div>
        </div>

        <div class="mt-4 overflow-x-auto">
            <table class="min-w-full divide-y divide-sage text-xs">
                <thead class="bg-surface/80">
                    <tr>
                        <th class="px-3 py-2.5 text-left font-semibold">Item (Station)</th>
                        <th class="px-3 py-2.5 text-right font-semibold">Deducted</th>
                        <th class="px-3 py-2.5 text-right font-semibold">Void Restored</th>
                        <th class="px-3 py-2.5 text-right font-semibold">Received</th>
                        <th class="px-3 py-2.5 text-right font-semibold">Expected</th>
                        <th class="px-3 py-2.5 text-right font-semibold">Physical Count</th>
                        <th class="px-3 py-2.5 text-right font-semibold">Variance</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-sage">
                    @foreach ($report['inventory_rows'] as $row)
                        @php $inv = $row['item']; @endphp
                        <tr class="hover:bg-canvas/60">
                            <td class="px-3 py-2">
                                <span class="font-semibold text-charcoal">{{ $inv->name }}</span>
                                <span class="ml-1 text-[11px] text-charcoal/55">({{ $inv->station->label() }})</span>
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums text-red-700">{{ $row['deducted'] > 0 ? '−'.$row['deducted'] : '0' }}</td>
                            <td class="px-3 py-2 text-right tabular-nums text-selected">{{ $row['restored'] > 0 ? '+'.$row['restored'] : '0' }}</td>
                            <td class="px-3 py-2 text-right tabular-nums text-forest">{{ $row['received'] > 0 ? '+'.$row['received'] : '0' }}</td>
                            <td class="px-3 py-2 text-right font-semibold tabular-nums">{{ $inv->formattedQty() }} {{ $inv->unit }}</td>
                            <td class="px-3 py-2 text-right">
                                <input
                                    type="number"
                                    step="0.001"
                                    min="0"
                                    wire:model="spotCounts.{{ $inv->id }}"
                                    placeholder="{{ $inv->formattedQty() }}"
                                    class="w-24 rounded border-sage bg-canvas px-2 py-1 text-right text-xs tabular-nums focus:border-pine focus:ring-pine"
                                >
                            </td>
                            <td @class([
                                'px-3 py-2 text-right font-semibold tabular-nums',
                                'text-red-700' => $row['variance'] !== null && $row['variance'] < 0,
                                'text-selected' => $row['variance'] !== null && $row['variance'] >= 0,
                                'text-charcoal/40' => $row['variance'] === null,
                            ])>
                                {{ $row['variance'] === null ? '—' : (($row['variance'] > 0 ? '+' : '').$row['variance']) }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>
