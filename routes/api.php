<?php

use App\Http\Controllers\Api\BranchSyncController;
use App\Http\Controllers\Api\ZoneSyncController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\PosTerminalController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Auth API (Sanctum tokens para PC/Móvil + PIN offline)
Route::post('/auth/login', [AuthController::class, 'apiLogin'])->name('api.auth.login');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user', fn (Request $request) => $request->user());
    Route::get('/auth/me', [AuthController::class, 'apiMe'])->name('api.auth.me');
    Route::post('/auth/verify-pin', [AuthController::class, 'apiVerifyPin'])->name('api.auth.verify-pin');
    Route::post('/auth/logout', [AuthController::class, 'apiLogout'])->name('api.auth.logout');

    // Etapa 2: Vendedores de Zona Offline
    Route::get('/zona/bootstrap', [ZoneSyncController::class, 'bootstrap'])->name('api.zona.bootstrap');
    Route::post('/zona/sync', [ZoneSyncController::class, 'sync'])->name('api.zona.sync');

    // Etapas 4B/4C/4D: Sucursal/POS Offline + Heartbeat de Terminales
    Route::get('/branch/bootstrap', [BranchSyncController::class, 'bootstrap'])->name('api.branch.bootstrap');
    Route::post('/branch/sync', [BranchSyncController::class, 'sync'])->name('api.branch.sync');
    Route::post('/pos/heartbeat', [PosTerminalController::class, 'heartbeat'])->name('api.pos.heartbeat');
});
