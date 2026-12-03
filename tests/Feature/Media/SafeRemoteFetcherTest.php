<?php

use App\Services\Media\ImportFailedException;
use App\Services\Media\UnsafeUrlException;
use App\Services\Media\UrlGuard;
use App\Services\SafeRemoteFetcher;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    app()->instance(UrlGuard::class, new UrlGuard(fn (string $host) => match ($host) {
        'media.example.test' => ['93.184.216.34'],
        'cdn.example.test' => ['93.184.216.35'],
        'mixed.example.test' => ['93.184.216.35', 'fd00::1'],
        default => [],
    }));
    $this->temporaries = glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'safe-remote-*');
});

afterEach(function () {
    expect(glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'safe-remote-*'))->toBe($this->temporaries);
});

test('SafeRemoteFetcher returns only the final response bytes and metadata in a local file', function () {
    Http::fake([
        'media.example.test/*' => Http::response('redirect', 302, ['Location' => 'https://cdn.example.test/bytes']),
        'cdn.example.test/*' => Http::response('data', 200, ['Content-Type' => 'Application/Octet-Stream; charset=binary', 'ETag' => '"v1"']),
    ]);

    $file = app(SafeRemoteFetcher::class)->fetch('https://media.example.test/mi%20audio.wav?token=secreto', 4, microtime(true) + 30);
    try {
        expect(file_get_contents($file['path']))->toBe('data')
            ->and(dirname($file['path']))->toBe(sys_get_temp_dir())
            ->and($file['name'])->toBe('mi audio.wav')
            ->and($file['mime'])->toBe('application/octet-stream')
            ->and($file['size'])->toBe(4)
            ->and($file)->not->toHaveKey('headers');
    } finally {
        unlink($file['path']);
    }
    Http::assertSentCount(2);
});

test('SafeRemoteFetcher creates an identifiable temporary before a failing download', function () {
    $paths = [];
    Http::fake(function () use (&$paths) {
        $paths = array_diff(glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'safe-remote-*'), $this->temporaries);

        return Http::response('', 404);
    });

    expect(fn () => app(SafeRemoteFetcher::class)->fetch('https://media.example.test/bytes', 4, microtime(true) + 30))
        ->toThrow(ImportFailedException::class, '404');
    expect($paths)->toHaveCount(1)->and(file_exists(reset($paths)))->toBeFalse();
});

test('SafeRemoteFetcher skips HTTP if the deadline expires during destination resolution', function () {
    app()->instance(UrlGuard::class, new UrlGuard(function () {
        usleep(100_000);

        return ['93.184.216.34'];
    }));
    Http::fake();

    expect(fn () => app(SafeRemoteFetcher::class)->fetch('https://media.example.test/bytes', 4, microtime(true) + 0.05))
        ->toThrow(ImportFailedException::class, 'agotó el tiempo de descarga');
    Http::assertNothingSent();
});

test('SafeRemoteFetcher shares URL and redirect validation with media', function (string $url, int $requests) {
    Http::fake(['media.example.test/*' => Http::response('', 302, ['Location' => 'https://mixed.example.test/bytes'])]);

    expect(fn () => app(SafeRemoteFetcher::class)->fetch($url, 16, microtime(true) + 30))->toThrow(UnsafeUrlException::class);
    Http::assertSentCount($requests);
})->with([
    'private' => ['http://10.0.0.1/bytes', 0],
    'loopback' => ['http://127.0.0.1/bytes', 0],
    'link-local' => ['http://169.254.169.254/bytes', 0],
    'reserved' => ['http://192.0.2.1/bytes', 0],
    'scheme' => ['ftp://media.example.test/bytes', 0],
    'redirect' => ['https://media.example.test/bytes', 1],
]);

test('SafeRemoteFetcher removes its file when the download fails', function ($response, string $message) {
    Http::fake(['media.example.test/*' => $response()]);

    expect(fn () => app(SafeRemoteFetcher::class)->fetch('https://media.example.test/bytes', 4, microtime(true) + 30))
        ->toThrow(ImportFailedException::class, $message);
})->with([
    'announced oversize' => [fn () => Http::response('data', 200, ['Content-Length' => '5']), 'tamaño máximo'],
    'streamed oversize' => [fn () => Http::response('extra', 200), 'tamaño máximo'],
    'truncated' => [fn () => Http::response('da', 200, ['Content-Length' => '4']), 'completo'],
    'wrong range' => [fn () => Http::response('data', 206, ['Content-Range' => 'bytes 4-7/4']), 'completo'],
    'http failure' => [fn () => Http::response('', 404), '404'],
    'connection failure' => [fn () => Http::failedConnection(), 'conectar'],
]);
