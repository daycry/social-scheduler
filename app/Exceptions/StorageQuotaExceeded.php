<?php

namespace App\Exceptions;

use InvalidArgumentException;

final class StorageQuotaExceeded extends InvalidArgumentException
{
    public function __construct(int $limitBytes)
    {
        $limit = number_format($limitBytes / 1024 ** 3, 2, ',', '.');
        parent::__construct("La cuota de {$limit} GB incluye las subidas en curso. Elimina archivos sin usar o cancela subidas para liberar espacio.");
    }
}
