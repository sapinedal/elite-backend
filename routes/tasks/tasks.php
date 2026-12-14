<?php

use App\Http\Modules\Tasks\Controller\TaskController;
use Illuminate\Support\Facades\Route;

Route::prefix('tasks')->middleware(['auth:sanctum', 'project'])->group(function () {
    // Bitácora abierta para todo el personal autenticado, limitada a sus proyectos (TaskPolicy)
    Route::get('/', [TaskController::class, 'index']);
    Route::post('/', [TaskController::class, 'store']);
    // Debe ir antes de /{task} para que no se interprete como un ID
    Route::get('/assignable-users', [TaskController::class, 'assignableUsers']);
    // Reporte de tiempos por área (permiso bitacora.reporte_tiempos / bitacora.reporte_tiempos_todas)
    Route::get('/time-report/options', [TaskController::class, 'timeReportOptions']);
    Route::get('/time-report', [TaskController::class, 'timeReport']);
    Route::get('/{task}', [TaskController::class, 'show']);
    Route::put('/{task}', [TaskController::class, 'update']);
    Route::delete('/{task}', [TaskController::class, 'destroy']);
    
    // Dailys y observaciones
    Route::post('/{task}/observations', [TaskController::class, 'storeObservation']);
});
