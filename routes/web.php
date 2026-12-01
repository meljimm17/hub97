<?php

use App\Models\User;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

// Public (Phase 4 replaces this with the 4-step Reservation flow)
Route::view('/', 'welcome')->name('home');

// Role-aware redirector: sends staff to their workspace home.
Route::get('dashboard', function () {
    /** @var User $user */
    $user = auth()->user();

    return redirect($user->homeUrl());
})->middleware('auth')->name('dashboard');

Route::view('profile', 'profile')
    ->middleware(['auth'])
    ->name('profile');

// Owner / Admin workspace
Route::middleware(['auth', 'role:owner'])->prefix('owner')->name('owner.')->group(function () {
    Volt::route('dashboard', 'owner.dashboard')->name('dashboard');
});

// Cashier / Barista workspace
Route::middleware(['auth', 'role:cashier,owner'])->prefix('cashier')->name('cashier.')->group(function () {
    Volt::route('pos', 'cashier.pos')->name('pos');
});

// Kitchen Chief workspace
Route::middleware(['auth', 'role:kitchen_chief,owner'])->prefix('kitchen')->name('kitchen.')->group(function () {
    Volt::route('display', 'kitchen.display')->name('display');
});

require __DIR__.'/auth.php';
