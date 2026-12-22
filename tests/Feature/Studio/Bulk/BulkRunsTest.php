<?php

use App\Connectors\Network;
use App\Enums\PostStatus;
use App\Jobs\PublishPostTarget;
use App\Jobs\Studio\AdvanceStudioBulkRun;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\Studio\Design;
use App\Models\Studio\DesignExport;
use App\Models\Studio\DesignFolder;
use App\Models\Studio\StudioBulkItem;
use App\Models\Studio\StudioBulkRun;
use App\Models\User;
use App\Services\Studio\Bulk\BulkProcessor;
use App\Services\Studio\StudioService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../../../Support/StudioBulkFixtures.php';

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
    $this->travelTo('2026-03-20 08:00:00');
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create(['timezone' => 'Europe/Madrid']);
    $this->actingAs($this->user);
    $this->original = bulkPhoto($this->user, $this->brand, 'original.jpg', 100, 100);
    $this->photos = collect(['uno.jpg', 'dos.jpg', 'tres.jpg'])->map(fn (string $name) => bulkPhoto($this->user, $this->brand, $name))->all();
    $this->design = app(StudioService::class)->create($this->user, $this->brand, ['name' => 'Oferta', 'document' => bulkDocument($this->original->uuid)]);
    $this->rows = [['Pan', '1,20', 'uno.jpg', 'Pan de hoy'], ['Leche', '0,95', 'DOS.JPG', 'Leche fresca'], ['Huevos', '2,10', $this->photos[2]->uuid, 'Huevos camperos']];
    $this->payload = fn (array $changes = []) => array_replace([
        'request_key' => 'lote-1', 'name' => 'Ofertas de marzo',
        'source' => ['columns' => ['Título', 'Precio', 'Foto', 'Texto'], 'rows' => $this->rows],
        'mapping' => ['slots' => [['slot' => 'text:titulo', 'column' => 'Título'], ['slot' => 'field:precio', 'column' => 'Precio'], ['slot' => 'image:foto', 'column' => 'Foto']], 'name_column' => 'Título'],
    ], $changes);
    $this->publication = fn (array $schedule, array $targets = []) => ['targets' => $targets ?: [['account_id' => $this->account->uuid]], 'text_column' => 'Texto', 'schedule' => $schedule];
    $this->create = fn (array $payload) => StudioBulkRun::query()->where('uuid', $this->postJson(route('studio.bulk.store', $this->design), $payload)->assertCreated()->json('run.id'))->firstOrFail();
    $this->account = SocialAccount::factory()->for($this->brand)->network(Network::Facebook)->create(['name' => 'La tienda']);
});

test('tres filas con dos textos y una foto dan tres diseños con su contenido en una carpeta propia', function () {
    $run = ($this->create)(($this->payload)());
    Queue::assertPushedOn('studio', AdvanceStudioBulkRun::class);
    fakeBulkRenderer();
    finishBulk($run);

    $folder = DesignFolder::query()->where('name', 'Ofertas de marzo')->sole();
    $designs = Design::query()->where('folder_id', $folder->id)->orderBy('id')->get();
    expect($run->status)->toBe('completed')->and($run->finished_at)->not->toBeNull()
        ->and($designs->pluck('name')->all())->toBe(['Pan', 'Leche', 'Huevos'])->and($designs->pluck('is_template')->unique()->all())->toBe([false]);
    foreach ($designs as $index => $design) {
        [$title, $price, $photo] = $design->document['pages'][0]['elements'];
        expect($title['text'])->toBe($this->rows[$index][0])->and($price['text'])->toBe('Desde '.$this->rows[$index][1].' €')
            ->and($photo['asset_id'])->toBe($this->photos[$index]->uuid)
            ->and([$photo['width'] * $photo['scaleX'], $photo['height'] * $photo['scaleY']])->toEqualWithDelta([100, 100], 0.0001);
    }
    expect($run->items()->pluck('status')->all())->toBe(['ready', 'ready', 'ready'])->and(Post::query()->count())->toBe(0)
        ->and(DesignExport::query()->where('status', 'ready')->where('format', 'png')->count())->toBe(3);
});

test('sin exportar solo se crean los diseños', function () {
    $run = finishBulk(($this->create)(($this->payload)(['export' => false])));

    expect($run->status)->toBe('completed')->and(DesignExport::query()->count())->toBe(0)->and($run->items()->whereNotNull('design_id')->count())->toBe(3);
});

test('con cuentas y cadencia semanal deja borradores con imagen, texto y la hora de la marca, también tras el cambio de hora', function () {
    $run = ($this->create)(($this->payload)(['publication' => ($this->publication)(['mode' => 'cadence', 'start_date' => '2026-03-25', 'time' => '10:30', 'every_days' => 7])]));
    fakeBulkRenderer();
    finishBulk($run);

    $posts = Post::query()->with(['targets', 'media'])->orderBy('id')->get();
    // El 29 de marzo Madrid pasa de UTC+1 a UTC+2: las 10:30 locales se mantienen.
    expect($posts->map(fn (Post $post) => $post->scheduled_at->toIso8601ZuluString())->all())->toBe(['2026-03-25T09:30:00Z', '2026-04-01T08:30:00Z', '2026-04-08T08:30:00Z'])
        ->and($posts->pluck('text')->all())->toBe(['Pan de hoy', 'Leche fresca', 'Huevos camperos'])
        ->and($posts->map(fn (Post $post) => $post->media->count())->all())->toBe([1, 1, 1]);
    foreach ($posts as $post) {
        expect($post->targets->sole()->status->value)->toBe('borrador')->and($post->targets->sole()->content_type->value)->toBe('facebook_photo');
    }
    Queue::assertNotPushed(PublishPostTarget::class);
});

test('los días de la semana y la columna de fecha también proponen fecha', function () {
    $weekdays = $this->postJson(route('studio.bulk.preview', $this->design), ['request_key' => null] + ($this->payload)(['publication' => ($this->publication)(['mode' => 'weekdays', 'start_date' => '2026-03-26', 'time' => '09:00', 'weekdays' => [1, 5]])]))->assertOk();
    expect(array_column($weekdays->json('rows'), 'scheduled_at'))->toBe(['2026-03-27T08:00:00+00:00', '2026-03-30T07:00:00+00:00', '2026-04-03T07:00:00+00:00']);

    $source = ['columns' => ['Título', 'Precio', 'Foto', 'Fecha'], 'rows' => [['A', '1', 'uno.jpg', '25/03/2026 10:00'], ['B', '1', 'uno.jpg', '2026-03-29T02:30'], ['C', '1', 'uno.jpg', '2026-03-19 10:00'], ['D', '1', 'uno.jpg', 'mañana'], ['E', '1', 'uno.jpg', '']]];
    $column = $this->postJson(route('studio.bulk.preview', $this->design), ['source' => $source, 'publication' => ['targets' => [['account_id' => $this->account->uuid]], 'schedule' => ['mode' => 'column', 'column' => 'Fecha']]])->assertOk();
    expect($column->json('rows.0.scheduled_at'))->toBe('2026-03-25T09:00:00+00:00')
        ->and(array_map(fn (array $row) => $row['problems'][0]['code'] ?? null, $column->json('rows')))->toBe([null, 'date_invalid', 'date_past', 'date_invalid', 'date_missing'])
        ->and($column->json('rows.4.problems.0'))->toBe(['code' => 'date_missing', 'column' => 'Fecha', 'message' => 'Falta la fecha de publicación.']);
});

test('una cadencia que cae en una hora inexistente avisa en esa fila y no mueve las demás', function () {
    $rows = $this->postJson(route('studio.bulk.preview', $this->design), ($this->payload)(['publication' => ($this->publication)(['mode' => 'cadence', 'start_date' => '2026-03-28', 'time' => '02:30', 'every_days' => 1])]))->assertOk()->json('rows');

    expect(array_column($rows, 'scheduled_at'))->toBe(['2026-03-28T01:30:00+00:00', null, '2026-03-30T00:30:00+00:00'])
        ->and($rows[1]['problems'][0]['message'])->toContain('29/03/2026')->toContain('cambio de hora');
});

test('la revisión propone el mapeo y enseña tres diseños resueltos sin crear nada', function () {
    $this->rows[] = ['Queso', '4', 'uno.jpg', ''];
    $preview = $this->postJson(route('studio.bulk.preview', $this->design), ['source' => ($this->payload)()['source']])->assertOk()
        ->assertJsonPath('mapping.slots', [['slot' => 'field:precio', 'column' => 'Precio'], ['slot' => 'text:titulo', 'column' => 'Título'], ['slot' => 'image:foto', 'column' => 'Foto']])
        ->assertJsonPath('summary', ['total' => 4, 'ready' => 4, 'with_problems' => 0])->assertJsonPath('issues', [])->assertJsonCount(3, 'previews')
        ->assertJsonPath('previews.1.document.pages.0.elements.0.text', 'Leche');

    expect(array_column($preview->json('assets'), 'id'))->toEqualCanonicalizing(array_map(fn ($photo) => $photo->uuid, $this->photos))
        ->and([Design::query()->count(), DesignFolder::query()->count(), StudioBulkRun::query()->count(), DesignExport::query()->count()])->toBe([1, 0, 0, 0]);
    assertPublicIdentifiers($preview->json());
});

test('la revisión explica cada problema junto a su columna', function () {
    bulkPhoto($this->user, $this->brand, 'Repetida.jpg');
    bulkPhoto($this->user, $this->brand, 'repetida.JPG');
    $this->account->update(['network' => Network::Bluesky]);
    $this->rows = [['', '1', 'uno.jpg', 'Bien'], ['A', '1', 'no-existe.jpg', 'Bien'], ['B', '1', 'repetida.jpg', 'Bien'], ['C', '1', 'uno.jpg', str_repeat('x', 301)], ['D', str_repeat('9', 9999), 'uno.jpg', '']];
    $rows = $this->postJson(route('studio.bulk.preview', $this->design), ($this->payload)(['publication' => ['targets' => [['account_id' => $this->account->uuid]], 'text_column' => 'Texto']]))->assertOk()->json('rows');

    expect(array_map(fn (array $row) => array_map(fn (array $problem) => [$problem['code'], $problem['column']], $row['problems']), $rows))->toBe([
        [['empty_value', 'Título']], [['image_missing', 'Foto']], [['image_ambiguous', 'Foto']], [['network_text', 'Texto']], [['text_too_long', null]],
    ])->and($rows[1]['problems'][0]['message'])->toContain('«no-existe.jpg»')->and($rows[2]['problems'][0]['message'])->toContain('Hay 2 imágenes')
        ->and($rows[3]['problems'][0]['message'])->toContain('La tienda')->toContain('300');
});

test('el número de consultas de la revisión no depende de las filas', function () {
    $count = function (int $rows): int {
        $this->rows = array_map(fn (int $i) => ['Fila '.$i, (string) $i, ['uno.jpg', 'dos.jpg', 'tres.jpg'][$i % 3], 'Texto'], range(1, $rows));
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->postJson(route('studio.bulk.preview', $this->design), ($this->payload)(['publication' => ['targets' => [['account_id' => $this->account->uuid]], 'text_column' => 'Texto']]))->assertOk();

        return count(DB::getQueryLog());
    };
    $count(3);

    expect($count(60))->toBe($count(3));
});

test('una fila con una imagen que no existe falla con su motivo y las otras dos se completan; corregida, crea solo lo suyo', function () {
    $this->rows[1][2] = 'perdida.jpg';
    $run = ($this->create)(($this->payload)(['publication' => ($this->publication)(['mode' => 'cadence', 'start_date' => '2026-03-25', 'time' => '10:00', 'every_days' => 1])]));
    fakeBulkRenderer();
    finishBulk($run);
    $before = $run->items()->get(['uuid', 'position', 'design_id', 'post_id'])->keyBy('position');

    expect($run->status)->toBe('completed')->and($run->items()->pluck('status')->all())->toBe(['ready', 'failed', 'ready'])
        ->and($run->items()->where('position', 2)->value('error'))->toBe('No hay ninguna imagen «perdida.jpg» en los recursos de la marca.')
        ->and(Post::query()->count())->toBe(2);

    $this->postJson(route('studio.bulk.retry', $run), ['items' => [['id' => $before[2]->uuid, 'values' => [['column' => 'Foto', 'value' => $this->photos[1]->uuid]]]]])->assertOk()
        ->assertJsonPath('run.status', 'processing')->assertJsonPath('run.items.1.status', 'pending')->assertJsonPath('run.items.1.values.2', $this->photos[1]->uuid);
    finishBulk($run);
    $after = $run->items()->with('post')->get()->keyBy('position');

    expect($after->pluck('status')->all())->toBe(['ready', 'ready', 'ready'])->and(Post::query()->count())->toBe(3)
        ->and(Design::query()->where('folder_id', $run->folder_id)->count())->toBe(3)
        ->and([$after[1]->design_id, $after[3]->post_id])->toBe([$before[1]->design_id, $before[3]->post_id])
        // La fila corregida conserva su hueco en el calendario.
        ->and($after[2]->post->scheduled_at->toIso8601ZuluString())->toBe('2026-03-26T09:00:00Z');
});

test('repetir la petición devuelve el mismo lote y la misma clave con otro contenido es un conflicto', function () {
    $payload = ($this->payload)();
    $run = ($this->create)($payload);
    fakeBulkRenderer();
    finishBulk($run);
    // Aunque el diseño cambie después, la repetición sigue siendo la misma petición.
    app(StudioService::class)->update($this->user, $this->design, ['revision' => 1, 'name' => 'Otra', 'document' => bulkDocument($this->original->uuid)]);

    $this->postJson(route('studio.bulk.store', $this->design), $payload)->assertOk()->assertJsonPath('run.id', $run->uuid);
    $this->postJson(route('studio.bulk.store', $this->design), ['name' => 'Otro nombre'] + $payload)->assertStatus(409);
    expect([StudioBulkRun::query()->count(), DesignFolder::query()->count(), Design::query()->count()])->toBe([1, 1, 4]);
});

test('el lote usa la revisión del momento de crearlo y rechaza una que ya cambió', function () {
    $run = ($this->create)(($this->payload)(['revision' => 1]));
    $document = bulkDocument($this->original->uuid);
    $document['pages'][0]['background'] = '#ff0000';
    app(StudioService::class)->update($this->user, $this->design, ['revision' => 1, 'name' => 'Oferta', 'document' => $document]);
    fakeBulkRenderer();
    finishBulk($run);

    expect(Design::query()->where('folder_id', $run->folder_id)->get()->map(fn (Design $design) => $design->document['pages'][0]['background'])->unique()->all())->toBe(['#ffffff']);
    $this->postJson(route('studio.bulk.store', $this->design), ($this->payload)(['revision' => 1, 'request_key' => 'lote-2']))->assertStatus(409)->assertJsonPath('current_revision', 2);
});

test('un render que falla deja su fila con el motivo, y al reintentar se reutiliza el diseño', function () {
    fakeBulkRenderer(fn (array $input) => $input['document']['pages'][0]['elements'][0]['text'] === 'Leche');
    $run = finishBulk(($this->create)(($this->payload)(['publication' => ($this->publication)(['mode' => 'cadence', 'start_date' => '2026-03-25', 'time' => '10:00', 'every_days' => 1])])));
    $failed = $run->items()->where('status', 'failed')->sole();
    expect($failed->position)->toBe(2)->and($failed->error)->toContain('El renderizador no pudo')->and($failed->design_id)->not->toBeNull();

    fakeBulkRenderer();
    $this->postJson(route('studio.bulk.retry', $run))->assertOk();
    finishBulk($run);
    expect($failed->refresh()->status)->toBe('ready')->and(Design::query()->where('folder_id', $run->folder_id)->count())->toBe(3)->and(Post::query()->count())->toBe(3);
});

test('corregir una fila que ya tenía diseño lo actualiza en una revisión nueva en vez de duplicarlo', function () {
    fakeBulkRenderer(fn (array $input) => $input['document']['pages'][0]['elements'][0]['text'] === 'Leche');
    $run = finishBulk(($this->create)(($this->payload)()));
    $failed = $run->items()->where('status', 'failed')->sole();

    $this->postJson(route('studio.bulk.retry', $run), ['items' => [['id' => $failed->uuid, 'values' => [['column' => 'Título', 'value' => 'Leche entera']]]]])->assertOk();
    finishBulk($run);
    $design = $failed->refresh()->design;
    expect($failed->status)->toBe('ready')->and($design->id)->toBe($failed->getOriginal('design_id'))->and($design->revision)->toBe(2)->and($design->name)->toBe('Leche entera')
        ->and($design->document['pages'][0]['elements'][0]['text'])->toBe('Leche entera')->and($failed->export->revision)->toBe(2);
});

test('si la cuenta se desconecta a medias, la fila espera con su exportación hecha y el reintento solo crea el borrador', function () {
    fakeBulkRenderer();
    $run = ($this->create)(($this->payload)(['publication' => ($this->publication)(['mode' => 'cadence', 'start_date' => '2026-03-25', 'time' => '10:00', 'every_days' => 1])]));
    bulkPass($run);
    $this->account->update(['status' => SocialAccount::STATUS_DISCONNECTED]);
    finishBulk($run);
    expect($run->items()->pluck('error')->unique()->all())->toBe(['La cuenta La tienda ya no está conectada a la marca.'])->and(Post::query()->count())->toBe(0);
    $this->postJson(route('studio.bulk.retry', $run))->assertUnprocessable();

    $this->account->update(['status' => SocialAccount::STATUS_ACTIVE]);
    $exports = DesignExport::query()->count();
    $this->postJson(route('studio.bulk.retry', $run))->assertOk();
    finishBulk($run);
    expect($run->items()->pluck('status')->unique()->all())->toBe(['ready'])->and(Post::query()->count())->toBe(3)->and(DesignExport::query()->count())->toBe($exports);
});

test('respeta el tope de exportaciones en curso y sigue cuando se libera sitio', function () {
    config(['studio.batch.max_active' => 2]);
    $run = ($this->create)(($this->payload)());
    app(BulkProcessor::class)->advance($run->id);
    expect($run->items()->pluck('status')->all())->toBe(['exporting', 'exporting', 'pending'])->and(DesignExport::query()->count())->toBe(2);
    app(BulkProcessor::class)->advance($run->id);
    expect(DesignExport::query()->count())->toBe(2)->and(Design::query()->count())->toBe(3);

    fakeBulkRenderer();
    finishBulk($run);
    expect($run->status)->toBe('completed')->and(DesignExport::query()->count())->toBe(3);
});

test('cancelar detiene lo pendiente, conserva lo creado y se puede reanudar', function () {
    config(['studio.batch.max_active' => 1]);
    fakeBulkRenderer();
    $run = ($this->create)(($this->payload)());
    bulkPass($run);
    app(BulkProcessor::class)->advance($run->id);
    $this->postJson(route('studio.bulk.cancel', $run))->assertOk()->assertJsonPath('run.status', 'cancelled')->assertJsonPath('run.counts', ['pending' => 0, 'exporting' => 0, 'ready' => 1, 'failed' => 0, 'cancelled' => 2]);
    expect(app(BulkProcessor::class)->advance($run->id))->toBeFalse()->and(DesignExport::query()->where('status', 'pending')->count())->toBe(0);
    $created = Design::query()->where('folder_id', $run->folder_id)->pluck('id')->all();
    $this->postJson(route('studio.bulk.cancel', $run))->assertOk();

    $this->postJson(route('studio.bulk.retry', $run))->assertOk();
    finishBulk($run);
    expect($run->status)->toBe('completed')->and($run->items()->pluck('status')->unique()->all())->toBe(['ready'])
        ->and(Design::query()->where('folder_id', $run->folder_id)->count())->toBe(3)->and(array_diff($created, Design::query()->pluck('id')->all()))->toBe([]);
});

test('un error inesperado en una fila se registra y no detiene las demás', function () {
    Exceptions::fake();
    Design::creating(fn (Design $design) => $design->name === 'Leche' ? throw new RuntimeException('disco lleno') : null);
    $run = finishBulk(($this->create)(($this->payload)(['export' => false])));

    Exceptions::assertReported(RuntimeException::class);
    expect($run->items()->pluck('status')->all())->toBe(['ready', 'failed', 'ready'])->and($run->items()->where('position', 2)->value('error'))->toContain('error inesperado');
});

test('repetir una pasada no crea nada dos veces', function () {
    fakeBulkRenderer();
    $run = ($this->create)(($this->payload)(['publication' => ($this->publication)(['mode' => 'cadence', 'start_date' => '2026-03-25', 'time' => '10:00', 'every_days' => 1])]));
    bulkPass($run);
    app(BulkProcessor::class)->advance($run->id);
    app(BulkProcessor::class)->advance($run->id);

    expect(Design::query()->where('folder_id', $run->folder_id)->count())->toBe(3)->and(Post::query()->count())->toBe(3)->and(DesignExport::query()->count())->toBe(3);
});

test('la fecha que pasa mientras el lote espera en la cola no tira el borrador', function () {
    fakeBulkRenderer();
    $run = ($this->create)(($this->payload)(['publication' => ($this->publication)(['mode' => 'cadence', 'start_date' => '2026-03-20', 'time' => '09:30', 'every_days' => 1])]));
    $this->travelTo('2026-03-20 12:00:00');
    finishBulk($run);

    expect($run->items()->pluck('status')->all())->toBe(['ready', 'ready', 'ready'])->and(Post::query()->first()->status)->toBe(PostStatus::Draft);
});

test('una fila con la fecha ya pasada se reintenta con otra fecha', function () {
    $this->rows[0][2] = 'perdida.jpg';
    fakeBulkRenderer();
    $run = finishBulk(($this->create)(($this->payload)(['publication' => ($this->publication)(['mode' => 'cadence', 'start_date' => '2026-03-20', 'time' => '09:30', 'every_days' => 1])])));
    $this->travelTo('2026-03-21 12:00:00');
    $item = $run->items()->first();
    $fix = ['id' => $item->uuid, 'values' => [['column' => 'Foto', 'value' => 'uno.jpg']]];
    $this->postJson(route('studio.bulk.retry', $run), ['items' => [$fix]])->assertOk()->assertJsonPath('run.items.0.error', 'La fecha de publicación ya ha pasado.')->assertJsonPath('run.status', 'completed');
    $this->postJson(route('studio.bulk.retry', $run), ['items' => [$fix + ['scheduled_at' => '2026-03-29T02:30']]])->assertUnprocessable();
    $this->postJson(route('studio.bulk.retry', $run), ['items' => [$fix + ['scheduled_at' => '2026-03-23T09:30']]])->assertOk();
    finishBulk($run);

    expect($item->refresh()->post->scheduled_at->toIso8601ZuluString())->toBe('2026-03-23T08:30:00Z');
});

test('Instagram solo admite JPEG, así que el lote exporta en JPEG', function () {
    $this->account->update(['network' => Network::Instagram]);
    fakeBulkRenderer();
    $run = finishBulk(($this->create)(($this->payload)(['publication' => ['targets' => [['account_id' => $this->account->uuid]], 'text_column' => 'Texto']])));

    expect($run->items()->pluck('error', 'status')->all())->toBe(['ready' => null])->and(DesignExport::query()->pluck('format')->unique()->all())->toBe(['jpeg'])
        ->and(Post::query()->whereNotNull('scheduled_at')->count())->toBe(0);
    $this->postJson(route('studio.bulk.store', $this->design), ($this->payload)(['request_key' => 'otro', 'format' => 'png', 'publication' => ['targets' => [['account_id' => $this->account->uuid]]]]))
        ->assertUnprocessable()->assertJsonValidationErrors('publication.targets.0');
});

test('un destino que no sirve para el diseño se explica antes de crear', function (Network $network, string $message) {
    config(['services.pinterest.client_id' => 'app']);
    $this->account->update(['network' => $network]);
    $preview = $this->postJson(route('studio.bulk.preview', $this->design), ($this->payload)(['publication' => ['targets' => [['account_id' => $this->account->uuid]]]]))->assertOk();

    expect($preview->json('issues.0.message'))->toContain($message);
    $this->postJson(route('studio.bulk.store', $this->design), ($this->payload)(['publication' => ['targets' => [['account_id' => $this->account->uuid]]]]))->assertUnprocessable();
    expect(StudioBulkRun::query()->count())->toBe(0);
})->with([[Network::YouTube, 'no admite publicaciones con una imagen'], [Network::Pinterest, 'Elige el tablero']]);

test('no se crea un lote que no puede dar nada', function (Closure $changes, string $field) {
    $this->postJson(route('studio.bulk.store', $this->design), ($this->payload)($changes->call($this)))->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(StudioBulkRun::query()->count())->toBe(0)->and(DesignFolder::query()->count())->toBe(0);
})->with([
    'campo sin columna' => [fn () => ['mapping' => ['slots' => [['slot' => 'text:titulo', 'column' => 'Título']]]], 'mapping.slots'],
    'nada elegido' => [fn () => ['mapping' => ['slots' => []]], 'mapping.slots'],
    'hueco inexistente' => [fn () => ['mapping' => ['slots' => [['slot' => 'text:otro', 'column' => 'Título']]]], 'mapping.slots.0.slot'],
    'columna inexistente' => [fn () => ['mapping' => ['slots' => [['slot' => 'field:precio', 'column' => 'Importe']]]], 'mapping.slots.0.column'],
    'todas las filas mal' => [fn () => ['source' => ['columns' => ['Título', 'Precio', 'Foto'], 'rows' => [['A', '1', 'nada.jpg']]]], 'source'],
    'cadencia sin hora' => [fn () => ['publication' => ['targets' => [['account_id' => $this->account->uuid]], 'schedule' => ['mode' => 'cadence', 'start_date' => '2026-04-01', 'every_days' => 1]]], 'publication.schedule.time'],
    'sin clave' => [fn () => ['request_key' => ''], 'request_key'],
]);

test('sin ninguna columna elegida, la revisión y la creación explican qué falta', function () {
    $message = 'Elige al menos una columna: sin ninguna, todos los diseños serían iguales.';
    DB::table('studio_designs')->where('id', $this->design->id)->update(['document' => str_replace('{{precio}}', '1', $this->design->getRawOriginal('document'))]);
    $empty = ($this->payload)(['mapping' => ['slots' => []]]);

    $this->postJson(route('studio.bulk.preview', $this->design), $empty)->assertOk()->assertJsonPath('issues', [['field' => 'mapping.slots', 'message' => $message]]);
    $this->postJson(route('studio.bulk.store', $this->design), $empty)->assertUnprocessable()->assertExactJson(['message' => $message, 'errors' => ['mapping.slots' => [$message]]]);
    $this->postJson(route('studio.bulk.preview', $this->design), ($this->payload)(['mapping' => ['name_column' => 'Título']]))->assertUnprocessable()
        ->assertJsonPath('message', 'El campo mapping.slots debe estar presente cuando mapping está presente.');
});

test('un diseño con línea de tiempo se rechaza con su motivo', function () {
    DB::table('studio_designs')->where('id', $this->design->id)->update(['document' => json_encode(['schema_version' => 2] + bulkDocument($this->original->uuid))]);
    $this->postJson(route('studio.bulk.preview', $this->design))->assertUnprocessable()->assertJsonValidationErrors('design');
    $this->get(route('studio.bulk.create', $this->design))->assertRedirect(route('studio.designs.edit', $this->design))->assertSessionHas('error');
});

test('hay un tope de lotes en curso por usuario', function () {
    config(['studio.bulk.max_active_runs' => 1]);
    $run = ($this->create)(($this->payload)());
    $this->postJson(route('studio.bulk.store', $this->design), ($this->payload)(['request_key' => 'lote-2']))->assertUnprocessable()->assertJsonValidationErrors('run');
    $this->postJson(route('studio.bulk.cancel', $run))->assertOk();
    $this->postJson(route('studio.bulk.store', $this->design), ($this->payload)(['request_key' => 'lote-2']))->assertCreated();
});

test('nada de otro usuario es accesible ni utilizable', function () {
    $run = ($this->create)(($this->payload)());
    $other = User::factory()->create();
    $otherBrand = Brand::factory()->for($other)->create();
    $otherAccount = SocialAccount::factory()->for($otherBrand)->create();
    $this->postJson(route('studio.bulk.preview', $this->design), ($this->payload)(['publication' => ['targets' => [['account_id' => $otherAccount->uuid]]]]))->assertNotFound();
    $this->postJson(route('studio.bulk.preview', $this->design), ['source' => ['dataset_id' => $otherAccount->uuid]])->assertNotFound();
    $foreign = $this->actingAs($other)->app->make(StudioService::class)->create($other, $otherBrand, ['name' => 'Ajeno', 'document' => ['pages' => [['elements' => []] + bulkDocument('x')['pages'][0]]] + bulkDocument('x')]);

    $this->actingAs($other);
    $this->getJson(route('studio.bulk.show', $run))->assertNotFound();
    $this->postJson(route('studio.bulk.cancel', $run))->assertNotFound();
    $this->postJson(route('studio.bulk.retry', $run))->assertNotFound();
    $this->getJson(route('studio.bulk.index', $this->brand))->assertNotFound();
    $this->get(route('studio.bulk.create', $this->design))->assertNotFound();
    $this->postJson(route('studio.bulk.store', $this->design), ($this->payload)())->assertNotFound();

    $this->actingAs($this->user);
    $this->postJson(route('studio.bulk.preview', $foreign))->assertNotFound();
    $other_photo = bulkPhoto($other, $otherBrand, 'ajena.jpg');
    $this->rows[0][2] = $other_photo->uuid;
    $this->postJson(route('studio.bulk.preview', $this->design), ($this->payload)())->assertOk()->assertJsonPath('rows.0.problems.0.code', 'image_missing');
});

test('las filas de un lote no se reintentan desde otro ni mientras se crean', function () {
    $run = ($this->create)(($this->payload)());
    $second = ($this->create)(($this->payload)(['request_key' => 'lote-2']));
    $this->postJson(route('studio.bulk.retry', $run), ['items' => [['id' => $second->items()->first()->uuid]]])->assertNotFound();
    $this->postJson(route('studio.bulk.retry', $run), ['items' => [['id' => $run->items()->first()->uuid]]])->assertStatus(409);
});

test('las páginas de creación, listado y seguimiento reciben lo que muestran', function () {
    $this->get(route('studio.bulk.create', $this->design))->assertOk()->assertInertia(fn ($page) => $page->component('Studio/Bulk/Create', false)
        ->where('design.id', $this->design->uuid)->has('slots', 3)->where('accounts.0.content_types.0.value', 'facebook_photo')->has('fonts')->where('limits.rows', 100));
    $run = ($this->create)(($this->payload)());
    $this->get(route('studio.bulk.show', $run))->assertOk()->assertInertia(fn ($page) => $page->component('Studio/Bulk/Show', false)->where('run.id', $run->uuid)->has('run.items', 3)->where('run.image_columns', ['Foto']));
    $this->get(route('studio.bulk.index', $this->brand))->assertOk()->assertInertia(fn ($page) => $page->component('Studio/Bulk/Index', false)->where('runs.0.counts.pending', 3)->where('pagination.total', 1));
    assertPublicIdentifiers($this->getJson(route('studio.bulk.show', $run))->assertOk()->json());
});

test('borrar la marca borra sus lotes, y borrar el diseño de origen no los afecta', function () {
    $run = ($this->create)(($this->payload)());
    $this->design->forceDelete();
    fakeBulkRenderer();
    expect(finishBulk($run)->status)->toBe('completed')->and($run->design_id)->toBeNull();
    Brand::query()->whereKey($this->brand->id)->delete();
    expect(StudioBulkRun::withoutUserScope()->count())->toBe(0)->and(StudioBulkItem::query()->count())->toBe(0);
});

test('un lote cuyo job se perdió se retoma, y el que avanza no', function () {
    $run = ($this->create)(($this->payload)());
    Queue::fake();
    $this->artisan('studio:recover-bulk')->assertSuccessful();
    Queue::assertNothingPushed();
    $this->travel(4)->minutes();
    $this->artisan('studio:recover-bulk')->assertSuccessful();
    Queue::assertPushed(AdvanceStudioBulkRun::class, fn (AdvanceStudioBulkRun $job) => $job->runId === $run->id);
});

test('el job se vuelve a encolar solo mientras quede trabajo', function () {
    $run = ($this->create)(($this->payload)());
    Bus::fake();
    $this->travel(2)->minutes(); // caduca el candado de unicidad del job que creó el lote
    (new AdvanceStudioBulkRun($run->id))->handle(app(BulkProcessor::class));
    Bus::assertDispatched(AdvanceStudioBulkRun::class, 1);
    $this->postJson(route('studio.bulk.cancel', $run))->assertOk();
    (new AdvanceStudioBulkRun($run->id))->handle(app(BulkProcessor::class));
    Bus::assertDispatched(AdvanceStudioBulkRun::class, 1);
});

test('los lotes terminados caducan sin llevarse los diseños', function () {
    $run = finishBulk(($this->create)(($this->payload)(['export' => false])));
    $active = ($this->create)(($this->payload)(['request_key' => 'lote-2']));
    $this->travel(91)->days();
    $this->artisan('model:prune', ['--model' => [StudioBulkRun::class]])->assertSuccessful();
    expect(StudioBulkRun::query()->pluck('id')->all())->toBe([$active->id])->and(Design::query()->count())->toBe(4);
});

test('cancelar justo cuando empieza una pasada deja el lote cancelado y no crea nada', function () {
    $run = ($this->create)(($this->payload)());
    $cancelled = false;
    StudioBulkRun::retrieved(function (StudioBulkRun $read) use (&$cancelled, $run) {
        if (! $cancelled && $read->is($run)) {
            $cancelled = true;
            DB::table('studio_bulk_items')->where('run_id', $run->id)->update(['status' => 'cancelled']);
            DB::table('studio_bulk_runs')->where('id', $run->id)->update(['status' => 'cancelled', 'finished_at' => now()]);
        }
    });

    expect(app(BulkProcessor::class)->advance($run->id))->toBeFalse()->and($run->refresh()->status)->toBe('cancelled')->and(Design::query()->count())->toBe(1);
});

test('un diseño editado a mano se vuelve a exportar antes de dejar su borrador', function (bool $cancel) {
    fakeBulkRenderer();
    $run = ($this->create)(($this->payload)(['publication' => ['targets' => [['account_id' => $this->account->uuid]], 'text_column' => 'Texto']]));
    bulkPass($run);
    if ($cancel) {
        $this->postJson(route('studio.bulk.cancel', $run))->assertOk();
    }
    $item = $run->items()->first();
    $document = $item->design->document;
    $document['pages'][0]['elements'][0]['text'] = 'Editado a mano';
    app(StudioService::class)->update($this->user, $item->design, ['revision' => 1, 'name' => 'Pan', 'document' => $document]);
    if ($cancel) {
        $this->postJson(route('studio.bulk.retry', $run))->assertOk();
    }
    finishBulk($run);

    expect($item->refresh()->status)->toBe('ready')->and($item->export->revision)->toBe(2)->and($item->post->media->pluck('uuid')->all())->toBe($item->export->media_ids)
        ->and(DesignExport::query()->count())->toBe(4)->and(Post::query()->count())->toBe(3);
})->with(['mientras se exporta' => false, 'tras cancelar' => true]);

test('una exportación cuya imagen ya no está se repite en vez de fallar sin salida', function () {
    fakeBulkRenderer();
    $run = ($this->create)(($this->payload)(['publication' => ['targets' => [['account_id' => $this->account->uuid]]]]));
    bulkPass($run);
    $item = $run->items()->first();
    MediaAsset::query()->where('uuid', $item->export->media_ids[0])->forceDelete();
    finishBulk($run);

    expect($run->items()->pluck('error', 'status')->all())->toBe(['ready' => null])->and(DesignExport::query()->count())->toBe(4)->and(Post::query()->count())->toBe(3);
});

test('una exportación sin cambios en una hora hace fallar su fila, se cancela y se puede reintentar', function () {
    $run = ($this->create)(($this->payload)());
    app(BulkProcessor::class)->advance($run->id);
    DesignExport::query()->first()->update(['status' => 'processing']);
    $this->travel(59)->minutes();
    expect(app(BulkProcessor::class)->advance($run->id))->toBeTrue();
    $this->travel(2)->minutes();

    expect(app(BulkProcessor::class)->advance($run->id))->toBeFalse()->and($run->refresh()->status)->toBe('completed')
        ->and($run->items()->pluck('error', 'status')->all())->toBe(['failed' => 'La exportación de esta fila lleva más de una hora sin avanzar. Vuelve a intentarlo.'])
        ->and(DesignExport::query()->pluck('status')->unique()->all())->toBe(['cancelled']);
    fakeBulkRenderer();
    $this->postJson(route('studio.bulk.retry', $run))->assertOk();
    expect(finishBulk($run)->items()->pluck('status')->unique()->all())->toBe(['ready'])->and(Design::query()->where('folder_id', $run->folder_id)->count())->toBe(3);
});

test('una foto que no encaja en su hueco es un problema de su fila, esté donde esté', function () {
    bulkPhoto($this->user, $this->brand, 'enorme.jpg', 12000, 12000);
    $document = bulkDocument($this->original->uuid);
    $document['pages'][0]['elements'][2] = ['width' => 60, 'height' => 60] + $document['pages'][0]['elements'][2];
    app(StudioService::class)->update($this->user, $this->design, ['revision' => 1, 'name' => 'Oferta', 'document' => $document]);
    $this->rows = [['A', '1', 'enorme.jpg', ''], ...$this->rows, ['E', '1', 'enorme.jpg', '']];

    $preview = $this->postJson(route('studio.bulk.preview', $this->design), ($this->payload)())->assertOk()->assertJsonPath('issues', [])->assertJsonCount(3, 'previews')
        ->assertJsonPath('summary', ['total' => 5, 'ready' => 3, 'with_problems' => 2]);
    foreach ([0, 4] as $index) {
        expect($preview->json("rows.{$index}.problems"))->toBe([['code' => 'image_scale', 'column' => 'Foto', 'message' => 'La imagen «enorme.jpg» es demasiado grande para su hueco (más de 100 veces). Usa una más pequeña.']]);
    }
    $run = ($this->create)(($this->payload)());
    expect($run->items()->pluck('status')->all())->toBe(['failed', 'pending', 'pending', 'pending', 'failed']);
});

test('un diseño de fila que no se puede guardar es un problema de esa fila, no del lote', function () {
    // La foto de la segunda fila desaparece después de comprobar las filas y antes de comprobar su diseño.
    $lost = $this->photos[1];
    $reads = 0;
    DB::listen(function ($query) use (&$reads, $lost) {
        if (str_contains($query->sql, 'studio_assets') && $reads++ === 1) {
            DB::table('studio_assets')->where('media_asset_id', $lost->id)->delete();
        }
    });
    $preview = $this->postJson(route('studio.bulk.preview', $this->design), ($this->payload)())->assertOk()->assertJsonPath('issues', [])->assertJsonPath('summary.ready', 2)->assertJsonCount(2, 'previews');

    expect($preview->json('rows.1.problems.0.code'))->toBe('design_invalid')->and($preview->json('rows.1.problems.0.message'))->toStartWith('El diseño de esta fila no se puede guardar: ');
});

test('una fecha que la base de datos no puede guardar es un problema de fila', function () {
    $this->rows = array_map(fn (int $i) => ['Fila '.$i, '1', 'uno.jpg', ''], range(1, 13));
    $publication = ($this->publication)(['mode' => 'cadence', 'start_date' => '2026-04-01', 'time' => '10:00', 'every_days' => 365]);
    $problem = ['code' => 'date_too_far', 'column' => null, 'message' => 'La fecha de publicación debe ser anterior a 2038.'];
    $this->postJson(route('studio.bulk.preview', $this->design), ($this->payload)(['publication' => $publication]))->assertOk()
        ->assertJsonPath('rows.11.problems', [])->assertJsonPath('rows.12.problems', [$problem])->assertJsonPath('rows.12.scheduled_at', null);

    $run = ($this->create)(($this->payload)(['publication' => $publication]));
    $last = $run->items()->where('position', 13)->sole();
    expect($last->status)->toBe('failed')->and($last->scheduled_at)->toBeNull();
    $this->postJson(route('studio.bulk.cancel', $run))->assertOk();
    $this->postJson(route('studio.bulk.retry', $run), ['items' => [['id' => $last->uuid, 'scheduled_at' => '2040-01-01T10:00']]])->assertOk()->assertJsonPath('run.items.12.error', $problem['message']);
    $this->postJson(route('studio.bulk.retry', $run), ['items' => [['id' => $last->uuid, 'scheduled_at' => '2037-12-31T10:00']]])->assertOk()->assertJsonPath('run.items.12.status', 'pending');
});

test('las imágenes se encuentran aunque el nombre llegue con las tildes separadas', function () {
    $composed = 'Jamón ibérico.jpg';
    $decomposed = Normalizer::normalize($composed, Normalizer::FORM_D);
    bulkPhoto($this->user, $this->brand, $decomposed);
    $this->rows = [['A', '1', $composed, ''], [Normalizer::normalize('Jamón', Normalizer::FORM_D), '1', $decomposed, '']];

    $this->postJson(route('studio.bulk.preview', $this->design), ($this->payload)())->assertOk()->assertJsonPath('summary.ready', 2)->assertJsonPath('previews.1.document.pages.0.elements.0.text', 'Jamón');
});

test('los borradores llevan JPEG salvo que el diseño tenga fondo transparente y la red admita PNG', function (string|array $background, Network $network, string $format) {
    $document = bulkDocument($this->original->uuid);
    $document['pages'][0]['background'] = $background;
    app(StudioService::class)->update($this->user, $this->design, ['revision' => 1, 'name' => 'Oferta', 'document' => $document]);
    $this->account->update(['network' => $network]);

    $this->postJson(route('studio.bulk.preview', $this->design), ($this->payload)(['publication' => ['targets' => [['account_id' => $this->account->uuid]]]]))->assertOk()->assertJsonPath('format', $format);
    $this->postJson(route('studio.bulk.preview', $this->design), ($this->payload)())->assertOk()->assertJsonPath('format', 'png');
})->with([
    'fondo opaco' => ['#ffffff', Network::Facebook, 'jpeg'],
    'opaco con alfa' => ['#ffffffFF', Network::Facebook, 'jpeg'],
    'fondo transparente' => ['#ffffff00', Network::Facebook, 'png'],
    'corto con alfa' => ['#fff8', Network::Facebook, 'png'],
    'degradado con transparencia' => [['type' => 'linear', 'angle' => 0, 'stops' => [['offset' => 0, 'color' => '#ffffff'], ['offset' => 1, 'color' => '#ffffff00']]], Network::Facebook, 'png'],
    'transparente en una red sin PNG' => ['#ffffff00', Network::Instagram, 'jpeg'],
]);

test('una imagen que pesa más de lo que admite la red se exporta una vez más con menos calidad antes de fallar', function (bool $fits) {
    fakeBulkRenderer();
    $run = ($this->create)(($this->payload)(['publication' => ['targets' => [['account_id' => $this->account->uuid]]]]));
    $grow = fn () => MediaAsset::query()->whereIn('uuid', DesignExport::query()->get()->flatMap->media_ids)->update(['size' => 12 * 1024 * 1024]);
    bulkPass($run);
    $grow();
    config(['studio.batch.max_active' => 2]);
    bulkPass($run);
    expect(DesignExport::query()->count())->toBe(5)->and($run->items()->pluck('status')->unique()->all())->toBe(['exporting']);
    if (! $fits) {
        $grow();
    }
    bulkPass($run);
    if (! $fits) {
        $grow();
    }
    finishBulk($run);

    expect(DesignExport::query()->where('format', 'jpeg')->get()->map(fn (DesignExport $export) => $export->options['quality'])->sort()->values()->all())->toBe([0.7, 0.7, 0.7, 0.94, 0.94, 0.94])
        ->and($run->items()->pluck('error', 'status')->all())->toBe($fits ? ['ready' => null] : ['failed' => 'La imagen pesa 12 MB y una foto de Facebook admite como máximo 10 MB.']);
    if (! $fits) {
        $this->postJson(route('studio.bulk.retry', $run))->assertOk();
        finishBulk($run);
        expect(DesignExport::query()->count())->toBe(6);
    }
})->with(['y así cabe' => true, 'y ni así cabe' => false]);

/** Kit con marca de agua activa. */
function bulkWatermark(User $user, Brand $brand): string
{
    $logo = bulkPhoto($user, $brand, 'logo.jpg', 100, 100)->uuid;
    app(StudioService::class)->updateKit($user, $brand, ['logos' => [$logo], 'watermark' => ['enabled' => true, 'logo_id' => $logo]]);

    return $logo;
}

test('la revisión avisa de la marca de agua del kit y el lote guarda lo que se eligió', function (?bool $asked, bool $applied) {
    $this->postJson(route('studio.bulk.preview', $this->design), ($this->payload)())->assertOk()->assertJsonPath('watermark', ['available' => false, 'applied' => false]);
    $logo = bulkWatermark($this->user, $this->brand);
    $payload = ($this->payload)($asked === null ? [] : ['watermark' => $asked]);
    $this->postJson(route('studio.bulk.preview', $this->design), $payload)->assertOk()->assertJsonPath('watermark', ['available' => true, 'applied' => $applied])->assertJsonPath('issues', []);
    $run = ($this->create)($payload);
    // Cambiar el kit con el lote en marcha no cambia lo que se revisó.
    app(StudioService::class)->updateKit($this->user, $this->brand, ['watermark' => ['enabled' => ! $applied]]);
    app(BulkProcessor::class)->advance($run->id);

    expect(DesignExport::query()->get()->map(fn (DesignExport $export) => $export->options['watermark']['logo_id'] ?? null)->all())->toBe(array_fill(0, 3, $applied ? $logo : null));
})->with(['por defecto' => [null, true], 'quitada' => [false, false]]);

test('sin exportación no hay marca de agua', function () {
    bulkWatermark($this->user, $this->brand);
    $this->postJson(route('studio.bulk.preview', $this->design), ($this->payload)(['export' => false]))->assertOk()->assertJsonPath('watermark.applied', false);
});

test('un diseño demasiado grande para la marca de agua se avisa antes de crear y se puede crear sin ella', function () {
    bulkWatermark($this->user, $this->brand);
    app(StudioService::class)->update($this->user, $this->design, ['revision' => 1, 'name' => 'Oferta', 'document' => bulkDocument($this->original->uuid, 6000, 5000)]);
    $this->postJson(route('studio.bulk.preview', $this->design), ($this->payload)())->assertOk()->assertJsonCount(3, 'previews')
        ->assertJsonPath('issues', [['field' => 'watermark', 'message' => 'El diseño tiene 30 megapíxeles y la marca de agua solo se puede añadir hasta 25. Quítala de este lote o reduce el tamaño del diseño.']]);

    $this->postJson(route('studio.bulk.store', $this->design), ($this->payload)())->assertUnprocessable()->assertJsonValidationErrors('watermark');
    $this->postJson(route('studio.bulk.preview', $this->design), ($this->payload)(['watermark' => false]))->assertOk()->assertJsonPath('issues', []);
    ($this->create)(($this->payload)(['watermark' => false]));
});

test('un texto que no cabe se reduce igual en la vista previa y en el diseño, y si ni así cabe avisa en su fila sin impedir crearla', function () {
    $document = bulkDocument($this->original->uuid, 1080, 1080);
    $document['pages'][0]['elements'][0] = ['x' => 60, 'y' => 60, 'width' => 600, 'height' => 90, 'fontSize' => 80, 'text' => 'Café solo'] + $document['pages'][0]['elements'][0];
    $document['pages'][0]['elements'][1] = ['x' => 60, 'y' => 220, 'width' => 600, 'height' => 90, 'fontSize' => 80] + $document['pages'][0]['elements'][1];
    $document['pages'][0]['elements'][2] = ['x' => 60, 'y' => 320] + $document['pages'][0]['elements'][2];
    app(StudioService::class)->update($this->user, $this->design, ['revision' => 1, 'name' => 'Oferta', 'document' => $document]);
    $long = 'Café de especialidad de Etiopía tostado en casa cada mañana desde 1954';
    $this->rows = [['Café', '1', 'uno.jpg', ''], ['Café de especialidad largo', '1', 'uno.jpg', ''], ['Té', '1', 'uno.jpg', ''], [$long, '1', 'uno.jpg', ''], ['Té', str_repeat('9', 40), 'uno.jpg', '']];

    $preview = $this->postJson(route('studio.bulk.preview', $this->design), ($this->payload)())->assertOk()->assertJsonPath('summary.ready', 5)
        ->assertJsonPath('rows.0.warnings', [])->assertJsonPath('rows.1.warnings', [])->assertJsonPath('rows.3.problems', [])
        ->assertJsonPath('rows.3.warnings', [['code' => 'text_overflow', 'column' => 'Título', 'message' => 'El texto no cabe en «Título».']])
        ->assertJsonPath('rows.4.warnings', [['code' => 'text_overflow', 'column' => 'Precio', 'message' => 'El texto no cabe en «Desde {{precio}} €».']]);
    $size = $preview->json('previews.1.document.pages.0.elements.0.fontSize');
    expect($preview->json('previews.0.document.pages.0.elements.0.fontSize'))->toBe(80)->and($size)->toBeLessThan(80)->toBeGreaterThanOrEqual(48);

    $run = finishBulk(($this->create)(($this->payload)(['export' => false])));
    expect($run->items()->with('design')->get()->map(fn (StudioBulkItem $item) => $item->design->document['pages'][0]['elements'][0]['fontSize'])->all())->toBe([80, $size, 80, 48, 80]);
});
