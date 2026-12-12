@props(['name' => '', 'type' => null])

@php
    $key = strtolower((string) ($type ?: $name));
    $icon = match (true) {
        $key === 'all' => 'all',
        $key === 'bucket' => 'bucket',
        $key === 'kitchen' => 'food',
        $key === 'bar' => 'drink',
        str_contains($key, 'coffee') => 'coffee',
        str_contains($key, 'one shot') => 'shot',
        str_contains($key, 'whisky') || str_contains($key, 'scotch') || str_contains($key, 'bourbon') => 'bottle',
        str_contains($key, 'alcohol') || str_contains($key, 'bar') => 'drink',
        str_contains($key, 'vegetable') => 'veg',
        str_contains($key, 'soup') => 'soup',
        str_contains($key, 'fish') => 'fish',
        str_contains($key, 'value') || str_contains($key, 'pulutan') => 'meal',
        default => 'food',
    };
@endphp

@if ($icon === 'all')
    <svg {{ $attributes->merge(['class' => 'h-3.5 w-3.5 shrink-0', 'fill' => 'none', 'stroke' => 'currentColor', 'stroke-width' => '1.8', 'viewBox' => '0 0 24 24']) }}><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16" /></svg>
@elseif ($icon === 'bucket')
    <svg {{ $attributes->merge(['class' => 'h-3.5 w-3.5 shrink-0', 'fill' => 'none', 'stroke' => 'currentColor', 'stroke-width' => '1.8', 'viewBox' => '0 0 24 24']) }}><path stroke-linecap="round" stroke-linejoin="round" d="M5 9h14l-1.5 10a1 1 0 01-1 .85H7.5a1 1 0 01-1-.85L5 9zm2 0a5 5 0 0110 0" /></svg>
@elseif ($icon === 'coffee')
    <svg {{ $attributes->merge(['class' => 'h-3.5 w-3.5 shrink-0', 'fill' => 'none', 'stroke' => 'currentColor', 'stroke-width' => '1.8', 'viewBox' => '0 0 24 24']) }}><path stroke-linecap="round" stroke-linejoin="round" d="M4 10h12v5a5 5 0 01-5 5H9a5 5 0 01-5-5v-5zm12 1h2a2 2 0 010 4h-2" /></svg>
@elseif ($icon === 'shot')
    <svg {{ $attributes->merge(['class' => 'h-3.5 w-3.5 shrink-0', 'fill' => 'none', 'stroke' => 'currentColor', 'stroke-width' => '1.8', 'viewBox' => '0 0 24 24']) }}><path stroke-linecap="round" stroke-linejoin="round" d="M7 5h10l-1.5 14h-7L7 5zm1.5 5h7" /></svg>
@elseif ($icon === 'bottle')
    <svg {{ $attributes->merge(['class' => 'h-3.5 w-3.5 shrink-0', 'fill' => 'none', 'stroke' => 'currentColor', 'stroke-width' => '1.8', 'viewBox' => '0 0 24 24']) }}><path stroke-linecap="round" stroke-linejoin="round" d="M10 3h4v3l2 3v11a1 1 0 01-1 1H9a1 1 0 01-1-1V9l2-3V3z" /></svg>
@elseif ($icon === 'drink')
    <svg {{ $attributes->merge(['class' => 'h-3.5 w-3.5 shrink-0', 'fill' => 'none', 'stroke' => 'currentColor', 'stroke-width' => '1.8', 'viewBox' => '0 0 24 24']) }}><path stroke-linecap="round" stroke-linejoin="round" d="M6 5h10v11a3 3 0 01-3 3H9a3 3 0 01-3-3V5zm10 3h2a2 2 0 012 2v3a2 2 0 01-2 2h-2" /></svg>
@elseif ($icon === 'veg')
    <svg {{ $attributes->merge(['class' => 'h-3.5 w-3.5 shrink-0', 'fill' => 'none', 'stroke' => 'currentColor', 'stroke-width' => '1.8', 'viewBox' => '0 0 24 24']) }}><path stroke-linecap="round" stroke-linejoin="round" d="M5 19c7 0 13-6 14-14-8 1-14 7-14 14zm0 0l7-7" /></svg>
@elseif ($icon === 'soup')
    <svg {{ $attributes->merge(['class' => 'h-3.5 w-3.5 shrink-0', 'fill' => 'none', 'stroke' => 'currentColor', 'stroke-width' => '1.8', 'viewBox' => '0 0 24 24']) }}><path stroke-linecap="round" stroke-linejoin="round" d="M4 12h16a8 8 0 01-16 0z" /></svg>
@elseif ($icon === 'fish')
    <svg {{ $attributes->merge(['class' => 'h-3.5 w-3.5 shrink-0', 'fill' => 'none', 'stroke' => 'currentColor', 'stroke-width' => '1.8', 'viewBox' => '0 0 24 24']) }}><path stroke-linecap="round" stroke-linejoin="round" d="M3 12c3.5-4 8.5-5 13-2l5-3v10l-5-3c-4.5 3-9.5 2-13-2z" /></svg>
@elseif ($icon === 'meal')
    <svg {{ $attributes->merge(['class' => 'h-3.5 w-3.5 shrink-0', 'fill' => 'none', 'stroke' => 'currentColor', 'stroke-width' => '1.8', 'viewBox' => '0 0 24 24']) }}><path stroke-linecap="round" stroke-linejoin="round" d="M4 7h16v10a2 2 0 01-2 2H6a2 2 0 01-2-2V7zm8 0v12M4 13h8" /></svg>
@else
    <svg {{ $attributes->merge(['class' => 'h-3.5 w-3.5 shrink-0', 'fill' => 'none', 'stroke' => 'currentColor', 'stroke-width' => '1.8', 'viewBox' => '0 0 24 24']) }}><path stroke-linecap="round" stroke-linejoin="round" d="M8 4v7a2 2 0 002 2h0v7m-2-9V4m4 0v7m4-7v16m0-9h2a2 2 0 002-2V4" /></svg>
@endif
