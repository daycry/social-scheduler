<?php

use App\Http\Controllers\Api\InboxApiController;
use App\Http\Controllers\Api\InsightsApiController;
use App\Http\Controllers\Api\MediaApiController;
use App\Http\Controllers\Api\MediaTransferController;
use App\Http\Controllers\Api\ReportApiController;
use App\Http\Controllers\Api\SiteApiController;
use App\Http\Controllers\Api\SmartLinkApiController;
use App\Http\Controllers\ResourceController;
use App\Http\Middleware\AuditResourceFailure;
use App\Http\Middleware\RequireApiAbility;
use App\Mcp\Abilities;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

// Laravel firma la URL, así que cada operación tiene su propia ruta.
Route::prefix('api/v1/transfers')->name('api.transfers.')->group(function () {
    Route::get('{asset}/{owner}/file', [MediaTransferController::class, 'download'])->whereUuid(['asset', 'owner'])
        ->middleware(['signed', 'throttle:api.transfers.download'])->name('download');
    Route::put('{asset}/{owner}/upload', [MediaTransferController::class, 'upload'])->whereUuid(['asset', 'owner'])
        ->withoutMiddleware(SubstituteBindings::class)
        ->middleware(['throttle:api.transfers.upload', 'signed', 'throttle:signed-upload-asset'])->name('upload');
});

// API REST de media, buzon, informes, mejores horas, competidores, SmartLinks y sitios (T-29): los mismos servicios que usan la web y el MCP, con las
// mismas abilities que el MCP. Se carga desde routes/studio-api.php (middleware `api`, sin segundo prefijo). La marca siempre va en la ruta.
Route::prefix('api/v1')->name('api.')->middleware(['auth:sanctum', 'verified.api', 'throttle:api-v1'])->group(function () {
    Route::get('brands/{brand}/resources', [ResourceController::class, 'index'])->whereUuid('brand')->middleware(RequireApiAbility::class.':'.Abilities::MEDIA_READ)->middleware(AuditResourceFailure::class)->name('brands.resources.index');
    Route::get('brands/{brand}/resources/{media}/uses', [ResourceController::class, 'uses'])->whereUuid(['brand', 'media'])->middleware(RequireApiAbility::class.':'.Abilities::RESOURCES_USES)->middleware(AuditResourceFailure::class)->name('brands.resources.uses');
    Route::post('brands/{brand}/resources/batch', [ResourceController::class, 'batch'])->whereUuid('brand')->middleware(RequireApiAbility::class.':'.Abilities::RESOURCES_BATCH)->middleware(AuditResourceFailure::class)->name('brands.resources.batch');
    Route::post('brands/{brand}/resources/actions', [ResourceController::class, 'action'])->whereUuid('brand')->middleware(RequireApiAbility::class.':'.Abilities::RESOURCES_WRITE)->middleware(AuditResourceFailure::class)->name('brands.resources.action');
    Route::post('brands/{brand}/resources/uploads', [ResourceController::class, 'upload'])->whereUuid('brand')->middleware(RequireApiAbility::class.':'.Abilities::RESOURCES_UPLOAD.','.Abilities::MEDIA_WRITE)->middleware('throttle:api.media.store')->middleware(AuditResourceFailure::class)->name('brands.resources.upload');

    // Media del usuario (no es de una marca): el mismo controlador que la web; el binario se sube con `upload` (disco local) o directo a R2.
    Route::middleware(RequireApiAbility::class.':'.Abilities::MEDIA_READ)->group(function () {
        Route::get('media', [MediaApiController::class, 'index'])->name('media.index');
        Route::get('media/{asset}/download-link', [MediaApiController::class, 'downloadLink'])->whereUuid('asset')->name('media.download-link');
        Route::get('media/{asset}', [MediaApiController::class, 'show'])->whereUuid('asset')->name('media.show');
    });
    Route::middleware(RequireApiAbility::class.':'.Abilities::MEDIA_WRITE)->group(function () {
        Route::post('media', [MediaApiController::class, 'store'])->middleware('throttle:api.media.store')->name('media.store');
        Route::post('media/import-url', [MediaApiController::class, 'importUrl'])->middleware('throttle:api.media.import-url')->name('media.import-url');
        Route::put('media/{asset}/upload', [MediaApiController::class, 'upload'])->whereUuid('asset')->name('media.upload');
        Route::post('media/{asset}/complete', [MediaApiController::class, 'complete'])->whereUuid('asset')->name('media.complete');
        Route::delete('media/{asset}', [MediaApiController::class, 'destroy'])->whereUuid('asset')->name('media.destroy');
    });

    Route::get('brands/{brand}/comments', [InboxApiController::class, 'index'])->whereUuid('brand')
        ->middleware(RequireApiAbility::class.':'.Abilities::INBOX_READ)->name('comments.index');
    Route::post('comments/{comment}/reply', [InboxApiController::class, 'reply'])->whereUuid('comment')
        ->middleware([RequireApiAbility::class.':'.Abilities::INBOX_WRITE, 'throttle:api.comments.reply'])->name('comments.reply');

    Route::post('brands/{brand}/reports', [ReportApiController::class, 'store'])->whereUuid('brand')
        ->middleware([RequireApiAbility::class.':'.Abilities::REPORTS_WRITE, 'throttle:api.reports.store'])->name('reports.store');
    Route::get('reports/{report}', [ReportApiController::class, 'show'])->whereUuid('report')
        ->middleware(RequireApiAbility::class.':'.Abilities::REPORTS_READ)->name('reports.show');

    Route::middleware(RequireApiAbility::class.':'.Abilities::STATS_READ)->group(function () {
        Route::get('brands/{brand}/best-times', [InsightsApiController::class, 'bestTimes'])->whereUuid('brand')->name('best-times');
        Route::get('brands/{brand}/competitors', [InsightsApiController::class, 'competitors'])->whereUuid('brand')->middleware('throttle:api.competitors')->name('competitors');
    });

    Route::middleware(RequireApiAbility::class.':'.Abilities::SMARTLINKS_READ)->group(function () {
        Route::get('brands/{brand}/smart-link', [SmartLinkApiController::class, 'show'])->whereUuid('brand')->name('smartlinks.show');
        Route::get('brands/{brand}/smart-link/stats', [SmartLinkApiController::class, 'stats'])->whereUuid('brand')->name('smartlinks.stats');
    });
    Route::put('brands/{brand}/smart-link', [SmartLinkApiController::class, 'save'])->whereUuid('brand')
        ->middleware(RequireApiAbility::class.':'.Abilities::SMARTLINKS_WRITE)->name('smartlinks.save');

    Route::middleware(RequireApiAbility::class.':'.Abilities::SITES_READ)->group(function () {
        Route::get('brands/{brand}/sites', [SiteApiController::class, 'index'])->whereUuid('brand')->name('sites.index');
        Route::get('sites/{site}', [SiteApiController::class, 'show'])->whereUuid('site')->name('sites.show');
    });
    Route::middleware(RequireApiAbility::class.':'.Abilities::SITES_WRITE)->group(function () {
        Route::post('sites/{site}/publish', [SiteApiController::class, 'publish'])->whereUuid('site')->name('sites.publish');
        Route::post('sites/{site}/unpublish', [SiteApiController::class, 'unpublish'])->whereUuid('site')->name('sites.unpublish');
    });
});
