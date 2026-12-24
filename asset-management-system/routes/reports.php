<?php

use App\Http\Controllers\AssetOperationsController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\Operations\ReportController;
use App\Http\Controllers\ReportsDashboardController;
use Illuminate\Support\Facades\Route;

// Analytics dashboard
Route::middleware('auth.asset_managers')->prefix('operations')->name('operations.')->group(function (): void {
    Route::get('/analytics', ReportsDashboardController::class)->name('analytics');
});

// Operational reports & asset history
Route::middleware('auth.operations')->prefix('operations')->name('operations.')->group(function (): void {
    Route::get('/history', [AssetOperationsController::class, 'index'])->defaults('section', 'history')->name('history');
    Route::get('/reports', ReportController::class)->name('reports');
});

// Audit logs
Route::middleware('auth.audit_viewers')->get('/audit-logs', [AuditLogController::class, 'index'])->name('audit-logs');
