@props(['active'])

@php
$classes = ($active ?? false)
            ? 'block w-full rounded-lg bg-forest px-3 py-2 text-start text-base font-medium text-white transition'
            : 'block w-full rounded-lg px-3 py-2 text-start text-base font-medium text-charcoal/70 transition hover:bg-surface hover:text-forest';
@endphp

<a {{ $attributes->merge(['class' => $classes]) }}>
    {{ $slot }}
</a>
