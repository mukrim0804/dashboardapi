<?php

use App\Http\Controllers\Api\WeatherController;
use Illuminate\Support\Facades\Route;

Route::prefix('weather')->name('api.weather.')->group(function (): void {
    Route::get('/', [WeatherController::class, 'index'])->name('index');
    Route::get('/cities', [WeatherController::class, 'cities'])->name('cities');
    Route::post('/cache/clear', [WeatherController::class, 'clearCache'])->name('cache.clear');
});
