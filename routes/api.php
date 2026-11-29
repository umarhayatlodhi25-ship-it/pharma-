<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\LanHealthController;
use App\Http\Controllers\Api\MedicineSearchController;

Route::middleware(['throttle:120,1'])->group(function () {
    Route::get('/lan/health', [LanHealthController::class, 'health'])->name('api.lan.health');
});

Route::middleware(['web', 'auth', 'throttle:60,1'])->group(function () {
    Route::get('/lan/status', [LanHealthController::class, 'status'])->name('api.lan.status');
    Route::get('/medicines/search', [MedicineSearchController::class, 'search'])->name('api.medicines.search');
    Route::get('/medicines/master', [MedicineSearchController::class, 'masterSearch'])->name('api.medicines.master');
    Route::get('/medicines/stats', [MedicineSearchController::class, 'stats'])->name('api.medicines.stats');

    Route::middleware(['role:admin,pharmacist,cashier'])->group(function () {
        Route::post('/medicines/promote', [MedicineSearchController::class, 'promote'])->name('api.medicines.promote');
    });
});
