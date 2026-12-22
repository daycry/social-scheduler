<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class RequireApiAbility
{
    public function handle(Request $request, Closure $next, string ...$abilities): Response
    {
        abort_unless($request->bearerToken() && $request->user()?->currentAccessToken() instanceof PersonalAccessToken, 401);
        foreach ($abilities as $ability) {
            if (! $request->user()->tokenCan($ability)) {
                $request->attributes->set('missing_api_ability', $ability);
                abort(403, 'Falta el permiso '.$ability.'.');
            }
        }

        return $next($request);
    }
}
