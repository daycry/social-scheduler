<?php

use App\Connectors\Exceptions\PermanentPublishException;
use App\Connectors\Exceptions\TransientPublishException;
use App\Connectors\Support\MediaFile;
use App\Connectors\Support\TrustedUrl;
use Aws\Command;
use Aws\Exception\AwsException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToReadFile;

// BE-10 y BE-22: una sola lectura de imágenes y una sola comprobación de la dirección de subida, con un código de error cada una.

function mediaFileError(?string $disk, ?string $path): array
{
    try {
        MediaFile::bytes($disk, $path, 'No se pudo leer.');
    } catch (PermanentPublishException|TransientPublishException $e) {
        return [$e::class, $e->errorCode];
    }

    return ['leído', null];
}

test('lee el fichero, y uno ausente, vacío o sin ruta es un fallo permanente', function () {
    Storage::fake('local');
    Storage::disk('local')->put('a.jpg', 'BYTES');
    Storage::disk('local')->put('vacio.jpg', '');

    expect(MediaFile::bytes('local', 'a.jpg', 'x'))->toBe('BYTES')
        ->and(mediaFileError('local', 'no-esta.jpg'))->toBe([PermanentPublishException::class, 'media_ilegible'])
        ->and(mediaFileError('local', 'vacio.jpg'))->toBe([PermanentPublishException::class, 'media_ilegible'])
        ->and(mediaFileError(null, 'a.jpg'))->toBe([PermanentPublishException::class, 'media_ilegible']);
});

test('un almacenamiento que no responde es pasajero; un fichero que no existe, no', function (?int $status, string $class, string $code) {
    $aws = new AwsException('x', new Command('GetObject'), $status === null ? [] : ['response' => new Response($status)]);
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('get')->andThrow(UnableToReadFile::fromLocation('a.jpg', 'x', $aws));
    Storage::set('remoto', $disk);

    expect(mediaFileError('remoto', 'a.jpg'))->toBe([$class, $code]);
})->with([
    'sin conexión' => [null, TransientPublishException::class, 'lectura_media'],
    '503' => [503, TransientPublishException::class, 'lectura_media'],
    '404' => [404, PermanentPublishException::class, 'media_ilegible'],
]);

test('solo se admite una dirección https del dominio de la red o de sus subdominios', function (string $url, bool $ok) {
    expect(TrustedUrl::isUnder($url, ['red.test']))->toBe($ok);
})->with([
    ['https://red.test/x', true], ['https://sube.RED.test/x', true], ['http://red.test/x', false], ['https://malared.test/x', false],
    ['https://red.test.otro.test/x', false], ['https://u:p@red.test/x', false], ['https://u@red.test/x', false], ['', false], ['https:///x', false],
]);

test('una dirección de subida ajena se rechaza con un único código', function () {
    try {
        TrustedUrl::assertUpload('https://otro.test/x', ['red.test'], 'No válida.');
    } catch (PermanentPublishException $e) {
        expect([$e->getMessage(), $e->errorCode])->toBe(['No válida.', 'url_subida_invalida']);

        return;
    }
    $this->fail('No se rechazó.');
});
