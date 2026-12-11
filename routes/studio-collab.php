<?php

use App\Http\Controllers\Studio\StudioCollabController;
use App\Http\Controllers\Studio\StudioController;
use App\Http\Controllers\Studio\StudioLinkController;
use App\Http\Middleware\StudioLinkHeaders;
use Illuminate\Support\Facades\Route;

// Loaded by routes/studio.php and inherits the web middleware.
Route::middleware(['auth', 'verified'])->prefix('studio/designs/{design}')->whereUuid('design')->group(function () {
    Route::get('shared/resources', [StudioController::class, 'sharedResources'])->name('studio.shared.resources');
    Route::get('shared/assets/{media}/thumbnail', [StudioController::class, 'sharedThumbnail'])->whereUuid('media')->name('studio.shared.thumbnail');
    Route::get('shared/assets/{media}', [StudioController::class, 'sharedAsset'])->whereUuid('media')->name('studio.shared.asset');
    Route::get('shared/fonts/{font}', [StudioController::class, 'sharedFont'])->whereUuid('font')->name('studio.shared.font');
    Route::get('collab', [StudioCollabController::class, 'state'])->name('studio.collab.state');
    Route::get('shares', [StudioCollabController::class, 'shares'])->name('studio.shares.index');
    Route::post('shares', [StudioCollabController::class, 'share'])->middleware('throttle:studio-shares')->name('studio.shares.store');
    Route::patch('shares/{share}', [StudioCollabController::class, 'updateShare'])->whereUuid('share')->name('studio.shares.update');
    Route::delete('shares/{share}', [StudioCollabController::class, 'revokeShare'])->whereUuid('share')->name('studio.shares.destroy');
    Route::get('links', [StudioCollabController::class, 'links'])->name('studio.links.index');
    Route::post('links', [StudioCollabController::class, 'createLink'])->middleware('throttle:studio-links')->name('studio.links.store');
    Route::delete('links/{link}', [StudioCollabController::class, 'revokeLink'])->whereUuid('link')->name('studio.links.destroy');
    Route::get('comments', [StudioCollabController::class, 'comments'])->name('studio.comments.index');
    Route::post('comments', [StudioCollabController::class, 'addComment'])->middleware('throttle:studio.comments.store')->name('studio.comments.store');
    Route::post('comments/{comment}/resolve', [StudioCollabController::class, 'resolve'])->whereUuid('comment')->name('studio.comments.resolve');
    Route::post('comments/{comment}/reopen', [StudioCollabController::class, 'reopen'])->whereUuid('comment')->name('studio.comments.reopen');
    Route::delete('comments/{comment}', [StudioCollabController::class, 'deleteComment'])->whereUuid('comment')->name('studio.comments.destroy');
    Route::get('versions', [StudioCollabController::class, 'versions'])->name('studio.versions.index');
    Route::post('copies', [StudioCollabController::class, 'copy'])->middleware('throttle:studio-copies')->name('studio.copies.store');
    Route::post('versions/{version}/restore', [StudioCollabController::class, 'restoreVersion'])->whereUuid('version')->name('studio.versions.restore');
});

// Anonymous access by link: the token is checked against its hash on every request, so a revoked link stops working at once.
Route::prefix('d/{token}')->middleware(['throttle:studio-link-view', StudioLinkHeaders::class])->where(['token' => '[A-Za-z0-9]{48}'])->group(function () {
    Route::get('/', [StudioLinkController::class, 'show'])->name('studio.link.show');
    Route::get('comments', [StudioLinkController::class, 'comments'])->name('studio.link.comments.index');
    Route::post('comments', [StudioLinkController::class, 'addComment'])->middleware('throttle:studio-link-comments')->name('studio.link.comments.store');
    Route::get('assets/{media}', [StudioLinkController::class, 'asset'])->whereUuid('media')->name('studio.link.asset');
    Route::get('fonts/{font}', [StudioLinkController::class, 'font'])->whereUuid('font')->name('studio.link.font');
});
