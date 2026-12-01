@props(['status'])

@if ($status)
    <div {{ $attributes->merge(['class' => 'rounded-lg border border-sage bg-surface px-3 py-2 text-sm font-medium text-forest']) }}>
        {{ $status }}
    </div>
@endif
