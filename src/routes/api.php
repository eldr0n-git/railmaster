<?php

use App\Http\Controllers\Api\TariffController;
use Illuminate\Support\Facades\Route;

Route::get('/tariff/stations', [TariffController::class, 'stations']);
Route::get('/tariff/stations/search', [TariffController::class, 'searchStations']);
Route::get('/tariff/stations/{esr}/check', [TariffController::class, 'checkStation']);
Route::post('/tariff/distance', [TariffController::class, 'distance']);
Route::post('/tariff/route', [TariffController::class, 'route']);
Route::post('/tariff/calculate', [TariffController::class, 'calculate']);
