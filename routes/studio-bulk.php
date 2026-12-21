<?php

use App\Http\Controllers\Studio\StudioBulkController;
use Illuminate\Support\Facades\Route;

// Loaded by routes/web.php and inherits its web middleware.
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('brands/{brand}/studio/bulk', [StudioBulkController::class, 'index'])->whereUuid('brand')->name('studio.bulk.index');
    Route::get('studio/designs/{design}/bulk', [StudioBulkController::class, 'create'])->whereUuid('design')->name('studio.bulk.create');
    Route::post('studio/designs/{design}/bulk/preview', [StudioBulkController::class, 'preview'])->whereUuid('design')->middleware('throttle:studio.bulk.preview')->name('studio.bulk.preview');
    Route::post('studio/designs/{design}/bulk', [StudioBulkController::class, 'store'])->whereUuid('design')->middleware('throttle:studio.bulk.store')->name('studio.bulk.store');
    Route::get('studio/bulk/{run}', [StudioBulkController::class, 'show'])->whereUuid('run')->name('studio.bulk.show');
    Route::post('studio/bulk/{run}/cancel', [StudioBulkController::class, 'cancel'])->whereUuid('run')->name('studio.bulk.cancel');
    Route::post('studio/bulk/{run}/retry', [StudioBulkController::class, 'retry'])->whereUuid('run')->middleware('throttle:studio.bulk.retry')->name('studio.bulk.retry');
});
