<?php

use App\Http\Modules\Obra\Controller\CostComparisonController;
use App\Http\Modules\Obra\Controller\InterventoriaController;
use App\Http\Modules\Obra\Controller\ScheduleController;
use App\Http\Modules\Obra\Controller\SiteLogController;
use App\Http\Modules\Obra\Controller\TowerBoardController;
use Illuminate\Support\Facades\Route;

/**
 * Módulo Técnico: control de obra e interventoría.
 */
Route::prefix('obra')->middleware(['auth:sanctum', 'permission:obra.ver'])->group(function () {
    // Último informe semanal de interventoría (o uno puntual con ?numero=) y la serie histórica de avance
    Route::get('/interventoria', [InterventoriaController::class, 'show']);
    // Botón "Sincronizar": trae lo nuevo de Drive (si está configurado) y carga el último informe
    Route::post('/interventoria/sincronizar', [InterventoriaController::class, 'sync'])->middleware('throttle:6,1');
});

// Fotos del registro fotográfico: enlaces firmados y temporales que entrega la API (se usan directo en <img>)
Route::get('/obra/interventoria/fotos/{numero}/{archivo}', [InterventoriaController::class, 'photo'])
    ->whereNumber('numero')
    ->where('archivo', 'foto-\\d{2,3}\\.jpg')
    ->middleware(['signed', 'throttle:240,1'])
    ->name('obra.interventoria.foto');

/**
 * Bitácora de obra: registro diario por centro de costos.
 */
Route::prefix('bitacora-obra')->middleware(['auth:sanctum', 'project', 'permission:bitacora_obra.ver'])->group(function () {
    Route::get('/towers', [SiteLogController::class, 'towers']);
    Route::get('/towers/{tower}', [SiteLogController::class, 'index'])->whereNumber('tower');
    Route::get('/towers/{tower}/novedades', [SiteLogController::class, 'news'])->whereNumber('tower');
    Route::get('/towers/{tower}/pdf', [SiteLogController::class, 'pdf'])->whereNumber('tower');

    Route::middleware('permission:bitacora_obra.registrar')->group(function () {
        Route::post('/towers/{tower}', [SiteLogController::class, 'store'])->whereNumber('tower');
        Route::put('/registros/{log}', [SiteLogController::class, 'update'])->whereNumber('log');
        Route::post('/registros/{log}/adjuntos', [SiteLogController::class, 'attach'])->whereNumber('log');
        Route::delete('/adjuntos/{attachment}', [SiteLogController::class, 'detach'])->whereNumber('attachment');
    });
    Route::delete('/registros/{log}', [SiteLogController::class, 'destroy'])->whereNumber('log')->middleware('permission:bitacora_obra.eliminar');
});

/**
 * Programación de obra (Gantt) conectada con las tareas del Kanban.
 */
Route::prefix('programacion')->middleware(['auth:sanctum', 'project', 'permission:programacion.ver'])->group(function () {
    Route::get('/towers', [ScheduleController::class, 'towers']);
    Route::get('/towers/{tower}', [ScheduleController::class, 'show'])->whereNumber('tower');
    Route::get('/towers/{tower}/exportar', [ScheduleController::class, 'export'])->whereNumber('tower');

    Route::middleware('permission:programacion.editar')->group(function () {
        Route::get('/towers/{tower}/opciones', [ScheduleController::class, 'options'])->whereNumber('tower');
        Route::post('/towers/{tower}', [ScheduleController::class, 'store'])->whereNumber('tower');
        Route::put('/actividades/{activity}', [ScheduleController::class, 'update'])->whereNumber('activity');
        Route::delete('/actividades/{activity}', [ScheduleController::class, 'destroy'])->whereNumber('activity');
    });
});

/**
 * Comparativo gerencia: cortes mensuales leídos del Excel del presupuesto.
 */
Route::prefix('comparativo-gerencia')->middleware(['auth:sanctum', 'project', 'permission:comparativo_gerencia.ver'])->group(function () {
    Route::get('/towers', [CostComparisonController::class, 'towers']);
    Route::get('/towers/{tower}', [CostComparisonController::class, 'show'])->whereNumber('tower');

    Route::middleware('permission:comparativo_gerencia.cargar')->group(function () {
        Route::post('/towers/{tower}', [CostComparisonController::class, 'store'])->whereNumber('tower');
        Route::delete('/cortes/{cut}', [CostComparisonController::class, 'destroy'])->whereNumber('cut');
    });
});

/**
 * Tablero resumen de la torre.
 */
Route::prefix('tablero')->middleware(['auth:sanctum', 'project', 'permission:tablero.ver'])->group(function () {
    Route::get('/towers', [TowerBoardController::class, 'towers']);
    Route::get('/towers/{tower}', [TowerBoardController::class, 'show'])->whereNumber('tower');

    Route::middleware('permission:tablero.editar')->group(function () {
        Route::put('/towers/{tower}/datos', [TowerBoardController::class, 'settings'])->whereNumber('tower');
        Route::post('/towers/{tower}/memorias', [TowerBoardController::class, 'storeMemory'])->whereNumber('tower');
        Route::put('/memorias/{memory}', [TowerBoardController::class, 'updateMemory'])->whereNumber('memory');
        Route::delete('/memorias/{memory}', [TowerBoardController::class, 'destroyMemory'])->whereNumber('memory');
        Route::post('/towers/{tower}/ruta', [TowerBoardController::class, 'storeRoadmap'])->whereNumber('tower');
        Route::put('/ruta/{item}', [TowerBoardController::class, 'updateRoadmap'])->whereNumber('item');
        Route::delete('/ruta/{item}', [TowerBoardController::class, 'destroyRoadmap'])->whereNumber('item');
    });
});
