<?php

namespace App\Services\Studio;

use App\Support\PrivateText;

/**
 * Enmascara los datos sensibles de un subtitulo antes de enviarlo a la IA (correos, enlaces y telefonos) con marcadores numerados `⟦1⟧` y los
 * restaura en la traduccion. El mapa marcador -> original vive solo en memoria durante la peticion: a la IA llega el marcador, nunca el dato, y
 * al usuario le vuelve su dato original (no un «[telefono]»). Si la traduccion pierde un marcador o inventa otro, se rechaza.
 */
final class StudioCaptionMasker
{
    /** @var array<string, string> */
    private array $map = [];

    private int $next = 1;

    /** Devuelve el texto con marcadores; el mapa se acumula en la instancia (un mapa por peticion). */
    public function mask(string $text): string
    {
        return PrivateText::replace($text, function (string $original): string {
            $marker = '⟦'.$this->next++.'⟧';
            $this->map[$marker] = $original;

            return $marker;
        });
    }

    /** Marcadores que contiene un texto, en orden de aparicion. @return list<string> */
    public static function markers(string $text): array
    {
        preg_match_all('/⟦\d+⟧/u', $text, $found);

        return $found[0];
    }

    /**
     * Restaura los originales en la traduccion de UN subtitulo. `$sent` es el texto enmascarado que se envio: la traduccion debe llevar exactamente
     * los mismos marcadores (ni uno menos ni uno mas, cada uno una vez). Devuelve null si no coinciden.
     */
    public function restore(string $sent, string $translated): ?string
    {
        $expected = self::markers($sent);
        $got = self::markers($translated);
        sort($expected);
        sort($got);
        if ($expected !== $got || PrivateText::contains($translated)) {
            return null;
        }

        return strtr($translated, $this->map);
    }
}
