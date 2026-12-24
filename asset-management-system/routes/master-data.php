<?php

use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\DepartmentController;
use App\Http\Controllers\Admin\JobTitleController;
use App\Http\Controllers\Admin\LocationController;
use App\Http\Controllers\BrandController;
use App\Http\Controllers\DisposalMethodController;
use App\Http\Controllers\DisposalReasonController;
use App\Http\Controllers\Maintenance\MaintenanceProblemTypeController;
use App\Http\Controllers\Operations\AssetRegistryController;
use App\Http\Controllers\SupplierController;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

// Shared master data options
Route::middleware('auth')->get('/operations/brands/options', [BrandController::class, 'options'])->name('operations.brands.options');

// Admin-managed organization & item master data
Route::middleware('auth.admin')->prefix('admin')->name('admin.')->group(function (): void {
    // Items mutations
    Route::post('/items', [CategoryController::class, 'store'])->name('categories.store');
    Route::put('/items/{category}', [CategoryController::class, 'update'])->name('categories.update');
    Route::delete('/items/{category}', [CategoryController::class, 'destroy'])->name('categories.destroy');

    // Locations
    Route::get('/locations', [LocationController::class, 'index'])->name('locations');
    Route::post('/locations', [LocationController::class, 'store'])->name('locations.store');
    Route::put('/locations/{location}', [LocationController::class, 'update'])->name('locations.update');
    Route::delete('/locations/{location}', [LocationController::class, 'destroy'])->name('locations.destroy');

    // Departments
    Route::get('/departments', [DepartmentController::class, 'index'])->name('departments');
    Route::post('/departments', [DepartmentController::class, 'store'])->name('departments.store');
    Route::put('/departments/{department}', [DepartmentController::class, 'update'])->name('departments.update');
    Route::delete('/departments/{department}', [DepartmentController::class, 'destroy'])->name('departments.destroy');

    // Job titles
    Route::get('/job-titles', [JobTitleController::class, 'index'])->name('job-titles');
    Route::post('/job-titles', [JobTitleController::class, 'store'])->name('job-titles.store');
    Route::put('/job-titles/{jobTitle}', [JobTitleController::class, 'update'])->name('job-titles.update');
    Route::delete('/job-titles/{jobTitle}', [JobTitleController::class, 'destroy'])->name('job-titles.destroy');
});

// Operations-accessible catalog master data (Items, Brands, Suppliers, Disposal Methods/Reasons, Problem Types)
Route::middleware('auth.asset_managers')->prefix('operations')->name('operations.')->group(function (): void {
    Route::get('/items', [AssetRegistryController::class, 'categories'])->name('categories');
    Route::get('/categories', fn (): RedirectResponse => to_route('operations.categories'));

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

    Route::get('/disposal-reasons', [DisposalReasonController::class, 'index'])->name('disposal-reasons');
    Route::post('/disposal-reasons', [DisposalReasonController::class, 'store'])->name('disposal-reasons.store');
    Route::put('/disposal-reasons/{disposalReason}', [DisposalReasonController::class, 'update'])->name('disposal-reasons.update');
    Route::patch('/disposal-reasons/{disposalReason}/status', [DisposalReasonController::class, 'toggle'])->name('disposal-reasons.toggle');

    Route::get('/problem-types', [MaintenanceProblemTypeController::class, 'index'])->name('problem-types');
    Route::post('/problem-types', [MaintenanceProblemTypeController::class, 'store'])->name('problem-types.store');
    Route::put('/problem-types/{problemType}', [MaintenanceProblemTypeController::class, 'update'])->name('problem-types.update');
    Route::patch('/problem-types/{problemType}/status', [MaintenanceProblemTypeController::class, 'toggle'])->name('problem-types.toggle');
});
