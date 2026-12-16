<?php

use App\Http\Controllers\Api\ZoneSyncController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::get('/zona/bootstrap', [ZoneSyncController::class, 'bootstrap'])->name('api.zona.bootstrap');
Route::post('/zona/sync', [ZoneSyncController::class, 'sync'])->name('api.zona.sync');
