<?php

namespace App\Services\Ai;

final class GeneratedMarkers
{
    public const DELIMITERS = [['[', ']'], ['<<', '>>'], ['{{', '}}'], ['⟪', '⟫']];

    public const UNRESOLVED = 'Hay un marcador de enlace, correo o teléfono sin resolver.';

    /** @return list<string> */
    public static function in(string $text): array
    {
        $parts = array_map(fn (array $pair) => preg_quote($pair[0], '/').'(?:enlace|email|teléfono)\d*'.preg_quote($pair[1], '/'), self::DELIMITERS);
        preg_match_all('/'.implode('|', $parts).'/iu', $text, $matches);

        return $matches[0];
    }
}
