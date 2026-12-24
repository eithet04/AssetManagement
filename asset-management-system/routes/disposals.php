<?php

use App\Http\Controllers\Operations\VerificationDisposalController;
use Illuminate\Support\Facades\Route;

// Physical verification & asset disposals
Route::middleware('auth.operations')->prefix('operations')->name('operations.')->group(function (): void {
    Route::get('/verification', [VerificationDisposalController::class, 'verifications'])->name('verification');
    Route::post('/verification', [VerificationDisposalController::class, 'storeVerification'])->name('verification.store');
    Route::get('/disposals', [VerificationDisposalController::class, 'disposals'])->name('disposals');
    Route::post('/disposals', [VerificationDisposalController::class, 'storeDisposal'])->name('disposals.store');
});
