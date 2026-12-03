<?php

namespace App\Services\Studio;

final class StudioMaskPath
{
    private const ARITIES = ['M' => 2, 'L' => 2, 'H' => 1, 'V' => 1, 'C' => 6, 'S' => 4, 'Q' => 4, 'T' => 2, 'A' => 7, 'Z' => 0];

    private const MAX_LENGTH = 20000;

    private const MAX_OPERAND = 32000;

    private const PATH_ERROR = 'Indica un trazado SVG válido con comandos M L H V C S Q T A Z y números finitos.';

    private const RANGE_ERROR = 'Los operandos deben estar entre -32000 y 32000 y los radios de arco entre 0 y 32000.';

    public static function error(mixed $d): ?string
    {
        if (! is_string($d)) {
            return 'El trazado debe ser texto.';
        }
        if (mb_strlen($d) > self::MAX_LENGTH) {
            return 'El trazado SVG debe tener hasta '.self::MAX_LENGTH.' caracteres.';
        }

        $offset = 0;
        $command = '';
        $read = 0;
        $arity = 0;
        while (true) {
            $offset = self::skipSpaces($d, $offset);
            $next = strtoupper($d[$offset] ?? '');
            $complete = $arity === 0 || ($read >= $arity && $read % $arity === 0);
            if ($next === '') {
                return $command !== '' && $complete ? null : self::PATH_ERROR;
            }
            if (isset(self::ARITIES[$next])) {
                if (! $complete || ($command === '' && $next !== 'M')) {
                    return self::PATH_ERROR;
                }
                $command = $next;
                $arity = self::ARITIES[$command];
                $read = 0;
                $offset++;

                continue;
            }
            if ($arity === 0) {
                return self::PATH_ERROR;
            }
            if ($next === ',') {
                if ($read === 0) {
                    return self::PATH_ERROR;
                }
                $offset = self::skipSpaces($d, $offset + 1);
            }
            $slot = $read % $arity;
            if ($command === 'A' && ($slot === 3 || $slot === 4)) {
                if (! in_array($d[$offset] ?? '', ['0', '1'], true)) {
                    return self::PATH_ERROR;
                }
                $offset++;
            } else {
                if (! preg_match('/\G[-+]?(?:[0-9]*\.[0-9]+|[0-9]+\.?)(?:[eE][-+]?[0-9]+)?/', $d, $operand, 0, $offset)) {
                    return self::PATH_ERROR;
                }
                $value = (float) $operand[0];
                if (! is_finite($value)) {
                    return self::PATH_ERROR;
                }
                $minimum = $command === 'A' && $slot < 2 ? 0 : -self::MAX_OPERAND;
                if ($value < $minimum || $value > self::MAX_OPERAND) {
                    return self::RANGE_ERROR;
                }
                $offset += strlen($operand[0]);
            }
            $read++;
        }
    }

    private static function skipSpaces(string $d, int $offset): int
    {
        return $offset + strspn($d, " \t\r\n", $offset);
    }
}
