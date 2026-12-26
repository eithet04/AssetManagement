<?php

use App\Http\Controllers\Operations\PurchaseController;
use App\Http\Controllers\PurchaseCsvImportController;
use Illuminate\Support\Facades\Route;

// Purchase bulk import
Route::middleware('auth.asset_managers')->prefix('operations')->name('operations.')->group(function (): void {
    Route::get('/purchases/import', [PurchaseCsvImportController::class, 'index'])->name('purchases.import');
    Route::get('/purchases/import/template', [PurchaseCsvImportController::class, 'template'])->name('purchases.import.template');
    Route::post('/purchases/import/preview', [PurchaseCsvImportController::class, 'preview'])->name('purchases.import.preview');
    Route::post('/purchases/import/confirm', [PurchaseCsvImportController::class, 'confirm'])->name('purchases.import.confirm');
    Route::get('/purchases/import/{token}/errors', [PurchaseCsvImportController::class, 'errorRows'])->whereUuid('token')->name('purchases.import.errors');
    Route::get('/purchases/import/{token}/failed', [PurchaseCsvImportController::class, 'failedRows'])->whereUuid('token')->name('purchases.import.failed');
});

// Purchase records
Route::middleware('auth.operations')->prefix('operations')->name('operations.')->group(function (): void {
    Route::get('/purchases', [PurchaseController::class, 'index'])->name('purchases');
    Route::get('/purchases/create', [PurchaseController::class, 'create'])->name('purchases.create');
    Route::post('/purchases', [PurchaseController::class, 'store'])->name('purchases.store');
    Route::get('/purchases/{purchaseMaster}', [PurchaseController::class, 'show'])->whereNumber('purchaseMaster')->name('purchases.show');
});
