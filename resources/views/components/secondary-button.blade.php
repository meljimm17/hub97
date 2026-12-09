<button {{ $attributes->merge(['type' => 'button', 'class' => 'touch-manipulation inline-flex cursor-pointer items-center justify-center gap-2 rounded-lg border border-sage bg-white px-4 py-2.5 text-sm font-medium text-charcoal transition hover:border-pine hover:text-forest focus:outline-none focus-visible:ring-2 focus-visible:ring-pine focus-visible:ring-offset-2 focus-visible:ring-offset-canvas disabled:opacity-50']) }}>
    {{ $slot }}
</button>
