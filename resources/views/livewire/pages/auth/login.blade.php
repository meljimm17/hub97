<?php

use App\Livewire\Forms\LoginForm;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.guest')] class extends Component
{
    public LoginForm $form;

    /**
     * Handle an incoming authentication request.
     */
    public function login(): void
    {
        $this->validate();

        $this->form->authenticate();

        Session::regenerate();

        // Always land on the role's own workspace (AGENTS.md §6).
        $this->redirect(auth()->user()->homeUrl(), navigate: true);
    }
}; ?>

<div>
    <div class="mb-6">
        <h1 class="text-2xl font-semibold tracking-tight text-forest">Welcome back</h1>
        <p class="mt-1 text-xs text-charcoal/60">Staff sign in · Owner, Cashier &amp; Kitchen accounts only.</p>
    </div>

    <x-auth-session-status class="mb-4" :status="session('status')" />

    <form wire:submit="login" class="space-y-5">
        <div>
            <x-input-label for="login" value="Username or email" />
            <x-text-input wire:model="form.login" id="login" class="mt-1.5 block w-full" type="text" name="login" required autofocus autocomplete="username" />
            <x-input-error :messages="$errors->get('form.login')" class="mt-2" />
        </div>

        <div>
            <x-input-label for="password" :value="__('Password')" />
            <x-text-input wire:model="form.password" id="password" class="mt-1.5 block w-full"
                            type="password"
                            name="password"
                            required autocomplete="current-password" />
            <x-input-error :messages="$errors->get('form.password')" class="mt-2" />
        </div>

        <div class="flex items-center justify-between">
            <label for="remember" class="inline-flex items-center gap-2">
                <input wire:model="form.remember" id="remember" type="checkbox" class="rounded border-sage text-forest focus:ring-pine" name="remember">
                <span class="text-sm text-charcoal/70">{{ __('Remember me') }}</span>
            </label>

            @if (Route::has('password.request'))
                <a class="text-sm text-charcoal/70 underline-offset-4 hover:text-forest hover:underline" href="{{ route('password.request') }}" wire:navigate>
                    {{ __('Forgot password?') }}
                </a>
            @endif
        </div>

        <x-primary-button class="w-full">
            <span wire:loading.remove wire:target="login">{{ __('Login') }}</span>
            <span wire:loading wire:target="login">Signing in…</span>
        </x-primary-button>
    </form>
</div>
