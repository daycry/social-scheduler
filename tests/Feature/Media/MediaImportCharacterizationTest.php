<?php

use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Media\UnsafeUrlException;
use App\Services\Media\UrlGuard;
use App\Services\MediaUploadService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    config(['filesystems.media' => 'local', 'queue.default' => 'sync']);
    Http::preventStrayRequests();
    app()->instance(UrlGuard::class, new UrlGuard(fn (string $host) => match ($host) {
        'media.example.test', 'cdn.example.test' => ['93.184.216.34'],
        'internal.example.test' => ['10.0.0.2'],
        default => [],
    }));
    $this->user = User::factory()->create();
});

test('MediaImport follows a public redirect and keeps the original name and redacted source', function () {
    $original = 'https://media.example.test/mi%20foto.png?token=secreto';
    $cdn = 'https://cdn.example.test/bytes';
    $png = file_get_contents(base_path('tests/Fixtures/images/astronaut.png'));
    Http::fake([
        $original => Http::response('redirect', 302, ['Location' => $cdn]),
        $cdn => Http::response($png, 200, ['Content-Type' => 'image/png']),
    ]);

    $asset = app(MediaUploadService::class)->importFromUrl($this->user, $original)->fresh();

    expect($asset->status)->toBe(MediaAsset::STATUS_READY)
        ->and($asset->size)->toBe(strlen($png))
        ->and($asset->original_name)->toBe('mi foto.png')
        ->and($asset->source_ref)->toBe('https://media.example.test/mi%20foto.png')
        ->and(Storage::disk('local')->allFiles('media'))->toBe([$asset->path]);
    Http::assertSentCount(2);
});

test('MediaImport rejects unsafe initial URLs before allocating an asset', function (string $url) {
    Http::fake();

    expect(fn () => app(MediaUploadService::class)->importFromUrl($this->user, $url))->toThrow(UnsafeUrlException::class)
        ->and(MediaAsset::withoutUserScope()->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'private DNS' => 'https://internal.example.test/file.png',
    'loopback' => 'http://127.0.0.1/file.png',
    'scheme' => 'ftp://media.example.test/file.png',
]);

test('MediaImport rejects a redirect to private DNS and removes the partial', function () {
    Http::fake(['media.example.test/*' => Http::response('redirect', 302, ['Location' => 'https://internal.example.test/file.png'])]);

    $asset = app(MediaUploadService::class)->importFromUrl($this->user, 'https://media.example.test/file.png')->fresh();

    expect($asset->status)->toBe(MediaAsset::STATUS_INVALID)
        ->and($asset->error)->toContain('no permitida')
        ->and(Storage::disk('local')->allFiles('media'))->toBe([]);
    Http::assertSentCount(1);
});

test('MediaImport enforces actual downloaded bytes when the length is absent', function () {
    config(['media.max_bytes.image' => 8]);
    Http::fake(['media.example.test/*' => Http::response(str_repeat('x', 9), 200, ['Content-Type' => 'image/png'])]);

    $asset = app(MediaUploadService::class)->importFromUrl($this->user, 'https://media.example.test/file.png')->fresh();

    expect($asset->status)->toBe(MediaAsset::STATUS_INVALID)
        ->and($asset->error)->toContain('tamaño máximo')
        ->and(Storage::disk('local')->allFiles('media'))->toBe([]);
});
