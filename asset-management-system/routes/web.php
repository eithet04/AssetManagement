<?php

use App\Http\Controllers\Auth\AuthenticationController;
use App\Http\Controllers\SupportController;
use Illuminate\Support\Facades\Route;

// Public landing & information pages
Route::get('/', [AuthenticationController::class, 'dashboard'])->name('home');
Route::get('/about', [AuthenticationController::class, 'about'])->name('about');

// Public & authenticated support conversations
Route::get('/support', [SupportController::class, 'index'])->name('support.index');
Route::post('/support', [SupportController::class, 'store'])->middleware('throttle:5,1')->name('support.store');
Route::get('/support/{conversation}', [SupportController::class, 'show'])->name('support.show');
Route::post('/support/{conversation}/reply', [SupportController::class, 'reply'])->middleware('throttle:15,1')->name('support.reply');
Route::patch('/support/{conversation}/status', [SupportController::class, 'status'])->middleware('auth.admin')->name('support.status');

// Modular domain route files
require __DIR__.'/auth.php';
require __DIR__.'/admin.php';
require __DIR__.'/operations.php';
require __DIR__.'/consumables.php';
require __DIR__.'/portals.php';
