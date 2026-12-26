<?php

use App\Http\Controllers\Admin\AssetController;
use App\Http\Controllers\Admin\EmployeeController;
use App\Http\Controllers\Admin\EmployeeImportController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\SettingController;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

Route::middleware('auth.admin')->prefix('admin')->name('admin.')->group(function (): void {
    // Admin dashboard
    Route::get('/', [AssetController::class, 'index'])->name('dashboard');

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

    // Employees (user accounts) & bulk import
    Route::get('/users', [EmployeeController::class, 'index'])->name('users');
    Route::get('/users/import', [EmployeeImportController::class, 'index'])->name('users.import.index');
    Route::get('/users/import-template', [EmployeeImportController::class, 'template'])->name('users.import-template');
    Route::post('/users/import/preview', [EmployeeImportController::class, 'preview'])->name('users.import.preview');
    Route::post('/users/import/confirm', [EmployeeImportController::class, 'confirm'])->name('users.import.confirm');
    Route::get('/users/import/{token}/errors', [EmployeeImportController::class, 'errorRows'])->whereUuid('token')->name('users.import.errors');
    Route::post('/users', [EmployeeController::class, 'store'])->name('users.store');
    Route::post('/users/import', [EmployeeImportController::class, 'import'])->name('users.import');
    Route::put('/users/{user}', [EmployeeController::class, 'update'])->name('users.update');
    Route::delete('/users/{user}', [EmployeeController::class, 'destroy'])->name('users.destroy');

    // Roles & dynamic RBAC permission matrix
    Route::get('/roles', [RoleController::class, 'index'])->name('roles');
    Route::post('/roles', [RoleController::class, 'store'])->name('roles.store');
    Route::get('/roles/{role}/edit', [RoleController::class, 'edit'])->name('roles.edit');
    Route::put('/roles/{role}', [RoleController::class, 'update'])->name('roles.update');
    Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->name('roles.destroy');

    // Company settings
    Route::get('/settings', [SettingController::class, 'index'])->name('settings');
    Route::put('/settings', [SettingController::class, 'update'])->name('settings.update');
});
