@props(['title', 'description' => null, 'phase' => null])

<div {{ $attributes->merge(['class' => 'rounded-lg border border-sage bg-surface p-6']) }}>
    <div class="flex items-start justify-between gap-3">
        <h3 class="font-medium text-charcoal">{{ $title }}</h3>
        @if ($phase)
            <span class="shrink-0 rounded-full border border-sage bg-canvas px-2.5 py-0.5 text-xs text-charcoal/60">{{ $phase }}</span>
        @endif
    </div>
    @if ($description)
        <p class="mt-2 text-sm leading-relaxed text-charcoal/60">{{ $description }}</p>
    @endif
    {{ $slot }}
</div>
