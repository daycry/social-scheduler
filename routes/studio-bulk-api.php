<?php

use App\Http\Controllers\Studio\StudioBulkController;
use App\Http\Middleware\RequireApiAbility;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->name('api.')->middleware(['auth:sanctum', 'verified.api', 'throttle:api-v1'])->group(function () {
    Route::middleware(RequireApiAbility::class.':designs:read')->group(function () {
        Route::get('brands/{brand}/studio/bulk', [StudioBulkController::class, 'index'])->whereUuid('brand')->name('studio.bulk.index');
        Route::post('studio/designs/{design}/bulk/preview', [StudioBulkController::class, 'preview'])->whereUuid('design')->middleware('throttle:studio.bulk.preview')->name('studio.bulk.preview');
        Route::get('studio/bulk/{run}', [StudioBulkController::class, 'show'])->whereUuid('run')->name('studio.bulk.show');
    });
    Route::middleware(RequireApiAbility::class.':designs:write')->group(function () {
        Route::post('studio/designs/{design}/bulk', [StudioBulkController::class, 'store'])->whereUuid('design')->middleware('throttle:studio.bulk.store')->name('studio.bulk.store');
        Route::post('studio/bulk/{run}/cancel', [StudioBulkController::class, 'cancel'])->whereUuid('run')->name('studio.bulk.cancel');
        Route::post('studio/bulk/{run}/retry', [StudioBulkController::class, 'retry'])->whereUuid('run')->middleware('throttle:studio.bulk.retry')->name('studio.bulk.retry');
    });
});
