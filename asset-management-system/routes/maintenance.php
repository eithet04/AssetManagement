<?php

use App\Http\Controllers\Maintenance\MaintenanceCompletionController;
use App\Http\Controllers\Maintenance\MaintenanceReportController;
use App\Http\Controllers\Maintenance\MaintenanceReviewController;
use Illuminate\Support\Facades\Route;

// Maintenance workflow & management
Route::middleware('auth.operations')->prefix('operations')->name('operations.')->group(function (): void {
    Route::post('/my-maintenance', [MaintenanceReportController::class, 'store'])->name('my-maintenance.store');

    Route::get('/maintenance', [MaintenanceReviewController::class, 'index'])->name('maintenance');
    Route::post('/maintenance', [MaintenanceReviewController::class, 'store'])->name('maintenance.store');
    Route::put('/maintenance/{maintenanceRecord}', [MaintenanceCompletionController::class, 'update'])->name('maintenance.update');
    Route::put('/maintenance/{maintenanceRecord}/approve', [MaintenanceReviewController::class, 'approve'])->name('maintenance.approve');
    Route::put('/maintenance/{maintenanceRecord}/complete', [MaintenanceCompletionController::class, 'complete'])->name('maintenance.complete');
    Route::put('/maintenance/{maintenanceRecord}/reject', [MaintenanceReviewController::class, 'reject'])->name('maintenance.reject');
});

// Shared maintenance reporting & detail views for all roles
Route::middleware('auth.all_roles')->prefix('operations')->name('operations.')->group(function (): void {
    Route::get('/my-maintenance', [MaintenanceReportController::class, 'index'])->name('my-maintenance');
    Route::get('/maintenance/{maintenanceRecord}', [MaintenanceReportController::class, 'show'])->name('maintenance.show');
});
