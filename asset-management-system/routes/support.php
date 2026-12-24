<?php

use App\Http\Controllers\SupportController;
use Illuminate\Support\Facades\Route;

// Public & authenticated support conversations
Route::get('/support', [SupportController::class, 'index'])->name('support.index');
Route::post('/support', [SupportController::class, 'store'])->middleware('throttle:5,1')->name('support.store');
Route::get('/support/{conversation}', [SupportController::class, 'show'])->name('support.show');
Route::post('/support/{conversation}/reply', [SupportController::class, 'reply'])->middleware('throttle:15,1')->name('support.reply');
Route::patch('/support/{conversation}/status', [SupportController::class, 'status'])->middleware('auth.admin')->name('support.status');
