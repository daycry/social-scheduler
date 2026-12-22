<?php

use App\Connectors\Network;
use App\Enums\PostStatus;
use App\Exceptions\PostValidationException;
use App\Jobs\GenerateSeriesOccurrences;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\PostSeries;
use App\Models\PostSeriesOccurrence;
use App\Models\PostTarget;
use App\Models\SocialAccount;
use App\Models\User;
use App\Notifications\SeriesGenerationFailed;
use App\Services\PostService;
use App\Services\SeriesService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

// T-19 recurrencia: reglas diaria/semanal/mensual, fin por fecha o numero de veces, idempotencia por (serie, fecha) y zona de la marca.

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
    Carbon::setTestNow('2026-11-09 12:00:00'); // lunes
    $this->user = User::factory()->create();
    $this->other = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create(['timezone' => 'Europe/Madrid']);
    $this->fb = SocialAccount::factory()->for($this->user)->create(['brand_id' => $this->brand->id, 'network' => Network::Facebook]);
});

function seriesInput(array $over = [], bool $forHttp = false): array
{
    return array_replace([
        'brand_id' => $forHttp ? test()->brand->uuid : test()->brand->id, 'frequency' => 'semanal', 'weekdays' => [1, 3], 'time_local' => '10:00', 'starts_on' => '2026-11-10', 'max_occurrences' => 4,
        'text' => 'Serie', 'media' => [], 'targets' => [['account_id' => $forHttp ? test()->fb->uuid : test()->fb->id, 'content_type' => 'facebook_text']],
    ], $over);
}

function seriesDates(PostSeries $s): array
{
    return PostSeriesOccurrence::query()->where('series_id', $s->id)->orderBy('occurrence_date')->get()->map(fn ($o) => $o->occurrence_date->format('Y-m-d'))->all();
}

test('semanal con dias elegidos y fin por numero de veces genera exactamente esas ocurrencias a la hora de la marca', function () {
    $res = $this->actingAs($this->user)->postJson(route('workflow.series.store'), seriesInput(forHttp: true))->assertCreated();

    expect($res->json('series.generated'))->toBe(4);
    $series = PostSeries::withoutUserScope()->first();
    expect(seriesDates($series))->toBe(['2026-11-11', '2026-11-16', '2026-11-18', '2026-11-23']); // mi 11, lu 16, mi 18, lu 23 (starts_on = 10 martes)
    $post = Post::withoutUserScope()->where('series_id', $series->id)->orderBy('scheduled_at')->first();
    expect($post->status)->toBe(PostStatus::Scheduled)
        ->and($post->scheduled_at->utc()->format('Y-m-d H:i'))->toBe('2026-11-11 09:00') // 10:00 Madrid = 09:00 UTC en noviembre
        ->and($post->scheduledAtLocal()->format('H:i'))->toBe('10:00');
});

test('diaria con fin por fecha y mensual con dia 31 recortado al fin de mes', function () {
    $daily = app(SeriesService::class)->create($this->user, $this->brand, seriesInput(['frequency' => 'diaria', 'weekdays' => null, 'starts_on' => '2026-11-10', 'ends_on' => '2026-11-13', 'max_occurrences' => null]));
    expect(seriesDates($daily))->toBe(['2026-11-10', '2026-11-11', '2026-11-12', '2026-11-13']);

    $far = CarbonImmutable::parse('2027-06-01');
    $monthly = app(SeriesService::class)->create($this->user, $this->brand, seriesInput(['frequency' => 'mensual', 'weekdays' => null, 'starts_on' => '2026-11-30', 'max_occurrences' => 3]));
    expect(app(SeriesService::class)->dates($monthly, $far))->toBe(['2026-11-30', '2026-12-30', '2027-01-30']);
    $m = app(SeriesService::class)->create($this->user, $this->brand, seriesInput(['frequency' => 'mensual', 'weekdays' => null, 'starts_on' => '2026-12-31', 'max_occurrences' => 3]));
    expect(app(SeriesService::class)->dates($m, $far))->toBe(['2026-12-31', '2027-01-31', '2027-02-28']);
});

test('la generacion es idempotente: ejecutar el job dos veces no duplica y la clave unica lo impide aunque se fuerce', function () {
    $series = app(SeriesService::class)->create($this->user, $this->brand, seriesInput(['frequency' => 'diaria', 'weekdays' => null, 'max_occurrences' => 5]));
    $before = Post::withoutUserScope()->where('series_id', $series->id)->count();

    $job = app(GenerateSeriesOccurrences::class);
    $job();
    $job();
    expect(Post::withoutUserScope()->where('series_id', $series->id)->count())->toBe($before)->toBe(5);

    expect(fn () => PostSeriesOccurrence::query()->create(['series_id' => $series->id, 'occurrence_date' => '2026-11-10']))->toThrow(QueryException::class);
    // Una ocurrencia borrada no se regenera (la reserva sigue).
    $first = Post::withoutUserScope()->where('series_id', $series->id)->orderBy('scheduled_at')->first();
    app(PostService::class)->delete($this->user, $first);
    $job();
    expect(Post::withoutUserScope()->where('series_id', $series->id)->count())->toBe(4);
});

test('una serie abierta materializa solo el horizonte y avanza con los dias', function () {
    $series = app(SeriesService::class)->create($this->user, $this->brand, seriesInput(['frequency' => 'diaria', 'weekdays' => null, 'max_occurrences' => null]));
    $n = count(seriesDates($series));
    expect($n)->toBeBetween(40, 47);

    Carbon::setTestNow('2026-11-19 12:00:00');
    app(GenerateSeriesOccurrences::class)();
    expect(count(seriesDates($series)))->toBeGreaterThan($n);
});

test('editar la serie cambia las futuras sin editar y respeta las editadas a mano; cancelar borra las futuras', function () {
    $series = app(SeriesService::class)->create($this->user, $this->brand, seriesInput(['frequency' => 'diaria', 'weekdays' => null, 'max_occurrences' => 4, 'starts_on' => '2026-11-10']));
    $posts = Post::withoutUserScope()->where('series_id', $series->id)->orderBy('scheduled_at')->get();

    // Edicion de UNA ocurrencia por el camino normal: queda como excepcion.
    app(PostService::class)->update($this->user, $posts[1], ['text' => 'Solo esta', 'schedule' => true, 'scheduled_at' => '2026-11-11T10:00', 'media' => [], 'targets' => [['account_id' => $this->fb->id, 'content_type' => 'facebook_text']]]);
    expect($posts[1]->fresh()->series_exception)->toBeTrue();

    $this->actingAs($this->user)->patchJson(route('workflow.series.update', $series->uuid), ['text' => 'Nuevo texto', 'time_local' => '18:30'])->assertOk();

    $fresh = Post::withoutUserScope()->with('brand')->where('series_id', $series->id)->orderBy('scheduled_at')->get();
    expect($fresh[0]->text)->toBe('Nuevo texto')->and($fresh[0]->scheduledAtLocal()->format('H:i'))->toBe('18:30')
        ->and($fresh[1]->text)->toBe('Solo esta')->and($fresh[1]->scheduledAtLocal()->format('H:i'))->toBe('10:00')
        ->and($fresh[2]->text)->toBe('Nuevo texto');

    $this->actingAs($this->user)->deleteJson(route('workflow.series.cancel', $series->uuid))->assertOk()->assertJsonPath('series.status', 'cancelada');
    $this->actingAs($this->user)->deleteJson(route('workflow.series.cancel', $series->uuid))->assertOk(); // idempotente
    expect(Post::withoutUserScope()->where('series_id', $series->id)->count())->toBe(0);
    app(GenerateSeriesOccurrences::class)();
    expect(Post::withoutUserScope()->where('series_id', $series->id)->count())->toBe(0);
    $this->actingAs($this->user)->patchJson(route('workflow.series.update', $series->uuid), ['text' => 'x'])->assertStatus(422);
});

test('cambiar a menos veces borra las ocurrencias sobrantes y ya publicadas no se tocan', function () {
    $series = app(SeriesService::class)->create($this->user, $this->brand, seriesInput(['frequency' => 'diaria', 'weekdays' => null, 'max_occurrences' => 5]));
    $first = Post::withoutUserScope()->where('series_id', $series->id)->orderBy('scheduled_at')->first();
    $first->targets()->update(['status' => 'publicada']);
    $first->syncStatus();

    $this->actingAs($this->user)->patchJson(route('workflow.series.update', $series->uuid), ['max_occurrences' => 2])->assertOk();

    expect(Post::withoutUserScope()->where('series_id', $series->id)->count())->toBe(2)->and($first->fresh()->status)->toBe(PostStatus::Published);
});

test('validaciones: frecuencia, dias, hora, fin y contenido; un extrano no ve ni toca la serie', function () {
    $post = fn (array $over) => $this->actingAs($this->user)->postJson(route('workflow.series.store'), seriesInput($over, forHttp: true));

    $post(['frequency' => 'anual'])->assertStatus(422);
    $post(['weekdays' => [8]])->assertStatus(422);
    $post(['time_local' => '25:00'])->assertStatus(422);
    $post(['ends_on' => '2026-11-01'])->assertStatus(422);
    $post(['max_occurrences' => 0])->assertStatus(422);
    $post(['targets' => []])->assertStatus(422);
    $post(['targets' => [['account_id' => 99999, 'content_type' => 'facebook_text']]])->assertStatus(422);
    $post(['brand_id' => Brand::factory()->for($this->other)->create()->uuid])->assertNotFound();

    $id = $post([])->assertCreated()->json('series.id');
    $this->actingAs($this->other)->getJson(route('workflow.series.show', $id))->assertNotFound();
    $this->actingAs($this->other)->patchJson(route('workflow.series.update', $id), ['text' => 'x'])->assertNotFound();
    $this->actingAs($this->other)->deleteJson(route('workflow.series.cancel', $id))->assertNotFound();
    $this->actingAs($this->other)->getJson(route('workflow.series.index'))->assertJsonCount(0, 'series');
});

test('semanal sin dias: usa el dia de la semana del inicio y la ocurrencia pasada no se materializa', function () {
    $s = app(SeriesService::class)->create($this->user, $this->brand, seriesInput(['weekdays' => [], 'starts_on' => '2026-11-02', 'max_occurrences' => 3]));

    expect($s->weekdays)->toBe([1])->and(seriesDates($s))->toBe(['2026-11-16']); // 02 y 09 ya pasaron (cuentan); queda la 3.ª
});

test('una serie que falla al generar deja el motivo en la serie, avisa una sola vez y lo limpia al arreglarse', function () {
    Notification::fake();
    $series = app(SeriesService::class)->create($this->user, $this->brand, seriesInput(['frequency' => 'diaria', 'weekdays' => null, 'max_occurrences' => null]));
    expect($series->last_error)->toBeNull();

    $this->fb->delete(); // la cuenta destino desaparece
    $later = CarbonImmutable::now('UTC')->addDays(10);
    expect(app(SeriesService::class)->generate($series->fresh(), $later))->toBe(0);

    $series = $series->fresh();
    expect($series->status)->toBe(PostSeries::ACTIVE)->and($series->last_error)->not->toBeNull()->and($series->last_error_at)->not->toBeNull();
    Notification::assertSentToTimes($this->user, SeriesGenerationFailed::class, 1);

    app(SeriesService::class)->generate($series->fresh(), $later); // mismo motivo: no se repite el aviso
    Notification::assertSentToTimes($this->user, SeriesGenerationFailed::class, 1);

    $this->actingAs($this->user)->getJson(route('workflow.series.show', $series->uuid))->assertOk()->assertJsonPath('series.last_error', $series->last_error);

    $this->fb = SocialAccount::factory()->for($this->user)->create(['brand_id' => $this->brand->id, 'network' => Network::Facebook]);
    $s = $series->fresh();
    $s->forceFill(['payload' => array_replace($s->payload, ['targets' => [['account_id' => $this->fb->id, 'content_type' => 'facebook_text']]])])->save();
    expect(app(SeriesService::class)->generate($s->fresh(), $later))->toBeGreaterThan(0)->and($s->fresh()->last_error)->toBeNull();
});

test('la media de una serie activa cuenta como en uso y la de una cancelada ya no', function () {
    $media = MediaAsset::factory()->for($this->user)->create();
    $cover = MediaAsset::factory()->for($this->user)->create();
    $free = MediaAsset::factory()->for($this->user)->create();
    expect($media->usageReason())->toBeNull();

    $series = PostSeries::withoutUserScope()->create([
        'user_id' => $this->user->id, 'brand_id' => $this->brand->id, 'frequency' => 'diaria', 'time_local' => '10:00', 'starts_on' => '2026-11-10', 'status' => PostSeries::ACTIVE,
        'payload' => ['text' => 'x', 'media' => [$media->id], 'targets' => [['account_id' => $this->fb->id, 'content_type' => 'facebook_text', 'media' => [['id' => $cover->id, 'cover_id' => $cover->id]]]]],
    ]);

    expect($media->usageReason())->toContain('serie')->and($cover->usageReason())->toContain('serie')->and($free->usageReason())->toBeNull();
    $series->forceFill(['status' => PostSeries::CANCELLED])->save();
    expect($media->usageReason())->toBeNull();
});

test('cancelar una serie no calla las publicaciones que no se han podido borrar y repetirlo las borra (N-BE-09)', function () {
    Exceptions::fake();
    $service = app(SeriesService::class);
    $series = $service->create($this->user, $this->brand, seriesInput());
    $stuck = Post::withoutUserScope()->where('series_id', $series->id)->orderBy('scheduled_at')->first();
    $broken = true;
    Post::deleting(function (Post $post) use ($stuck, &$broken) {
        if ($broken && $post->id === $stuck->id) {
            throw new RuntimeException('fallo de base de datos');
        }
    });

    $this->actingAs($this->user)->deleteJson(route('workflow.series.cancel', $series))->assertStatus(422)
        ->assertJsonPath('errors.series.0', 'La serie está cancelada, pero 1 publicación futura no se ha podido borrar y sigue programada. Bórrala desde el calendario o vuelve a cancelar la serie.');

    Exceptions::assertReported(RuntimeException::class);
    expect($series->fresh()->status)->toBe(PostSeries::CANCELLED)
        ->and(Post::withoutUserScope()->where('series_id', $series->id)->pluck('id')->all())->toBe([$stuck->id]);

    $broken = false;
    $service->cancel($this->user, $series->fresh());
    expect(Post::withoutUserScope()->where('series_id', $series->id)->count())->toBe(0);
});

test('editar una serie no calla las publicaciones que no se han podido actualizar (N-BE-09)', function () {
    Exceptions::fake();
    $service = app(SeriesService::class);
    $series = $service->create($this->user, $this->brand, seriesInput());
    $stuck = Post::withoutUserScope()->where('series_id', $series->id)->orderBy('scheduled_at')->first();
    Post::updating(function (Post $post) use ($stuck) {
        if ($post->id === $stuck->id) {
            throw new RuntimeException('fallo de base de datos');
        }
    });

    expect(fn () => $service->update($this->user, $series, ['text' => 'Nuevo']))->toThrow(PostValidationException::class, '1 publicación futura no se ha podido actualizar');

    Exceptions::assertReported(RuntimeException::class);
    expect(Post::withoutUserScope()->where('series_id', $series->id)->where('text', 'Nuevo')->count())->toBe(3)
        ->and($series->fresh()->payload['text'])->toBe('Nuevo');
});

test('una serie rota no impide generar las demás y su error se registra (BE-07)', function () {
    Exceptions::fake();
    $service = app(SeriesService::class);
    [$broken, $healthy] = [$service->create($this->user, $this->brand, seriesInput(['max_occurrences' => null])), $service->create($this->user, $this->brand, seriesInput(['max_occurrences' => null]))];
    $before = PostSeriesOccurrence::query()->where('series_id', $healthy->id)->count();
    PostSeriesOccurrence::creating(function (PostSeriesOccurrence $o) use ($broken) {
        if ($o->series_id === $broken->id) {
            throw new QueryException('sqlite', 'insert into post_series_occurrences', [], new PDOException('disk I/O error'));
        }
    });

    Carbon::setTestNow('2026-11-23 12:00:00');
    expect($service->generateAll())->toBeGreaterThan(0);

    Exceptions::assertReported(QueryException::class);
    expect(PostSeriesOccurrence::query()->where('series_id', $healthy->id)->count())->toBeGreaterThan($before);
});

test('adelantar la hora de una serie cambia el texto de la publicación de hoy y conserva su hora', function () {
    $service = app(SeriesService::class);
    // Lunes 9 a las 13:00 de Madrid: la de hoy sale a las 18:00.
    $series = $service->create($this->user, $this->brand, seriesInput(['starts_on' => '2026-11-09', 'time_local' => '18:00']));

    $service->update($this->user, $series, ['text' => 'Nuevo', 'time_local' => '09:00']);

    $posts = Post::withoutUserScope()->with('brand')->where('series_id', $series->id)->orderBy('scheduled_at')->get();
    expect($posts->pluck('text')->unique()->all())->toBe(['Nuevo'])
        ->and($posts[0]->scheduledAtLocal()->format('Y-m-d H:i'))->toBe('2026-11-09 18:00')
        ->and($posts[1]->scheduledAtLocal()->format('Y-m-d H:i'))->toBe('2026-11-11 09:00')
        ->and($posts[0]->fresh()->series_exception)->toBeFalse();
});

test('una publicación de la serie que no admite el cambio se cuenta en el aviso', function () {
    $service = app(SeriesService::class);
    $series = $service->create($this->user, $this->brand, seriesInput());
    $rejected = Post::withoutUserScope()->where('series_id', $series->id)->orderBy('scheduled_at')->first();
    Post::updating(function (Post $post) use ($rejected) {
        if ($post->id === $rejected->id) {
            throw new PostValidationException(['targets' => ['La cuenta ya no admite este contenido.']]);
        }
    });

    expect(fn () => $service->update($this->user, $series, ['text' => 'Nuevo']))->toThrow(PostValidationException::class, '1 publicación futura no se ha podido actualizar');
});

test('una publicación de la serie que ya se está publicando no cuenta como fallo', function () {
    $service = app(SeriesService::class);
    $series = $service->create($this->user, $this->brand, seriesInput());
    $first = Post::withoutUserScope()->where('series_id', $series->id)->orderBy('scheduled_at')->first();
    PostTarget::withoutUserScope()->where('post_id', $first->id)->update(['status' => PostStatus::Publishing]);

    $service->update($this->user, $series, ['text' => 'Nuevo']);

    expect($first->fresh()->text)->toBe('Serie');
});
