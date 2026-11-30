<?php

use App\Http\Controllers\DemoController;
use App\Http\Controllers\ServiceWorkerController;
use Illuminate\Support\Facades\Route;

Route::get('/', [DemoController::class, 'show'])->name('home');
Route::post('demo/classify', [DemoController::class, 'classify'])->name('demo.classify');
Route::get('sw.js', ServiceWorkerController::class)->name('service-worker');

if (config('auth.enabled')) {
    Route::middleware(['auth', 'verified'])->group(function () {
        Route::view('dashboard', 'dashboard')->name('dashboard');
    });

    require __DIR__.'/settings.php';
}
