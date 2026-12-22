<?php

use App\Exceptions\OwnershipException;
use App\Http\Controllers\CspReportController;
use App\Http\Controllers\HealthController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LimitStudioDatasetPayload;
use App\Http\Middleware\McpGuard;
use App\Http\Middleware\RequireVerifiedEmail;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TrustProxiesFromConfig;
use App\Services\Studio\StudioAudioProbeUnavailable;
use App\Support\CrossUserAccessLogger;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // /health fuera del grupo `web` (sin sesion en BD) y con rate limit.
            Route::get('/health', HealthController::class)->middleware('throttle:30,1')->name('health');
            Route::post('/security/csp-report', CspReportController::class)
                ->middleware('throttle:csp-report')->name('security.csp-report');
            Route::middleware('api')->group(base_path('routes/studio-api.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Design documents are typed data: whitespace and empty text/strokes carry visual meaning.
        $studioJson = static fn (Request $request): bool => $request->isJson()
            && ($request->is('studio*', 'brands/*/studio*', 'api/v1/*')
                || ($request->is('mcp*') && ($request->input('params.name') === 'manage_studio_dataset' || is_array($request->input('params.arguments.document'))
                    || is_array($request->input('params.arguments.fields')))));
        // El receptor comprueba el tamaño antes de decodificar el JSON crudo.
        $keepRawJson = static fn (Request $request): bool => $request->is('security/csp-report') || $studioJson($request);
        $middleware->trimStrings(except: [$keepRawJson]);
        $middleware->convertEmptyStringsToNull(except: [$keepRawJson]);

        // Baja one-click de informes y del resumen semanal (RFC 8058): el cliente de correo no tiene token CSRF; la firma de la URL protege la peticion.
        $middleware->validateCsrfTokens(except: ['report-schedules/*/unsubscribe', 'digest/*/unsubscribe']);

        // Cada petición web compara la contraseña con la de la sesión: al cambiarla, las demás sesiones y sus «Recordarme» se cierran.
        $middleware->authenticateSessions();
        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->alias(['verified.api' => RequireVerifiedEmail::class]);

        // Detras de un proxy TLS (ngrok) route() generaria http:// y el redirect_uri de OAuth no
        // coincidiria. Los proxies salen de config('app.trusted_proxies') (TRUSTED_PROXIES) en cada
        // peticion; vacio = no se confia en ninguno (lo correcto con Nginx + PHP-FPM directo en Hestia).
        $middleware->replace(TrustProxies::class, TrustProxiesFromConfig::class);
        // Solo se aceptan peticiones dirigidas al host de APP_URL (y subdominios): un Host o
        // X-Forwarded-Host falso no puede envenenar URLs absolutas (p. ej. el enlace de reset).
        $middleware->trustHosts();
        // /mcp: Origin + limite por IP + log de 401, antes de la autenticacion (ver McpGuard). El cuerpo se lee despues, acotado, y siempre
        // antes de TrimStrings, el primero que consulta la entrada.
        $middleware->insertBefore(TrimStrings::class, [SecurityHeaders::class, McpGuard::class, LimitStudioDatasetPayload::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // La web y la API reciben el mismo 404 de un recurso inexistente.
        $exceptions->map(OwnershipException::class, fn () => new NotFoundHttpException);

        $exceptions->map(StudioAudioProbeUnavailable::class, fn ($e) => new ServiceUnavailableHttpException(null, $e->getMessage(), $e));

        // Registra el acceso cruzado cuando el binding del UserScope devuelve 404 antes de la Policy.
        $exceptions->render(function (NotFoundHttpException $e): void {
            CrossUserAccessLogger::log($e);
        });

        $exceptions->render(function (InvalidSignatureException $e, Request $request) {
            if ($request->routeIs('api.transfers.*')) {
                return response()->json(['message' => __('Invalid signature.', locale: 'es')], $e->getStatusCode());
            }
        });

        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->isMethodSafe() && array_key_exists('cursor', $e->errors())) {
                return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], 422);
            }

            if (! $request->isMethodSafe()) {
                return null;
            }

            foreach ($e->validator->failed() as $rules) {
                if (array_key_exists('Uuid', $rules)) {
                    return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], 422);
                }
            }
        });

        // 429 de `throttle`: el mensaje de Laravel sale en ingles ("Too Many Attempts."). En JSON (web con fetch/axios, API v1 y MCP)
        // se devuelve en castellano y con el tiempo de espera de Retry-After; las cabeceras originales se conservan.
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if (! ($request->is('api/*', 'mcp') || $request->expectsJson())) {
                return null;
            }
            $headers = $e->getHeaders();
            $retry = (int) ($headers['Retry-After'] ?? 0);

            return response()->json([
                'message' => $retry > 0
                    ? trans_choice('Demasiados intentos. Espera :seconds segundo y vuelve a probar.|Demasiados intentos. Espera :seconds segundos y vuelve a probar.', $retry, ['seconds' => $retry])
                    : 'Demasiados intentos. Espera unos segundos y vuelve a probar.',
            ], 429, $headers);
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*', 'mcp') || $request->expectsJson(),
        );
    })->create();
