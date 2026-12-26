<?php

use App\Http\Controllers\ConsumableCsvImportController;
use App\Http\Controllers\Consumables\ConsumableItemController;
use App\Http\Controllers\Consumables\ConsumableReportController;
use App\Http\Controllers\Consumables\ConsumableTransactionController;
use App\Http\Controllers\MyConsumablesController;
use Illuminate\Support\Facades\Route;

// Personal received consumables for all authenticated users
Route::middleware('auth')->get('/operations/my-consumables', MyConsumablesController::class)->name('operations.my-consumables');

// Consumable inventory management & read-only finance views
Route::middleware('auth.consumables_view')->prefix('operations/consumables')->name('operations.consumables.')->group(function (): void {
    Route::get('/', [ConsumableItemController::class, 'index'])->name('index');
    Route::get('/reports', ConsumableReportController::class)->name('reports');

    Route::middleware('permission:consumables.manage')->prefix('import')->name('import.')->group(function (): void {
        Route::get('/', [ConsumableCsvImportController::class, 'index'])->name('index');
        Route::get('/template', [ConsumableCsvImportController::class, 'template'])->name('template');
        Route::post('/preview', [ConsumableCsvImportController::class, 'preview'])->name('preview');
        Route::post('/confirm', [ConsumableCsvImportController::class, 'confirm'])->name('confirm');
        Route::get('/{token}/errors', [ConsumableCsvImportController::class, 'errorRows'])->whereUuid('token')->name('errors');
    });

    Route::get('/{consumable}', [ConsumableItemController::class, 'show'])->name('show');
    Route::post('/', [ConsumableItemController::class, 'store'])->name('store');
    Route::put('/{consumable}', [ConsumableItemController::class, 'update'])->name('update');
    Route::put('/{consumable}/status', [ConsumableItemController::class, 'status'])->name('status');
    Route::post('/{consumable}/transactions', [ConsumableTransactionController::class, 'store'])->name('transact');
});
