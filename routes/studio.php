<?php

use App\Http\Controllers\Studio\MediaThumbnailController;
use App\Http\Controllers\Studio\StudioController;
use App\Http\Controllers\Studio\StudioFontController;
use Illuminate\Support\Facades\Route;

require __DIR__.'/studio-bulk.php';
require __DIR__.'/studio-datasets.php';
require __DIR__.'/studio-collab.php';

// Loaded by routes/web.php and inherits its web middleware.
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('brands/{brand}/studio/fonts', [StudioFontController::class, 'index'])->whereUuid('brand')->name('studio.fonts.index');
    Route::post('brands/{brand}/studio/fonts', [StudioFontController::class, 'store'])->whereUuid('brand')->name('studio.fonts.store');
    Route::get('brands/{brand}/studio/fonts/{font}', [StudioFontController::class, 'show'])->whereUuid(['brand', 'font'])->name('studio.fonts.show');
    Route::delete('brands/{brand}/studio/fonts/{font}', [StudioFontController::class, 'destroy'])->whereUuid(['brand', 'font'])->name('studio.fonts.destroy');
    Route::post('brands/{brand}/studio/fonts/{font}/archive', [StudioFontController::class, 'archive'])->whereUuid(['brand', 'font'])->name('studio.fonts.archive');
    Route::post('brands/{brand}/studio/fonts/{font}/restore', [StudioFontController::class, 'restore'])->whereUuid(['brand', 'font'])->name('studio.fonts.restore');
    Route::get('brands/{brand}/studio/fonts/{font}/file', [StudioFontController::class, 'file'])->whereUuid(['brand', 'font'])->name('studio.fonts.file');
    Route::get('studio', [StudioController::class, 'index'])->name('studio.index');
    Route::get('studio/templates', [StudioController::class, 'templates'])->name('studio.templates.index');
    Route::get('brands/{brand}/studio/designs', [StudioController::class, 'indexBrand'])->whereUuid('brand')->name('studio.designs.index');
    Route::post('brands/{brand}/studio/designs', [StudioController::class, 'store'])->whereUuid('brand')->name('studio.designs.store');
    Route::post('brands/{brand}/studio/designs/from-image', [StudioController::class, 'fromImage'])->whereUuid('brand')->name('studio.designs.from-image');
    Route::get('studio/designs/{design}/edit', [StudioController::class, 'edit'])->whereUuid('design')->name('studio.designs.edit');
    Route::get('studio/designs/{design}', [StudioController::class, 'show'])->whereUuid('design')->name('studio.designs.show');
    Route::patch('studio/designs/{design}', [StudioController::class, 'update'])->whereUuid('design')->name('studio.designs.update');
    Route::delete('studio/designs/{design}', [StudioController::class, 'destroy'])->whereUuid('design')->name('studio.designs.destroy');
    Route::post('studio/designs/{design}/duplicate', [StudioController::class, 'duplicate'])->whereUuid('design')->name('studio.designs.duplicate');
    Route::post('studio/designs/{design}/restore', [StudioController::class, 'restore'])->withTrashed()->whereUuid('design')->name('studio.designs.restore');
    Route::delete('studio/designs/{design}/permanent', [StudioController::class, 'forceDestroy'])->withTrashed()->whereUuid('design')->name('studio.designs.force-destroy');
    Route::delete('studio/designs/{design}/template', [StudioController::class, 'releaseTemplate'])->whereUuid('design')->name('studio.designs.template.destroy');
    foreach (['template', 'instantiate', 'resize', 'variants', 'apply-kit'] as $operation) {
        Route::post('studio/designs/{design}/'.$operation, [StudioController::class, 'automation'])
            ->defaults('operation', $operation)->whereUuid('design')->name('studio.designs.'.$operation);
    }
    Route::get('brands/{brand}/studio/brand-kit', [StudioController::class, 'kit'])->whereUuid('brand')->name('studio.kit.show');
    Route::put('brands/{brand}/studio/brand-kit', [StudioController::class, 'updateKit'])->whereUuid('brand')->name('studio.kit.update');
    Route::post('brands/{brand}/studio/assets', [StudioController::class, 'attachAsset'])->whereUuid('brand')->name('studio.assets.store');
    Route::get('brands/{brand}/studio/assets/{media}/thumbnail', MediaThumbnailController::class)->whereUuid(['brand', 'media'])->name('studio.assets.thumbnail');
    Route::get('brands/{brand}/studio/assets/{media}/file', [StudioController::class, 'assetFile'])->whereUuid(['brand', 'media'])->name('studio.assets.file');
    Route::get('brands/{brand}/studio/folders', [StudioController::class, 'folders'])->whereUuid('brand')->name('studio.folders.index');
    Route::post('brands/{brand}/studio/folders', [StudioController::class, 'storeFolder'])->whereUuid('brand')->name('studio.folders.store');
    Route::patch('studio/folders/{folder}', [StudioController::class, 'updateFolder'])->whereUuid('folder')->name('studio.folders.update');
    Route::patch('studio/designs/{design}/folder', [StudioController::class, 'moveDesign'])->whereUuid('design')->name('studio.designs.move');
    Route::delete('studio/folders/{folder}', [StudioController::class, 'destroyFolder'])->whereUuid('folder')->name('studio.folders.destroy');
    Route::get('studio/designs/{design}/exports', [StudioController::class, 'exports'])->whereUuid('design')->name('studio.exports.index');
    Route::post('studio/designs/{design}/exports', [StudioController::class, 'registerExport'])->whereUuid('design')->name('studio.exports.store');
    Route::post('studio/designs/{design}/render', [StudioController::class, 'renderExport'])->whereUuid('design')->middleware('throttle:studio-exports')->name('studio.exports.render');
    Route::post('studio/designs/{design}/batch-export', [StudioController::class, 'batchExport'])->whereUuid('design')->middleware('throttle:studio-exports')->name('studio.exports.batch');
    Route::get('studio/exports/{export}', [StudioController::class, 'showExport'])->whereUuid('export')->name('studio.exports.show');
    Route::post('studio/exports/{export}/resources', [StudioController::class, 'saveResources'])->whereUuid('export')->name('studio.exports.resources');
    Route::post('studio/exports/{export}/post', [StudioController::class, 'createPost'])->whereUuid('export')->name('studio.exports.post');
    Route::post('studio/exports/{export}/cancel', [StudioController::class, 'cancelExport'])->whereUuid('export')->name('studio.exports.cancel');
    Route::post('studio/exports/{export}/retry', [StudioController::class, 'retryExport'])->whereUuid('export')->middleware('throttle:studio-exports')->name('studio.exports.retry');
});

require __DIR__.'/studio-images.php';
require __DIR__.'/studio-ai.php';
require __DIR__.'/studio-captions.php';
