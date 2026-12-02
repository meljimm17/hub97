<x-public-layout title="About Us">
    <section class="mx-auto max-w-5xl px-4 py-14 sm:px-6 lg:px-8">
        <div class="max-w-2xl">
            <span class="text-xs font-semibold uppercase tracking-widest text-pine">About Us</span>
            <h1 class="mt-2 text-3xl font-semibold tracking-tight text-forest sm:text-4xl">Hub 97 Billiards, Café & Restobar</h1>
            <p class="mt-4 text-base leading-relaxed text-charcoal/75">
                Built as a modern gathering space for cue sports, great coffee, and unhurried dining, Hub 97 pairs well-maintained billiard tables with a full kitchen and bar—open daily from 3:00 PM to 1:00 AM.
            </p>
        </div>

        <div class="mt-10 overflow-hidden rounded-lg border border-sage bg-white shadow-sm">
            <img src="{{ asset('images/hub97-hero.jpg') }}" alt="Inside Hub 97 Billiards Hall" class="h-72 w-full object-cover sm:h-96">
        </div>

        <div class="mt-12 grid gap-8 md:grid-cols-2">
            <div class="rounded-lg border border-sage bg-surface p-6">
                <h2 class="text-lg font-semibold text-forest">The Billiards Floor</h2>
                <p class="mt-2 text-sm leading-relaxed text-charcoal/75">
                    We operate five dedicated tables: three Standard tables (`Table 1`, `Table 2`, `Table 3`) at ₱150.00/hour and two private VIP Rooms (`VIP 1`, `VIP 2`) at ₱250.00/hour. Whether you reserve online or walk in, every session is tracked transparently to the minute.
                </p>
            </div>

            <div class="rounded-lg border border-sage bg-surface p-6">
                <h2 class="text-lg font-semibold text-forest">Kitchen & Bar Experience</h2>
                <p class="mt-2 text-sm leading-relaxed text-charcoal/75">
                    From sizzling Sisig, Buttered Chicken, and Meltique Steak to Spanish Lattes and chilled bar pitchers, our kitchen and bar serve straight to your table tab—or to your own counter tab if you are stopping by just to dine.
                </p>
            </div>
        </div>

        <div class="mt-10 flex flex-wrap items-center justify-between gap-4 rounded-lg border border-sage bg-white p-6 shadow-sm">
            <div>
                <h3 class="text-base font-semibold text-forest">Plan your visit</h3>
                <p class="mt-1 text-xs text-charcoal/65">Check real-time table availability and reserve your slot online.</p>
            </div>
            <a href="{{ route('reserve') }}" wire:navigate class="rounded-lg bg-forest px-5 py-2.5 text-sm font-semibold text-white transition hover:bg-pine">
                Reserve Table
            </a>
        </div>
    </section>
</x-public-layout>
