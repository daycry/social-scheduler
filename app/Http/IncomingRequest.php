<?php

namespace App\Http;

use App\Http\Middleware\LimitStudioDatasetPayload;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

/**
 * La petición entrante. `Request::capture()` lee y decodifica cualquier cuerpo JSON antes del primer middleware. En las rutas que admiten
 * cuerpos grandes se deja sin leer: `LimitStudioDatasetPayload` lo hace después del límite por IP y solo si la petición trae credenciales.
 */
final class IncomingRequest
{
    public static function capture(): Request
    {
        Request::enableHttpMethodParameterOverride();
        $base = SymfonyRequest::createFromGlobals();
        if (! LimitStudioDatasetPayload::covers($base)) {
            return Request::createFromBase($base);
        }

        // Laravel decide si lee el cuerpo por esta cabecera.
        $contentType = $base->headers->get('Content-Type');
        $base->headers->remove('Content-Type');
        $request = Request::createFromBase($base);
        if ($contentType !== null) {
            $request->headers->set('Content-Type', $contentType);
        }

        return $request;
    }
}
