<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <title>{{ config('app.name', 'Hub 97') }} · Billiards · Café · Bar</title>

        <link rel="icon" href="/favicon.ico" sizes="any">

        @fonts
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="min-h-screen bg-canvas font-sans text-charcoal antialiased">
        <header class="border-b border-sage">
            <div class="mx-auto flex h-16 max-w-6xl items-center justify-between px-4 sm:px-6">
                <a href="/" class="flex items-center gap-2.5">
                    <x-application-logo class="h-8 w-8" />
                    <span class="font-semibold tracking-tight text-forest">Hub 97</span>
                </a>

                @auth
                    <a href="{{ auth()->user()->homeUrl() }}" class="rounded-lg bg-forest px-4 py-2 text-sm font-medium text-white transition hover:bg-pine">Open workspace</a>
                @else
                    <a href="{{ route('login') }}" class="rounded-lg border border-sage px-4 py-2 text-sm font-medium transition hover:border-pine hover:text-forest">Staff sign in</a>
                @endauth
            </div>
        </header>

        <main class="mx-auto max-w-6xl px-4 py-20 sm:px-6">
            <div class="max-w-2xl">
                <p class="text-sm font-medium text-pine">Billiards · Café · Bar</p>
                <h1 class="mt-3 text-4xl font-semibold tracking-tight text-forest sm:text-5xl">Reserve your table at Hub 97.</h1>
                <p class="mt-5 text-lg leading-relaxed text-charcoal/70">
                    Three Standard tables and two VIP Rooms, open daily from 3:00 PM to 1:00 AM.
                    Online Reservations are opening soon.
                </p>
            </div>

            <div class="mt-14 grid gap-4 sm:grid-cols-2">
                <div class="rounded-lg border border-sage bg-surface p-6">
                    <div class="text-sm text-charcoal/60">Table 1 – Table 3 · Standard</div>
                    <div class="mt-2 text-2xl font-semibold tabular-nums">₱150<span class="text-base font-normal text-charcoal/60"> / hour</span></div>
                </div>
                <div class="rounded-lg border border-sage bg-surface p-6">
                    <div class="text-sm text-charcoal/60">VIP 1 – VIP 2 · VIP Room</div>
                    <div class="mt-2 text-2xl font-semibold tabular-nums">₱250<span class="text-base font-normal text-charcoal/60"> / hour</span></div>
                </div>
            </div>
        </main>

        <footer class="border-t border-sage">
            <div class="mx-auto max-w-6xl px-4 py-6 text-xs text-charcoal/50 sm:px-6">© {{ date('Y') }} Hub 97</div>
        </footer>
    </body>
</html>
