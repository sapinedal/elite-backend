<?php

use App\Http\Modules\Documental\Controller\DocumentalController;
use App\Http\Modules\Documental\Controller\DocumentEditorController;
use App\Http\Modules\Documental\Controller\DesktopKeyController;
use App\Http\Modules\Documental\Controller\ProjectDocumentController;
use Illuminate\Support\Facades\Route;

/**
 * Rutas modulares para el Módulo de Gestión Documental (S3 / DigitalOcean Spaces).
 * El acceso al módulo exige `documental.ver`; las acciones (subir, crear, renombrar, eliminar)
 * se validan en DocumentalService combinando los permisos del rol con las restricciones por carpeta.
 */
Route::prefix('documental')->middleware(['auth:sanctum', 'permission:documental.ver', 'project'])->group(function () {

    // Navegación del bucket S3 y listado de contenidos
    Route::get('/', [DocumentalController::class, 'index']);

    // Crear carpetas en el bucket
    Route::post('/folders', [DocumentalController::class, 'createFolder']);

    // Subir archivos a una carpeta del bucket
    Route::post('/upload', [DocumentalController::class, 'upload']);

    // Eliminar archivo o carpeta
    Route::delete('/item', [DocumentalController::class, 'deleteItem']);

    // Renombrar archivo o carpeta
    Route::post('/rename', [DocumentalController::class, 'renameItem']);

    // Descarga / URL firmada temporal de archivo
    Route::get('/download', [DocumentalController::class, 'download']);

    // Enlaces públicos permanentes (no caducan) de archivos
    Route::post('/share-links', [DocumentalController::class, 'createShareLink']);
    Route::delete('/share-links', [DocumentalController::class, 'revokeShareLink']);

    // Permisos efectivos del usuario (y restricciones por carpeta si administra el módulo)
    Route::get('/permissions', [DocumentalController::class, 'permissions']);

    // Editor en el navegador (ONLYOFFICE): disponibilidad, configuración firmada y archivos nuevos en blanco
    Route::get('/editor/info', [DocumentEditorController::class, 'info']);
    Route::get('/editor/config', [DocumentEditorController::class, 'config']);
    Route::post('/editor/new', [DocumentEditorController::class, 'create']);

    // Claves de escritorio propias para conectar la unidad de red (WebDAV)
    Route::get('/desktop-keys', [DesktopKeyController::class, 'index']);
    Route::post('/desktop-keys', [DesktopKeyController::class, 'store']);
    Route::delete('/desktop-keys/{key}', [DesktopKeyController::class, 'destroy'])->whereNumber('key');

    // Configuración del módulo (tamaño máximo y extensiones); la consulta la usa el formulario de subida
    Route::get('/settings', [DocumentalController::class, 'settings']);

    // Administración de restricciones por carpeta, configuración y auditoría
    Route::middleware('permission:documental.administrar')->group(function () {
        Route::put('/permissions/folder', [DocumentalController::class, 'syncFolderRules']);
        Route::put('/settings', [DocumentalController::class, 'updateSettings']);
        // Asignar una carpeta (y su contenido) a un proyecto, o volverla transversal
        Route::put('/project-folders', [DocumentalController::class, 'setFolderProject']);
        Route::get('/logs', [DocumentalController::class, 'logs']);
    });
});

/**
 * Menú de documentos del proyecto activo: qué carpeta, archivo o enlace abre cada módulo.
 */
Route::prefix('documentos-proyecto')->middleware(['auth:sanctum', 'project'])->group(function () {
    Route::get('/', [ProjectDocumentController::class, 'index'])->middleware('permission:documental.ver');
    // Vencimientos de las pólizas registradas en Contratación
    Route::get('/polizas', [ProjectDocumentController::class, 'policies'])->middleware('permission:contratacion.ver');

    Route::middleware('permission:documental.administrar')->group(function () {
        Route::get('/editores', [ProjectDocumentController::class, 'editors']);
        Route::get('/sugerencias', [ProjectDocumentController::class, 'suggestions'])->middleware('throttle:6,1');
        Route::post('/', [ProjectDocumentController::class, 'store']);
        Route::post('/lote', [ProjectDocumentController::class, 'storeMany']);
        Route::put('/{link}', [ProjectDocumentController::class, 'update'])->whereNumber('link');
        Route::delete('/{link}', [ProjectDocumentController::class, 'destroy'])->whereNumber('link');
    });
});

// Callback de guardado de ONLYOFFICE: no lleva sesión; se protege con URL firmada y el JWT del servidor de documentos
Route::post('/documental/editor/callback', [DocumentEditorController::class, 'callback'])
    ->middleware(['signed:relative', 'throttle:120,1'])
    ->name('documental.editor.callback');

// Enlace público permanente: sin sesión, se protege con el token aleatorio y se puede revocar
Route::get('/documental/public/{token}', [DocumentalController::class, 'openShareLink'])
    ->where('token', '[A-Za-z0-9]{48}')
    ->middleware('throttle:60,1')
    ->name('documental.share');
