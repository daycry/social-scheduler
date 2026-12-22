<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;

// BE-07: `schedule:run` ejecuta las tareas en orden y espera a cada una: publicar va antes que cualquier mantenimiento.

test('solo el latido va antes que publicar lo vencido', function () {
    $names = collect(app(Schedule::class)->events())->map(fn ($e) => $e->description)->take(2)->all();

    expect($names)->toBe(['health-heartbeat', 'dispatch-due-posts']);
});

test('el mantenimiento por comandos corre en segundo plano', function (string $command) {
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, $command));

    expect($event)->not->toBeNull()->and($event->runInBackground)->toBeTrue();
})->with(['app:media-prune', 'studio:recover', 'youtube:enforce-retention', 'reports:prune', 'reports:send-scheduled', 'exports:prune', 'posts:purge-trash', 'connections:notify-expiry', 'model:prune']);

test('SOCIAL_ANALYTICS_REFRESH_HOURS fija cada cuánto se refrescan las publicaciones recientes (N-BE-19)', function () {
    config(['social.analytics.refresh_hours' => 4]);
    $schedule = new Schedule;
    $this->app->instance(Schedule::class, $schedule);
    ScheduleFacade::clearResolvedInstance(Schedule::class);

    require base_path('routes/console.php');

    expect(collect($schedule->events())->firstWhere('description', 'refresh-post-metrics')?->expression)->toBe('15 */4 * * *');
});
