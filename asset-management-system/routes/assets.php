<?php

use App\Http\Controllers\Admin\AssetController;
use App\Http\Controllers\AssetLifecycleController;
use App\Http\Controllers\Operations\AssetRegistryController;
use Illuminate\Support\Facades\Route;

// Shared asset lifecycle timeline
Route::middleware('auth')->get('/assets/{asset}/lifecycle', [AssetLifecycleController::class, 'show'])->name('assets.lifecycle');

// Admin asset register export, import, and direct mutations
Route::middleware('auth.admin')->prefix('admin')->name('admin.')->group(function (): void {
    Route::get('/assets/export', [AssetController::class, 'export'])->name('assets.export');
    Route::get('/assets/export/pdf', [AssetController::class, 'exportPdf'])->name('assets.export.pdf');
    Route::get('/assets/import', [AssetController::class, 'importIndex'])->name('assets.import.index');
    Route::get('/assets/import-template', [AssetController::class, 'importTemplate'])->name('assets.import-template');
    Route::post('/assets/import/preview', [AssetController::class, 'importPreview'])->name('assets.import.preview');
    Route::post('/assets/import/confirm', [AssetController::class, 'importConfirm'])->name('assets.import.confirm');
    Route::get('/assets/import/{token}/errors', [AssetController::class, 'importErrorRows'])->whereUuid('token')->name('assets.import.errors');
    Route::post('/assets/import', [AssetController::class, 'import'])->name('assets.import');
    Route::post('/assets', [AssetController::class, 'store'])->name('assets.store');
    Route::put('/assets/{asset}', [AssetController::class, 'update'])->name('assets.update');
});

// Asset register & stock summary
Route::middleware('auth.asset_managers')->prefix('operations')->name('operations.')->group(function (): void {
    Route::get('/assets', [AssetRegistryController::class, 'index'])->name('assets');
    Route::get('/assets/create', [AssetRegistryController::class, 'create'])->name('assets.create');
    Route::get('/stock-by-model', [AssetRegistryController::class, 'stockByModel'])->name('stock-by-model');
    Route::post('/assets', [AssetRegistryController::class, 'store'])->name('assets.store');
    Route::put('/assets/{asset}', [AssetRegistryController::class, 'update'])->name('assets.update');
});

// Status & condition updates
Route::middleware('auth.operations')->prefix('operations')->name('operations.')->group(function (): void {
    Route::get('/status', [AssetRegistryController::class, 'status'])->name('status');
    Route::put('/assets/{asset}/status', [AssetRegistryController::class, 'updateStatus'])->name('status.update');
});
