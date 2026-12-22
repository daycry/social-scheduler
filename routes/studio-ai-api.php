<?php

use App\Http\Controllers\Studio\StudioAiController;
use App\Http\Middleware\RequireApiAbility;
use App\Mcp\Abilities;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->name('api.')->middleware(['auth:sanctum', 'verified.api', 'throttle:api-v1', RequireApiAbility::class.':'.Abilities::DESIGNS_AI])->group(function () {
    Route::get('brands/{brand}/ai', [StudioAiController::class, 'status'])->whereUuid('brand')->name('studio.ai.status');
    Route::post('brands/{brand}/ai-image-jobs', [StudioAiController::class, 'store'])->middleware('throttle:studio-ai')->whereUuid('brand')->name('studio.ai-jobs.store');
    Route::get('brands/{brand}/ai-image-jobs/{job}', [StudioAiController::class, 'show'])->whereUuid(['brand', 'job'])->name('studio.ai-jobs.show');
    Route::post('brands/{brand}/ai-text', [StudioAiController::class, 'text'])->middleware('throttle:studio-ai-text')->whereUuid('brand')->name('studio.ai-text');
});
