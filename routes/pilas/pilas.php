<?php

use App\Http\Modules\Pilas\Controller\PileController;
use Illuminate\Support\Facades\Route;

/**
 * Módulo Técnico › Seguimiento de pilas (por torre / centro de costos).
 */
Route::prefix('pilas')->middleware(['auth:sanctum', 'project', 'permission:pilas.ver'])->group(function () {
    Route::get('/towers', [PileController::class, 'towers']);
    Route::get('/towers/{tower}', [PileController::class, 'tower'])->whereNumber('tower');
    Route::get('/piles/{pile}', [PileController::class, 'pile'])->whereNumber('pile');

    // Avance de excavación
    Route::middleware('permission:pilas.registrar')->group(function () {
        Route::post('/piles/{pile}/avances', [PileController::class, 'storeProgress'])->whereNumber('pile');
        Route::post('/towers/{tower}/avances', [PileController::class, 'storeBatch'])->whereNumber('tower');
        Route::put('/avances/{log}', [PileController::class, 'updateProgress'])->whereNumber('log');
        Route::delete('/avances/{log}', [PileController::class, 'destroyProgress'])->whereNumber('log');
    });

    // Vaciado
    Route::middleware('permission:pilas.vaciado')->group(function () {
        Route::post('/piles/{pile}/vaciado', [PileController::class, 'storePour'])->whereNumber('pile');
        Route::delete('/piles/{pile}/vaciado', [PileController::class, 'destroyPour'])->whereNumber('pile');
    });

    // Parametrización
    Route::middleware('permission:pilas.parametrizar')->group(function () {
        Route::put('/piles/{pile}', [PileController::class, 'updatePile'])->whereNumber('pile');
        Route::put('/towers/{tower}/profundidades', [PileController::class, 'applyDepths'])->whereNumber('tower');
        Route::put('/towers/{tower}/estratos', [PileController::class, 'updateStrata'])->whereNumber('tower');
        Route::post('/towers/{tower}/plantilla', [PileController::class, 'loadTemplate'])->whereNumber('tower');
    });
});
