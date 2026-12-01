@props(['active'])

@php
$classes = ($active ?? false)
            ? 'inline-flex items-center rounded-lg bg-forest px-3 py-2 text-sm font-medium text-white transition'
            : 'inline-flex items-center rounded-lg px-3 py-2 text-sm font-medium text-charcoal/70 transition hover:bg-surface hover:text-forest';
@endphp

<a {{ $attributes->merge(['class' => $classes]) }}>
    {{ $slot }}
</a>
