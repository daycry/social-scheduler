<?php

use App\Http\Controllers\Canva\CanvaController;
use Illuminate\Support\Facades\Route;

/*
| Integracion oficial con Canva (T-16), por marca. Se carga desde routes/web.php. La conexion OAuth se inicia con POST (CSRF);
| `canva/callback` es la Redirect URL y `canva/return` la Return URL que se registran en Canva Developers.
*/

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('brands/{brand}/canva', [CanvaController::class, 'index'])->whereUuid('brand')->name('canva.index');
    Route::get('brands/{brand}/canva/status', [CanvaController::class, 'status'])->whereUuid('brand')->name('canva.status');
    Route::post('brands/{brand}/canva/connect', [CanvaController::class, 'connect'])->middleware('throttle:canva-connect')->whereUuid('brand')->name('canva.connect');
    Route::delete('brands/{brand}/canva', [CanvaController::class, 'disconnect'])->whereUuid('brand')->name('canva.disconnect');
    Route::get('canva/callback', [CanvaController::class, 'callback'])->middleware('throttle:canva-connect')->name('canva.callback');
    Route::get('canva/return', [CanvaController::class, 'return'])->middleware('throttle:canva-connect')->name('canva.return');

    Route::middleware('throttle:canva')->group(function () {
        Route::get('brands/{brand}/canva/designs', [CanvaController::class, 'designs'])->whereUuid('brand')->name('canva.designs.index');
        Route::post('brands/{brand}/canva/designs', [CanvaController::class, 'createDesign'])->whereUuid('brand')->name('canva.designs.store');
        Route::get('brands/{brand}/canva/designs/{design}', [CanvaController::class, 'showDesign'])->whereUuid('brand')->name('canva.designs.show');
        Route::post('brands/{brand}/canva/exports', [CanvaController::class, 'storeExport'])->whereUuid('brand')->name('canva.exports.store');
        Route::post('brands/{brand}/canva/uploads', [CanvaController::class, 'storeUpload'])->whereUuid('brand')->name('canva.uploads.store');
        Route::get('brands/{brand}/canva/templates', [CanvaController::class, 'templates'])->whereUuid('brand')->name('canva.templates.index');
        Route::get('brands/{brand}/canva/templates/{template}/dataset', [CanvaController::class, 'templateDataset'])->whereUuid('brand')->name('canva.templates.dataset');
        Route::post('brands/{brand}/canva/autofills', [CanvaController::class, 'storeAutofill'])->whereUuid('brand')->name('canva.autofills.store');
        Route::get('brands/{brand}/canva/jobs/{job}', [CanvaController::class, 'showJob'])->whereUuid(['brand', 'job'])->name('canva.jobs.show');
    });
});
