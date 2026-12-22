<?php

namespace App\Support\Logging;

use Monolog\Formatter\FormatterInterface;
use Monolog\LogRecord;

/**
 * Tapa credenciales en el texto YA formateado: asi cubre tambien el mensaje, la traza y las excepciones anteriores de lo que se registra
 * con `report()`. Los clientes HTTP repiten la URL en sus errores, y Meta y Telegram llevan ahi el token.
 */
final class RedactingFormatter implements FormatterInterface
{
    private const MASK = '[oculto]';

    private const PATTERNS = [
        '/\b(Bearer|Basic)\s+[\w.~+\/=-]{8,}/i' => '$1 '.self::MASK,
        // clave=valor de una URL, un formulario, un JSON (tambien escapado) o una consulta SQL.
        '/((?:access_token|refresh_token|id_token|credential_secret|client_secret|appsecret_proof|fb_exchange_token|input_token|code_verifier|password|api_?key|x-amz-(?:signature|credential|security-token))[`"\'\\\\]*\s*(?:=>|[:=])\s*[`"\'\\\\]*)[^\s"\'&,)\]}\\\\]+/i' => '$1'.self::MASK,
        '/([?&](?:token|code|key|secret|signature|sig)=)[^\s"\'&]+/i' => '$1'.self::MASK,
        '/\/bot\d+:[\w-]+/' => '/bot'.self::MASK,
        // Con forma propia, aparezcan donde aparezcan: JWT y valores cifrados de Laravel, tokens de Meta, de Google y claves de esta aplicacion.
        '/\beyJ[\w+\/=.-]{20,}/' => self::MASK,
        '/\bEAA[A-Za-z0-9]{20,}/' => self::MASK,
        '/\bya29\.[\w-]+/' => self::MASK,
        '/\b\d+\|[A-Za-z0-9_]{40,}/' => self::MASK,
    ];

    public function __construct(private readonly FormatterInterface $inner) {}

    public function format(LogRecord $record): mixed
    {
        return $this->redact($this->inner->format($record));
    }

    public function formatBatch(array $records): mixed
    {
        return $this->redact($this->inner->formatBatch($records));
    }

    private function redact(mixed $formatted): mixed
    {
        if (! is_string($formatted)) {
            return $formatted;
        }

        return preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $formatted)
            ?? 'Registro omitido: no se pudieron ocultar sus credenciales ('.preg_last_error_msg().').'.PHP_EOL;
    }
}
