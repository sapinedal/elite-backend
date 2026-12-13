<?php

use App\Http\Modules\Configuracion\Controller\ConfiguracionController;
use App\Http\Modules\Configuracion\Controller\ProjectController;
use App\Http\Modules\Configuracion\Controller\ProveedorController;
use App\Http\Modules\Configuracion\Controller\TowerController;
use App\Http\Modules\Auditoria\Controller\AuditController;
use Illuminate\Support\Facades\Route;

Route::prefix('configuracion')->middleware('auth:sanctum')->group(function () {
    Route::get('projects', [ProjectController::class, 'index'])->middleware('permission:proyectos.ver|configuracion.ver');
    Route::post('projects', [ProjectController::class, 'store'])->middleware('permission:proyectos.crear|configuracion.editar');
    Route::get('projects/{project}', [ProjectController::class, 'show'])->middleware('permission:proyectos.ver|configuracion.ver');
    Route::put('projects/{project}', [ProjectController::class, 'update'])->middleware('permission:proyectos.editar|configuracion.editar');
    Route::delete('projects/{project}', [ProjectController::class, 'destroy'])->middleware('permission:proyectos.eliminar|configuracion.editar');

    // Proyectos visibles para el usuario autenticado (selector de proyecto activo)
    Route::get('my-projects', [ProjectController::class, 'myProjects']);

    // Usuarios asignados a cada proyecto
    Route::get('projects/{project}/users', [ProjectController::class, 'users'])->middleware('permission:proyectos.ver|configuracion.ver');
    Route::put('projects/{project}/users', [ProjectController::class, 'syncUsers'])->middleware('permission:proyectos.editar|configuracion.editar');

    Route::get('projects/{project}/towers', [TowerController::class, 'index'])->middleware('permission:proyectos.ver|configuracion.ver');
    Route::post('projects/{project}/towers', [TowerController::class, 'store'])->middleware('permission:proyectos.crear|configuracion.editar');
    Route::put('towers/{tower}', [TowerController::class, 'update'])->middleware('permission:proyectos.editar|configuracion.editar');
    Route::delete('towers/{tower}', [TowerController::class, 'destroy'])->middleware('permission:proyectos.eliminar|configuracion.editar');

    // Auditoría: quién hizo qué en el proyecto y en cada centro de costos
    Route::get('projects/{project}/historial', [AuditController::class, 'project'])->middleware('permission:proyectos.ver|configuracion.ver');
    Route::get('towers/{tower}/historial', [AuditController::class, 'tower'])->middleware('permission:proyectos.ver|configuracion.ver');

    Route::get('areas', [ConfiguracionController::class, 'getAreas']);
    Route::post('areas', [ConfiguracionController::class, 'storeArea'])->middleware('permission:configuracion.editar');
    Route::put('areas/{area}', [ConfiguracionController::class, 'updateArea'])->middleware('permission:configuracion.editar');
    Route::delete('areas/{area}', [ConfiguracionController::class, 'destroyArea'])->middleware('permission:configuracion.editar');
    
    Route::get('areas/{area}/positions', [ConfiguracionController::class, 'getPositions']);
    Route::post('positions', [ConfiguracionController::class, 'storePosition'])->middleware('permission:configuracion.editar');
    Route::put('positions/{position}', [ConfiguracionController::class, 'updatePosition'])->middleware('permission:configuracion.editar');
    Route::delete('positions/{position}', [ConfiguracionController::class, 'destroyPosition'])->middleware('permission:configuracion.editar');

    // Proveedores (se crean desde Contratación)
    Route::get('proveedores', [ProveedorController::class, 'index'])->middleware('permission:proveedores.ver');
    Route::put('proveedores/{proveedor}', [ProveedorController::class, 'update'])->middleware('permission:proveedores.editar');
    Route::delete('proveedores/{proveedor}', [ProveedorController::class, 'destroy'])->middleware('permission:proveedores.eliminar');
});
