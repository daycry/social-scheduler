<?php

use App\Enums\PostStatus;
use App\Jobs\PollPublishStatus;
use App\Models\PostTarget;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;

/** @return array<class-string, list<string>> clase => claves de `queue.map` que nombra */
function queueKeysByClass(string $dir): array
{
    $found = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path($dir), FilesystemIterator::SKIP_DOTS)) as $file) {
        $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], substr(str_replace('\\', '/', $file->getPathname()), strlen(str_replace('\\', '/', app_path())) + 1));
        $code = (string) file_get_contents($file->getPathname());
        if (! class_exists($class) || ! is_subclass_of($class, ShouldQueue::class)) {
            continue;
        }
        preg_match_all("/onQueue\((.*)\);/", $code, $calls);
        foreach ($calls[1] as $call) {
            expect($call)->toMatch("/config\(\s*['\"]queue\.map\./", "$class nombra su cola fuera de `queue.map`");
        }
        preg_match_all("/'queue\.map\.([a-z_]+)'/", $code, $keys);
        $found[$class] = $keys[1];
    }

    return $found;
}

test('todo trabajo y aviso en cola toma su cola del mapa único (T-19)', function () {
    $classes = queueKeysByClass('Jobs') + queueKeysByClass('Notifications');
    unset($classes['App\Jobs\QueueProbeJob']); // va a cada cola: la elige `app:queue-probe`

    expect($classes)->not->toBeEmpty();
    foreach ($classes as $class => $keys) {
        expect($keys)->not->toBe([], "$class caería en la cola `default`, sin worker");
        foreach ($keys as $key) {
            expect(config('queue.map'))->toHaveKey($key);
        }
    }
});

test('`poll` solo la usan los sondeos y los avisos van a la suya', function () {
    $poll = array_keys(array_filter(queueKeysByClass('Jobs'), fn (array $keys) => in_array('poll', $keys, true)));

    expect($poll)->toBe([PollPublishStatus::class])
        ->and(array_unique(array_merge(...array_values(queueKeysByClass('Notifications')))))->toBe(['notifications']);
});

test('la fase de subida de un sondeo va a la cola de subidas', function (array $attrs, string $queue) {
    $target = (new PostTarget)->forceFill(['id' => 1, 'status' => PostStatus::Processing] + $attrs);

    expect(PollPublishStatus::for($target)->queue)->toBe($queue);
})->with([
    'subiendo' => [['external_reference' => 'subiendo'], 'uploads'],
    'subida por fases' => [['external_reference' => 'v_1', 'progress' => ['phase' => 'uploading']], 'uploads'],
    'procesándose en la red' => [['external_reference' => 'v_1'], 'poll'],
]);

test('el planificador atiende las colas que no tienen worker en el cron del servidor', function () {
    $served = collect(app(Schedule::class)->events())
        ->filter(fn ($e) => str_contains((string) $e->command, 'queue:work'))
        ->each(fn ($e) => expect($e->runInBackground)->toBeTrue()->and($e->withoutOverlapping)->toBeTrue()
            ->and($e->expression)->toBe('* * * * *')->and($e->command)->toContain('--stop-when-empty', '--timeout=120', '--tries=3'))
        ->flatMap(fn ($e) => preg_match('/--queue=["\']?([a-z,-]+)/', $e->command, $m) ? explode(',', $m[1]) : [])->all();

    expect($served)->toBe(['uploads', 'notifications', 'background']);

    // Y las demás siguen siendo las que ya atienden los workers instalados.
    expect(array_values(array_diff(config('queue.map'), $served)))->toBe(['publish', 'poll', 'metrics', 'reports', 'media', 'studio', 'studio-render', 'exports']);
});
