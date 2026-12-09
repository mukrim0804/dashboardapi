<?php

use App\Http\Controllers\ApiDocsController;
use App\Http\Controllers\WeatherDashboardController;
use Illuminate\Support\Facades\Route;

Route::get('/', [WeatherDashboardController::class, 'index'])->name('dashboard.index');
Route::get('/lang/{locale}', [WeatherDashboardController::class, 'switchLocale'])
    ->whereIn('locale', ['id', 'en'])
    ->name('lang.switch');

Route::get('/docs/api', [ApiDocsController::class, 'ui'])->name('docs.api');
Route::get('/docs/openapi.json', [ApiDocsController::class, 'spec'])->name('docs.openapi');
