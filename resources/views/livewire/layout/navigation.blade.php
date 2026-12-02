<?php

use App\Livewire\Actions\Logout;
use App\Support\Shift;
use Livewire\Volt\Component;

new class extends Component
{
    /**
     * Log the current user out of the application.
     */
    public function logout(Logout $logout): void
    {
        $logout();

        $this->redirect('/', navigate: true);
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $user = auth()->user();
        $links = [];

        if ($user->isOwner()) {
            $links[] = ['label' => 'Owner Overview', 'route' => 'owner.dashboard', 'active' => 'owner.*'];
        }

        if ($user->hasRole('cashier', 'owner')) {
            $links[] = ['label' => 'Cashier & POS', 'route' => 'cashier.pos', 'active' => 'cashier.*'];
        }

        if ($user->hasRole('kitchen_chief', 'owner')) {
            $links[] = ['label' => 'Kitchen Display', 'route' => 'kitchen.display', 'active' => 'kitchen.*'];
        }

        return [
            'links' => $links,
            'shiftDate' => Shift::today(),
        ];
    }
}; ?>

<nav x-data="{ open: false }" class="no-print sticky top-0 z-40 border-b border-sage bg-white/95 backdrop-blur">
    <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
        <div class="flex h-16 items-center justify-between gap-4">
            <div class="flex items-center gap-6">
                <a href="{{ auth()->user()->homeUrl() }}" wire:navigate class="flex items-center gap-2.5">
                    <x-application-logo class="h-9 w-9 shadow-sm rounded-full" />
                    <div class="leading-tight">
                        <span class="block text-base font-semibold tracking-tight text-forest">Hub 97</span>
                        <span class="block text-[11px] font-medium text-charcoal/55">Billiards · POS · Inventory</span>
                    </div>
                </a>

                <div class="hidden h-6 w-px bg-sage sm:block"></div>

                <div class="hidden items-center gap-1.5 sm:flex">
                    @foreach ($links as $link)
                        <x-nav-link :href="route($link['route'])" :active="request()->routeIs($link['active'])" wire:navigate.hover>
                            {{ $link['label'] }}
                        </x-nav-link>
                    @endforeach
                </div>
            </div>

            <div class="hidden items-center gap-3 sm:flex">
                <div class="flex items-center gap-2 rounded-lg border border-sage bg-surface/80 px-3 py-1.5 text-xs text-charcoal/80">
                    <span class="inline-block h-2 w-2 rounded-full bg-selected"></span>
                    <span class="font-semibold text-forest">Shift</span>
                    <span class="font-medium tabular-nums">{{ $shiftDate->format('D, M j, Y') }}</span>
                    <span class="hidden text-charcoal/35 lg:inline">|</span>
                    <span class="hidden tabular-nums text-charcoal/65 lg:inline">3:00 PM – 1:00 AM</span>
                </div>

                <x-dropdown align="right" width="48">
                    <x-slot name="trigger">
                        <button class="flex items-center gap-2.5 rounded-lg border border-sage bg-white px-2.5 py-1.5 text-sm shadow-sm transition hover:border-pine">
                            <span class="flex h-7 w-7 items-center justify-center rounded-full bg-forest text-xs font-semibold text-white">{{ auth()->user()->initials() }}</span>
                            <span class="text-left leading-tight">
                                <span class="block text-xs font-semibold text-charcoal" x-data="{{ json_encode(['name' => auth()->user()->name]) }}" x-text="name" x-on:profile-updated.window="name = $event.detail.name"></span>
                                <span class="block text-[11px] text-charcoal/55">{{ auth()->user()->role->label() }}</span>
                            </span>
                            <svg class="h-4 w-4 text-charcoal/45" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" /></svg>
                        </button>
                    </x-slot>

                    <x-slot name="content">
                        <x-dropdown-link :href="route('profile')" wire:navigate>
                            {{ __('Profile Settings') }}
                        </x-dropdown-link>

                        <button wire:click="logout" class="w-full text-start">
                            <x-dropdown-link>
                                {{ __('Log Out') }}
                            </x-dropdown-link>
                        </button>
                    </x-slot>
                </x-dropdown>
            </div>

            <button @click="open = ! open" class="inline-flex items-center justify-center rounded-lg border border-sage bg-white p-2 text-charcoal/70 transition hover:bg-surface sm:hidden" aria-label="Toggle navigation">
                <svg class="h-5 w-5" stroke="currentColor" fill="none" viewBox="0 0 24 24">
                    <path :class="{'hidden': open, 'inline-flex': ! open }" class="inline-flex" stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 6h16M4 12h16M4 18h16" />
                    <path :class="{'hidden': ! open, 'inline-flex': open }" class="hidden" stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
        </div>
    </div>

    <div x-cloak x-show="open" class="border-t border-sage bg-white sm:hidden">
        <div class="space-y-1 px-4 py-3">
            @foreach ($links as $link)
                <x-responsive-nav-link :href="route($link['route'])" :active="request()->routeIs($link['active'])" wire:navigate>
                    {{ $link['label'] }}
                </x-responsive-nav-link>
            @endforeach
        </div>

        <div class="border-t border-sage px-4 py-3">
            <div class="font-medium text-charcoal">{{ auth()->user()->name }}</div>
            <div class="text-xs text-charcoal/60">{{ auth()->user()->role->label() }} · Shift {{ $shiftDate->format('M j, Y') }}</div>

            <div class="mt-3 space-y-1">
                <x-responsive-nav-link :href="route('profile')" wire:navigate>
                    {{ __('Profile Settings') }}
                </x-responsive-nav-link>

                <button wire:click="logout" class="w-full text-start">
                    <x-responsive-nav-link>
                        {{ __('Log Out') }}
                    </x-responsive-nav-link>
                </button>
            </div>
        </div>
    </div>
</nav>
