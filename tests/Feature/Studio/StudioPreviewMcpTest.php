<?php

use App\Jobs\Studio\RenderStudioPreview;
use App\Models\Brand;
use App\Models\Studio\Design;
use App\Models\Studio\DesignExport;
use App\Models\Studio\DesignRevision;
use App\Models\Studio\StudioFont;
use App\Models\User;
use App\Services\Studio\StudioCollab;
use App\Services\Studio\StudioFonts;
use App\Services\Studio\StudioService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\McpClient;

uses(McpClient::class);

beforeEach(function () {
    config(['queue.studio_connection' => 'sync']);
    Storage::fake('local');
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->key = $this->mcpKey($this->user, ['designs:read']);
    $this->document = ['schema_version' => 1, 'width' => 2400, 'height' => 1200, 'pages' => [
        ['id' => 'cover', 'name' => 'Portada', 'background' => '#ffffff', 'duration' => 5, 'elements' => []],
        ['id' => 'body', 'name' => 'Interior', 'background' => '#000000', 'duration' => 5, 'elements' => []],
    ]];
    $this->design = app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Vista previa', 'document' => $this->document]);
});

test('preview_design devuelve un JPEG acotado de la primera página de la revisión actual', function (?int $maxSide, int $expected) {
    $updated = $this->document;
    $updated['pages'][0]['background'] = '#ff0000';
    app(StudioService::class)->update($this->user, $this->design, ['name' => $this->design->name, 'document' => $updated, 'revision' => 1]);
    fakeDesignPreviewRender('cover', '#ff0000');

    $arguments = ['design_id' => $this->design->uuid] + ($maxSide === null ? [] : ['max_side' => $maxSide]);
    [$error, $message, $response] = $this->callTool($this->key, 'preview_design', $arguments);

    expect($error)->toBeFalse((string) $message);
    $response->assertJsonPath('result.content.0.type', 'image')->assertJsonPath('result.content.0.mimeType', 'image/jpeg');
    $bytes = base64_decode($response->json('result.content.0.data'), true);
    expect(bin2hex(substr($bytes, 0, 3)))->toBe('ffd8ff');
    expect(array_slice(getimagesizefromstring($bytes), 0, 2))->toBe([$expected, $expected / 2]);
    $disk = Storage::disk('local');
    expect($disk->allDirectories('studio-previews'))->toBe(['studio-previews/'.$this->user->id])->and($disk->allFiles())->toHaveCount(1)
        ->and($disk->get($disk->allFiles()[0]))->toBe($bytes)->and(DesignExport::withoutUserScope()->count())->toBe(0);
    Process::assertRanTimes(fn () => true, 1);
})->with([[null, 1024], [2048, 2048], [48, 48]]);

test('preview_design selecciona page_id en la revisión histórica indicada', function () {
    $updated = $this->document;
    $updated['pages'][1]['background'] = '#ff0000';
    app(StudioService::class)->update($this->user, $this->design, ['name' => $this->design->name, 'document' => $updated, 'revision' => 1]);
    fakeDesignPreviewRender('body', '#000000');

    [$error, $message, $response] = $this->callTool($this->key, 'preview_design', [
        'design_id' => $this->design->uuid, 'page_id' => 'body', 'revision' => 1, 'max_side' => 384,
    ]);

    expect($error)->toBeFalse((string) $message);
    $response->assertJsonPath('result.content.0.type', 'image');
    expect(array_slice(getimagesizefromstring(base64_decode($response->json('result.content.0.data'), true)), 0, 2))->toBe([384, 192]);
    Process::assertRanTimes(fn () => true, 1);
});

test('preview_design exige designs:read y oculta los diseños ajenos', function () {
    Process::fake();
    $arguments = ['design_id' => $this->design->uuid];
    [$denied, $permission] = $this->callTool($this->mcpKey($this->user, ['designs:write']), 'preview_design', $arguments);
    [$hidden, $foreign] = $this->callTool($this->mcpKey(User::factory()->create(), ['designs:read']), 'preview_design', $arguments);
    [$missing, $absent] = $this->callTool($this->key, 'preview_design', ['design_id' => '01938900-0000-7000-8000-000000000999']);

    expect($denied)->toBeTrue()->and($permission)->toContain('designs:read')
        ->and($hidden)->toBeTrue()->and($missing)->toBeTrue()->and($foreign)->toBe($absent)->toContain('no encontrado');
    Process::assertNothingRan();
});

test('preview_design valida la selección y el límite antes de renderizar', function (array $arguments, ?string $field) {
    Process::fake();
    if ($field !== null) {
        $arguments += ['design_id' => $this->design->uuid];
    }

    [$error, $message] = $this->callTool($this->key, 'preview_design', $arguments);

    expect($error)->toBeTrue()->and($message)->toContain($field ?? 'exactamente uno');
    Process::assertNothingRan();
})->with([
    'sin origen' => [[], null],
    'con dos orígenes' => [['export_id' => '01938900-0000-7000-8000-000000000001'], 'exactamente uno'],
    'límite absoluto' => [['max_side' => 2049], '2048'],
    'página inexistente' => [['page_id' => 'missing'], 'page_id'],
    'revisión inexistente' => [['revision' => 99], 'revisión'],
    'instante para un diseño' => [['at_ms' => 0], 'at_ms'],
]);

test('preview_design informa del fallo de Chromium y borra sus archivos parciales', function () {
    $directory = null;
    Process::fake(function ($process) use (&$directory) {
        $directory = $process->command[2];
        file_put_contents($directory.DIRECTORY_SEPARATOR.'partial.jpg', 'parcial');

        return Process::result(errorOutput: 'detalle interno', exitCode: 1);
    });

    [$error, $message] = $this->callTool($this->key, 'preview_design', ['design_id' => $this->design->uuid]);

    expect($error)->toBeTrue()->and($message)->toContain('renderizador')->not->toContain('detalle interno');
    expect($directory)->not->toBeNull()->and(is_dir($directory))->toBeFalse();
});

test('preview_design espera la cola, reutiliza el trabajo pendiente y entrega el resultado reciente', function () {
    Queue::fake();
    config(['studio.preview_wait_ms' => 10]);
    fakeDesignPreviewRender('cover', '#ffffff');
    $args = ['design_id' => $this->design->uuid];

    [$timeout, $message] = $this->callTool($this->key, 'preview_design', $args);
    expect($timeout)->toBeTrue()->and($message)->toBe('La vista previa sigue en cola; vuelve a llamar en unos segundos');
    Queue::assertPushedOn(config('queue.map.studio'), RenderStudioPreview::class);
    Process::assertNothingRan();
    [$pending, $retry] = $this->callTool($this->key, 'preview_design', $args + ['page_id' => 'cover', 'revision' => 1, 'max_side' => 1024]);
    expect($pending)->toBeTrue()->and($retry)->toBe($message);
    [$busy, $retryOther] = $this->callTool($this->key, 'preview_design', $args + ['page_id' => 'body']);
    expect($busy)->toBeTrue()->and($retryOther)->toContain('otra vista previa', 'vuelve a llamar');
    Queue::assertPushed(RenderStudioPreview::class, 1);
    Process::assertNothingRan();

    app()->call([Queue::pushed(RenderStudioPreview::class)->first(), 'handle']);

    [$error, $message, $response] = $this->callTool($this->key, 'preview_design', $args);
    expect($error)->toBeFalse((string) $message);
    $response->assertJsonPath('result.content.0.type', 'image');
    [$cached, , $cachedResponse] = $this->callTool($this->key, 'preview_design', $args);
    expect($cached)->toBeFalse()->and($cachedResponse->json('result.content.0.data'))->toBe($response->json('result.content.0.data'));
    Queue::assertPushed(RenderStudioPreview::class, 1);
    Process::assertRanTimes(fn () => true, 1);

    $this->travel(11)->minutes();
    [$expired, $retryExpired] = $this->callTool($this->key, 'preview_design', $args);
    expect($expired)->toBeTrue()->and($retryExpired)->toContain('sigue en cola');
    Queue::assertPushed(RenderStudioPreview::class, 2);
});

test('preview_design descarta la caché tras cambios del catálogo de la marca', function () {
    fakeDesignPreviewRender('cover', '#ffffff');
    $args = ['design_id' => $this->design->uuid];
    $preview = function () use ($args): void {
        [$error, $message] = $this->callTool($this->key, 'preview_design', $args);
        expect($error)->toBeFalse((string) $message);
    };
    $preview();
    $preview();
    Process::assertRanTimes(fn () => true, 1);

    $font = StudioFont::create(['brand_id' => $this->brand->id, 'user_id' => $this->user->id, 'family' => 'Atlas', 'name' => 'Atlas',
        'weight' => 400, 'style' => 'normal', 'mime' => 'font/woff2', 'format' => 'woff2', 'size' => 20,
        'sha256' => str_repeat('a', 64), 'source_sha256' => str_repeat('a', 64), 'disk' => 'local', 'path' => 'fixture.woff2']);
    $preview();
    Process::assertRanTimes(fn () => true, 2);

    $fonts = app(StudioFonts::class);
    $fonts->archive($this->user, $this->brand, $font->id, true);
    $preview();
    $fonts->archive($this->user, $this->brand, $font->id, false);
    $preview();
    $fonts->delete($this->user, $this->brand, $font->id);
    $preview();
    Process::assertRanTimes(fn () => true, 5);
});

test('preview_design usa la conexión del estudio aunque la conexión por defecto sea sync', function () {
    config(['queue.default' => 'sync', 'queue.studio_connection' => 'database', 'cache.default' => 'database', 'studio.preview_wait_ms' => 10]);
    fakeDesignPreviewRender('cover', '#ffffff');
    $args = ['design_id' => $this->design->uuid];

    [$pending, $message] = $this->callTool($this->key, 'preview_design', $args);
    expect($pending)->toBeTrue()->and($message)->toContain('sigue en cola');
    Process::assertNothingRan();
    $queue = Queue::connection('database');
    $job = $queue->pop(config('queue.map.studio'));
    expect($job)->not->toBeNull()->and($job->resolveName())->toBe(RenderStudioPreview::class);
    auth()->forgetGuards();
    $job->fire();

    [$error, $message, $response] = $this->callTool($this->key, 'preview_design', $args);
    expect($error)->toBeFalse((string) $message);
    $response->assertJsonPath('result.content.0.type', 'image');
    Process::assertRanTimes(fn () => true, 1);
    expect($queue->size(config('queue.map.studio')))->toBe(0);
});

test('preview_design acepta el diseño compartido de get_design y comprueba el acceso de nuevo', function () {
    $reader = User::factory()->create();
    $share = app(StudioCollab::class)->share($this->user, $this->design, $reader->email, 'reader');
    $key = $this->mcpKey($reader, ['designs:read']);
    $args = ['design_id' => $this->design->uuid];
    [$getError, $design] = $this->callTool($key, 'get_design', $args);
    expect($getError)->toBeFalse()->and($design['role'])->toBe('reader');
    fakeDesignPreviewRender('cover', '#ffffff');

    [$error, $message] = $this->callTool($key, 'preview_design', $args + ['revision' => $design['revision']]);
    expect($error)->toBeFalse((string) $message);

    $share->delete();
    [$denied, $message] = $this->callTool($key, 'preview_design', $args);
    expect($denied)->toBeTrue()->and($message)->toBe('Diseño no encontrado.');
    Process::assertRanTimes(fn () => true, 1);
});

test('preview_design informa de la revisión podada como dato inválido', function () {
    app(StudioService::class)->update($this->user, $this->design, ['name' => 'Revisión vigente', 'document' => $this->document, 'revision' => 1]);
    DesignRevision::ownedBy($this->user)->where('design_id', $this->design->id)->where('revision', 1)->delete();
    Process::fake();

    [$error, $message] = $this->callTool($this->key, 'preview_design', ['design_id' => $this->design->uuid, 'revision' => 1]);

    expect($error)->toBeTrue()->and($message)->toContain('revision', 'La revisión indicada ya no existe')->not->toContain('409');
    Process::assertNothingRan();
});

test('preview_design acepta un JPEG de página superior a dos MB a 2048 px', function () {
    fakeDesignPreviewRender('cover', '#ffffff', padding: 2_100_000);

    [$error, $message, $response] = $this->callTool($this->key, 'preview_design', ['design_id' => $this->design->uuid, 'max_side' => 2048]);

    expect($error)->toBeFalse((string) $message);
    $response->assertJsonPath('result.content.0.mimeType', 'image/jpeg');
    expect(strlen(base64_decode($response->json('result.content.0.data'), true)))->toBeGreaterThan(2_000_000);
});

test('la caché guarda la ruta de la vista previa, no la imagen', function () {
    config(['cache.default' => 'database']);
    fakeDesignPreviewRender('cover', '#ffffff', padding: 500_000);

    [$error, $message, $response] = $this->callTool($this->key, 'preview_design', ['design_id' => $this->design->uuid]);

    expect($error)->toBeFalse((string) $message)
        ->and(strlen(base64_decode($response->json('result.content.0.data'), true)))->toBeGreaterThan(500_000)
        ->and(DB::table('cache')->get()->max(fn ($row) => strlen($row->value)))->toBeLessThan(2_000);
});

test('una vista previa reciente cuyo archivo falta se vuelve a generar', function () {
    fakeDesignPreviewRender('cover', '#ffffff');
    $args = ['design_id' => $this->design->uuid];
    $this->callTool($this->key, 'preview_design', $args);
    Storage::disk('local')->deleteDirectory('studio-previews');

    [$error, $message, $response] = $this->callTool($this->key, 'preview_design', $args);

    expect($error)->toBeFalse((string) $message);
    $response->assertJsonPath('result.content.0.type', 'image');
    Process::assertRanTimes(fn () => true, 2);
});

test('un render sustituido o cuyo diseño se eliminó no deja su imagen', function (Closure $meanwhile) {
    Queue::fake();
    config(['studio.preview_wait_ms' => 10]);
    $this->callTool($this->key, 'preview_design', ['design_id' => $this->design->uuid]);
    $job = Queue::pushed(RenderStudioPreview::class)->sole();
    fakeDesignPreviewRender('cover', '#ffffff', before: fn () => $meanwhile($job, $this->design));

    app()->call([$job, 'handle']);

    Process::assertRanTimes(fn () => true, 1);
    expect(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'sustituido' => fn (RenderStudioPreview $job) => Cache::put('studio:preview:pending:'.$job->userId, ['attempt' => 'otro', 'fingerprint' => 'otra', 'started' => false], 60),
    'eliminado' => fn (RenderStudioPreview $job, Design $design) => $design->forceDelete(),
]);

test('studio:prune-previews borra los restos de un corte y las vistas previas caducadas', function () {
    $disk = Storage::disk('local');
    $root = 'studio-previews/'.$this->user->id.'/';
    $files = [
        'carpeta huérfana' => [$root.'14b38579-63e6-4d3e-860f-d26047743b91/partial.jpg', 3700, false],
        'carpeta en curso' => [$root.'894e15fd-1361-4ba0-bcf4-8ef4430ff042/partial.jpg', 60, true],
        'imagen caducada' => [$root.'12-5f0c8a7e-7a53-4c39-9c0b-1c0f8d3f2f11.jpg', 1000, false],
        'imagen vigente' => [$root.'12-7d1b6c52-0f4e-4f35-8a9d-2f6a5b1c9e22.webp', 500, true],
        'archivo ajeno' => [$root.'nota.txt', 9000, true],
    ];
    foreach ($files as [$path, $age]) {
        $disk->put($path, 'x');
        touch($disk->path($path), time() - $age);
        if (str_contains($path, '/partial')) {
            touch($disk->path(dirname($path)), time() - $age);
        }
    }

    $this->artisan('studio:prune-previews')->assertSuccessful();

    foreach ($files as $name => [$path, , $kept]) {
        expect($disk->exists($path))->toBe($kept, $name);
    }
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'studio:prune-previews'));
    expect($event)->not->toBeNull()->and($event->expression)->toBe('0 * * * *');
});

test('una llamada no retiene la petición más de diez segundos', function () {
    expect(config('studio.preview_wait_ms'))->toBeLessThanOrEqual(10_000);
});

function fakeDesignPreviewRender(string $pageId, string $background, int $padding = 0, ?Closure $before = null): void
{
    Process::fake(function ($process) use ($pageId, $background, $padding, $before) {
        $before === null || $before();
        $input = json_decode($process->input, true, flags: JSON_THROW_ON_ERROR);
        $page = collect($input['document']['pages'])->firstWhere('id', $pageId);
        expect($input['pageIds'])->toBe([$pageId])->and($page['background'])->toBe($background)
            ->and($input['format'])->toBe('jpeg')->and($process->timeout)->toBeGreaterThan(0)->toBeLessThanOrEqual(100);
        expect(str_replace('\\', '/', $process->command[2]))->toMatch('~/studio-(?:exports/[1-9]\d*/[1-9]\d*|previews/[1-9]\d*)/[a-f0-9-]{36}$~i');
        $image = imagecreatetruecolor((int) round($input['document']['width'] * $input['scale']), (int) round($input['document']['height'] * $input['scale']));
        $jpeg = $process->command[2].DIRECTORY_SEPARATOR.'page-001.jpg';
        imagejpeg($image, $jpeg);
        if ($padding > 0) {
            file_put_contents($jpeg, str_repeat("\0", $padding), FILE_APPEND);
        }

        return Process::result(output: '{"files":[{"name":"page-001.jpg","mime":"image/jpeg"}]}');
    });
}
