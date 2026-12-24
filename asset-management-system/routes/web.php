<?php

use App\Http\Controllers\Auth\AuthenticationController;
use Illuminate\Support\Facades\Route;

// Public landing & information pages
Route::get('/', [AuthenticationController::class, 'dashboard'])->name('home');
Route::get('/about', [AuthenticationController::class, 'about'])->name('about');

// Modular domain route files
require __DIR__.'/auth.php';
require __DIR__.'/support.php';
require __DIR__.'/admin.php';
require __DIR__.'/master-data.php';
require __DIR__.'/assets.php';
require __DIR__.'/operations.php';
require __DIR__.'/purchases.php';
require __DIR__.'/consumables.php';
require __DIR__.'/maintenance.php';
require __DIR__.'/disposals.php';
require __DIR__.'/reports.php';
require __DIR__.'/portals.php';
