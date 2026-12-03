<?php

use App\Http\Controllers\ApiController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'app');

Route::prefix('api')->group(function () {
    Route::post('login', [ApiController::class, 'login']);
    Route::post('logout', [ApiController::class, 'logout']);
    Route::get('me', [ApiController::class, 'me']);
    Route::get('import-report', [ApiController::class, 'importReport']);
    Route::post('{action}', [ApiController::class, 'act']);
});
