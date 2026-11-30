<?php

use App\Http\Controllers\Api\V1\ClassifyController;
use App\Http\Controllers\HealthController;
use App\Http\Middleware\EnsureHcrApiIsEnabled;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->middleware(EnsureHcrApiIsEnabled::class)->group(function () {
    Route::get('health', HealthController::class)->name('health');

    Route::post('classify', [ClassifyController::class, 'store'])->name('classify');
});
