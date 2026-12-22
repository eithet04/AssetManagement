<?php

use App\Http\Controllers\Admin\AssetController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\DepartmentController;
use App\Http\Controllers\Admin\EmployeeController;
use App\Http\Controllers\Admin\EmployeeImportController;
use App\Http\Controllers\Admin\JobTitleController;
use App\Http\Controllers\Admin\LocationController;
use App\Http\Controllers\Admin\SettingController;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

Route::middleware('auth.admin')->prefix('admin')->name('admin.')->group(function (): void {
    // Admin dashboard & asset register export/import
    Route::get('/', [AssetController::class, 'index'])->name('dashboard');
    Route::get('/assets/export', [AssetController::class, 'export'])->name('assets.export');
    Route::get('/assets/export/pdf', [AssetController::class, 'exportPdf'])->name('assets.export.pdf');
    Route::post('/assets/import', [AssetController::class, 'import'])->name('assets.import');
    Route::post('/assets', [AssetController::class, 'store'])->name('assets.store');
    Route::put('/assets/{asset}', [AssetController::class, 'update'])->name('assets.update');

    // Legacy URL redirects to shared Operations pages
    Route::get('/management', fn (): RedirectResponse => to_route('operations.categories'))->name('management');
    Route::get('/categories', function (): RedirectResponse {
        session()->reflash();

        return to_route('operations.categories');
    })->name('categories');
    Route::get('/maintenance', function (): RedirectResponse {
        session()->reflash();

        return to_route('operations.maintenance');
    })->name('maintenance');

    // Categories (Items) mutations
    Route::post('/categories', [CategoryController::class, 'store'])->name('categories.store');
    Route::put('/categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
    Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])->name('categories.destroy');

    // Locations master data
    Route::get('/locations', [LocationController::class, 'index'])->name('locations');
    Route::post('/locations', [LocationController::class, 'store'])->name('locations.store');
    Route::put('/locations/{location}', [LocationController::class, 'update'])->name('locations.update');
    Route::delete('/locations/{location}', [LocationController::class, 'destroy'])->name('locations.destroy');

    // Departments master data
    Route::get('/departments', [DepartmentController::class, 'index'])->name('departments');
    Route::post('/departments', [DepartmentController::class, 'store'])->name('departments.store');
    Route::put('/departments/{department}', [DepartmentController::class, 'update'])->name('departments.update');
    Route::delete('/departments/{department}', [DepartmentController::class, 'destroy'])->name('departments.destroy');

    // Job titles master data
    Route::get('/job-titles', [JobTitleController::class, 'index'])->name('job-titles');
    Route::post('/job-titles', [JobTitleController::class, 'store'])->name('job-titles.store');
    Route::put('/job-titles/{jobTitle}', [JobTitleController::class, 'update'])->name('job-titles.update');
    Route::delete('/job-titles/{jobTitle}', [JobTitleController::class, 'destroy'])->name('job-titles.destroy');

    // Employees (user accounts) & bulk import
    Route::get('/users', [EmployeeController::class, 'index'])->name('users');
    Route::get('/users/import-template', [EmployeeImportController::class, 'template'])->name('users.import-template');
    Route::post('/users', [EmployeeController::class, 'store'])->name('users.store');
    Route::post('/users/import', [EmployeeImportController::class, 'import'])->name('users.import');
    Route::put('/users/{user}', [EmployeeController::class, 'update'])->name('users.update');
    Route::delete('/users/{user}', [EmployeeController::class, 'destroy'])->name('users.destroy');

    // Company settings
    Route::get('/settings', [SettingController::class, 'index'])->name('settings');
    Route::put('/settings', [SettingController::class, 'update'])->name('settings.update');
});
