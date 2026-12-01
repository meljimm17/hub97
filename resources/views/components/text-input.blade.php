@props(['disabled' => false])

<input @disabled($disabled) {{ $attributes->merge(['class' => 'rounded-lg border-sage bg-white text-charcoal placeholder:text-charcoal/40 focus:border-pine focus:ring-pine disabled:bg-surface']) }}>
