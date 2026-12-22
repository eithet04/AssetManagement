<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AssetLifecycleController;
use App\Http\Controllers\Auth\AuthenticationController;
use App\Http\Controllers\Auth\FirstPasswordController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Http\Controllers\BrandController;
use Illuminate\Support\Facades\Route;

// Guest authentication, 2FA verification, and password reset
Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthenticationController::class, 'createLogin'])->name('login');
    Route::post('/login', [AuthenticationController::class, 'storeLogin'])->middleware('throttle:login')->name('login.store');

    Route::get('/login/verify', [TwoFactorController::class, 'show'])->name('login.verify');
    Route::post('/login/verify', [TwoFactorController::class, 'verify'])->middleware('throttle:two-factor')->name('login.verify.store');
    Route::post('/login/verify/resend', [TwoFactorController::class, 'resend'])->middleware('throttle:two-factor-resend')->name('login.verify.resend');
    Route::post('/login/verify/cancel', [TwoFactorController::class, 'cancel'])->name('login.verify.cancel');

    Route::get('/forgot-password', [PasswordResetController::class, 'requestForm'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'sendResetLink'])->middleware('throttle:password-reset')->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'resetForm'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:password-reset')->name('password.update');
});

// Shared authenticated routes (all signed-in users)
Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [AuthenticationController::class, 'destroy'])->name('logout');
    Route::get('/account', AccountController::class)->name('account');
    Route::get('/change-password', [FirstPasswordController::class, 'show'])->name('password.change');
    Route::post('/change-password', [FirstPasswordController::class, 'update'])->name('password.change.update');
    Route::get('/assets/{asset}/lifecycle', [AssetLifecycleController::class, 'show'])->name('assets.lifecycle');
    Route::get('/operations/brands/options', [BrandController::class, 'options'])->name('operations.brands.options');
});
