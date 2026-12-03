<?php

use App\Http\Controllers\ApiController;
use App\Http\Middleware\EnsureDailyBackup;
use Illuminate\Support\Facades\Route;

Route::view('/', 'app')->middleware(EnsureDailyBackup::class);

Route::prefix('api')->group(function () {
    Route::match(['get', 'post'], 'first-run', [ApiController::class, 'firstRun']);
    Route::post('login', [ApiController::class, 'login']);
    Route::post('logout', [ApiController::class, 'logout']);
    Route::get('me', [ApiController::class, 'me']);
    Route::get('import-report', [ApiController::class, 'importReport']);
    Route::post('{action}', [ApiController::class, 'act']);
});
