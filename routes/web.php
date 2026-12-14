<?php

use App\Http\Controllers\Cashier\EndShiftReportController as CashierEndShiftReportController;
use App\Http\Controllers\Cashier\MatrixController;
use App\Http\Controllers\Cashier\PosController;
use App\Http\Controllers\Cashier\ReceiptController;
use App\Http\Controllers\Cashier\ReservationController as CashierReservationController;
use App\Http\Controllers\Cashier\StockController;
use App\Http\Controllers\DashboardRedirectController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\Kitchen\DisplayController as KitchenDisplayController;
use App\Http\Controllers\Kitchen\EndShiftReportController as KitchenEndShiftReportController;
use App\Http\Controllers\Kitchen\StockController as KitchenStockController;
use App\Http\Controllers\MyReservationController;
use App\Http\Controllers\Owner\AuditLogController as OwnerAuditLogController;
use App\Http\Controllers\Owner\DashboardController as OwnerDashboardController;
use App\Http\Controllers\Owner\ManagementController as OwnerManagementController;
use App\Http\Controllers\Owner\ReportController as OwnerReportController;
use App\Http\Controllers\Owner\ReservationController as OwnerReservationController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

// Public Website & 4-Step Reservation Flow (No Login Required)
Route::get('/', [HomeController::class, 'index'])->name('home');
Route::get('/about', [HomeController::class, 'about'])->name('about');
Route::get('/terms', [HomeController::class, 'terms'])->name('terms');
Route::get('/reserve', [HomeController::class, 'reserve'])->name('reserve');
Route::get('/my-reservations', [MyReservationController::class, 'index'])->name('my-reservations');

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
    Route::get('reservations', [OwnerReservationController::class, 'index'])->name('reservations');
    Route::get('reservations/{reservation}/proof', [OwnerReservationController::class, 'proof'])->name('reservations.proof');
    Route::get('manage', [OwnerManagementController::class, 'index'])->name('manage');
    Route::get('reports', [OwnerReportController::class, 'index'])->name('reports');
    Route::get('reports/closing-pdf', [OwnerReportController::class, 'closingPdf'])->name('reports.closing-pdf');
    Route::get('reports/shopping-list-pdf', [OwnerReportController::class, 'shoppingListPdf'])->name('reports.shopping-list-pdf');
    Route::get('audit-logs', [OwnerAuditLogController::class, 'index'])->name('audit-logs');
});

// Cashier / Barista workspace
Route::middleware(['auth', 'role:cashier,owner'])->prefix('cashier')->name('cashier.')->group(function () {
    Route::get('pos', [PosController::class, 'index'])->name('pos');
    Route::get('matrix', [MatrixController::class, 'index'])->name('matrix');
    Route::get('reservations', [CashierReservationController::class, 'index'])->name('reservations');
    Route::get('reservations/{reservation}/proof', [CashierReservationController::class, 'proof'])->name('reservations.proof');
    Route::get('stock', [StockController::class, 'index'])->name('stock');
    Route::get('receipts', [ReceiptController::class, 'index'])->name('receipts.index');
    Route::get('receipts/{receipt}', [ReceiptController::class, 'show'])->name('receipts.show');
    Route::post('receipts/{receipt}/additional-order', [ReceiptController::class, 'additionalOrder'])->name('receipts.additional-order');
    Route::get('end-shift-report', CashierEndShiftReportController::class)->name('end-shift-report');
});

// Kitchen Chief workspace
Route::middleware(['auth', 'role:kitchen_chief,owner'])->prefix('kitchen')->name('kitchen.')->group(function () {
    Route::get('display', [KitchenDisplayController::class, 'index'])->name('display');
    Route::get('stock', [KitchenStockController::class, 'index'])->name('stock');
    Route::get('end-shift-report', KitchenEndShiftReportController::class)->name('end-shift-report');
});

require __DIR__.'/auth.php';
