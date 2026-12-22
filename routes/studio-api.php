<?php

use App\Http\Controllers\AnalyticsApiController;
use App\Http\Controllers\Studio\StudioApiController;
use App\Http\Controllers\Studio\StudioFontController;
use App\Http\Middleware\RequireApiAbility;
use Illuminate\Support\Facades\Route;

require __DIR__.'/posts-api.php';
require __DIR__.'/api.php';
require __DIR__.'/post-workflow-api.php';
require __DIR__.'/canva-api.php';
require __DIR__.'/studio-bulk-api.php';
require __DIR__.'/studio-captions-api.php';
require __DIR__.'/studio-collab-api.php';
require __DIR__.'/studio-datasets-api.php';

// The application loads this file with the stateless api middleware, without a second prefix.
Route::prefix('api/v1')->name('api.')->middleware(['auth:sanctum', 'verified.api', 'throttle:api-v1'])->group(function () {
    Route::middleware(RequireApiAbility::class.':designs:read')->group(function () {
        Route::get('brands/{brand}/design-fonts', [StudioFontController::class, 'index'])->whereUuid('brand')->name('studio.fonts.index');
        Route::get('brands/{brand}/design-fonts/{font}', [StudioFontController::class, 'show'])->whereUuid(['brand', 'font'])->name('studio.fonts.show');
        Route::get('brands/{brand}/design-fonts/{font}/file', [StudioFontController::class, 'file'])->whereUuid(['brand', 'font'])->name('studio.fonts.file');
        Route::get('brands/{brand}/designs', [StudioApiController::class, 'index'])->whereUuid('brand')->name('studio.designs.index');
        Route::get('design-templates', [StudioApiController::class, 'templates'])->name('studio.templates.index');
        Route::get('designs/{design}', [StudioApiController::class, 'show'])->whereUuid('design')->name('studio.designs.show');
        Route::get('brands/{brand}/brand-kit', [StudioApiController::class, 'kit'])->whereUuid('brand')->name('studio.kit.show');
        Route::get('brands/{brand}/design-folders', [StudioApiController::class, 'folders'])->whereUuid('brand')->name('studio.folders.index');
        Route::get('brands/{brand}/design-assets', [StudioApiController::class, 'assets'])->whereUuid('brand')->name('studio.assets.index');
        Route::get('brands/{brand}/design-assets/{media}/file', [StudioApiController::class, 'assetFile'])->whereUuid(['brand', 'media'])->name('studio.assets.file');
        Route::get('designs/{design}/exports', [StudioApiController::class, 'exports'])->whereUuid('design')->name('studio.exports.index');
        Route::get('design-exports/{export}', [StudioApiController::class, 'showExport'])->whereUuid('export')->name('studio.exports.show');
    });
    Route::middleware(RequireApiAbility::class.':designs:write')->group(function () {
        Route::post('brands/{brand}/design-fonts', [StudioFontController::class, 'store'])->whereUuid('brand')->name('studio.fonts.store');
        Route::delete('brands/{brand}/design-fonts/{font}', [StudioFontController::class, 'destroy'])->whereUuid(['brand', 'font'])->name('studio.fonts.destroy');
        Route::post('brands/{brand}/design-fonts/{font}/archive', [StudioFontController::class, 'archive'])->whereUuid(['brand', 'font'])->name('studio.fonts.archive');
        Route::post('brands/{brand}/design-fonts/{font}/restore', [StudioFontController::class, 'restore'])->whereUuid(['brand', 'font'])->name('studio.fonts.restore');
        Route::post('brands/{brand}/designs', [StudioApiController::class, 'store'])->whereUuid('brand')->name('studio.designs.store');
        Route::patch('designs/{design}', [StudioApiController::class, 'update'])->whereUuid('design')->name('studio.designs.update');
        Route::delete('designs/{design}', [StudioApiController::class, 'destroy'])->whereUuid('design')->name('studio.designs.destroy');
        Route::post('designs/{design}/duplicate', [StudioApiController::class, 'duplicate'])->whereUuid('design')->name('studio.designs.duplicate');
        Route::post('designs/{design}/restore', [StudioApiController::class, 'restore'])->withTrashed()->whereUuid('design')->name('studio.designs.restore');
        Route::delete('designs/{design}/permanent', [StudioApiController::class, 'forceDestroy'])->withTrashed()->whereUuid('design')->name('studio.designs.force-destroy');
        Route::delete('designs/{design}/template', [StudioApiController::class, 'releaseTemplate'])->whereUuid('design')->name('studio.designs.template.destroy');
        foreach (['template', 'instantiate', 'resize', 'variants', 'apply-kit'] as $operation) {
            Route::post('designs/{design}/'.$operation, [StudioApiController::class, 'automation'])
                ->defaults('operation', $operation)->whereUuid('design')->name('studio.designs.'.$operation);
        }
        Route::put('brands/{brand}/brand-kit', [StudioApiController::class, 'updateKit'])->whereUuid('brand')->name('studio.kit.update');
        Route::post('brands/{brand}/design-folders', [StudioApiController::class, 'storeFolder'])->whereUuid('brand')->name('studio.folders.store');
        Route::patch('design-folders/{folder}', [StudioApiController::class, 'updateFolder'])->whereUuid('folder')->name('studio.folders.update');
        Route::patch('designs/{design}/folder', [StudioApiController::class, 'moveDesign'])->whereUuid('design')->name('studio.designs.move');
        Route::delete('design-folders/{folder}', [StudioApiController::class, 'destroyFolder'])->whereUuid('folder')->name('studio.folders.destroy');
        Route::post('brands/{brand}/design-assets', [StudioApiController::class, 'attachAsset'])->whereUuid('brand')->name('studio.assets.store');
        Route::post('designs/{design}/exports', [StudioApiController::class, 'export'])->whereUuid('design')->name('studio.exports.store');
        Route::post('design-exports/{export}/cancel', [StudioApiController::class, 'cancelExport'])->whereUuid('export')->name('studio.exports.cancel');
        Route::post('design-exports/{export}/retry', [StudioApiController::class, 'retryExport'])->whereUuid('export')->name('studio.exports.retry');
        Route::post('design-exports/{export}/post', [StudioApiController::class, 'createPost'])->whereUuid('export')
            ->middleware(RequireApiAbility::class.':posts:write')->name('studio.exports.post');
    });
    Route::get('brands/{brand}/analytics', AnalyticsApiController::class)->middleware(RequireApiAbility::class.':stats:read')->whereUuid('brand')->name('analytics');
});

require __DIR__.'/studio-images-api.php';
require __DIR__.'/studio-ai-api.php';
require __DIR__.'/studio-audio-api.php';
