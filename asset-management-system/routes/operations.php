<?php

use App\Http\Controllers\AssetOperationsController;
use App\Http\Controllers\Operations\AssetRequestController;
use App\Http\Controllers\Operations\AssignmentController;
use App\Http\Controllers\Operations\NotificationAttachmentController;
use App\Http\Controllers\Operations\RecordManagementController;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

// Available assets JSON endpoint for assignment modal
Route::middleware('auth.asset_managers')->prefix('operations')->name('operations.')->group(function (): void {
    Route::get('/assignments/available-assets', [AssignmentController::class, 'availableAssetsJson'])->name('assignments.available-assets');
});

// Core daily operations: assignments, returns, transfers, requests, notifications, record management
Route::middleware('auth.operations')->prefix('operations')->name('operations.')->group(function (): void {
    // Assignments, returns, transfers & requests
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

    // Personal asset requests for non-employee operations roles
    Route::get('/my-requests', [AssetRequestController::class, 'myRequests'])->name('my-requests');
    Route::post('/my-requests', [AssetRequestController::class, 'store'])->name('my-requests.store');
    Route::put('/my-requests/{assetRequest}', [AssetRequestController::class, 'updateOwn'])->name('my-requests.update');

    // Employee assets directory
    Route::get('/people', [AssetOperationsController::class, 'index'])->defaults('section', 'people')->name('people');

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

// Shared authenticated attachments download
Route::middleware('auth.all_roles')->prefix('operations')->name('operations.')->group(function (): void {
    Route::get('/attachments/{type}/{id}', [NotificationAttachmentController::class, 'downloadAttachment'])
        ->whereIn('type', ['invoice', 'maintenance'])
        ->name('attachments.download');
});
