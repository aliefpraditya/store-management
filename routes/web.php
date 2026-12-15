<?php

use App\Http\Controllers\Auth\AccountPasswordController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Central\CrossStoreReportController;
use App\Http\Controllers\Central\DashboardController;
use App\Http\Controllers\Central\RoleController;
use App\Http\Controllers\Central\SettingController;
use App\Http\Controllers\Central\StoreController;
use App\Http\Controllers\Central\StoreProvisionController;
use App\Http\Controllers\Central\StoreStatusController;
use App\Http\Controllers\Central\UserController;
use App\Http\Controllers\Central\UserStatusController;
use App\Http\Controllers\HomeController;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');

Route::middleware('guest')->group(function () {
    Route::get('login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('login', [AuthenticatedSessionController::class, 'store']);
});

// Outside `shift.none-open`: a cashier may change their password with a shift open. Throttled because the current password is checked.
Route::put('akun/password', AccountPasswordController::class)->middleware(['auth', 'throttle:6,1'])->name('account.password.update');

Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])->middleware(['auth', 'shift.none-open'])->name('logout');
Route::prefix('pusat')
    ->name('central.')
    ->middleware(['auth', 'super.admin', 'shift.none-open'])
    ->group(function () {
        Route::get('/', DashboardController::class)->name('dashboard');

        Route::resource('stores', StoreController::class)->except(['show', 'destroy']);
        Route::patch('stores/{store}/status', StoreStatusController::class)->name('stores.status');
        Route::post('stores/{store}/provision', StoreProvisionController::class)->name('stores.provision');

        Route::resource('users', UserController::class)->except(['show', 'destroy']);
        Route::patch('users/{user}/status', UserStatusController::class)->name('users.status');

        Route::resource('roles', RoleController::class)->except(['show']);

        Route::get('laporan', [CrossStoreReportController::class, 'index'])->name('reports.index');
        Route::get('laporan/export', [CrossStoreReportController::class, 'export'])->name('reports.export');

        Route::get('settings', [SettingController::class, 'index'])->name('settings.index');
        Route::put('settings', [SettingController::class, 'update'])->name('settings.update');
    });
