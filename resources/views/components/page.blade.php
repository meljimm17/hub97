@props(['title', 'subtitle' => null])

<div class="mx-auto max-w-7xl px-4 py-10 sm:px-6 lg:px-8">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-forest">{{ $title }}</h1>
            @if ($subtitle)
                <p class="mt-1 text-sm text-charcoal/60">{{ $subtitle }}</p>
            @endif
        </div>

        @isset($actions)
            <div class="flex items-center gap-2">{{ $actions }}</div>
        @endisset
    </div>

    <div class="mt-8">
        {{ $slot }}
    </div>
</div>
