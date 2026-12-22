<?php

use App\Jobs\CollectCompetitorPosts;
use App\Jobs\CollectCompetitorSnapshots;
use App\Jobs\CollectSnapshots;
use App\Jobs\DispatchDuePosts;
use App\Jobs\DispatchPendingWebhooks;
use App\Jobs\EvaluateGoals;
use App\Jobs\GenerateAutolistPosts;
use App\Jobs\GenerateSeriesOccurrences;
use App\Jobs\RefreshPostMetrics;
use App\Jobs\RefreshTokens;
use App\Jobs\SendWeeklyDigest;
use App\Jobs\SyncInboxComments;
use App\Services\Media\StudioResourceBackfill;
use App\Services\YouTubeRetentionService;
use App\Support\DailyQuota;
use App\Support\HealthCheck;
use App\Support\Retention;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('studio:reindex-resources', function (StudioResourceBackfill $backfill) {
    $backfill->run();
    $this->info('Índices de recursos del Estudio reconstruidos.');
})->purpose('Reconstruye los índices de recursos de diseños, revisiones y exportaciones');

// Latido del scheduler: lo comprueba `app:health` / `/health` para detectar que el cron esta caido.
Schedule::call(fn () => Cache::put(HealthCheck::HEARTBEAT_KEY, now()->timestamp, 600))
    ->everyMinute()
    ->name('health-heartbeat');

// Publica lo vencido y recupera lo colgado (T-20). Va antes que el resto: `schedule:run` ejecuta las tareas en orden y espera a cada una; por
// lo mismo, el mantenimiento por comandos lleva `runInBackground()`. En linea (no en cola) para que no espere a un worker ocupado;
// withoutOverlapping evita pasadas solapadas si una tarda mas de un minuto.
Schedule::call(fn () => app(DispatchDuePosts::class)())->everyMinute()->name('dispatch-due-posts')->withoutOverlapping(5);

// Workers de las colas que no atiende el cron del servidor (deploy/hestia/README.md, 5.1): una pasada corta por minuto. El cerrojo caduca a los
// 5 min, mas que `--max-time` + `--timeout`, por si el proceso muere sin soltarlo.
foreach ([['uploads'], ['notifications', 'background']] as $keys) {
    $queues = implode(',', array_map(fn (string $key): string => (string) config("queue.map.$key"), $keys));
    Schedule::command('queue:work', [config('queue.default'), "--queue=$queues", '--stop-when-empty', '--max-time=55', '--timeout=120', '--tries=3'])
        ->everyMinute()->name('worker-'.$keys[0])->withoutOverlapping(5)->runInBackground();
}

// Elimina jobs fallidos antiguos (el historial util vive en publish_attempts, T-19).
Schedule::command('queue:prune-failed --hours=720')->daily();

// Limpia subidas de media abandonadas (pendientes/invalidas) y aborta sus multiparts abiertos (T-17).
Schedule::command('app:media-prune')->hourly()->name('media-prune')->withoutOverlapping()->runInBackground();
// Recupera las miniaturas que no llegaron a generarse; un archivo que falla se repite cada seis horas.
Schedule::command('media:thumbnails --cooldown=360')->everyTenMinutes()->name('media-thumbnails')->withoutOverlapping()->runInBackground();

// Bounded private Studio recovery; native work stays on its dedicated queue.
Schedule::command('studio:recover --limit=25')->everyMinute()->name('studio-av-recovery')->withoutOverlapping(2)->runInBackground();
Schedule::command('studio:recover-bulk')->everyMinute()->name('studio-bulk-recovery')->withoutOverlapping(2)->runInBackground();

Artisan::command('youtube:enforce-retention', function (YouTubeRetentionService $retention) {
    return $retention->sweep() === 0 ? 0 : 1;
})->purpose('Verifica y caduca los datos almacenados de YouTube');

Schedule::command('youtube:enforce-retention')->dailyAt('08:15')->timezone('UTC')->withoutOverlapping(120)->runInBackground();

// Renueva tokens de redes sociales antes de caducar; si falla marca la cuenta y avisa (T-16).
Schedule::job(new RefreshTokens)->everyThirtyMinutes()->name('refresh-social-tokens')->withoutOverlapping();

// Snapshot diario de metricas por cuenta (T-31, CA-09): ayer ya esta cerrado. Cola `metrics`.
Schedule::job(new CollectSnapshots)->dailyAt((string) config('social.analytics.daily_at', '12:00'))->name('collect-snapshots')->withoutOverlapping();

// Metricas de publicaciones recientes cada `refresh_hours` (6 h) durante las primeras 72 h (T-36).
Schedule::call(fn () => RefreshPostMetrics::dispatchDue())->cron('15 */'.max(1, min(23, (int) config('social.analytics.refresh_hours', 6))).' * * *')->name('refresh-post-metrics')->withoutOverlapping(30);

// Informes (M-9): expira los atascados y purga ficheros/filas pasada la retencion (reports.retention_days).
Schedule::command('reports:prune')->dailyAt('04:10')->name('reports-prune')->withoutOverlapping()->runInBackground();

// Estudio: borra los ficheros de descarga caducados (studio.export.files_days) y las carpetas de trabajo sin dueño.
Schedule::command('studio:prune-exports')->dailyAt('04:20')->name('studio-prune-exports')->withoutOverlapping()->runInBackground();
// Estudio: vistas previas caducadas (10 min) y carpetas de vistas previas y miniaturas que dejó un corte del worker.
Schedule::command('studio:prune-previews')->hourly()->name('studio-prune-previews')->withoutOverlapping()->runInBackground();

// Informes programados (T-21): cada hora encola los envios por email (semanal/mensual) cuya fecha ya paso. Cola `reports`.
Schedule::command('reports:send-scheduled')->hourly()->name('reports-send-scheduled')->withoutOverlapping()->runInBackground();

// Resumen semanal (T-86): cada hora mira quien tiene ya lunes 08:00 en su zona y no ha recibido el de esta semana (claim atomico por usuario). Cola `reports`.
Schedule::job(new SendWeeklyDigest)->hourly()->name('send-weekly-digest')->withoutOverlapping();

// Exportacion completa de datos (T-84): borra los ZIP caducados (exports.retention_hours) y libera las exportaciones atascadas.
Schedule::command('exports:prune')->hourly()->name('exports-prune')->withoutOverlapping()->runInBackground();

// Papelera (PA-06): elimina las publicaciones con mas de 30 dias en la papelera.
Schedule::command('posts:purge-trash')->dailyAt('04:30')->name('posts-purge-trash')->withoutOverlapping()->runInBackground();

// Competidores de Instagram (PA-08): snapshot diario de seguidores y publicaciones (Business Discovery). Cola `metrics`.
Schedule::job(new CollectCompetitorSnapshots)->dailyAt((string) config('social.competitors.daily_at', '13:00'))->name('collect-competitor-snapshots')->withoutOverlapping();
Schedule::job(new CollectCompetitorPosts)->dailyAt((string) config('social.competitors.posts_at', '13:30'))->name('collect-competitor-posts')->withoutOverlapping();

// Caducidad de conexiones (T-23): avisa N dias antes (Meta 90 dias, LinkedIn sin renovacion); una vez por umbral y fecha.
Schedule::command('connections:notify-expiry')->dailyAt((string) config('social.expiry_notice_at', '09:00'))->name('notify-connection-expiry')->withoutOverlapping()->runInBackground();

// Autolistas (PA-09): genera las publicaciones programadas de los proximos dias (idempotente). Cola `background`.
Schedule::job(new GenerateAutolistPosts)->dailyAt((string) config('social.autolists.daily_at', '02:00'))->name('generate-autolist-posts')->withoutOverlapping();

// Inbox de comentarios (PA-10): sincroniza los comentarios de las publicaciones propias de IG/FB. Cola `background`.
Schedule::job(new SyncInboxComments)->cron('*/'.max(5, (int) config('social.inbox.sync_minutes', 15)).' * * * *')->name('sync-inbox-comments')->withoutOverlapping();

// Series recurrentes (T-19): materializa las ocurrencias de los proximos dias (idempotente por serie y fecha) y limpia claves de idempotencia.
Schedule::call(fn () => app(GenerateSeriesOccurrences::class)())->hourly()->name('generate-series-occurrences')->withoutOverlapping(10);

// Servidor OAuth del MCP (CA-31): clientes sin token vivo en 30 dias y codigos caducados.
Schedule::command('mcp:oauth-prune')->dailyAt('04:40')->name('mcp-oauth-prune')->withoutOverlapping();

// Retencion (A-08, config/retention.php): poda por lotes las tablas con MassPrunable (auditoria, intentos, trabajos del estudio y Canva,
// revisiones del estudio) y las notificaciones leidas antiguas.
Schedule::command('model:prune')->dailyAt('04:50')->name('model-prune')->withoutOverlapping()->runInBackground();
Schedule::call(fn () => Retention::pruneNotifications())->dailyAt('04:55')->name('notifications-prune')->withoutOverlapping();
Schedule::call(fn () => DailyQuota::prune())->dailyAt('04:56')->name('daily-quotas-prune')->withoutOverlapping();

// Sonda de colas (A-09): un job de prueba por cola; si ningun worker lo coge, `app:health` ve la cola atrasada.
Schedule::command('app:queue-probe')->everyFifteenMinutes()->name('queue-probe')->withoutOverlapping();

// Objetivos sobre datos locales: después de la recogida de snapshots, sin llamadas a las redes.
Schedule::job(new EvaluateGoals)->dailyAt((string) config('goals.daily_at', '13:15'))
    ->name('evaluate-goals')->withoutOverlapping();

// Outbox: las entregas conservadas tras una caída de cola se reencolan al recuperarse.
Schedule::job(new DispatchPendingWebhooks)->everyMinute()->name('dispatch-pending-webhooks')->withoutOverlapping();
