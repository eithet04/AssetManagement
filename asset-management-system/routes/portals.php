<?php

use App\Http\Controllers\Maintenance\MaintenanceReportController;
use App\Http\Controllers\MaintenanceTechnicianDashboardController;
use App\Http\Controllers\ManagerDashboardController;
use App\Http\Controllers\Operations\AssetRegistryController;
use App\Http\Controllers\Operations\AssetRequestController;
use App\Http\Controllers\Operations\AssignmentController;
use App\Http\Controllers\Operations\EmployeePortalController;
use App\Http\Controllers\Operations\NotificationAttachmentController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ViewerDashboardController;
use Illuminate\Support\Facades\Route;

// Manager portal
Route::middleware(['auth', 'role:manager'])->group(function (): void {
    Route::get('/manager', ManagerDashboardController::class)->name('manager.dashboard');
});

// Asset Controller portal
Route::middleware(['auth', 'role:asset_controller'])->prefix('asset-controller')->name('asset-controller.')->group(function (): void {
    Route::get('/', [AssetRegistryController::class, 'assetControllerDashboard'])->name('dashboard');
    Route::put('/profile', [ProfileController::class, 'updateProfile'])->name('profile.update');
    Route::put('/password', [ProfileController::class, 'updatePassword'])->name('password.update');
});

// Management Viewer portal
Route::middleware(['auth', 'role:management_viewer'])->prefix('viewer')->name('viewer.')->group(function (): void {
    Route::get('/', [ViewerDashboardController::class, 'index'])->name('dashboard');
    Route::get('/assets', [ViewerDashboardController::class, 'index'])->defaults('page', 'assets')->name('assets');
    Route::get('/breakdown', [ViewerDashboardController::class, 'index'])->defaults('page', 'breakdown')->name('breakdown');
    Route::get('/assets/{asset}', [ViewerDashboardController::class, 'show'])->name('assets.show');
    Route::put('/profile', [ProfileController::class, 'updateProfile'])->name('profile.update');
    Route::put('/password', [ProfileController::class, 'updatePassword'])->name('password.update');
});

// Legacy /it-technician URL redirect -> /maintenance-technician
Route::middleware('auth')->get('/it-technician/{any?}', fn (?string $any = null) => redirect()->to('/maintenance-technician'.($any ? '/'.$any : '')))
    ->where('any', '.*');

// Maintenance Technician portal
Route::middleware(['auth', 'permission:maintenance.inspect'])->prefix('maintenance-technician')->name('it.')->group(function (): void {
    Route::get('/', [MaintenanceTechnicianDashboardController::class, 'index'])->name('dashboard');
    Route::get('/assets', [MaintenanceTechnicianDashboardController::class, 'index'])->defaults('page', 'assets')->name('assets');
    Route::get('/inspections', [MaintenanceTechnicianDashboardController::class, 'index'])->defaults('page', 'inspections')->name('inspections');
    Route::get('/assets/{asset}', [MaintenanceTechnicianDashboardController::class, 'showAsset'])->name('assets.show');
    Route::post('/assets/{asset}/inspections', [MaintenanceTechnicianDashboardController::class, 'storeInspection'])->name('inspections.store');
    Route::get('/reports', [MaintenanceTechnicianDashboardController::class, 'reports'])->name('reports');
    Route::get('/reports/export', [MaintenanceTechnicianDashboardController::class, 'exportReport'])->name('reports.export');
    Route::put('/profile', [ProfileController::class, 'updateProfile'])->name('profile.update');
    Route::put('/password', [ProfileController::class, 'updatePassword'])->name('password.update');
});

// Personal asset workspace for staff roles outside Admin and Asset Controller
Route::middleware('auth.staff_workspace')->prefix('employee')->name('employee.')->group(function (): void {
    Route::get('/', [EmployeePortalController::class, 'dashboard'])->name('dashboard');
    Route::get('/assets', [EmployeePortalController::class, 'assets'])->name('assets');
    Route::post('/transfers', [AssignmentController::class, 'storeTransfer'])->name('transfers.store');
});

// Employee self-service routes
Route::middleware(['auth', 'role:employee'])->prefix('employee')->name('employee.')->group(function (): void {
    Route::get('/asset-requests', [AssetRequestController::class, 'myRequests'])->name('requests');
    Route::get('/asset-requests/{assetRequest}', [AssetRequestController::class, 'show'])->name('requests.show');
    Route::post('/asset-requests', [AssetRequestController::class, 'store'])->name('requests.store');
    Route::put('/asset-requests/{assetRequest}', [AssetRequestController::class, 'updateOwn'])->name('requests.update');

    Route::get('/maintenance-requests/{maintenanceRecord}', [MaintenanceReportController::class, 'show'])->name('maintenance.show');
    Route::post('/maintenance-reports', [MaintenanceReportController::class, 'store'])->name('maintenance.report');
    Route::post('/returns', [AssignmentController::class, 'storeEmployeeReturn'])->name('returns.store');

    Route::get('/notifications', [NotificationAttachmentController::class, 'index'])->name('notifications');
    Route::post('/notifications/{notification}/read', [NotificationAttachmentController::class, 'markRead'])->name('notifications.read');
    Route::post('/notifications/read-all', [NotificationAttachmentController::class, 'markAllRead'])->name('notifications.read-all');
    Route::delete('/notifications/{notification}', [NotificationAttachmentController::class, 'destroyOwn'])->name('notifications.destroy');
});
