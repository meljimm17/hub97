<?php

use App\Enums\OrderStatus;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\StockMovement;
use Livewire\Volt\Component;

new class extends Component
{
    public function boot(): void
    {
        abort_unless(auth()->user()?->hasRole('owner'), 403);
    }

    public string $tab = 'admin';

    public string $search = '';

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $term = trim($this->search);

        $auditLogs = AuditLog::query()
            ->with('user')
            ->when($term !== '', function ($q) use ($term) {
                $q->where('description', 'like', "%{$term}%")
                    ->orWhere('module', 'like', "%{$term}%")
                    ->orWhere('action', 'like', "%{$term}%");
            })
            ->latest('id')
            ->limit(50)
            ->get();

        $stockMovements = StockMovement::query()
            ->with(['inventoryItem', 'user'])
            ->when($term !== '', function ($q) use ($term) {
                $q->where('notes', 'like', "%{$term}%")
                    ->orWhereHas('inventoryItem', fn ($iq) => $iq->where('name', 'like', "%{$term}%"));
            })
            ->latest('id')
            ->limit(50)
            ->get();

        $voidedOrders = Order::query()
            ->with(['tab', 'voider', 'items'])
            ->where('status', OrderStatus::Void->value)
            ->latest('voided_at')
            ->limit(30)
            ->get();

        return [
            'auditLogs' => $auditLogs,
            'stockMovements' => $stockMovements,
            'voidedOrders' => $voidedOrders,
        ];
    }
}; ?>

<div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-lg font-semibold tracking-tight text-forest">Audit Logs & Operational Trail</h1>
            <p class="text-xs text-charcoal/60">Track all administrative changes, stock movements, and voided POS rounds</p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @foreach (['admin' => 'Admin & System Logs', 'stock' => 'Stock Ledger', 'voids' => 'Voided Orders'] as $k => $lbl)
                <button
                    type="button"
                    wire:click="$set('tab', '{{ $k }}')"
                    @class([
                        'rounded-lg px-3.5 py-2 text-xs font-semibold transition',
                        'bg-forest text-white shadow-sm' => $tab === $k,
                        'border border-sage bg-white text-charcoal hover:border-pine' => $tab !== $k,
                    ])
                >{{ $lbl }}</button>
            @endforeach

            <input
                type="search"
                wire:model.live.debounce.250ms="search"
                placeholder="Search logs..."
                class="rounded-lg border-sage bg-white px-3 py-1.5 text-xs text-charcoal placeholder:text-charcoal/40 focus:border-pine focus:ring-pine"
            >
        </div>
    </div>

    @if ($tab === 'admin')
        <div class="mt-5 overflow-hidden rounded-lg border border-sage bg-white shadow-sm">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-sage text-xs">
                    <thead class="bg-surface/80">
                        <tr>
                            <th class="px-4 py-3 text-left font-semibold">Timestamp</th>
                            <th class="px-3 py-3 text-left font-semibold">Staff</th>
                            <th class="px-3 py-3 text-left font-semibold">Module</th>
                            <th class="px-3 py-3 text-left font-semibold">Action</th>
                            <th class="px-4 py-3 text-left font-semibold">Description</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-sage">
                        @forelse ($auditLogs as $log)
                            <tr class="hover:bg-canvas/60">
                                <td class="whitespace-nowrap px-4 py-2.5 tabular-nums text-charcoal/65">{{ $log->created_at->format('M j, Y g:i A') }}</td>
                                <td class="px-3 py-2.5 font-medium text-charcoal">{{ $log->user?->name ?? 'System' }}</td>
                                <td class="px-3 py-2.5">
                                    <span class="rounded border border-sage bg-surface px-2 py-0.5 text-[11px] font-medium">{{ $log->module }}</span>
                                </td>
                                <td class="px-3 py-2.5 font-mono text-[11px] text-pine">{{ $log->action }}</td>
                                <td class="px-4 py-2.5 text-charcoal">{{ $log->description }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-4 py-10 text-center text-charcoal/55">No administrative audit events recorded yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @elseif ($tab === 'stock')
        <div class="mt-5 overflow-hidden rounded-lg border border-sage bg-white shadow-sm">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-sage text-xs">
                    <thead class="bg-surface/80">
                        <tr>
                            <th class="px-4 py-3 text-left font-semibold">Timestamp</th>
                            <th class="px-3 py-3 text-left font-semibold">Item</th>
                            <th class="px-3 py-3 text-left font-semibold">Type</th>
                            <th class="px-3 py-3 text-right font-semibold">Delta</th>
                            <th class="px-3 py-3 text-right font-semibold">Balance After</th>
                            <th class="px-4 py-3 text-left font-semibold">Staff / Notes</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-sage">
                        @foreach ($stockMovements as $mov)
                            <tr class="hover:bg-canvas/60">
                                <td class="whitespace-nowrap px-4 py-2.5 tabular-nums text-charcoal/65">{{ $mov->created_at->format('M j, g:i A') }}</td>
                                <td class="px-3 py-2.5 font-semibold text-charcoal">{{ $mov->inventoryItem?->name }}</td>
                                <td class="px-3 py-2.5">{{ $mov->type->label() }}</td>
                                <td @class(['px-3 py-2.5 text-right font-semibold tabular-nums', 'text-red-700' => (float) $mov->quantity < 0, 'text-selected' => (float) $mov->quantity >= 0])>
                                    {{ (float) $mov->quantity > 0 ? '+' : '' }}{{ rtrim(rtrim(number_format((float) $mov->quantity, 3, '.', ','), '0'), '.') }}
                                </td>
                                <td class="px-3 py-2.5 text-right tabular-nums">{{ rtrim(rtrim(number_format((float) $mov->balance_after, 3, '.', ','), '0'), '.') }}</td>
                                <td class="px-4 py-2.5 text-charcoal/70">{{ $mov->user?->name ?? 'System' }} — {{ $mov->notes }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @else
        <div class="mt-5 overflow-hidden rounded-lg border border-sage bg-white shadow-sm">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-sage text-xs">
                    <thead class="bg-surface/80">
                        <tr>
                            <th class="px-4 py-3 text-left font-semibold">Voided At</th>
                            <th class="px-3 py-3 text-left font-semibold">Tab / Round</th>
                            <th class="px-3 py-3 text-left font-semibold">Voided By</th>
                            <th class="px-3 py-3 text-left font-semibold">Reason</th>
                            <th class="px-4 py-3 text-left font-semibold">Items</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-sage">
                        @forelse ($voidedOrders as $vo)
                            <tr>
                                <td class="whitespace-nowrap px-4 py-2.5 tabular-nums text-charcoal/65">{{ $vo->voided_at?->format('M j, g:i A') }}</td>
                                <td class="px-3 py-2.5 font-semibold text-charcoal">{{ $vo->tab?->customer_name }} (R#{{ $vo->round_no }})</td>
                                <td class="px-3 py-2.5">{{ $vo->voider?->name ?? 'Staff' }}</td>
                                <td class="px-3 py-2.5 text-red-700">{{ $vo->void_reason }}</td>
                                <td class="px-4 py-2.5 text-charcoal/75">
                                    {{ $vo->items->map(fn ($i) => "{$i->quantity}x {$i->name}")->implode(', ') }}
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-4 py-10 text-center text-charcoal/55">No voided orders recorded.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>
