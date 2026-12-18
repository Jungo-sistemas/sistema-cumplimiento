<?php

use App\Cascadeo\Http\Controllers\CascadeoCaptureController;
use App\Cascadeo\Http\Controllers\CascadeoController;
use App\Cascadeo\Http\Controllers\CascadeoGroupController;
use App\Cascadeo\Http\Controllers\CascadeoImportLogController;
use App\Cascadeo\Http\Controllers\CascadeoSubmissionController;
use App\Cascadeo\Http\Controllers\CascadeoSummaryController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Cascadeo de objetivos (piloto MDI)
|--------------------------------------------------------------------------
|
| Las carga CascadeoServiceProvider solo con el módulo encendido
| (CASCADEO_ENABLED). Mismos middlewares que el resto del sistema.
|
*/

Route::middleware(['web', 'auth', 'license.active', 'kpi.restrict', 'module.access'])->group(function () {
    Route::get('/cascadeo', [CascadeoController::class, 'index'])
        ->name('cascadeo.index');

    // Vista de grupo: unidades de negocio y sus objetivos (superadmin y directores de grupo)
    Route::get('/cascadeo/grupo', [CascadeoGroupController::class, 'index'])
        ->name('cascadeo.grupo');

    // Resumen: árbol de cumplimiento y mapa de calor de la rama del usuario
    Route::get('/cascadeo/resumen', [CascadeoSummaryController::class, 'index'])
        ->name('cascadeo.summary');

    // Captura y cierre de mes (solo admin de la empresa) — antes de {orgNode}
    Route::prefix('cascadeo/captura')->name('cascadeo.capture.')->group(function () {
        Route::get('/', [CascadeoCaptureController::class, 'index'])->name('index');
        Route::post('/', [CascadeoCaptureController::class, 'save'])->name('save');
        Route::get('/plantilla', [CascadeoCaptureController::class, 'template'])->name('template');
        Route::post('/importar', [CascadeoCaptureController::class, 'import'])->name('import');
        Route::get('/excel', [CascadeoCaptureController::class, 'workbook'])->name('workbook');
        Route::post('/excel', [CascadeoCaptureController::class, 'importWorkbook'])->name('workbook.import');
        Route::post('/cerrar', [CascadeoCaptureController::class, 'close'])->name('close');
        Route::post('/reabrir', [CascadeoCaptureController::class, 'reopen'])->name('reopen');
    });

    // Bitácora de cargas y lo que tiene cada mes por fuente (solo admin)
    Route::get('/cascadeo/cargas', [CascadeoImportLogController::class, 'index'])->name('cascadeo.imports.index');

    // Captura con validación: quien captura reales sin ser admin, y quien los valida (CaptureRights)
    Route::get('/cascadeo/mis-capturas', [CascadeoSubmissionController::class, 'index'])->name('cascadeo.submissions.index');
    Route::post('/cascadeo/mis-capturas', [CascadeoSubmissionController::class, 'store'])->name('cascadeo.submissions.store');
    Route::get('/cascadeo/validar', [CascadeoSubmissionController::class, 'validations'])->name('cascadeo.validations.index');
    Route::post('/cascadeo/validar', [CascadeoSubmissionController::class, 'decide'])->name('cascadeo.validations.decide');

    Route::get('/cascadeo/{orgNode}', [CascadeoController::class, 'show'])
        ->whereNumber('orgNode')
        ->name('cascadeo.show');
});
