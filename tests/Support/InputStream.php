<?php

namespace Tests\Support;

use Closure;

/** Sustituye `php://input` y `$_SERVER` durante una llamada y cuenta los bytes leídos: en la consola no hay cuerpo que capturar. */
final class InputStream
{
    private static string $body = '';

    private static int $read = 0;

    /** @var resource|null */
    public $context;

    private int $position = 0;

    /** @return array{0: mixed, 1: int} resultado y bytes leídos */
    public static function with(string $body, array $server, Closure $callback): array
    {
        [self::$body, self::$read, $previous, $_SERVER] = [$body, 0, $_SERVER, $server];
        stream_wrapper_unregister('php');
        stream_wrapper_register('php', self::class);
        try {
            return [$callback(), self::$read];
        } finally {
            stream_wrapper_restore('php');
            $_SERVER = $previous;
        }
    }

    public function stream_open(string $path): bool
    {
        return $path === 'php://input';
    }

    public function stream_read(int $count): string
    {
        $chunk = substr(self::$body, $this->position, $count);
        $this->position += strlen($chunk);
        self::$read += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$body);
    }

    public function stream_stat(): array
    {
        return [];
    }
}
