<?php

use App\Http\Modules\Auditoria\Controller\AuditController;
use App\Http\Modules\Pilas\Controller\PileController;
use Illuminate\Support\Facades\Route;

/**
 * Módulo Técnico › Seguimiento de pilas (por torre / centro de costos).
 */
Route::prefix('pilas')->middleware(['auth:sanctum', 'project', 'permission:pilas.ver'])->group(function () {
    Route::get('/towers', [PileController::class, 'towers']);
    Route::get('/towers/{tower}', [PileController::class, 'tower'])->whereNumber('tower');
    Route::get('/towers/{tower}/version', [PileController::class, 'version'])->whereNumber('tower');
    Route::get('/towers/{tower}/exportar', [PileController::class, 'export'])->whereNumber('tower');
    Route::get('/piles/{pile}', [PileController::class, 'pile'])->whereNumber('pile');
    Route::get('/towers/{tower}/historial', [AuditController::class, 'pilesOfTower'])->whereNumber('tower');
    Route::get('/piles/{pile}/historial', [AuditController::class, 'pile'])->whereNumber('pile');
    Route::get('/materiales', [PileController::class, 'materials']);

    // Avance de excavación
    Route::middleware('permission:pilas.registrar')->group(function () {
        Route::post('/piles/{pile}/avances', [PileController::class, 'storeProgress'])->whereNumber('pile');
        Route::post('/towers/{tower}/avances', [PileController::class, 'storeBatch'])->whereNumber('tower');
        Route::put('/avances/{log}', [PileController::class, 'updateProgress'])->whereNumber('log');
        // Con soporte adjunto (multipart): PHP no lee archivos en PUT
        Route::post('/avances/{log}', [PileController::class, 'updateProgress'])->whereNumber('log');
        Route::delete('/avances/{log}', [PileController::class, 'destroyProgress'])->whereNumber('log');
    });

    // Acero instalado y vaciado
    Route::middleware('permission:pilas.vaciado')->group(function () {
        Route::post('/piles/{pile}/acero', [PileController::class, 'storeSteel'])->whereNumber('pile');
        Route::delete('/piles/{pile}/acero', [PileController::class, 'destroySteel'])->whereNumber('pile');
        Route::post('/piles/{pile}/vaciado', [PileController::class, 'storePour'])->whereNumber('pile');
        Route::delete('/piles/{pile}/vaciado', [PileController::class, 'destroyPour'])->whereNumber('pile');
    });

    // Parametrización
    Route::middleware('permission:pilas.parametrizar')->group(function () {
        Route::post('/towers/{tower}/pilas', [PileController::class, 'storePile'])->whereNumber('tower');
        Route::put('/piles/{pile}', [PileController::class, 'updatePile'])->whereNumber('pile');
        Route::delete('/piles/{pile}', [PileController::class, 'destroyPile'])->whereNumber('pile');
        Route::put('/towers/{tower}/ejes', [PileController::class, 'updateAxes'])->whereNumber('tower');
        Route::post('/towers/{tower}/copiar', [PileController::class, 'copyGeometry'])->whereNumber('tower');
        Route::delete('/towers/{tower}/geometria', [PileController::class, 'clearGeometry'])->whereNumber('tower');
        Route::put('/towers/{tower}/profundidades', [PileController::class, 'applyDepths'])->whereNumber('tower');
        Route::put('/towers/{tower}/estratos', [PileController::class, 'updateStrata'])->whereNumber('tower');
        Route::post('/materiales', [PileController::class, 'storeMaterial']);
        Route::put('/materiales/{material}', [PileController::class, 'updateMaterial'])->whereNumber('material');
        Route::delete('/materiales/{material}', [PileController::class, 'destroyMaterial'])->whereNumber('material');
        Route::post('/towers/{tower}/plantilla', [PileController::class, 'loadTemplate'])->whereNumber('tower');
    });
});
