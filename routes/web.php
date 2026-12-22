<?php

use App\Connectors\Network;
use App\Http\Controllers\ActivityController;
use App\Http\Controllers\ApiKeyController;
use App\Http\Controllers\BrandController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\CalendarFeedController;
use App\Http\Controllers\CalendarViewController;
use App\Http\Controllers\CampaignController;
use App\Http\Controllers\ConnectionController;
use App\Http\Controllers\CredentialConnectionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\FirstCommentController;
use App\Http\Controllers\FullExportController;
use App\Http\Controllers\GettingStartedController;
use App\Http\Controllers\GifController;
use App\Http\Controllers\GoalController;
use App\Http\Controllers\HashtagController;
use App\Http\Controllers\InstagramAudioController;
use App\Http\Controllers\InstagramGridController;
use App\Http\Controllers\LibraryController;
use App\Http\Controllers\MarketingDatesController;
use App\Http\Controllers\Mcp\OAuth\AuthorizeController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\NotificationPreferenceController;
use App\Http\Controllers\OAuth\OAuthController;
use App\Http\Controllers\PostController;
use App\Http\Controllers\PostImportController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReportScheduleController;
use App\Http\Controllers\ReportTemplateController;
use App\Http\Controllers\ResourceController;
use App\Http\Controllers\SavedTextController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\Studio\StudioExportDownloadController;
use App\Http\Controllers\Studio\StudioThumbnailController;
use App\Http\Controllers\SystemStatusController;
use App\Http\Controllers\WebhookController;
use App\Http\Middleware\AuditResourceFailure;
use App\Http\Middleware\ConfirmEmailChange;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// Paginas legales publicas: Google (consentimiento OAuth) y TikTok (auditoria) las exigen.
Route::view('/privacy', 'legal.privacy')->name('legal.privacy');
Route::view('/terms', 'legal.terms')->name('legal.terms');

Route::get('/', function () {
    return Inertia::render('Welcome', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
        'networks' => array_map(fn (Network $n) => $n->toArray(), Network::offered()),
    ]);
});

// Dashboards de analitica por marca (T-37): Summary y pagina por red.
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/dashboard/todas-las-marcas', [DashboardController::class, 'allBrands'])->name('dashboard.all');
    Route::get('/dashboard/{network}', [DashboardController::class, 'network'])
        ->whereIn('network', array_column(Network::cases(), 'value'))->name('dashboard.network');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::whereUuid('brand')->group(function () {
        Route::resource('brands', BrandController::class);
    });
    Route::get('brands/{brand}/avatar', [BrandController::class, 'avatar'])->whereUuid('brand')->name('brands.avatar');

    // Conexiones de redes sociales por marca (T-12..T-15).
    Route::get('brands/{brand}/connections', [ConnectionController::class, 'index'])->whereUuid('brand')->name('brands.connections.index');
    Route::get('brands/{brand}/accounts/{account}/instagram-audio/{audio?}', InstagramAudioController::class)
        ->whereUuid(['brand', 'account'])->where('audio', '[0-9]{1,40}')->middleware('throttle:brands.instagram-audio')->name('brands.instagram-audio');
    Route::post('brands/{brand}/connections/select', [ConnectionController::class, 'select'])->whereUuid('brand')->name('brands.connections.select');
    Route::delete('brands/{brand}/connections/pending', [ConnectionController::class, 'discardPending'])->whereUuid('brand')->name('brands.connections.pending.discard');
    Route::delete('brands/{brand}/connections/{account}', [ConnectionController::class, 'destroy'])->whereUuid(['brand', 'account'])->name('brands.connections.destroy');
    Route::post('brands/{brand}/connections/{account}/pinterest-boards', [ConnectionController::class, 'refreshPinterestBoards'])->whereUuid(['brand', 'account'])->middleware('throttle:brands.connections.pinterest-boards.refresh')->name('brands.connections.pinterest-boards.refresh');
    Route::patch('brands/{brand}/connections/{account}/direct-post', [ConnectionController::class, 'directPost'])->whereUuid(['brand', 'account'])->name('brands.connections.direct-post');
    Route::get('brands/{brand}/connections/{account}/tiktok-creator', [ConnectionController::class, 'tiktokCreator'])->middleware('throttle:brands.connections.tiktok-creator')->whereUuid(['brand', 'account'])->name('brands.connections.tiktok-creator');
    Route::get('brands/{brand}/connections/{account}/places', [ConnectionController::class, 'places'])->whereUuid(['brand', 'account'])->middleware('throttle:brands.connections.places')->name('brands.connections.places');
    // POST (con CSRF): iniciar el OAuth cambia el estado de la sesion y puede reactivar cuentas; un GET
    // forzado desde otra web no debe poder lanzarlo.
    Route::post('brands/{brand}/connections/{provider}/connect', [OAuthController::class, 'redirect'])
        ->whereUuid('brand')->whereIn('provider', Network::providers())->name('brands.connections.connect');
    // Conexion con credenciales (Bluesky: handle + app password). Throttle propio: es un formulario con secretos.
    Route::post('brands/{brand}/connections/{provider}/credentials', [CredentialConnectionController::class, 'store'])
        ->whereUuid('brand')->whereIn('provider', Network::providers())->middleware('throttle:brands.connections.credentials')->name('brands.connections.credentials');
    Route::get('connections/{provider}/callback', [OAuthController::class, 'callback'])
        ->whereIn('provider', Network::providers())->name('connections.callback');

    // Búsqueda global de la paleta de comandos (T-85): JSON, solo lo que el usuario puede ver.
    Route::get('search', SearchController::class)->middleware('throttle:search')->name('search');
    Route::get('activity', [ActivityController::class, 'index'])->name('activity.index');
    Route::get('system', SystemStatusController::class)->name('system.index');
    Route::get('profile/notifications', [PushSubscriptionController::class, 'index'])->name('profile.notifications');
    Route::patch('profile/notification-preferences', [NotificationPreferenceController::class, 'update'])->middleware('throttle:profile.notification-preferences')->name('profile.notification-preferences');
    Route::patch('profile/onboarding', [GettingStartedController::class, 'onboarding'])->name('profile.onboarding');
    Route::post('profile/push-subscriptions', [PushSubscriptionController::class, 'store'])->middleware('throttle:push-settings')->name('profile.push-subscriptions.store');
    Route::delete('profile/push-subscriptions/{pushSubscription}', [PushSubscriptionController::class, 'destroy'])->middleware('throttle:push-settings')->whereUuid('pushSubscription')->name('profile.push-subscriptions.destroy');
    // Exportacion completa de datos en ZIP (T-84): se pide, se genera en cola y se descarga con un enlace firmado (`link` lo genera al pulsar).
    Route::get('profile/export', [FullExportController::class, 'index'])->name('profile.export');
    Route::post('profile/export', [FullExportController::class, 'store'])->middleware('throttle:profile.export.store')->name('profile.export.store');
    Route::get('profile/export/{export}/link', [FullExportController::class, 'link'])->whereUuid('export')->middleware('throttle:profile.export.link')->name('profile.export.link');
    Route::get('profile/export/{export}/download/{owner}', [FullExportController::class, 'download'])->whereUuid(['export', 'owner'])
        ->middleware(['signed', 'throttle:profile.export.download'])->name('profile.export.download');
    Route::get('webhooks', [WebhookController::class, 'index'])->name('webhooks.index');
    Route::post('brands/{brand}/webhooks', [WebhookController::class, 'store'])->whereUuid('brand')->name('brands.webhooks.store')->middleware('throttle:webhook-settings');
    Route::put('webhooks/{webhook}', [WebhookController::class, 'update'])->whereUuid('webhook')->name('webhooks.update')->middleware('throttle:webhook-settings');
    Route::delete('webhooks/{webhook}', [WebhookController::class, 'destroy'])->whereUuid('webhook')->name('webhooks.destroy')->middleware('throttle:webhook-settings');
    Route::get('goals', [GoalController::class, 'index'])->name('goals.index');
    Route::post('brands/{brand}/goals', [GoalController::class, 'store'])->whereUuid('brand')->name('brands.goals.store');
    Route::put('goals/{goal}', [GoalController::class, 'update'])->whereUuid('goal')->name('goals.update');
    Route::delete('goals/{goal}', [GoalController::class, 'destroy'])->whereUuid('goal')->name('goals.destroy');

    // Avisos in-app (T-25).
    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::post('notifications/{id}/read', [NotificationController::class, 'read'])->whereUuid('id')->name('notifications.read');

    // Calendario (T-24).
    Route::get('calendar', [CalendarController::class, 'index'])->name('calendar.index');
    Route::patch('posts/{post}/reschedule', [CalendarController::class, 'reschedule'])->whereUuid('post')->name('posts.reschedule');
    // Vistas guardadas del calendario (C-03a).
    Route::post('calendar/views', [CalendarViewController::class, 'store'])->middleware('throttle:calendar-views.store')->name('calendar-views.store');
    Route::put('calendar/views/{view}', [CalendarViewController::class, 'update'])->middleware('throttle:calendar-views.update')->whereUuid('view')->name('calendar-views.update');
    Route::delete('calendar/views/{view}', [CalendarViewController::class, 'destroy'])->middleware('throttle:calendar-views.destroy')->whereUuid('view')->name('calendar-views.destroy');
    // Feed .ics por usuario y fechas señaladas (T-90).
    Route::post('calendar/feed', [CalendarFeedController::class, 'store'])->middleware('throttle:calendar-feed.store')->name('calendar.feed.store');
    Route::delete('calendar/feed', [CalendarFeedController::class, 'destroy'])->middleware('throttle:calendar-feed.destroy')->name('calendar.feed.destroy');
    Route::patch('calendar/marketing-dates', [MarketingDatesController::class, 'update'])->middleware('throttle:calendar.marketing-dates')->name('calendar.marketing-dates.update');
    // Cuadricula de Instagram (C-02): solo lectura; lo publicado se lee en vivo de Graph con cache de 10 min.
    Route::get('instagram/grid', [InstagramGridController::class, 'index'])->name('instagram.grid');

    // Compositor de publicaciones (T-23).
    Route::get('brands/{brand}/posts/create', [PostController::class, 'create'])->whereUuid('brand')->name('brands.posts.create');
    Route::post('brands/{brand}/posts', [PostController::class, 'store'])->middleware('throttle:publish-now')->whereUuid('brand')->name('brands.posts.store');
    Route::get('brands/{brand}/resources', [ResourceController::class, 'index'])->whereUuid('brand')->middleware(AuditResourceFailure::class)->name('brands.resources.index');
    Route::get('brands/{brand}/resources/{media}/uses', [ResourceController::class, 'uses'])->whereUuid(['brand', 'media'])->middleware(AuditResourceFailure::class)->name('brands.resources.uses');
    Route::post('brands/{brand}/resources/batch', [ResourceController::class, 'batch'])->whereUuid('brand')->middleware(AuditResourceFailure::class)->name('brands.resources.batch');
    Route::post('brands/{brand}/resources/actions', [ResourceController::class, 'action'])->whereUuid('brand')->middleware(AuditResourceFailure::class)->name('brands.resources.action');
    Route::post('brands/{brand}/resources/uploads', [ResourceController::class, 'upload'])->whereUuid('brand')->middleware('throttle:api.media.store')->middleware(AuditResourceFailure::class)->name('brands.resources.upload');

    Route::post('brands/{brand}/posts/resources', [PostController::class, 'linkResource'])->whereUuid('brand')->name('brands.posts.resources.store');
    Route::post('brands/{brand}/posts/validate', [PostController::class, 'validatePost'])->whereUuid('brand')->name('brands.posts.validate');
    // Importacion masiva por CSV (T-83): vista previa sin crear nada y confirmacion de un solo uso.
    Route::get('brands/{brand}/posts/import', [PostImportController::class, 'show'])->whereUuid('brand')->name('brands.posts.import.show');
    Route::get('brands/{brand}/posts/import/sample', [PostImportController::class, 'sample'])->whereUuid('brand')->name('brands.posts.import.sample');
    Route::post('brands/{brand}/posts/import/preview', [PostImportController::class, 'preview'])->middleware('throttle:brands.posts.import.preview')->whereUuid('brand')->name('brands.posts.import.preview');
    Route::post('brands/{brand}/posts/import/confirm', [PostImportController::class, 'confirm'])->middleware('throttle:brands.posts.import.confirm')->whereUuid('brand')->name('brands.posts.import.confirm');
    Route::get('brands/{brand}/hashtags', [HashtagController::class, 'index'])->middleware('throttle:brands.hashtags')->whereUuid('brand')->name('brands.hashtags');
    // «Guardar en biblioteca» con el contenido actual del compositor (sin post guardado, CA-26).
    Route::post('brands/{brand}/library', [LibraryController::class, 'storeFromComposer'])->whereUuid('brand')->name('brands.library.store');
    Route::get('posts/{post}/edit', [PostController::class, 'edit'])->whereUuid('post')->name('posts.edit');
    Route::post('posts/{post}/duplicate', [PostController::class, 'duplicate'])->whereUuid('post')->name('posts.duplicate');
    Route::put('posts/{post}', [PostController::class, 'update'])->middleware('throttle:publish-now')->whereUuid('post')->name('posts.update');
    Route::patch('posts/{post}/notes', [PostController::class, 'updateNotes'])->whereUuid('post')->name('posts.notes');
    Route::patch('posts/{post}/campaign', [PostController::class, 'updateCampaign'])->whereUuid('post')->name('posts.campaign');
    Route::delete('posts/{post}', [PostController::class, 'destroy'])->whereUuid('post')->name('posts.destroy');
    // Primer comentario (C-01b): editar el texto de un comentario `fallido` y reintentarlo. Solo web; el MCP no lo expone.
    Route::patch('posts/{post}/targets/{target}/first-comment', [FirstCommentController::class, 'update'])->middleware('throttle:posts.first-comment.update')->whereUuid(['post', 'target'])->name('posts.first-comment.update');
    Route::post('posts/{post}/targets/{target}/first-comment/retry', [FirstCommentController::class, 'retry'])->middleware('throttle:posts.first-comment.retry')->whereUuid(['post', 'target'])->name('posts.first-comment.retry');
    Route::post('posts/{post}/targets/{target}/first-comment/published', [FirstCommentController::class, 'markPublished'])->middleware('throttle:posts.first-comment.published')->whereUuid(['post', 'target'])->name('posts.first-comment.published');
    // «Publicar ahora» fuera del compositor (calendario y lista): misma validacion y mismas defensas que el compositor.
    Route::post('posts/{post}/publish-now', [PostController::class, 'publishNow'])->middleware('throttle:publish-now')->whereUuid('post')->name('posts.publish-now');

    // Informes PDF/CSV (T-40). `link` genera un enlace firmado nuevo al pulsar Descargar (no caduca en pantalla);
    // la descarga en si (`reports.download`, mas abajo) va solo con firma, sin sesion.
    // Exportaciones CSV sincronas (C-03c): analitica de una marca o de todas.
    Route::get('export/analytics.csv', [ExportController::class, 'analytics'])->middleware('throttle:exports.analytics')->name('exports.analytics');
    Route::get('export/posts.csv', [ExportController::class, 'posts'])->middleware('throttle:exports.posts')->name('exports.posts');
    Route::get('reports', [ReportController::class, 'index'])->name('reports.index');
    Route::post('reports', [ReportController::class, 'store'])->middleware('throttle:reports.store')->name('reports.store');
    Route::post('reports/preview', [ReportController::class, 'preview'])->middleware('throttle:report-builder')->name('reports.preview');
    // Constructor (T-21): plantillas por marca y envios programados por email. `throttle` acota altas/cambios de destinatarios.
    Route::post('report-templates', [ReportTemplateController::class, 'store'])->middleware('throttle:report-builder')->name('report-templates.store');
    Route::put('report-templates/{template}', [ReportTemplateController::class, 'update'])->middleware('throttle:report-builder')->whereUuid('template')->name('report-templates.update');
    Route::delete('report-templates/{template}', [ReportTemplateController::class, 'destroy'])->whereUuid('template')->name('report-templates.destroy');
    Route::post('report-schedules', [ReportScheduleController::class, 'store'])->middleware('throttle:report-schedules')->name('report-schedules.store');
    Route::put('report-schedules/{schedule}', [ReportScheduleController::class, 'update'])->middleware('throttle:report-schedules')->whereUuid('schedule')->name('report-schedules.update');
    Route::delete('report-schedules/{schedule}', [ReportScheduleController::class, 'destroy'])->whereUuid('schedule')->name('report-schedules.destroy');
    Route::get('reports/{report}/link', [ReportController::class, 'link'])->whereUuid('report')->name('reports.link');
    Route::delete('reports/{report}', [ReportController::class, 'destroy'])->whereUuid('report')->name('reports.destroy');

    // Consentimiento OAuth del MCP (ADR-004): `auth` guarda url.intended y vuelve tras el login (2FA incluido). El GET también pide la
    // contraseña confirmada: así se confirma antes de decidir y se vuelve con todos los parámetros de la petición.
    Route::get('oauth/authorize', [AuthorizeController::class, 'show'])->middleware(['throttle:mcp-oauth-authorize', 'password.confirm'])->name('mcp.oauth.authorize');
    Route::post('oauth/authorize', [AuthorizeController::class, 'decide'])->middleware(['throttle:mcp-oauth-authorize', 'password.confirm'])->name('mcp.oauth.authorize.decide');

    // Ajustes · Textos guardados (C-01a). `{id}` a mano: el texto de otro usuario responde 403, no 404.
    Route::get('settings/saved-texts', [SavedTextController::class, 'index'])->name('saved-texts.index');
    Route::post('settings/saved-texts', [SavedTextController::class, 'store'])->name('saved-texts.store');
    Route::put('settings/saved-texts/{id}', [SavedTextController::class, 'update'])->whereUuid('id')->name('saved-texts.update');
    Route::delete('settings/saved-texts/{id}', [SavedTextController::class, 'destroy'])->whereUuid('id')->name('saved-texts.destroy');

    // Campañas (C-03). {id} a mano: la campaña de otro usuario responde 404 (UserScope), como el resto del proyecto.
    Route::get('campaigns', [CampaignController::class, 'index'])->name('campaigns.index');
    Route::get('campaigns/{id}', [CampaignController::class, 'show'])->whereUuid('id')->name('campaigns.show');
    Route::post('campaigns', [CampaignController::class, 'store'])->name('campaigns.store');
    Route::put('campaigns/{id}', [CampaignController::class, 'update'])->whereUuid('id')->name('campaigns.update');
    Route::put('campaigns/{id}/archive', [CampaignController::class, 'archive'])->whereUuid('id')->name('campaigns.archive');
    Route::delete('campaigns/{id}', [CampaignController::class, 'destroy'])->whereUuid('id')->name('campaigns.destroy');

    // API keys personales para el MCP (T-28).
    Route::get('api-keys', [ApiKeyController::class, 'index'])->name('api-keys.index');
    // Crear una exige la contraseña confirmada hace poco: una sesión robada no se convierte en un acceso de un año.
    Route::get('api-keys/confirm', [ApiKeyController::class, 'confirm'])->middleware('password.confirm')->name('api-keys.confirm');
    Route::post('api-keys', [ApiKeyController::class, 'store'])->middleware('password.confirm')->name('api-keys.store');
    Route::delete('api-keys/{key}', [ApiKeyController::class, 'destroy'])->whereUuid('key')->name('api-keys.destroy');

    // Media (T-17): prefirmado/finalizacion JSON; el binario va directo a R2 (o a `upload` en dev).
    Route::get('media', [MediaController::class, 'index'])->name('media.index');
    Route::post('media', [MediaController::class, 'store'])->middleware('throttle:api.media.store')->name('media.store');
    // Importacion remota (C-04a). `import-url` antes que `{asset}` para que no lo capture el comodin.
    Route::post('media/import-url', [MediaController::class, 'importUrl'])->middleware('throttle:media.import-url')->name('media.import-url');
    Route::get('gifs', [GifController::class, 'search'])->middleware('throttle:giphy')->name('gifs.search');
    Route::post('media/import-gif', [GifController::class, 'import'])->middleware('throttle:media.import-gif')->name('media.import-gif');
    Route::post('media/import-drive', [MediaController::class, 'importDrive'])->middleware('throttle:media.import-drive')->name('media.import-drive');
    Route::get('media/{asset}', [MediaController::class, 'show'])->whereUuid('asset')->name('media.show');
    Route::put('media/{asset}/upload', [MediaController::class, 'upload'])->whereUuid('asset')->name('media.upload');
    Route::post('media/{asset}/complete', [MediaController::class, 'complete'])->whereUuid('asset')->name('media.complete');
    Route::delete('media/{asset}', [MediaController::class, 'destroy'])->whereUuid('asset')->name('media.destroy');
    Route::get('media/{asset}/file', [MediaController::class, 'file'])->whereUuid('asset')->name('media.file');
    Route::get('media/{asset}/thumbnail', [MediaController::class, 'thumbnail'])->whereUuid('asset')->name('media.thumbnail');
    Route::get('media/{asset}/download', [MediaController::class, 'download'])->whereUuid('asset')->name('media.download');
});

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->middleware(ConfirmEmailChange::class)->name('profile.update');
    Route::get('/profile/email', [ProfileController::class, 'changeEmail'])->middleware('password.confirm')->name('profile.email');
    Route::patch('/profile/theme', [ProfileController::class, 'updateTheme'])->name('profile.theme');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::patch('/profile/shortcuts', [GettingStartedController::class, 'shortcuts'])->name('profile.shortcuts');
});

require __DIR__.'/auth.php';

// Descarga de informes SOLO con firma (T-42 / Fase 9): sin sesion, para que la use tambien un agente MCP. La firma
// (5 min) cubre el id del informe y su dueno; el controlador comprueba que coinciden, que el informe esta `ready` y audita.
// Baja de informes programados: el GET solo confirma (sin efectos); el POST firmado (RFC 8058 one-click) da de baja y
// esta fuera de CSRF en bootstrap/app.php. Misma URL firmada para ambos.
Route::get('report-schedules/{schedule}/unsubscribe', [ReportScheduleController::class, 'confirmUnsubscribe'])
    ->middleware(['signed', 'throttle:report-schedules.unsubscribe.confirm'])->whereUuid('schedule')->name('report-schedules.unsubscribe.confirm');
Route::post('report-schedules/{schedule}/unsubscribe', [ReportScheduleController::class, 'unsubscribe'])
    ->middleware(['signed', 'throttle:report-schedules.unsubscribe'])->whereUuid('schedule')->name('report-schedules.unsubscribe');
// Baja del resumen semanal (T-86): mismo patron firmado y de un clic (GET confirma sin efectos, POST firmado desactiva).
Route::get('digest/{user}/unsubscribe', [NotificationPreferenceController::class, 'confirmUnsubscribe'])
    ->middleware(['signed', 'throttle:digest.unsubscribe.confirm'])->whereUuid('user')->name('digest.unsubscribe.confirm');
Route::post('digest/{user}/unsubscribe', [NotificationPreferenceController::class, 'unsubscribe'])
    ->middleware(['signed', 'throttle:digest.unsubscribe'])->whereUuid('user')->name('digest.unsubscribe');
Route::get('reports/{report}/download/{owner}', [ReportController::class, 'download'])
    ->middleware(['signed', 'throttle:reports.download'])->whereUuid(['report', 'owner'])->name('reports.download');

require __DIR__.'/parity.php';
require __DIR__.'/sites.php';
require __DIR__.'/canva.php';
require __DIR__.'/studio.php';
require __DIR__.'/post-workflow.php';

Route::get('studio/thumbnails/{design}/{owner}', StudioThumbnailController::class)
    ->whereUuid(['design', 'owner'])->middleware(['signed', 'throttle:studio.thumbnails'])->name('studio.designs.thumbnail');
Route::get('studio/downloads/{export}/{owner}', StudioExportDownloadController::class)
    ->whereUuid(['export', 'owner'])->middleware(['signed', 'throttle:studio.exports.download'])->name('studio.exports.download');
