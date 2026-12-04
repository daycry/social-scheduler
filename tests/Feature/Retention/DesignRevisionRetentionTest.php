<?php

use App\Models\Brand;
use App\Models\Studio\Design;
use App\Models\Studio\DesignRevision;
use App\Models\Studio\StudioFont;
use App\Models\User;
use App\Services\Studio\StudioDesignConflict;
use App\Services\Studio\StudioFonts;
use App\Services\Studio\StudioRenderer;
use App\Services\Studio\StudioService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

function retentionDocument(string $text = 'Hola'): array
{
    return ['schema_version' => 1, 'width' => 1080, 'height' => 1080, 'pages' => [
        ['id' => 'page_1', 'name' => 'Primera', 'background' => '#ffffff', 'duration' => 5, 'elements' => [
            ['id' => 'title', 'type' => 'text', 'x' => 20, 'y' => 30, 'width' => 600, 'height' => 100, 'text' => $text, 'fill' => '#111827', 'fontFamily' => 'Arial', 'fontSize' => 64],
        ]],
    ]];
}

/** Revisiones visibles en el historial; con `$all` también las sustituidas por un autoguardado. */
function revisionRows(Design $design, bool $all = false): array
{
    return DesignRevision::withoutUserScope()->where('design_id', $design->id)->when(! $all, fn ($q) => $q->whereNull('superseded_at'))->orderBy('revision')->pluck('revision')->all();
}

function saveDesign(object $test, Design $design, string $text, bool $autosave): Design
{
    return $test->studio->update($test->user, $design, ['name' => 'Diseño', 'document' => retentionDocument($text), 'revision' => $design->revision, 'autosave' => $autosave]);
}

function retentionFont(object $test): StudioFont
{
    Storage::disk('local')->put('fonts/f.woff2', 'x');

    return StudioFont::withoutUserScope()->create(['user_id' => $test->user->id, 'brand_id' => $test->brand->id, 'name' => 'F', 'family' => 'Fuente', 'style' => 'normal', 'weight' => 400,
        'format' => 'woff2', 'mime' => 'font/woff2', 'size' => 10, 'sha256' => str_repeat('a', 64), 'source_sha256' => str_repeat('b', 64), 'disk' => 'local', 'path' => 'fonts/f.woff2', 'status' => 'ready']);
}

beforeEach(function () {
    Storage::fake('local');
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->actingAs($this->user);
    $this->studio = app(StudioService::class);
    $this->design = $this->studio->create($this->user, $this->brand, ['name' => 'Diseño', 'document' => retentionDocument()]);
});

test('autosaves within the minimum interval rewrite the recent revision instead of adding one', function () {
    config(['studio.revisions.min_interval_seconds' => 300]);
    $design = saveDesign($this, $this->design, 'uno', true);
    $design = saveDesign($this, $design, 'dos', true);
    $design = saveDesign($this, $design, 'tres', true);

    expect($design->revision)->toBe(4)->and(revisionRows($design))->toBe([1, 4]);
    $latest = DesignRevision::withoutUserScope()->where('design_id', $design->id)->where('revision', 4)->first();
    expect($latest->document['pages'][0]['elements'][0]['text'])->toBe('tres');
});

test('an explicit save or an expired interval always creates a revision', function () {
    config(['studio.revisions.min_interval_seconds' => 300]);
    $design = saveDesign($this, $this->design, 'uno', true);
    $design = saveDesign($this, $design, 'manual', false);
    expect(revisionRows($design))->toBe([1, 2, 3]);

    $this->travel(10)->minutes();
    $design = saveDesign($this, $design, 'tarde', true);
    expect(revisionRows($design))->toBe([1, 2, 3, 4]);
});

test('a zero interval disables coalescing', function () {
    config(['studio.revisions.min_interval_seconds' => 0]);
    $design = saveDesign($this, $this->design, 'uno', true);
    $design = saveDesign($this, $design, 'dos', true);
    expect(revisionRows($design))->toBe([1, 2, 3]);
});

test('pruning keeps the last N revisions and one per day, and drops the rest with their font usages', function () {
    config(['retention.design_revisions.keep_last' => 3, 'retention.design_revisions.daily_days' => 30]);
    $font = retentionFont($this);
    DesignRevision::withoutUserScope()->where('design_id', $this->design->id)->delete();

    // 12 revisiones: dos por día durante 6 días (a las 09:00 y a las 18:00).
    foreach (range(1, 12) as $n) {
        $at = now()->subDays(intdiv(12 - $n, 2))->setTime($n % 2 === 0 ? 18 : 9, 0);
        $row = DesignRevision::withoutUserScope()->create(['user_id' => $this->user->id, 'author_id' => $this->user->id, 'design_id' => $this->design->id, 'revision' => $n, 'name' => 'x',
            'document' => retentionDocument(), 'kit_reference' => null, 'created_at' => $at, 'updated_at' => $at]);
        DB::table('studio_font_usages')->insert(['user_id' => $this->user->id, 'font_id' => $font->id, 'revision_id' => $row->id]);
    }

    $this->artisan('model:prune', ['--model' => [DesignRevision::class]])->assertSuccessful();

    // Últimas 3 (10, 11, 12) más la última de cada día (2, 4, 6, 8, 10, 12).
    expect(revisionRows($this->design))->toBe([2, 4, 6, 8, 10, 11, 12])
        ->and(DB::table('studio_font_usages')->count())->toBe(7);
});

test('a font only used by pruned revisions can be deleted afterwards', function () {
    config(['retention.design_revisions.keep_last' => 1, 'retention.design_revisions.daily_days' => 1]);
    $font = retentionFont($this);
    DesignRevision::withoutUserScope()->where('design_id', $this->design->id)->update(['created_at' => now()->subDays(10)]);
    $old = DesignRevision::withoutUserScope()->where('design_id', $this->design->id)->first();
    DB::table('studio_font_usages')->insert(['user_id' => $this->user->id, 'font_id' => $font->id, 'revision_id' => $old->id]);
    $design = saveDesign($this, $this->design, 'nuevo', false);

    expect(fn () => app(StudioFonts::class)->delete($this->user, $this->brand, $font->id))->toThrow(HttpException::class);

    $this->artisan('model:prune', ['--model' => [DesignRevision::class]])->assertSuccessful();
    expect(revisionRows($design))->toBe([2]);

    app(StudioFonts::class)->delete($this->user, $this->brand, $font->id);
    expect(StudioFont::withoutUserScope()->whereKey($font->id)->exists())->toBeFalse();
});

function pinExport(object $test, Design $design, int $revision, string $status = 'pending'): void
{
    DB::table('studio_design_exports')->insert(['uuid' => (string) Str::uuid7(), 'user_id' => $test->user->id, 'brand_id' => $test->brand->id, 'design_id' => $design->id, 'revision' => $revision,
        'format' => 'png', 'pages' => '["page_1"]', 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
}

test('the real editor payload (with kit_revision) coalesces autosaves through HTTP', function () {
    if (! Route::has('studio.index') && is_file(base_path('routes/studio.php'))) {
        Route::middleware('web')->group(base_path('routes/studio.php'));
        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();
    }
    config(['studio.revisions.min_interval_seconds' => 300]);
    $url = '/studio/designs/'.$this->design->uuid;
    $payload = fn (string $text, int $revision) => ['name' => 'Diseño', 'document' => retentionDocument($text), 'revision' => $revision, 'is_template' => false, 'folder_id' => null, 'kit_revision' => 1, 'autosave' => true];

    $this->patchJson($url, $payload('a', 1))->assertOk();
    $this->patchJson($url, $payload('b', 2))->assertOk();
    $this->patchJson($url, $payload('c', 3))->assertOk()->assertJsonPath('design.revision', 4);

    expect(revisionRows($this->design))->toBe([1, 4]);
});

test('an autosave never rewrites an explicit checkpoint', function () {
    config(['studio.revisions.min_interval_seconds' => 300]);
    $design = saveDesign($this, $this->design, 'manual', false);      // revisión 2, punto de control
    $design = saveDesign($this, $design, 'auto', true);               // revisión 3, nueva fila
    expect(revisionRows($design))->toBe([1, 2, 3]);
    $manual = DesignRevision::withoutUserScope()->where('design_id', $design->id)->where('revision', 2)->first();
    expect($manual->document['pages'][0]['elements'][0]['text'])->toBe('manual');
});

test('an autosave does not reuse the number of a revision pinned by an unfinished export', function () {
    config(['studio.revisions.min_interval_seconds' => 300]);
    $design = saveDesign($this, $this->design, 'uno', true);          // revisión 2 (autoguardado)
    pinExport($this, $design, 2);
    $design = saveDesign($this, $design, 'dos', true);

    $pinned = DesignRevision::withoutUserScope()->where('design_id', $design->id)->where('revision', 2)->first();
    expect($pinned)->not->toBeNull()->and($pinned->document['pages'][0]['elements'][0]['text'])->toBe('uno')
        ->and(revisionRows($design, true))->toBe([1, 2, 3]);
});

test('pruning keeps revisions pinned by unfinished exports', function () {
    config(['retention.design_revisions.keep_last' => 1, 'retention.design_revisions.daily_days' => 1]);
    $design = saveDesign($this, $this->design, 'uno', false);
    $design = saveDesign($this, $design, 'dos', false);
    DesignRevision::withoutUserScope()->where('design_id', $design->id)->update(['created_at' => now()->subDays(20)]);
    pinExport($this, $design, 2, 'failed');
    pinExport($this, $design, 1, 'ready');

    $this->artisan('model:prune', ['--model' => [DesignRevision::class]])->assertSuccessful();

    expect(revisionRows($design))->toBe([2, 3]);
});

test('pruning computes the keep set once and deletes in batches', function () {
    config(['retention.design_revisions.keep_last' => 1, 'retention.design_revisions.daily_days' => 1]);
    DesignRevision::withoutUserScope()->where('design_id', $this->design->id)->delete();
    foreach (range(1, 25) as $n) {
        DesignRevision::withoutUserScope()->create(['user_id' => $this->user->id, 'author_id' => $this->user->id, 'design_id' => $this->design->id, 'revision' => $n, 'name' => 'x',
            'document' => retentionDocument(), 'kit_reference' => null, 'created_at' => now()->subDays(30), 'updated_at' => now()->subDays(30)]);
    }
    $windowQueries = 0;
    DB::listen(function ($q) use (&$windowQueries) {
        if (str_contains($q->sql, 'row_number()')) {
            $windowQueries++;
        }
    });

    $deleted = (new DesignRevision)->pruneAll(10);

    expect($deleted)->toBe(24)->and($windowQueries)->toBe(1);
});

test('a superseded revision stays usable as an export base and is hidden from the history', function () {
    config(['studio.revisions.min_interval_seconds' => 300]);
    $design = saveDesign($this, $this->design, 'uno', true);    // 2
    $design = saveDesign($this, $design, 'dos', true);          // 3 sustituye a 2

    $export = app(StudioRenderer::class)->export($this->user, $design, ['revision' => 2, 'format' => 'png', 'pages' => ['page_1']]);
    expect($export->revision)->toBe(2);
    expect(DesignRevision::withoutUserScope()->where('design_id', $design->id)->where('revision', 2)->value('superseded_at'))->not->toBeNull();
    expect(collect($this->studio->versions($this->user, $design))->pluck('revision')->all())->toBe([3, 1]);
});

test('superseded revisions are pruned only after the grace period and never when pinned', function () {
    config(['retention.design_revisions.keep_last' => 50, 'retention.design_revisions.daily_days' => 90, 'retention.design_revisions.superseded_minutes' => 15]);
    $design = saveDesign($this, $this->design, 'uno', false);   // 2
    $design = saveDesign($this, $design, 'dos', false);         // 3
    $design = saveDesign($this, $design, 'tres', false);        // 4
    $mark = fn (int $revision, $at) => DesignRevision::withoutUserScope()->where('design_id', $design->id)->where('revision', $revision)->update(['superseded_at' => $at]);
    $mark(2, now()->subMinutes(5));   // dentro del margen
    $mark(3, now()->subMinutes(30));  // pasado el margen
    $mark(4, now()->subMinutes(30));  // pasado el margen pero fijada
    pinExport($this, $design, 4, 'pending');

    $this->artisan('model:prune', ['--model' => [DesignRevision::class]])->assertSuccessful();

    expect(revisionRows($design, true))->toBe([1, 2, 4]);
});

test('consecutive autosaves leave at most one superseded revision per design', function () {
    config(['studio.revisions.min_interval_seconds' => 300]);
    $design = $this->design;
    foreach (range(1, 8) as $n) {
        $design = saveDesign($this, $design, "texto {$n}", true);
    }

    $superseded = DesignRevision::withoutUserScope()->where('design_id', $design->id)->whereNotNull('superseded_at')->pluck('revision')->all();
    expect($superseded)->toHaveCount(1)->and($superseded)->toBe([$design->revision - 1])
        ->and(revisionRows($design))->toBe([1, $design->revision])
        ->and(DB::table('studio_font_usages')->whereNotIn('revision_id', DesignRevision::withoutUserScope()->pluck('id'))->count())->toBe(0);
});

test('an autosave never supersedes a revision pinned by an unfinished export', function () {
    config(['studio.revisions.min_interval_seconds' => 300]);
    $design = saveDesign($this, $this->design, 'uno', true);     // 2
    pinExport($this, $design, 2);
    $design = saveDesign($this, $design, 'dos', true);           // 3 no sustituye a 2

    expect(DesignRevision::withoutUserScope()->where('design_id', $design->id)->where('revision', 2)->value('superseded_at'))->toBeNull()
        ->and(revisionRows($design))->toBe([1, 2, 3]);
});

test('pruning rechecks the export pin inside the DELETE, not only when it picks the ids', function () {
    config(['retention.design_revisions.keep_last' => 1, 'retention.design_revisions.daily_days' => 1]);
    $design = saveDesign($this, $this->design, 'uno', false);
    $design = saveDesign($this, $design, 'dos', false);
    DesignRevision::withoutUserScope()->where('design_id', $design->id)->update(['created_at' => now()->subDays(20)]);
    $pinned = false;
    DB::listen(function ($q) use (&$pinned, $design) {
        if (! $pinned && str_contains($q->sql, 'row_number()')) {
            $pinned = true;   // la exportación llega justo después de elegir los ids y antes del DELETE
            pinExport($this, $design, 1);
        }
    });

    (new DesignRevision)->pruneAll();

    expect(revisionRows($design))->toBe([1, 3]);
});

/** Deja el diseño en la revisión 4 con la 2 ya borrada por la fusión (tope de una sustituida). */
function mergedAwayDesign(object $test): Design
{
    config(['studio.revisions.min_interval_seconds' => 300]);
    $design = $test->design;
    foreach (['uno', 'dos', 'tres'] as $text) {
        $design = saveDesign($test, $design, $text, true);
    }
    expect(DesignRevision::withoutUserScope()->where('design_id', $design->id)->where('revision', 2)->exists())->toBeFalse();

    return $design;
}

test('exporting a revision removed by a merge is a 409 conflict with the current revision', function () {
    $design = mergedAwayDesign($this);

    expect(fn () => app(StudioRenderer::class)->export($this->user, $design, ['revision' => 2, 'format' => 'png', 'pages' => ['page_1']]))
        ->toThrow(function (StudioDesignConflict $e) {
            expect($e->getStatusCode())->toBe(409)->and($e->currentRevision)->toBe(4)->and($e->getMessage())->toContain('El diseño ha cambiado desde que lo abriste');
        });
});

test('the 409 reaches the web and the API clients with the current revision', function () {
    if (! Route::has('studio.index') && is_file(base_path('routes/studio.php'))) {
        Route::middleware('web')->group(base_path('routes/studio.php'));
        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();
    }
    $design = mergedAwayDesign($this);

    $this->postJson('/studio/designs/'.$design->uuid.'/render', ['revision' => 2, 'format' => 'png', 'pages' => ['page_1']])
        ->assertStatus(409)->assertJsonPath('current_revision', 4);
    $this->postJson('/studio/designs/'.$design->uuid.'/render', ['revision' => 999, 'format' => 'png', 'pages' => ['page_1']])->assertStatus(422);
});

test('a revision removed between validating and inserting the export rolls the export back with the same 409', function () {
    $design = saveDesign($this, $this->design, 'uno', false);   // 2
    $removed = false;
    DB::listen(function ($q) use (&$removed, $design) {
        if (! $removed && str_contains($q->sql, 'insert into "studio_design_exports"')) {
            $removed = true;   // la fusión borra la revisión justo después de insertar la exportación
            DesignRevision::withoutUserScope()->where('design_id', $design->id)->where('revision', 2)->delete();
            Design::withoutUserScope()->whereKey($design->id)->update(['revision' => 4]);   // y el diseño ya va por una revisión posterior
        }
    });

    expect(fn () => app(StudioRenderer::class)->export($this->user, $design, ['revision' => 2, 'format' => 'png', 'pages' => ['page_1']]))
        ->toThrow(StudioDesignConflict::class);
    expect(DB::table('studio_design_exports')->where('design_id', $design->id)->count())->toBe(0);
});
