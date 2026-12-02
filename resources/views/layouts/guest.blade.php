<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ config('app.name', 'Hub 97') }}</title>

        <link rel="icon" href="/favicon.ico" sizes="any">

        @fonts
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="min-h-screen bg-canvas font-sans text-charcoal antialiased">
        <div class="grid min-h-screen w-full md:grid-cols-12">
            <!-- Left Visual Panel (Full-Bleed Homepage Hero Background + HUB97 Wordmark) -->
            <div class="relative flex min-h-[240px] flex-col justify-between overflow-hidden bg-charcoal p-7 text-white md:col-span-6 md:min-h-screen md:p-10 lg:col-span-7">
                <img
                    src="{{ asset('images/hub97-hero.webp') }}"
                    alt="Hub 97 Billiards, Café, and Restobar"
                    class="absolute inset-0 h-full w-full object-cover object-center"
                >
                <div class="absolute inset-0 bg-gradient-to-b from-black/55 via-black/45 to-black/80"></div>

                <div class="relative z-10 flex items-center justify-between">
                    <a href="{{ route('home') }}" wire:navigate class="inline-flex items-center gap-2 rounded-full border border-white/25 bg-black/35 px-3.5 py-1.5 text-xs font-medium text-white backdrop-blur-xs transition hover:bg-white/15">
                        ← Back to Home
                    </a>
                </div>

                <div class="relative z-10 my-auto py-8 text-center md:text-left">
                    <img
                        src="{{ asset('images/hub97-wordmark.png') }}"
                        alt="HUB97"
                        class="mx-auto h-auto w-52 select-none drop-shadow-[0_6px_20px_rgba(0,0,0,0.75)] md:mx-0 md:w-64 lg:w-72"
                    >
                    <p class="mt-2.5 text-xs font-bold uppercase tracking-[0.24em] text-white/95 sm:text-sm">
                        BILLIARDS. DARTS. BOARDS. KTV. DINE.
                    </p>
                    <p class="mt-3 hidden max-w-md text-xs leading-relaxed text-white/80 md:block sm:text-sm">
                        Unified floor timers, F&amp;B POS, kitchen display, inventory tracking, and online table reservations.
                    </p>
                </div>

                <div class="relative z-10 flex items-center gap-2 text-xs font-medium text-white/85">
                    <span class="inline-block h-2 w-2 rounded-full bg-lime"></span>
                    <span>Open daily · 3:00 PM – 1:00 AM</span>
                </div>
            </div>

            <!-- Right Form Panel (Full Height Butter Cream) -->
            <div class="flex flex-col justify-center bg-canvas px-6 py-10 sm:px-10 md:col-span-6 lg:col-span-5 lg:px-14">
                <div class="mx-auto w-full max-w-md">
                    <div class="mb-7 flex items-center gap-2.5">
                        <x-application-logo class="h-10 w-10 rounded-full shadow-sm" />
                        <div class="leading-tight">
                            <div class="text-base font-semibold tracking-tight text-forest">Hub 97</div>
                            <div class="text-[11px] text-charcoal/55">Staff Operations Portal</div>
                        </div>
                    </div>

                    {{ $slot }}
                </div>
            </div>
        </div>
    </body>
</html>
