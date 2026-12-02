@props(['title' => null])

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ $title ? $title.' · ' : '' }}{{ config('app.name', 'Hub 97') }}</title>

        <link rel="icon" href="/favicon.ico" sizes="any">

        @fonts
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="flex min-h-screen flex-col bg-canvas font-sans text-charcoal antialiased">
        @php $isHome = request()->routeIs('home'); @endphp

        <!-- Floating Public Navigation Bar (border-radius: 20px, white text over hero, adapts on scroll) -->
        <header id="public-header" class="fixed inset-x-0 top-4 z-50 px-4 sm:px-6 lg:px-8">
            <div
                id="public-nav-shell"
                @class([
                    'mx-auto max-w-7xl rounded-[20px] border backdrop-blur-md transition-colors duration-300',
                    'border-white/25 bg-black/45 text-white shadow-lg' => $isHome,
                    'border-sage bg-canvas/95 text-charcoal shadow-sm' => ! $isHome,
                ])
            >
                <div class="flex h-16 items-center justify-between gap-4 px-4 sm:px-6">
                    <a href="{{ route('home') }}" wire:navigate class="flex items-center gap-2.5">
                        <x-application-logo class="h-9 w-9 rounded-full shadow-sm ring-1 ring-white/20" />
                        <div class="leading-tight">
                            <span
                                id="public-brand-title"
                                @class([
                                    'block text-base font-semibold tracking-tight transition-colors',
                                    'text-white' => $isHome,
                                    'text-forest' => ! $isHome,
                                ])
                            >Hub 97</span>
                            <span
                                id="public-brand-sub"
                                @class([
                                    'block text-[11px] font-medium transition-colors',
                                    'text-white/80' => $isHome,
                                    'text-charcoal/55' => ! $isHome,
                                ])
                            >Billiards · Café · Restobar</span>
                        </div>
                    </a>

                    <!-- Desktop Navigation -->
                    <nav class="hidden items-center gap-1 md:flex">
                        @php
                            $navItems = [
                                ['label' => 'Home', 'route' => 'home', 'active' => 'home'],
                                ['label' => 'About Us', 'route' => 'about', 'active' => 'about'],
                                ['label' => 'My Reservation', 'route' => 'my-reservations', 'active' => 'my-reservations'],
                                ['label' => 'Terms and Conditions', 'route' => 'terms', 'active' => 'terms'],
                            ];
                        @endphp

                        @foreach ($navItems as $item)
                            @php $isActive = request()->routeIs($item['active']); @endphp
                            <a
                                href="{{ route($item['route']) }}"
                                wire:navigate.hover
                                data-nav-link
                                data-active="{{ $isActive ? '1' : '0' }}"
                                @class([
                                    'rounded-xl px-3 py-2 text-sm font-medium transition',
                                    'bg-white/20 text-white font-semibold' => $isHome && $isActive,
                                    'text-white/90 hover:bg-white/15 hover:text-white' => $isHome && ! $isActive,
                                    'bg-surface text-forest font-semibold' => ! $isHome && $isActive,
                                    'text-charcoal/75 hover:bg-surface/70 hover:text-forest' => ! $isHome && ! $isActive,
                                ])
                            >
                                {{ $item['label'] }}
                            </a>
                        @endforeach

                        <div id="public-nav-divider" @class(['mx-2 h-5 w-px transition-colors', 'bg-white/25' => $isHome, 'bg-sage' => ! $isHome])></div>

                        @auth
                            <a
                                href="{{ auth()->user()->homeUrl() }}"
                                class="rounded-xl border border-white/20 bg-forest px-4 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-pine"
                            >
                                Dashboard
                            </a>
                        @else
                            <a
                                href="{{ route('login') }}"
                                class="rounded-xl border border-white/20 bg-forest px-4 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-pine"
                            >
                                Login
                            </a>
                        @endauth
                    </nav>

                    <!-- Mobile Hamburger -->
                    <button
                        type="button"
                        id="public-mobile-toggle"
                        @class([
                            'inline-flex items-center justify-center rounded-xl border p-2 transition md:hidden',
                            'border-white/25 bg-white/10 text-white hover:bg-white/20' => $isHome,
                            'border-sage bg-white text-charcoal/80 hover:border-pine hover:text-forest' => ! $isHome,
                        ])
                        aria-label="Toggle navigation"
                    >
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M4 6h16M4 12h16M4 18h16" />
                        </svg>
                    </button>
                </div>

                <!-- Mobile Menu -->
                <div
                    id="public-mobile-menu"
                    @class([
                        'hidden rounded-b-[20px] border-t px-4 py-4 backdrop-blur-md md:hidden',
                        'border-white/15 bg-charcoal/95 text-white' => $isHome,
                        'border-sage bg-canvas/95 text-charcoal' => ! $isHome,
                    ])
                >
                    <div class="space-y-1">
                        <a href="{{ route('home') }}" wire:navigate class="block rounded-lg px-3 py-2.5 text-sm font-medium hover:bg-white/10">Home</a>
                        <a href="{{ route('about') }}" wire:navigate class="block rounded-lg px-3 py-2.5 text-sm font-medium hover:bg-white/10">About Us</a>
                        <a href="{{ route('reserve') }}" wire:navigate class="block rounded-lg px-3 py-2.5 text-sm font-medium hover:bg-white/10">Reserve Table</a>
                        <a href="{{ route('my-reservations') }}" wire:navigate class="block rounded-lg px-3 py-2.5 text-sm font-medium hover:bg-white/10">My Reservation</a>
                        <a href="{{ route('terms') }}" wire:navigate class="block rounded-lg px-3 py-2.5 text-sm font-medium hover:bg-white/10">Terms and Conditions</a>
                    </div>
                    <div @class(['mt-3 border-t pt-3', 'border-white/15' => $isHome, 'border-sage' => ! $isHome])>
                        @auth
                            <a href="{{ auth()->user()->homeUrl() }}" class="block w-full rounded-lg bg-forest px-4 py-2.5 text-center text-sm font-medium text-white">Dashboard</a>
                        @else
                            <a href="{{ route('login') }}" class="block w-full rounded-lg bg-forest px-4 py-2.5 text-center text-sm font-medium text-white">Login</a>
                        @endauth
                    </div>
                </div>
            </div>
        </header>

        <script>
            (function () {
                const toggle = document.getElementById('public-mobile-toggle');
                const menu = document.getElementById('public-mobile-menu');
                if (toggle && menu) {
                    toggle.addEventListener('click', () => menu.classList.toggle('hidden'));
                }

                @if ($isHome)
                const shell = document.getElementById('public-nav-shell');
                const title = document.getElementById('public-brand-title');
                const sub = document.getElementById('public-brand-sub');
                const divider = document.getElementById('public-nav-divider');
                const links = document.querySelectorAll('[data-nav-link]');

                const syncNavTheme = () => {
                    const scrolled = window.scrollY > 420;
                    if (!shell) return;
                    if (scrolled) {
                        shell.className = 'mx-auto max-w-7xl rounded-[20px] border border-sage bg-canvas/95 text-charcoal shadow-sm backdrop-blur-md transition-colors duration-300';
                        if (title) title.className = 'block text-base font-semibold tracking-tight text-forest transition-colors';
                        if (sub) sub.className = 'block text-[11px] font-medium text-charcoal/55 transition-colors';
                        if (divider) divider.className = 'mx-2 h-5 w-px bg-sage transition-colors';
                        links.forEach((el) => {
                            const active = el.dataset.active === '1';
                            el.className = active
                                ? 'rounded-xl px-3 py-2 text-sm font-semibold bg-surface text-forest transition'
                                : 'rounded-xl px-3 py-2 text-sm font-medium text-charcoal/75 hover:bg-surface/70 hover:text-forest transition';
                        });
                    } else {
                        shell.className = 'mx-auto max-w-7xl rounded-[20px] border border-white/25 bg-black/45 text-white shadow-lg backdrop-blur-md transition-colors duration-300';
                        if (title) title.className = 'block text-base font-semibold tracking-tight text-white transition-colors';
                        if (sub) sub.className = 'block text-[11px] font-medium text-white/80 transition-colors';
                        if (divider) divider.className = 'mx-2 h-5 w-px bg-white/25 transition-colors';
                        links.forEach((el) => {
                            const active = el.dataset.active === '1';
                            el.className = active
                                ? 'rounded-xl px-3 py-2 text-sm font-semibold bg-white/20 text-white transition'
                                : 'rounded-xl px-3 py-2 text-sm font-medium text-white/90 hover:bg-white/15 hover:text-white transition';
                        });
                    }
                };
                window.addEventListener('scroll', syncNavTheme, { passive: true });
                @endif
            })();
        </script>

        <main @class(['flex-1', 'pt-24' => ! request()->routeIs('home')])>
            {{ $slot }}
        </main>

        <!-- Professional Footer -->
        <footer class="border-t border-sage bg-surface/60">
            <div class="mx-auto max-w-7xl px-4 py-10 sm:px-6 lg:px-8">
                <div class="grid gap-8 sm:grid-cols-2 lg:grid-cols-4">
                    <div class="lg:col-span-2">
                        <div class="flex items-center gap-2.5">
                            <x-application-logo class="h-8 w-8 rounded-full" />
                            <span class="text-base font-semibold text-forest">Hub 97</span>
                        </div>
                        <p class="mt-3 max-w-md text-xs leading-relaxed text-charcoal/70">
                            Modern billiards hall, café, and restobar offering regulation tables, VIP rooms, specialty coffee, comfort dishes, and bar drinks.
                        </p>
                    </div>

                    <div>
                        <div class="text-xs font-semibold uppercase tracking-wide text-forest">Navigation</div>
                        <ul class="mt-3 space-y-2 text-xs text-charcoal/75">
                            <li><a href="{{ route('home') }}" wire:navigate class="hover:text-forest">Home</a></li>
                            <li><a href="{{ route('about') }}" wire:navigate class="hover:text-forest">About Us</a></li>
                            <li><a href="{{ route('reserve') }}" wire:navigate class="hover:text-forest">Reserve Table</a></li>
                            <li><a href="{{ route('my-reservations') }}" wire:navigate class="hover:text-forest">My Reservation</a></li>
                            <li><a href="{{ route('terms') }}" wire:navigate class="hover:text-forest">Terms and Conditions</a></li>
                        </ul>
                    </div>

                    <div>
                        <div class="text-xs font-semibold uppercase tracking-wide text-forest">Hours & Operations</div>
                        <ul class="mt-3 space-y-2 text-xs text-charcoal/75">
                            <li>Open Daily: 3:00 PM – 1:00 AM</li>
                            <li>3 Standard Tables · 2 VIP Rooms</li>
                            <li><a href="{{ route('login') }}" class="font-medium text-forest hover:underline">Staff Portal Login</a></li>
                        </ul>
                    </div>
                </div>

                <div class="mt-8 border-t border-sage pt-5 text-xs text-charcoal/55">
                    © {{ date('Y') }} Hub 97 Billiards · Café · Restobar. All rights reserved.
                </div>
            </div>
        </footer>
    </body>
</html>
