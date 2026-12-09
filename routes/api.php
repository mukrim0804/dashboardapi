<?php

use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\WeatherController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class)->name('api.health');

Route::prefix('weather')
    ->name('api.weather.')
    ->middleware('throttle:weather-api')
    ->group(function (): void {
        Route::get('/', [WeatherController::class, 'index'])->name('index');
        Route::get('/cities', [WeatherController::class, 'cities'])->name('cities');
        Route::post('/cache/clear', [WeatherController::class, 'clearCache'])->name('cache.clear');
    });
