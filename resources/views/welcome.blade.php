<x-public-layout title="Billiards · Café · Restobar">
    <!-- FULL-BLEED IMMERSIVE HERO SECTION -->
    <section class="relative w-full overflow-hidden bg-charcoal">
        <div class="relative flex min-h-[600px] w-full items-center justify-center sm:min-h-[680px] lg:min-h-[760px]">
            <img
                src="{{ asset('images/hub97-hero.webp') }}"
                alt="Hub 97 Billiards, Café, and Restobar"
                class="animate-hub97-hero-zoom absolute inset-0 h-full w-full object-cover object-center"
            >
            <!-- Darker overlay for crisp text readability -->
            <div class="absolute inset-0 bg-gradient-to-b from-black/55 via-black/55 to-black/75"></div>

            <!-- Centered Brand Display & Action Buttons -->
            <div class="relative z-10 mx-auto flex max-w-3xl flex-col items-center px-4 pb-8 pt-16 text-center">
                
                <img
                    src="{{ asset('images/hub97-wordmark.png') }}"
                    alt="HUB97"
                    class="animate-hub97-fade-up animate-delay-100 h-auto w-64 select-none drop-shadow-[0_6px_24px_rgba(0,0,0,0.75)] sm:w-80 lg:w-96"
                >
                <p class="animate-hub97-fade-up animate-delay-200 mt-3 text-xs font-extrabold uppercase tracking-[0.26em] text-white/95 drop-shadow sm:text-sm">
                    BILLIARDS. DARTS. BOARDS. KTV. DINE.
                </p>

                <div class="animate-hub97-fade-up animate-delay-300 mt-8 flex flex-wrap items-center justify-center gap-3 sm:gap-4">
                    <a
                        href="{{ route('reserve') }}"
                        wire:navigate
                        class="inline-flex min-w-[180px] items-center justify-center rounded-lg bg-forest px-6 py-3.5 text-sm font-semibold text-white shadow-md transition hover:bg-pine focus:outline-none focus-visible:ring-2 focus-visible:ring-lime"
                    >
                        Reserve Table
                    </a>
                    <a
                        href="{{ route('my-reservations') }}"
                        wire:navigate
                        class="inline-flex min-w-[180px] items-center justify-center rounded-lg border-2 border-white/90 bg-transparent px-6 py-3.5 text-sm font-semibold text-white backdrop-blur-xs transition hover:bg-white/15 focus:outline-none focus-visible:ring-2 focus-visible:ring-white"
                    >
                        My Reservation
                    </a>
                </div>
            </div>
        </div>
    </section>

    <!-- ABOUT HUB 97 INTRODUCTION (clean rounded overlap into Butter Cream) -->
    <section class="animate-hub97-fade-up animate-delay-400 relative z-20 -mt-8 rounded-t-[28px] bg-canvas">
        <div class="mx-auto max-w-7xl px-4 pb-16 pt-12 sm:px-6 lg:px-8">
        <div class="grid items-center gap-10 lg:grid-cols-12">
            <div class="lg:col-span-6">
                <span class="text-xs font-semibold uppercase tracking-widest text-pine">Welcome to Hub 97</span>
                <h1 class="mt-2 text-3xl font-semibold tracking-tight text-forest sm:text-4xl">
                    Precision billiards, freshly cooked plates, and crafted drinks under one roof.
                </h1>
                <p class="mt-4 text-sm leading-relaxed text-charcoal/75 sm:text-base">
                    Open daily from 3:00 PM to 1:00 AM, Hub 97 brings together regulation billiard tables, private VIP rooms, specialty espresso, and full restobar dining with effortless online table reservations.
                </p>
                <div class="mt-6 flex flex-wrap gap-3">
                    <a href="{{ route('reserve') }}" wire:navigate class="rounded-lg bg-forest px-5 py-2.5 text-sm font-medium text-white transition hover:bg-pine">
                        Reserve Table
                    </a>
                    <a href="{{ route('about') }}" wire:navigate class="rounded-lg border border-sage bg-white px-5 py-2.5 text-sm font-medium text-charcoal transition hover:border-pine hover:text-forest">
                        Learn More About Us
                    </a>
                </div>
            </div>

            <div class="grid gap-4 sm:grid-cols-2 lg:col-span-6">
                <div class="rounded-lg border border-sage bg-surface p-6 transition duration-300 hover:-translate-y-0.5 hover:border-pine/50">
                    <div class="text-xs font-semibold uppercase tracking-wide text-pine">Standard Tables</div>
                    <div class="mt-1 text-lg font-semibold text-forest">Table 1 – Table 3</div>
                    <p class="mt-2 text-xs leading-relaxed text-charcoal/70">Tournament-grade felt and lighting for casual games and friendly matches.</p>
                    <div class="mt-4 text-xl font-bold tabular-nums text-charcoal">₱150.00 <span class="text-xs font-normal text-charcoal/60">/ hour</span></div>
                </div>

                <div class="rounded-lg border border-sage bg-surface p-6 transition duration-300 hover:-translate-y-0.5 hover:border-pine/50">
                    <div class="text-xs font-semibold uppercase tracking-wide text-pine">Private Lounge</div>
                    <div class="mt-1 text-lg font-semibold text-forest">VIP 1 – VIP 2</div>
                    <p class="mt-2 text-xs leading-relaxed text-charcoal/70">Spacious VIP rooms tailored for groups, celebrations, and uninterrupted play.</p>
                    <div class="mt-4 text-xl font-bold tabular-nums text-charcoal">₱250.00 <span class="text-xs font-normal text-charcoal/60">/ hour</span></div>
                </div>
            </div>
        </div>
        </div>
    </section>

    <!-- CAFÉ & RESTOBAR HIGHLIGHTS -->
    <section class="border-y border-sage bg-surface/60">
        <div class="mx-auto max-w-7xl px-4 py-16 sm:px-6 lg:px-8">
            <div class="max-w-2xl">
                <span class="text-xs font-semibold uppercase tracking-widest text-pine">Café & Restobar</span>
                <h2 class="mt-2 text-2xl font-semibold tracking-tight text-forest sm:text-3xl">Cooked fresh to your table tab.</h2>
                <p class="mt-2 text-sm text-charcoal/70">Order food and drinks straight to your billiard table or counter tab—settled in one clear itemized receipt.</p>
            </div>

            <div class="mt-8 grid gap-4 sm:grid-cols-3">
                <div class="rounded-lg border border-sage bg-white p-6 shadow-sm">
                    <div class="text-sm font-semibold text-forest">Signature Mains & Pulutan</div>
                    <p class="mt-2 text-xs leading-relaxed text-charcoal/70">Buttered Chicken, Chicken Wings, Meltique Steak, Sisig with Rice, Grilled Pork, Kinilaw, and sharing platters.</p>
                </div>
                <div class="rounded-lg border border-sage bg-white p-6 shadow-sm">
                    <div class="text-sm font-semibold text-forest">Specialty Coffee & Café</div>
                    <p class="mt-2 text-xs leading-relaxed text-charcoal/70">Double-shot espresso, Iced Spanish Latte, Caramel Frappes, fresh mango shakes, and chilled sodas.</p>
                </div>
                <div class="rounded-lg border border-sage bg-white p-6 shadow-sm">
                    <div class="text-sm font-semibold text-forest">Bar Pitchers & Spirits</div>
                    <p class="mt-2 text-xs leading-relaxed text-charcoal/70">Mojito pitchers, ice-cold Pale Pilsen, San Mig Light, Heineken, classic cocktails, and full bottles.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- FINAL CTA -->
    <section class="mx-auto max-w-7xl px-4 py-16 sm:px-6 lg:px-8">
        <div class="flex flex-col items-start justify-between gap-6 rounded-lg border border-sage bg-surface p-8 sm:flex-row sm:items-center">
            <div>
                <h2 class="text-xl font-semibold text-forest">Ready for a frame?</h2>
                <p class="mt-1 text-sm text-charcoal/70">Lock in your preferred table and hours online in four simple steps.</p>
            </div>
            <div class="flex flex-wrap gap-3">
                <a href="{{ route('reserve') }}" wire:navigate class="rounded-lg bg-forest px-5 py-2.5 text-sm font-semibold text-white transition hover:bg-pine">
                    Reserve Table
                </a>
                <a href="{{ route('my-reservations') }}" wire:navigate class="rounded-lg border border-sage bg-white px-5 py-2.5 text-sm font-semibold text-charcoal transition hover:border-pine hover:text-forest">
                    My Reservation
                </a>
            </div>
        </div>
    </section>
</x-public-layout>
