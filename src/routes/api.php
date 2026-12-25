<?php

use App\Http\Controllers\Api\TariffController;
use Illuminate\Support\Facades\Route;

Route::get('/tariff/stations', [TariffController::class, 'stations']);
Route::get('/tariff/cargos', [TariffController::class, 'cargoes']);
Route::get('/tariff/wagons', [TariffController::class, 'wagons']);
Route::get('/tariff/stations/search', [TariffController::class, 'searchStations']);
Route::get('/tariff/stations/{esr}/check', [TariffController::class, 'checkStation']);
Route::post('/tariff/distance', [TariffController::class, 'distance']);
Route::post('/tariff/route', [TariffController::class, 'route']);
Route::post('/tariff/calculate', [TariffController::class, 'calculate']);

// Машиночитаемая спецификация API (OpenAPI 3.1). Канонический файл — docs/openapi.yaml,
// копия для отдачи статикой — src/public/openapi.yaml (nginx: GET /openapi.yaml).
Route::get('/openapi', fn () => response(
    file_get_contents(public_path('openapi.yaml')),
    200,
    ['Content-Type' => 'application/yaml; charset=utf-8'],
));
