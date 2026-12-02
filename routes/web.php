<?php

use App\Http\Controllers\Cashier\MatrixController;
use App\Http\Controllers\Cashier\PosController;
use App\Http\Controllers\Cashier\ReceiptController;
use App\Http\Controllers\Cashier\StockController;
use App\Http\Controllers\DashboardRedirectController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\Kitchen\DisplayController as KitchenDisplayController;
use App\Http\Controllers\Kitchen\StockController as KitchenStockController;
use App\Http\Controllers\Owner\DashboardController as OwnerDashboardController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

// Public (Phase 4 replaces this with the 4-step Reservation flow)
Route::get('/', [HomeController::class, 'index'])->name('home');

// Role-aware redirector: sends staff to their workspace home.
Route::get('dashboard', DashboardRedirectController::class)
    ->middleware('auth')
    ->name('dashboard');

Route::get('profile', [ProfileController::class, 'edit'])
    ->middleware('auth')
    ->name('profile');

// Owner / Admin workspace
Route::middleware(['auth', 'role:owner'])->prefix('owner')->name('owner.')->group(function () {
    Route::get('dashboard', [OwnerDashboardController::class, 'index'])->name('dashboard');
});

// Cashier / Barista workspace
Route::middleware(['auth', 'role:cashier,owner'])->prefix('cashier')->name('cashier.')->group(function () {
    Route::get('pos', [PosController::class, 'index'])->name('pos');
    Route::get('matrix', [MatrixController::class, 'index'])->name('matrix');
    Route::get('stock', [StockController::class, 'index'])->name('stock');
    Route::get('receipts', [ReceiptController::class, 'index'])->name('receipts.index');
    Route::get('receipts/{receipt}', [ReceiptController::class, 'show'])->name('receipts.show');
});

// Kitchen Chief workspace
Route::middleware(['auth', 'role:kitchen_chief,owner'])->prefix('kitchen')->name('kitchen.')->group(function () {
    Route::get('display', [KitchenDisplayController::class, 'index'])->name('display');
    Route::get('stock', [KitchenStockController::class, 'index'])->name('stock');
});

require __DIR__.'/auth.php';
