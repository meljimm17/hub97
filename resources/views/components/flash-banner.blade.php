@props(['message' => null, 'type' => 'success', 'dismiss' => null])

@if ($message)
    @php
        $styles = match ($type) {
            'warning' => 'border-amber bg-amber/25 text-charcoal',
            'error' => 'border-red-800 bg-red-700 text-white',
            default => 'border-selected bg-selected text-white',
        };
        $dot = match ($type) {
            'warning' => 'bg-amber',
            'error' => 'bg-white',
            default => 'bg-lime',
        };
        $dismissClass = $type === 'warning'
            ? 'text-charcoal/70 hover:text-charcoal'
            : 'text-white/80 hover:text-white';
    @endphp

    <div {{ $attributes->merge(['class' => "mb-5 flex items-center justify-between gap-4 rounded-lg border px-4 py-3 text-sm shadow-sm {$styles}"]) }}>
        <div class="flex items-center gap-2.5">
            <span class="inline-block h-2.5 w-2.5 shrink-0 rounded-full {{ $dot }}"></span>
            <span class="font-medium">{{ $message }}</span>
        </div>
        @if ($dismiss)
            <button type="button" wire:click="{{ $dismiss }}" class="shrink-0 text-xs font-semibold {{ $dismissClass }}">Dismiss</button>
        @else
            <button type="button" wire:click="$set('flashBanner', null)" class="shrink-0 text-xs font-semibold {{ $dismissClass }}">Dismiss</button>
        @endif
    </div>
@endif
