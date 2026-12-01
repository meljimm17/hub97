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
        <div class="flex min-h-screen flex-col items-center justify-center px-4 py-12">
            <a href="/" wire:navigate class="flex items-center gap-3">
                <x-application-logo class="h-11 w-11" />
                <div class="leading-tight">
                    <div class="text-lg font-semibold tracking-tight text-forest">Hub 97</div>
                    <div class="text-xs text-charcoal/60">Billiards · Café · Bar</div>
                </div>
            </a>

            <div class="mt-8 w-full max-w-md rounded-lg border border-sage bg-surface p-8">
                {{ $slot }}
            </div>

            <p class="mt-6 text-xs text-charcoal/50">Open daily · 3:00 PM – 1:00 AM</p>
        </div>
    </body>
</html>
