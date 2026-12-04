<?php

use App\Http\Controllers\ApprovalPageController;
use App\Http\Controllers\DesignApprovalController;
use App\Http\Controllers\PostWorkflowController;
use Illuminate\Support\Facades\Route;

// Aprobaciones, publicacion manual, series, lotes y colaboradores de marca (T-19). Se carga desde routes/web.php (middleware web).
// Los ids son enteros y los resuelve el servicio (propietario o aprobador): un post ajeno responde 404 como uno inexistente.
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('approvals', [ApprovalPageController::class, 'index'])->name('approvals.index');
    Route::get('series', [ApprovalPageController::class, 'series'])->name('series.index');
    Route::get('posts/{post}/manual', [ApprovalPageController::class, 'manual'])->whereUuid('post')->name('posts.manual.show');

    Route::prefix('workflow')->name('workflow.')->group(function () {
        Route::get('approvals', [PostWorkflowController::class, 'pending'])->name('approvals.pending');
        Route::prefix('designs/{design}/approval')->whereUuid('design')->name('design-approval.')->group(function () {
            Route::post('request', [DesignApprovalController::class, 'requestApproval'])->middleware('throttle:approval.request')->name('request');
            Route::post('approve', [DesignApprovalController::class, 'approve'])->middleware('throttle:approval.approve')->name('approve');
            Route::post('reject', [DesignApprovalController::class, 'reject'])->middleware('throttle:approval.reject')->name('reject');
        });
        Route::post('posts/{post}/approval/request', [PostWorkflowController::class, 'requestApproval'])->whereUuid('post')->middleware('throttle:approval.request')->name('approval.request');
        Route::post('posts/{post}/approval/approve', [PostWorkflowController::class, 'approve'])->whereUuid('post')->middleware('throttle:approval.approve')->name('approval.approve');
        Route::post('posts/{post}/approval/reject', [PostWorkflowController::class, 'reject'])->whereUuid('post')->middleware('throttle:approval.reject')->name('approval.reject');
        Route::get('posts/{post}/manual', [PostWorkflowController::class, 'manualContent'])->whereUuid('post')->name('manual.content');
        Route::post('posts/{post}/targets/{target}/manual-published', [PostWorkflowController::class, 'markPublished'])->whereUuid(['post', 'target'])->middleware('throttle:manual.published')->name('manual.published');
        Route::post('posts/{post}/retry', [PostWorkflowController::class, 'retry'])->whereUuid('post')->middleware('throttle:retry')->name('retry');
        Route::post('posts/batch', [PostWorkflowController::class, 'batch'])->middleware('throttle:post-batches')->name('batch');

        Route::get('series', [PostWorkflowController::class, 'seriesIndex'])->name('series.index');
        Route::post('series', [PostWorkflowController::class, 'seriesStore'])->middleware('throttle:series.store')->name('series.store');
        Route::get('series/{series}', [PostWorkflowController::class, 'seriesShow'])->whereUuid('series')->name('series.show');
        Route::patch('series/{series}', [PostWorkflowController::class, 'seriesUpdate'])->whereUuid('series')->middleware('throttle:series.update')->name('series.update');
        Route::post('series/{series}/recover', [PostWorkflowController::class, 'seriesRecover'])->whereUuid('series')->middleware('throttle:series.update')->name('series.recover');
        Route::delete('series/{series}', [PostWorkflowController::class, 'seriesCancel'])->whereUuid('series')->name('series.cancel');

        Route::get('brands/{brand}/collaborators', [PostWorkflowController::class, 'collaborators'])->whereUuid('brand')->name('collaborators.index');
        Route::post('brands/{brand}/collaborators', [PostWorkflowController::class, 'invite'])->whereUuid('brand')->middleware('throttle:brand-collaborators')->name('collaborators.store');
        Route::delete('brands/{brand}/collaborators/{collaborator}', [PostWorkflowController::class, 'revoke'])->whereUuid(['brand', 'collaborator'])->name('collaborators.destroy');
    });
});
