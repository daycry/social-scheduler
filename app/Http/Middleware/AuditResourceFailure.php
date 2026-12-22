<?php

namespace App\Http\Middleware;

use App\Models\Brand;
use App\Services\AuditLog;
use App\Services\Media\ResourceLibrary;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuditResourceFailure
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    /** Incluye los rechazos del binding, la política y el FormRequest. */
    public function terminate(Request $request, Response $response): void
    {
        $status = $response->getStatusCode();
        $upload = $request->routeIs('*resources.upload');
        $missingAbility = $upload && $status === 403 ? $request->attributes->get('missing_api_ability') : null;
        if ($missingAbility === null && ! in_array($status, [404, 409, 422, 429], true)) {
            return;
        }
        $action = $request->input('action');
        $listing = $request->routeIs('*resources.index');
        $action = match (true) {
            $request->routeIs('*resources.batch') => 'resource_batch',
            $request->routeIs('*resources.uses') => 'resource_uses',
            $listing => 'list_resource_folders',
            $upload => 'upload_resource',
            in_array($action, ResourceLibrary::ACTIONS, true) => $action,
            default => 'manage_resources',
        };
        $brand = $request->route('brand');
        app(AuditLog::class)->record($request->user(), $action,
            in_array($status, [403, 404], true) ? AuditLog::DENIED : AuditLog::ERROR, $listing ? 'brand' : ($upload ? 'media' : 'resource'),
            detail: $missingAbility === null ? 'HTTP '.$status : 'Falta el permiso '.$missingAbility,
            channel: $request->routeIs('api.*') ? 'api' : 'web', brandId: $brand instanceof Brand ? $brand->id : null);
    }
}
