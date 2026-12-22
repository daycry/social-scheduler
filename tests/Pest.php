<?php

use App\Models\Post;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Carpeta temporal propia de cada proceso: varios tests comprueban que no quedan ficheros sueltos en sys_get_temp_dir(), y con --parallel
 * verian los de los demas. PHP la resuelve una sola vez, en la primera llamada: por eso se fija aqui y se comprueba. Los hijos la heredan.
 */
(function () {
    $temporary = (getenv('TMPDIR') ?: getenv('TMP') ?: getenv('TEMP') ?: '/tmp').DIRECTORY_SEPARATOR.'pest-'.getmypid();
    (new Filesystem)->ensureDirectoryExists($temporary);
    foreach (['TMPDIR', 'TMP', 'TEMP'] as $name) {
        putenv("$name=$temporary");
    }
    if (realpath(sys_get_temp_dir()) !== realpath($temporary)) {
        throw new RuntimeException('Algo ha usado la carpeta temporal del sistema antes de tests/Pest.php.');
    }
    register_shutdown_function(function () use ($temporary) {
        // Git deja sus objetos en solo lectura y Windows no borra un fichero asi.
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temporary, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! $file->isLink() && ! $file->isWritable()) {
                chmod($file->getPathname(), 0600);
            }
        }
        (new Filesystem)->deleteDirectory($temporary);
    });
})();

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(fn () => $this->withoutVite())
    ->afterEach(fn () => gc_collect_cycles())
    ->in('Feature');

/**
 * Color RGB con tolerancia por canal: la GD de cada plataforma redondea distinto al remuestrear o codificar (en Linux un 255 puede
 * salir 252), asi que los tests de pixeles comparan con margen en vez de igualdad exacta.
 */
expect()->extend('toBeNearColor', function (array $rgb, int $tolerance = 8) {
    foreach ($rgb as $channel => $expected) {
        expect(abs($this->value[$channel] - $expected))->toBeLessThanOrEqual($tolerance, 'canal '.$channel.': '.json_encode($this->value).' frente a '.json_encode($rgb));
    }

    return $this;
});

/** Firma del contenido que se aprueba, tal como la manda la pantalla de aprobacion. */
function wfSig(Post $post): string
{
    return (string) $post->fresh()->approval_signature;
}

/** Genera un par EC P-256 de prueba, configura VAPID con el y devuelve las claves de una suscripcion de navegador. */
function pushTestKeys(): array
{
    $config = tempnam(sys_get_temp_dir(), 'push-openssl-');
    file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\nCN = push-fixture\n");
    $key = openssl_pkey_new(['config' => $config, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $ec = openssl_pkey_get_details($key)['ec'];
    unlink($config);
    foreach (['x', 'y', 'd'] as $coordinate) {
        $ec[$coordinate] = str_pad($ec[$coordinate], 32, "\x00", STR_PAD_LEFT);
    }
    $encode = fn (string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    config()->set([
        'push.enabled' => true, 'push.vapid.subject' => 'mailto:operator@example.test',
        'push.vapid.public_key' => $encode("\x04".$ec['x'].$ec['y']), 'push.vapid.private_key' => $encode($ec['d']),
    ]);

    return ['p256dh' => $encode("\x04".$ec['x'].$ec['y']), 'auth' => $encode(str_repeat("\x02", 16))];
}

function assertPublicIdentifiers(array $payload, string $parent = ''): void
{
    foreach ($payload as $key => $value) {
        $path = $parent === '' ? (string) $key : $parent.'.'.$key;
        if (is_array($value)) {
            if (is_string($key) && (str_ends_with($key, '_ids') || $key === 'ids')) {
                foreach ($value as $index => $id) {
                    expect(is_int($id))->toBeFalse("Internal identifier at {$path}.{$index}");
                }
            }
            assertPublicIdentifiers($value, $path);
        } elseif (is_string($key) && (in_array($key, ['id', 'ids'], true) || str_ends_with($key, '_id') || str_ends_with($key, '_ids'))) {
            expect(is_int($value))->toBeFalse("Internal identifier at {$path}");
        }
    }
}
