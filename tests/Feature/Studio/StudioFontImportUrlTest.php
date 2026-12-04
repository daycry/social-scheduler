<?php

use App\Models\Brand;
use App\Models\Studio\StudioFont;
use App\Models\User;
use App\Services\Media\UrlGuard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\McpClient;

uses(McpClient::class);

beforeEach(function () {
    Storage::fake('local');
    config(['studio.fonts.disk' => 'local']);
    Http::preventStrayRequests();
    app()->instance(UrlGuard::class, new UrlGuard(fn (string $host) => $host === 'cdn.jsdelivr.net' ? ['93.184.216.34'] : []));
    $this->user = User::factory()->create();
    $this->brand = Brand::factory()->for($this->user)->create();
    $this->key = $this->mcpKey($this->user, ['designs:write']);
    $this->temporaries = glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'safe-remote-*');
});

afterEach(function () {
    expect(glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'safe-remote-*'))->toBe($this->temporaries);
});

test('Studio font MCP shares the two URL import slots per user across brands', function () {
    Http::fake(fn () => Http::response('not a font'));
    $first = Cache::lock("studio.url-import.{$this->user->id}.0", 180);
    $second = Cache::lock("studio.url-import.{$this->user->id}.1", 180);
    expect($first->get())->toBeTrue()->and($second->get())->toBeTrue();
    $otherBrand = Brand::factory()->for($this->user)->create();
    $otherUser = User::factory()->create();
    $otherUserBrand = Brand::factory()->for($otherUser)->create();
    $otherKey = $this->mcpKey($otherUser, ['designs:write']);
    $args = ['action' => 'import_url', 'url' => 'https://cdn.jsdelivr.net/fixture.woff'];

    try {
        [$error, $data] = $this->callTool($this->key, 'manage_studio_font', $args + ['brand_id' => $otherBrand->uuid]);
        expect($error)->toBeTrue()->and($data)->toContain('Ya tienes importaciones en curso; vuelve a intentarlo en unos segundos');
        Http::assertNothingSent();

        [$otherError, $otherData] = $this->callTool($otherKey, 'manage_studio_font', $args + ['brand_id' => $otherUserBrand->uuid]);
        expect($otherError)->toBeTrue()->and($otherData)->toContain('fuente TTF');
        Http::assertSentCount(1);
    } finally {
        $second->release();
        $first->release();
    }
});

test('Studio font MCP bounds the synchronous download to 30 seconds after each redirect', function () {
    $timeouts = [];
    Http::fake(function ($request, array $options) use (&$timeouts) {
        $timeouts[] = $options['timeout'];

        return count($timeouts) === 1
            ? Http::response('', 302, ['Location' => '/normalized.woff'])
            : Http::response('', 404);
    });

    [$error, $data] = $this->callTool($this->key, 'manage_studio_font', [
        'action' => 'import_url', 'brand_id' => $this->brand->uuid, 'url' => 'https://cdn.jsdelivr.net/fixture.woff',
    ]);

    expect($error)->toBeTrue()->and($data)->toContain('404')->and($timeouts)->toHaveCount(2)
        ->and($timeouts[0])->toBeLessThanOrEqual(30)
        ->and($timeouts[1])->toBeGreaterThan(0)->toBeLessThan($timeouts[0]);
});

test('Studio font MCP imports each supported source format using the real probe', function (string $fixture, string $remoteName, string $family, int $weight) {
    $url = 'https://cdn.jsdelivr.net/npm/@fontsource/space-grotesk/files/'.$remoteName;
    $bytes = file_get_contents(base_path('tests/Fixtures/fonts/'.$fixture));
    Http::fake([$url => Http::response($bytes, 200, ['Content-Type' => 'application/octet-stream'])]);

    [$error, $data] = $this->callTool($this->key, 'manage_studio_font', ['action' => 'import_url', 'brand_id' => $this->brand->uuid, 'url' => $url]);

    expect($error)->toBeFalse((string) (is_string($data) ? $data : ''))
        ->and($data['font'])->toMatchArray(['brand_id' => $this->brand->uuid, 'family' => $family, 'weight' => $weight,
            'name' => $remoteName, 'format' => 'woff2', 'status' => 'ready']);
    $font = StudioFont::withoutUserScope()->where('uuid', $data['font']['id'])->firstOrFail();
    expect($font->source_sha256)->toBe(hash('sha256', $bytes))
        ->and(Storage::disk('local')->get($font->path))->toStartWith('wOF2')
        ->and(Storage::disk('local')->allFiles())->toBe([$font->path]);
})->with([
    'WOFF2' => ['SpaceGrotesk-Variable.woff2', 'space-grotesk-latin-400-normal.woff2', 'Space Grotesk', 300],
    'TTF' => ['SpaceGrotesk-Variable.ttf', 'space-grotesk.ttf', 'Space Grotesk', 300],
    'OTF' => ['StudioFixture.otf', 'fixture.otf', 'Studio Fixture', 600],
    'WOFF' => ['StudioFixture.woff', 'fixture.woff', 'Studio Fixture', 600],
]);

test('Studio font MCP applies optional metadata and normalizes bytes the same way as base64', function () {
    $url = 'https://cdn.jsdelivr.net/fixture.woff';
    $bytes = file_get_contents(base_path('tests/Fixtures/fonts/StudioFixture.woff'));
    Http::fake([$url => Http::response($bytes)]);
    $brand = ['brand' => $this->brand->name];

    [$error, $import] = $this->callTool($this->key, 'manage_studio_font', $brand + ['action' => 'import_url', 'url' => $url, 'family' => 'Marca Editorial', 'weight' => 725]);
    [$uploadError, $upload] = $this->callTool($this->key, 'manage_studio_font', $brand + ['action' => 'upload', 'file_base64' => base64_encode($bytes)]);

    expect($error)->toBeFalse((string) (is_string($import) ? $import : ''))->and($uploadError)->toBeFalse()
        ->and($import['font'])->toMatchArray(['family' => 'Marca Editorial', 'weight' => 725, 'format' => 'woff2'])
        ->and($upload['font'])->toMatchArray(['family' => 'Studio Fixture', 'weight' => 600]);
    $sources = StudioFont::withoutUserScope()->orderBy('id')->pluck('source_sha256')->all();
    expect($sources)->toBe(array_fill(0, 2, hash('sha256', $bytes)));
});

test('Studio font MCP lists numeric weights for two files in one family', function () {
    $url = 'https://cdn.jsdelivr.net/fixture.woff';
    $bytes = file_get_contents(base_path('tests/Fixtures/fonts/StudioFixture.woff'));
    Http::fake(fn () => Http::response($bytes));
    foreach ([300, 800] as $weight) {
        [$error, $data] = $this->callTool($this->key, 'manage_studio_font', [
            'action' => 'import_url', 'brand_id' => $this->brand->uuid, 'url' => $url, 'family' => 'Atlas', 'weight' => $weight,
        ]);
        expect($error)->toBeFalse(is_string($data) ? $data : '');
        expect(StudioFont::withoutUserScope()->where('uuid', $data['font']['id'])->firstOrFail()->weight)->toBe($weight);
    }

    $reader = $this->mcpKey($this->user, ['designs:read']);
    [$error, $data] = $this->callTool($reader, 'manage_studio_font', ['action' => 'list', 'brand_id' => $this->brand->uuid]);
    expect($error)->toBeFalse()
        ->and(array_column($data['fonts'], 'family'))->toBe(['Atlas', 'Atlas'])
        ->and(array_column($data['fonts'], 'weight'))->toBe([800, 300]);
});

test('Studio font MCP rejects an invalid or inaccessible source without storing the font', function (string $url, string $bytes, array $limits, string $message) {
    config($limits);
    Http::fake(['cdn.jsdelivr.net/*' => Http::response($bytes, 200, ['Content-Type' => 'font/woff2'])]);

    [$error, $data] = $this->callTool($this->key, 'manage_studio_font', [
        'action' => 'import_url', 'brand_id' => $this->brand->uuid, 'url' => $url,
    ]);

    expect($error)->toBeTrue()->and($data)->toContain($message)
        ->and(StudioFont::withoutUserScope()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'non-font' => ['https://cdn.jsdelivr.net/invalid.woff2', '<html>not a font</html>', [], 'fuente TTF, OTF, WOFF o WOFF2 válida'],
    'corrupt structure' => ['https://cdn.jsdelivr.net/corrupt.woff2', 'wOF2'.str_repeat("\0", 44), [], 'estructura tipográfica no es válida'],
    'private' => ['http://127.0.0.1/font.woff2', '', [], 'no permitida'],
    'size' => ['https://cdn.jsdelivr.net/large.woff2', str_repeat('x', 32), ['studio.fonts.max_bytes' => 16], 'tamaño máximo'],
]);

test('Studio font MCP validates scope and metadata before requesting the source', function () {
    Http::fake();
    $other = Brand::factory()->for(User::factory()->create())->create();
    $read = $this->mcpKey($this->user, ['designs:read']);
    $args = ['action' => 'import_url', 'brand_id' => $this->brand->uuid, 'url' => 'https://cdn.jsdelivr.net/fixture.woff'];

    [$denied, $scope] = $this->callTool($read, 'manage_studio_font', $args);
    [$wrongBrand, $brandError] = $this->callTool($this->key, 'manage_studio_font', array_replace($args, ['brand_id' => $other->uuid]));
    [$badFamily, $family] = $this->callTool($this->key, 'manage_studio_font', $args + ['family' => 'StudioFont_reserved']);
    [$badWeight, $weight] = $this->callTool($this->key, 'manage_studio_font', $args + ['weight' => 950]);

    expect($denied)->toBeTrue()->and($scope)->toContain('designs:write')
        ->and($wrongBrand)->toBeTrue()->and($brandError)->toContain('Marca no encontrada')
        ->and($badFamily)->toBeTrue()->and($family)->toContain('family')
        ->and($badWeight)->toBeTrue()->and($weight)->toContain('weight');
    Http::assertNothingSent();
});
