<?php

use App\Http\Controllers\ForecastController;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:api')->group(function () {
    Route::get('/locations', [ForecastController::class, 'locations']);

    Route::prefix('/locations/{location}')->group(function () {
        Route::get('/runs', [ForecastController::class, 'runs']);
        Route::get('/forecasts/daily', [ForecastController::class, 'daily']);
        Route::get('/forecasts/hourly', [ForecastController::class, 'hourly']);
        Route::get('/forecasts/daily/{date}/history', [ForecastController::class, 'history']);
    });
});
