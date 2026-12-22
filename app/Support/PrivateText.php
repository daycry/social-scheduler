<?php

namespace App\Support;

final class PrivateText
{
    // Primero se reconoce el enlace entero, incluso si contiene un correo. Las fechas y cifras separadas no son teléfonos.
    private const PATTERN = <<<'REGEX'
~(?<link>https?://\S+|www\.\S+)
|(?<email>[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,})
|(?<![\d+./-])(?<data>(?&date)|(?&years)|(?&thousands))
|(?<![\d+])(?<phone>\+?\d(?:(?!\h+(?:(?&date)|(?&years)|(?&thousands)))[\s().-]*\d){8,14})(?!\d)
(?(DEFINE)
    (?<date>
        (?:[12]\d{3}(?<iso>[./-])(?:0?[1-9]|1[0-2])\k<iso>(?:0?[1-9]|[12]\d|3[01])
        |(?:0?[1-9]|[12]\d|3[01])(?<local>[./-])(?:0?[1-9]|1[0-2])\k<local>[12]\d{3})
        (?!\d|[./-]\d)(?:[T\h]\d{1,2}:\d{2}(?::\d{2})?)?
    )
    (?<years>[12]\d{3}\h*[-–—]\h*[12]\d{3}(?!\d|[./-]\d))
    (?<thousands>(?:\d{1,3}(?:\.\d{3}){3,}|(?:\d{1,2}|[0-5]\d{2})(?:\.\d{3}){2})(?!\d|\.\d|\h+\d{3}\b)
        |(?:\d{1,3}(?:\h\d{3}){3,}|(?:\d{1,2}|[0-5]\d{2})(?:\h\d{3}){2})(?!\d|\h+\d{3}\b))
)
~iux
REGEX;

    /** @param \Closure(string, string): string $mask */
    public static function replace(string $text, \Closure $mask): string
    {
        return preg_replace_callback(self::PATTERN, static function (array $match) use ($mask): string {
            $kind = match (true) {
                ($match['link'] ?? '') !== '' => 'enlace',
                ($match['email'] ?? '') !== '' => 'email',
                ($match['phone'] ?? '') !== '' => 'teléfono',
                default => null,
            };

            return $kind === null ? $match[0] : $mask($match[0], $kind);
        }, $text) ?? $text;
    }

    public static function contains(string $text): bool
    {
        return self::replace($text, static fn () => '') !== $text;
    }
}
