<?php

use App\Http\Controllers\ForecastController;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:api')->group(function () {
    Route::get('/locations', [ForecastController::class, 'locations']);

    // Ids that cannot be a bigint are a 404, not a database error.
    Route::prefix('/locations/{location}')->where(['location' => '[0-9]{1,18}'])->group(function () {
        Route::get('/runs', [ForecastController::class, 'runs']);
        Route::get('/forecasts/daily', [ForecastController::class, 'daily']);
        Route::get('/forecasts/hourly', [ForecastController::class, 'hourly']);
        Route::get('/forecasts/daily/{date}/history', [ForecastController::class, 'history']);
    });
});
