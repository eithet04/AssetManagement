<?php

use App\Http\Controllers\AssetOperationsController;
use App\Http\Controllers\BrandController;
use App\Http\Controllers\DisposalMethodController;
use App\Http\Controllers\Maintenance\MaintenanceCompletionController;
use App\Http\Controllers\Maintenance\MaintenanceProblemTypeController;
use App\Http\Controllers\Maintenance\MaintenanceReportController;
use App\Http\Controllers\Maintenance\MaintenanceReviewController;
use App\Http\Controllers\Operations\AssetRegistryController;
use App\Http\Controllers\Operations\AssetRequestController;
use App\Http\Controllers\Operations\AssignmentController;
use App\Http\Controllers\Operations\NotificationAttachmentController;
use App\Http\Controllers\Operations\PurchaseController;
use App\Http\Controllers\Operations\RecordManagementController;
use App\Http\Controllers\Operations\ReportController;
use App\Http\Controllers\Operations\VerificationDisposalController;
use App\Http\Controllers\PurchaseCsvImportController;
use App\Http\Controllers\ReportsDashboardController;
use App\Http\Controllers\SupplierController;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

// Admin & Asset Controller management routes
Route::middleware('auth.asset_managers')->prefix('operations')->name('operations.')->group(function (): void {
    // Asset registry & stock summary
    Route::get('/assets', [AssetRegistryController::class, 'index'])->name('assets');
    Route::get('/assets/create', [AssetRegistryController::class, 'create'])->name('assets.create');
    Route::get('/stock-by-model', [AssetRegistryController::class, 'stockByModel'])->name('stock-by-model');
    Route::get('/assignments/available-assets', [AssignmentController::class, 'availableAssetsJson'])->name('assignments.available-assets');
    Route::post('/assets', [AssetRegistryController::class, 'store'])->name('assets.store');
    Route::put('/assets/{asset}', [AssetRegistryController::class, 'update'])->name('assets.update');
    Route::get('/items', [AssetRegistryController::class, 'categories'])->name('categories');
    Route::get('/categories', fn (): RedirectResponse => to_route('operations.categories'));

    // Master data: Brands, Suppliers, Disposal Methods
    Route::get('/brands', [BrandController::class, 'index'])->name('brands');
    Route::post('/brands', [BrandController::class, 'store'])->name('brands.store');
    Route::put('/brands/{brand}', [BrandController::class, 'update'])->name('brands.update');
    Route::patch('/brands/{brand}/status', [BrandController::class, 'toggle'])->name('brands.toggle');

    Route::get('/suppliers', [SupplierController::class, 'index'])->name('suppliers');
    Route::post('/suppliers', [SupplierController::class, 'store'])->name('suppliers.store');
    Route::put('/suppliers/{supplier}', [SupplierController::class, 'update'])->name('suppliers.update');
    Route::patch('/suppliers/{supplier}/status', [SupplierController::class, 'toggle'])->name('suppliers.toggle');

    Route::get('/disposal-methods', [DisposalMethodController::class, 'index'])->name('disposal-methods');
    Route::post('/disposal-methods', [DisposalMethodController::class, 'store'])->name('disposal-methods.store');
    Route::put('/disposal-methods/{disposalMethod}', [DisposalMethodController::class, 'update'])->name('disposal-methods.update');
    Route::patch('/disposal-methods/{disposalMethod}/status', [DisposalMethodController::class, 'toggle'])->name('disposal-methods.toggle');

    Route::get('/problem-types', [MaintenanceProblemTypeController::class, 'index'])->name('problem-types');
    Route::post('/problem-types', [MaintenanceProblemTypeController::class, 'store'])->name('problem-types.store');
    Route::put('/problem-types/{problemType}', [MaintenanceProblemTypeController::class, 'update'])->name('problem-types.update');
    Route::patch('/problem-types/{problemType}/status', [MaintenanceProblemTypeController::class, 'toggle'])->name('problem-types.toggle');

    // Purchase CSV import
    Route::get('/purchases/import', [PurchaseCsvImportController::class, 'index'])->name('purchases.import');
    Route::get('/purchases/import/template', [PurchaseCsvImportController::class, 'template'])->name('purchases.import.template');
    Route::post('/purchases/import/preview', [PurchaseCsvImportController::class, 'preview'])->name('purchases.import.preview');
    Route::post('/purchases/import/confirm', [PurchaseCsvImportController::class, 'confirm'])->name('purchases.import.confirm');
    Route::get('/purchases/import/{token}/failed', [PurchaseCsvImportController::class, 'failedRows'])->whereUuid('token')->name('purchases.import.failed');

    // Analytics dashboard
    Route::get('/analytics', ReportsDashboardController::class)->name('analytics');
});

// Operations workspace routes (explicit individual routes)
Route::middleware('auth.operations')->prefix('operations')->name('operations.')->group(function (): void {
    // Asset operations tabs (assignments, returns, transfers, requests)
    Route::get('/assignments', [AssetOperationsController::class, 'index'])->defaults('section', 'assignments')->name('assignments');
    Route::post('/assignments', [AssignmentController::class, 'storeAssignment'])->name('assignments.store');

    Route::get('/returns', function (): RedirectResponse {
        session()->reflash();

        return redirect()->to(route('operations.assignments').(auth()->user()->role?->slug === User::ROLE_ADMIN ? '#return-history' : '#returns'));
    })->name('returns');
    Route::post('/returns/{assignment}', [AssignmentController::class, 'storeReturn'])->name('returns.store');
    Route::post('/returns', [AssignmentController::class, 'storeReturnForAsset'])->name('returns.store-for-asset');

    Route::get('/transfers', [AssetOperationsController::class, 'openOperationsTab'])->defaults('section', 'transfers')->name('transfers');
    Route::post('/transfers', [AssignmentController::class, 'storeTransfer'])->name('transfers.store');

    Route::get('/requests', [AssetOperationsController::class, 'openOperationsTab'])->defaults('section', 'requests')->name('requests');
    Route::get('/requests/{assetRequest}', [AssetRequestController::class, 'show'])->name('requests.show');
    Route::put('/requests/{assetRequest}', [AssetRequestController::class, 'review'])->name('requests.review');
    Route::post('/requests/{assetRequest}/fulfill', [AssetRequestController::class, 'fulfill'])->name('requests.fulfill');

    // Personal requests & maintenance reporting for non-employee operations roles
    Route::get('/my-requests', [AssetRequestController::class, 'myRequests'])->name('my-requests');
    Route::post('/my-requests', [AssetRequestController::class, 'store'])->name('my-requests.store');
    Route::put('/my-requests/{assetRequest}', [AssetRequestController::class, 'updateOwn'])->name('my-requests.update');
    Route::post('/my-maintenance', [MaintenanceReportController::class, 'store'])->name('my-maintenance.store');

    // Status, history, reports, and employee directory
    Route::get('/status', [AssetRegistryController::class, 'status'])->name('status');
    Route::put('/assets/{asset}/status', [AssetRegistryController::class, 'updateStatus'])->name('status.update');
    Route::get('/history', [AssetOperationsController::class, 'index'])->defaults('section', 'history')->name('history');
    Route::get('/reports', ReportController::class)->name('reports');
    Route::get('/people', [AssetOperationsController::class, 'index'])->defaults('section', 'people')->name('people');

    // Purchases
    Route::get('/purchases', [PurchaseController::class, 'index'])->name('purchases');
    Route::get('/purchases/create', [PurchaseController::class, 'create'])->name('purchases.create');
    Route::post('/purchases', [PurchaseController::class, 'store'])->name('purchases.store');
    Route::get('/purchases/{purchaseMaster}', [PurchaseController::class, 'show'])->whereNumber('purchaseMaster')->name('purchases.show');

    // Verification & disposals
    Route::get('/verification', [VerificationDisposalController::class, 'verifications'])->name('verification');
    Route::post('/verification', [VerificationDisposalController::class, 'storeVerification'])->name('verification.store');
    Route::get('/disposals', [VerificationDisposalController::class, 'disposals'])->name('disposals');
    Route::post('/disposals', [VerificationDisposalController::class, 'storeDisposal'])->name('disposals.store');

    // Maintenance workflow
    Route::get('/maintenance', [MaintenanceReviewController::class, 'index'])->name('maintenance');
    Route::post('/maintenance', [MaintenanceReviewController::class, 'store'])->name('maintenance.store');
    Route::put('/maintenance/{maintenanceRecord}', [MaintenanceCompletionController::class, 'update'])->name('maintenance.update');
    Route::put('/maintenance/{maintenanceRecord}/approve', [MaintenanceReviewController::class, 'approve'])->name('maintenance.approve');
    Route::put('/maintenance/{maintenanceRecord}/complete', [MaintenanceCompletionController::class, 'complete'])->name('maintenance.complete');
    Route::put('/maintenance/{maintenanceRecord}/reject', [MaintenanceReviewController::class, 'reject'])->name('maintenance.reject');

    // Notifications
    Route::get('/notifications', [NotificationAttachmentController::class, 'index'])->name('notifications');
    Route::post('/notifications/{notification}/read', [NotificationAttachmentController::class, 'markRead'])->name('notifications.read');
    Route::post('/notifications/read-all', [NotificationAttachmentController::class, 'markAllRead'])->name('notifications.read-all');

    // Transaction record edits & soft-deletes
    Route::put('/records/{type}/{record}', [RecordManagementController::class, 'update'])
        ->whereIn('type', ['assignment', 'return', 'transfer', 'purchase', 'verification', 'disposal'])
        ->whereNumber('record')
        ->name('records.update');
    Route::delete('/records/{type}/{record}', [RecordManagementController::class, 'destroy'])
        ->whereIn('type', ['assignment', 'return', 'transfer', 'purchase', 'verification', 'disposal', 'maintenance', 'notification'])
        ->where('record', '[A-Za-z0-9-]+')
        ->name('records.destroy');
});

// Shared operations routes for all roles (including Employees)
Route::middleware('auth.all_roles')->prefix('operations')->name('operations.')->group(function (): void {
    Route::get('/my-maintenance', [MaintenanceReportController::class, 'index'])->name('my-maintenance');
    Route::get('/maintenance/{maintenanceRecord}', [MaintenanceReportController::class, 'show'])->name('maintenance.show');
    Route::get('/attachments/{type}/{id}', [NotificationAttachmentController::class, 'downloadAttachment'])
        ->whereIn('type', ['invoice', 'maintenance'])
        ->name('attachments.download');
});
