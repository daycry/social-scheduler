<?php

use App\Http\Controllers\AdsController;
use App\Http\Controllers\AiAssistantController;
use App\Http\Controllers\AutolistController;
use App\Http\Controllers\AutolistRecycleController;
use App\Http\Controllers\BestTimesController;
use App\Http\Controllers\CalendarFeedController;
use App\Http\Controllers\CompetitorController;
use App\Http\Controllers\ContentPlanController;
use App\Http\Controllers\InboxController;
use App\Http\Controllers\InboxNoteController;
use App\Http\Controllers\LibraryController;
use App\Http\Controllers\PublicShortLinkController;
use App\Http\Controllers\PublicSmartLinkController;
use App\Http\Controllers\ShortLinkController;
use App\Http\Controllers\SmartLinkController;
use App\Http\Controllers\TrashController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\ShortLink;
use App\Services\CalendarFeed;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/*
| Rutas de paridad con Metricool (iniciativa metricool-parity, fase P2). Se cargan desde routes/web.php con una sola
| linea `require`, asi que heredan el grupo `web`.
*/

// Paginas de gestion (autenticadas).
Route::middleware(['auth', 'verified'])->group(function () {
    // Planificacion · Mejores horas (PA-05).
    Route::get('best-times', [BestTimesController::class, 'index'])->name('best-times.index');
    Route::get('brands/{brand}/best-time-suggestion', [BestTimesController::class, 'suggest'])->whereUuid('brand')->name('best-times.suggest');

    // Planificacion · Biblioteca (PA-06).
    Route::get('library', [LibraryController::class, 'index'])->name('library.index');
    Route::post('library', [LibraryController::class, 'store'])->name('library.store');
    Route::post('library/{template}/use', [LibraryController::class, 'use'])->whereUuid('template')->name('library.use');
    Route::delete('library/{template}', [LibraryController::class, 'destroy'])->whereUuid('template')->name('library.destroy');

    // Planificacion · Papelera (PA-06). `withTrashed`: el binding encuentra tambien las borradas (siempre dentro del UserScope).
    Route::get('trash', [TrashController::class, 'index'])->name('trash.index');
    Route::post('trash/{post}/restore', [TrashController::class, 'restore'])->withTrashed()->whereUuid('post')->name('trash.restore');
    Route::delete('trash/{post}', [TrashController::class, 'destroy'])->withTrashed()->whereUuid('post')->name('trash.destroy');

    // SmartLinks (PA-07): el microsite de la marca.
    Route::get('smartlinks', [SmartLinkController::class, 'index'])->name('smartlinks.index');
    Route::post('smartlinks', [SmartLinkController::class, 'save'])->name('smartlinks.save');
    Route::get('smartlinks/{smartLink}/subscribers.csv', [SmartLinkController::class, 'subscribers'])->middleware('throttle:smartlinks.subscribers')->whereUuid('smartLink')->name('smartlinks.subscribers');
    Route::delete('smartlinks/{smartLink}/subscribers/{subscriber}', [SmartLinkController::class, 'destroySubscriber'])->middleware('throttle:smartlinks.subscribers.destroy')->whereUuid(['smartLink', 'subscriber'])->name('smartlinks.subscribers.destroy');
    Route::delete('smartlinks/{smartLink}/subscribers', [SmartLinkController::class, 'clearSubscribers'])->middleware('throttle:smartlinks.subscribers.clear')->whereUuid('smartLink')->name('smartlinks.subscribers.clear');
    // Acortador propio (T-89): enlaces `/s/{code}` del usuario, en la misma pantalla.
    Route::post('smartlinks/short', [ShortLinkController::class, 'store'])->middleware('throttle:30,1,shortlinks-store')->name('shortlinks.store');
    Route::patch('smartlinks/short/{shortLink}', [ShortLinkController::class, 'update'])->middleware('throttle:60,1,shortlinks-update')->whereUuid('shortLink')->name('shortlinks.update');
    Route::delete('smartlinks/short/{shortLink}', [ShortLinkController::class, 'destroy'])->middleware('throttle:60,1,shortlinks-destroy')->whereUuid('shortLink')->name('shortlinks.destroy');
    Route::delete('smartlinks/{smartLink}', [SmartLinkController::class, 'destroy'])->whereUuid('smartLink')->name('smartlinks.destroy');

    // Analytics · Competidores de Instagram (PA-08).
    Route::get('competitors', [CompetitorController::class, 'index'])->name('competitors.index');
    Route::post('competitors', [CompetitorController::class, 'store'])->middleware('throttle:competitors.store')->name('competitors.store');
    // T-20: comparativa por rango, publicaciones del competidor y CSV.
    Route::get('competitors/export.csv', [CompetitorController::class, 'export'])->middleware('throttle:competitors.export')->name('competitors.export');
    Route::post('competitors/{competitor}/posts', [CompetitorController::class, 'refreshPosts'])->middleware('throttle:competitors.posts.refresh')->whereUuid('competitor')->name('competitors.posts.refresh');
    Route::delete('competitors/{competitor}', [CompetitorController::class, 'destroy'])->whereUuid('competitor')->name('competitors.destroy');

    // Planificacion · Autolistas (PA-09).
    Route::get('autolists', [AutolistController::class, 'index'])->name('autolists.index');
    Route::post('autolists', [AutolistController::class, 'store'])->name('autolists.store');
    Route::patch('autolists/{autolist}', [AutolistController::class, 'update'])->whereUuid('autolist')->name('autolists.update');
    Route::delete('autolists/{autolist}', [AutolistController::class, 'destroy'])->whereUuid('autolist')->name('autolists.destroy');
    Route::post('autolists/{autolist}/items', [AutolistController::class, 'addItem'])->whereUuid('autolist')->name('autolists.items.store');
    Route::delete('autolists/{autolist}/items/{item}', [AutolistController::class, 'removeItem'])->whereUuid(['autolist', 'item'])->name('autolists.items.destroy');
    Route::post('autolists/{autolist}/generate', [AutolistController::class, 'generate'])->middleware('throttle:autolists.generate')->whereUuid('autolist')->name('autolists.generate');

    // Planificacion · Reciclado inteligente de mejores posts (T-92).
    Route::get('autolists/recycle', [AutolistRecycleController::class, 'index'])->name('autolists.recycle.index');
    Route::post('autolists/recycle/{post}', [AutolistRecycleController::class, 'store'])->middleware('throttle:autolists.recycle')->whereUuid('post')->name('autolists.recycle.store');
    Route::post('autolists/recycle/{post}/dismiss', [AutolistRecycleController::class, 'dismiss'])->middleware('throttle:autolists.recycle')->whereUuid('post')->name('autolists.recycle.dismiss');

    // Inbox de comentarios de Instagram/Facebook (PA-10).
    Route::get('inbox', [InboxController::class, 'index'])->name('inbox.index');
    Route::post('inbox/sync', [InboxController::class, 'sync'])->middleware('throttle:inbox.sync')->name('inbox.sync');
    Route::post('inbox/read-all', [InboxController::class, 'readAll'])->name('inbox.read-all');
    Route::post('inbox/{comment}/read', [InboxController::class, 'read'])->whereUuid('comment')->name('inbox.read');
    Route::post('inbox/{comment}/reply', [InboxController::class, 'reply'])->middleware('throttle:inbox.reply')->whereUuid('comment')->name('inbox.reply');
    Route::post('inbox/{comment}/hide', [InboxController::class, 'hide'])->middleware('throttle:inbox.hide')->whereUuid('comment')->name('inbox.hide');
    // T-20: triaje (cerrar, etiquetas, asignar, lotes) y respuestas guardadas.
    Route::post('inbox/batch', [InboxController::class, 'batch'])->middleware('throttle:inbox.batch')->name('inbox.batch');
    Route::post('inbox/{comment}/close', [InboxController::class, 'close'])->middleware('throttle:inbox.close')->whereUuid('comment')->name('inbox.close');
    Route::post('inbox/{comment}/label', [InboxController::class, 'label'])->middleware('throttle:inbox.label')->whereUuid('comment')->name('inbox.label');
    Route::post('inbox/{comment}/assign', [InboxController::class, 'assign'])->middleware('throttle:inbox.assign')->whereUuid('comment')->name('inbox.assign');
    Route::post('inbox/saved-replies', [InboxController::class, 'storeSavedReply'])->middleware('throttle:inbox.saved-replies.store')->name('inbox.saved-replies.store');
    Route::delete('inbox/saved-replies/{reply}', [InboxController::class, 'destroySavedReply'])->middleware('throttle:inbox.saved-replies.destroy')->whereUuid('reply')->name('inbox.saved-replies.destroy');
    // Notas internas de los comentarios (C-04d).
    Route::post('inbox/{comment}/notes', [InboxNoteController::class, 'store'])->middleware('throttle:inbox.notes.store')->whereUuid('comment')->name('inbox.notes.store');
    Route::delete('inbox/notes/{note}', [InboxNoteController::class, 'destroy'])->middleware('throttle:inbox.notes.destroy')->whereUuid('note')->name('inbox.notes.destroy');

    // Analytics · Meta Ads, solo lectura (PA-11).
    Route::get('ads', [AdsController::class, 'index'])->middleware('throttle:ads.index')->name('ads.index');

    // Asistente IA opcional del compositor (T-14): JSON; solo existe con AI_ASSISTANT_ENABLED y ANTHROPIC_API_KEY.
    Route::get('ai/status', [AiAssistantController::class, 'status'])->name('ai.status');
    Route::post('ai/suggest', [AiAssistantController::class, 'suggest'])->middleware('throttle:ai.suggest')->name('ai.suggest');
    Route::post('ai/refine', [AiAssistantController::class, 'refine'])->middleware('throttle:ai.refine')->name('ai.refine');
    Route::post('ai/schedule', [AiAssistantController::class, 'schedule'])->middleware('throttle:ai.schedule')->name('ai.schedule');
    Route::post('ai/adapt', [AiAssistantController::class, 'adapt'])->middleware('throttle:ai.adapt')->name('ai.adapt');
    Route::post('ai/alt', [AiAssistantController::class, 'alt'])->middleware('throttle:ai.alt')->name('ai.alt');

    // Plan de contenido en lenguaje natural (T-93): la propuesta (`ai.plan`) no crea nada; solo `content-plan.store` crea el lote confirmado.
    Route::get('content-plan', [ContentPlanController::class, 'index'])->name('content-plan.index');
    Route::post('ai/plan', [ContentPlanController::class, 'propose'])->middleware('throttle:ai.plan')->name('ai.plan');
    Route::post('content-plan', [ContentPlanController::class, 'store'])->middleware('throttle:content-plan.store')->name('content-plan.store');
});

// SmartLinks publicos (PA-07): sin login, sin sesion ni cookies (ni Set-Cookie ni CSRF) y sin el middleware de Inertia
// (que lee la sesion). Lo unico que se guarda son contadores diarios agregados.
Route::withoutMiddleware([
    EncryptCookies::class,
    AddQueuedCookiesToResponse::class,
    StartSession::class,
    ShareErrorsFromSession::class,
    ValidateCsrfToken::class,
    PreventRequestForgery::class,
    HandleInertiaRequests::class,
])->middleware('throttle:web-public-parity')->group(function () {
    $slug = '[a-z0-9](?:[a-z0-9-]{1,38}[a-z0-9])';
    Route::get('l/{slug}', [PublicSmartLinkController::class, 'show'])->where('slug', $slug)->name('smartlinks.public');
    Route::post('l/{slug}/subscribe/{block}', [PublicSmartLinkController::class, 'subscribe'])->middleware('throttle:5,1,smartlink-subscribe')->where('slug', $slug)->whereUuid('block')->name('smartlinks.subscribe');
    Route::get('l/{slug}/go/{block}', [PublicSmartLinkController::class, 'go'])->where('slug', $slug)->whereUuid('block')->name('smartlinks.go');
    // Acortador propio (T-89): el codigo empieza por mayuscula, asi que no choca con `s/{slug}` de los sitios (slug en minusculas).
    Route::get('s/{code}', [PublicShortLinkController::class, 'go'])->where('code', ShortLink::CODE_PATTERN)->name('shortlinks.go');
    // Feed .ics del calendario (T-90): el token identifica al usuario; sin sesion ni cookies y con su propio limitador (`calendar-feed`).
    Route::get('calendar/feed/{token}.ics', [CalendarFeedController::class, 'show'])->where('token', CalendarFeed::TOKEN_PATTERN)->withoutMiddleware('throttle:web-public-parity')->middleware('throttle:calendar-feed')->name('calendar.feed');
});
