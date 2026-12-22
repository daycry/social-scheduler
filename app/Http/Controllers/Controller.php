<?php

namespace App\Http\Controllers;

use App\Exceptions\PostValidationException;
use Illuminate\Validation\ValidationException;

abstract class Controller
{
    /**
     * Punto de entrada de todas las acciones. Los datos que rechaza un servicio se responden como los que rechaza la validacion de la
     * peticion: vuelta al formulario con los errores por campo o, en JSON, 422 con `{message, errors}`. Una accion solo captura
     * `PostValidationException` si responde de otra manera. La API y el MCP lo traducen en `ApiController` y `SchedulerTool`.
     *
     * @param  array<string, mixed>  $parameters
     */
    public function callAction(string $method, array $parameters): mixed
    {
        try {
            return $this->{$method}(...array_values($parameters));
        } catch (PostValidationException $e) {
            throw ValidationException::withMessages($e->errors());
        }
    }
}
