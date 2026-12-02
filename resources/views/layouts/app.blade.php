<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ isset($title) ? $title.' · ' : '' }}{{ config('app.name', 'Hub 97') }}</title>

        <link rel="icon" href="/favicon.ico" sizes="any">

        @fonts
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="min-h-screen bg-canvas font-sans text-charcoal antialiased">
        <div x-data="{ sidebarOpen: false }" class="flex min-h-screen">
            <livewire:layout.navigation :page-title="$title ?? 'Workspace'" />

            <div class="flex min-w-0 flex-1 flex-col lg:pl-64">
                <!-- Top Utility Bar -->
                <header class="no-print sticky top-0 z-30 flex h-16 items-center justify-between gap-4 border-b border-sage bg-canvas/95 px-4 backdrop-blur sm:px-6 lg:px-8">
                    <div class="flex items-center gap-3">
                        <button
                            type="button"
                            @click="sidebarOpen = true"
                            class="inline-flex items-center justify-center rounded-lg border border-sage bg-white p-2 text-charcoal/80 transition hover:border-pine hover:text-forest lg:hidden"
                            aria-label="Open sidebar"
                        >
                            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M4 6h16M4 12h16M4 18h16" />
                            </svg>
                        </button>

                        <div class="min-w-0">
                            <div class="truncate text-sm font-semibold text-forest sm:text-base">{{ $title ?? 'Hub 97 Workspace' }}</div>
                            @isset($subtitle)
                                <div class="truncate text-[11px] text-charcoal/60">{{ $subtitle }}</div>
                            @endisset
                        </div>
                    </div>

                    <div class="flex items-center gap-3">
                        <div class="hidden items-center gap-2 rounded-lg border border-sage bg-surface/80 px-3 py-1.5 text-xs text-charcoal/80 sm:flex">
                            <span class="inline-block h-2 w-2 rounded-full bg-selected"></span>
                            <span class="font-semibold text-forest">Shift</span>
                            <span class="font-medium tabular-nums">{{ \App\Support\Shift::today()->format('D, M j, Y') }}</span>
                            <span class="hidden text-charcoal/35 md:inline">|</span>
                            <span class="hidden tabular-nums text-charcoal/65 md:inline">3:00 PM – 1:00 AM</span>
                        </div>

                        <a href="{{ route('profile') }}" wire:navigate class="flex items-center gap-2 rounded-lg border border-sage bg-white px-2.5 py-1.5 text-xs shadow-sm transition hover:border-pine">
                            <span class="flex h-6 w-6 items-center justify-center rounded-full bg-forest text-[11px] font-semibold text-white">{{ auth()->user()->initials() }}</span>
                            <span class="hidden font-medium text-charcoal sm:inline">{{ auth()->user()->name }}</span>
                        </a>
                    </div>
                </header>

                <main class="min-w-0 flex-1 overflow-x-clip">
                    {{ $slot }}
                </main>
            </div>
        </div>
    </body>
</html>
