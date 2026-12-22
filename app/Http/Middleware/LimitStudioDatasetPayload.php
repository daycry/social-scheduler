<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

/**
 * Runs after the MCP IP limit and before input transforms, so nothing has read the body yet (see IncomingRequest).
 * Requests that cannot authenticate continue without their body; Content-Length only rejects early, it is not a decoding bound.
 */
final class LimitStudioDatasetPayload
{
    public const MAX_JSON_BYTES = 53 * 1024 * 1024;

    public const MAX_MCP_JSON_BYTES = 160 * 1024 * 1024;

    private const API_DATASETS = ['api/v1/brands/*/datasets', 'api/v1/brands/*/datasets/*'];

    private const WEB_DATASETS = ['brands/*/studio/datasets', 'brands/*/studio/datasets/*'];

    /** Routes whose body this middleware reads. */
    public static function covers(SymfonyRequest $request): bool
    {
        return Str::is(['mcp', ...self::API_DATASETS, ...self::WEB_DATASETS], rawurldecode(trim($request->getPathInfo(), '/')));
    }

    public function handle(Request $request, Closure $next)
    {
        // The MCP SDK decodes every POST body regardless of Content-Type.
        // Bound it before SDK header validation or transport can materialize it.
        $mcpPost = $request->is('mcp') && $request->isMethod('POST');
        $datasetJson = $request->isJson() && $request->is(...self::API_DATASETS, ...self::WEB_DATASETS);
        if (! $mcpPost && ! $datasetJson) {
            return $next($request);
        }
        if (! $this->carriesCredentials($request)) {
            $this->replaceBody($request, '');

            return $next($request);
        }
        $max = $mcpPost ? self::MAX_MCP_JSON_BYTES : self::MAX_JSON_BYTES;
        abort_if((int) $request->headers->get('Content-Length') > $max, 413, 'Dataset JSON body too large.');
        $stream = $request->getContent(true);
        $bytes = stream_get_contents($stream, $max + 1);
        abort_if($bytes === false, 400, 'Unreadable request body.');
        abort_if(strlen($bytes) > $max, 413, 'Dataset JSON body too large.');
        $this->replaceBody($request, $bytes);

        return $next($request);
    }

    /** Only their presence: `auth` checks them later. The web has the session cookie, the API and MCP a Bearer token. */
    private function carriesCredentials(Request $request): bool
    {
        return $request->is(...self::WEB_DATASETS)
            ? $request->cookies->has(config('session.cookie'))
            : filled($request->bearerToken());
    }

    private function replaceBody(Request $request, string $bytes): void
    {
        // Supported Symfony content setter; Laravel's route/user/session resolvers
        // remain on the same request. Preserve headers modified by callers too.
        $headers = $request->headers->all();
        $request->initialize($request->query->all(), $request->request->all(), $request->attributes->all(), $request->cookies->all(), $request->files->all(), $request->server->all(), $bytes);
        $request->headers->replace($headers);
        if ($request->isJson()) {
            // Same input Laravel sets when it captures a JSON request.
            $request->setJson($bytes === '' ? new InputBag : $request->json());
            $request->request->replace($request->json()->all());
        }
    }
}
