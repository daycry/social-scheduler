<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tighten\Ziggy\Ziggy;

/** Lo que se carga sin sesión, además de la revisión de un diseño por enlace. */
const GUEST_PAGES = [
    'Pages/Welcome.vue', 'Pages/Auth/Login.vue', 'Pages/Auth/Register.vue', 'Pages/Auth/ForgotPassword.vue',
    'Pages/Auth/ResetPassword.vue', 'Pages/Auth/TwoFactorChallenge.vue', 'Layouts/PublicShareLayout.vue', 'app.js',
];

function dumpedRoutes(?string $group = null): array
{
    Ziggy::clearRoutes();

    return array_keys((new Ziggy($group))->toArray()['routes']);
}

/** @return array<string, string> código por ruta relativa a resources/js */
function frontendSources(): array
{
    $root = resource_path('js').DIRECTORY_SEPARATOR;
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

    return collect($files)
        ->filter(fn (SplFileInfo $file) => in_array($file->getExtension(), ['js', 'vue'], true))
        ->mapWithKeys(fn (SplFileInfo $file) => [str_replace('\\', '/', Str::after($file->getPathname(), $root)) => file_get_contents($file->getPathname())])
        ->all();
}

/**
 * Nombres de ruta que usa un fichero: los escritos enteros, aunque lleguen a `route()` por una variable, y los que se construyen con
 * una plantilla (`studio.bulk.${action}`), cuando la parte variable también está escrita en el fichero.
 *
 * @param  list<string>  $registered
 * @return list<string>
 */
function routesUsedIn(string $code, array $registered): array
{
    preg_match_all('/([\'"`])([\w.-]+)\1/', $code, $literals);
    preg_match_all('/\broute\(\s*[\'"`]([\w-]+)[\'"`]/', $code, $direct);
    preg_match_all('/`([\w.-]*\.(?:[\w.-]|\$\{[^}`]*\})*)`/', $code, $templates);
    // Los nombres de una sola palabra («login», «search») solo cuentan en una llamada: también son textos corrientes.
    $used = [...array_filter($literals[2], fn (string $name) => str_contains($name, '.')), ...$direct[1]];
    foreach (array_filter($templates[1], fn (string $name) => str_contains($name, '${')) as $template) {
        $pattern = '/^'.preg_replace('/\\\\\$\\\\\{.*?\\\\\}/', '(.+)', preg_quote($template, '/')).'$/';
        foreach ($registered as $name) {
            if (preg_match($pattern, $name, $parts) && array_diff(array_slice($parts, 1), $literals[2]) === []) {
                $used[] = $name;
            }
        }
    }

    return array_values(array_intersect($registered, $used));
}

/** @return list<string> ficheros que carga una página, siguiendo sus importaciones */
function importedFiles(string $entry, array $sources): array
{
    $pending = [$entry];
    $seen = [];
    while ($file = array_pop($pending)) {
        if (isset($seen[$file])) {
            continue;
        }
        $seen[$file] = true;
        preg_match_all('/(?:\bfrom\s+|\bimport\s*\(?\s*)[\'"]([^\'"]+)[\'"]/', $sources[$file], $imports);
        foreach ($imports[1] as $import) {
            $path = match (true) {
                str_starts_with($import, '@/') => substr($import, 2),
                str_starts_with($import, '.') => ltrim(preg_replace('#[^/]+/\.\./#', '', str_replace('/./', '/', dirname($file).'/'.$import)), './'),
                default => null,
            };
            while ($path !== null && str_contains($path, '/../')) {
                $path = preg_replace('#[^/]+/\.\./#', '', $path, 1);
            }
            foreach ($path === null ? [] : [$path, "{$path}.js", "{$path}.vue"] as $candidate) {
                if (isset($sources[$candidate])) {
                    $pending[] = $candidate;
                    break;
                }
            }
        }
    }

    return array_keys($seen);
}

test('todas las rutas que usa el frontend se vuelcan en la página, también las que se construyen por partes', function () {
    $registered = array_keys(Route::getRoutes()->getRoutesByName());
    $dumped = dumpedRoutes();
    $missing = [];
    $used = [];
    foreach (frontendSources() as $file => $code) {
        // Un nombre concatenado con «+» escaparía a esta comprobación.
        expect($code)->not->toMatch('/\broute\(\s*[\'"][\w.-]*[\'"]\s*\+/', $file);
        $names = routesUsedIn($code, $registered);
        $used = [...$used, ...$names];
        foreach (array_diff($names, $dumped) as $name) {
            $missing[] = "{$file}: {$name}";
        }
    }

    expect($missing)->toBe([])
        // El análisis ve los nombres directos, los que llegan por una variable y los construidos.
        ->and($used)->toContain('calendar.index', 'goals.index', 'studio.bulk.cancel', 'studio.link.comments.store', 'studio.datasets.get', 'workflow.design-approval.approve');
});

test('la página no publica las rutas de la API, del MCP ni las internas', function () {
    $internal = ['api.*', 'mcp.oauth.token', 'mcp.oauth.register', 'mcp.oauth.protected-resource*', 'sanctum.*', 'storage.*', 'security.*', 'health', '*.callback', 'sites.public*', 'shortlinks.go', '*.unsubscribe*'];
    $registered = array_keys(Route::getRoutes()->getRoutesByName());
    foreach ($internal as $pattern) {
        expect(array_filter($registered, fn (string $name) => Str::is($pattern, $name)))->not->toBeEmpty("{$pattern} ya no existe");
    }

    expect(array_values(array_filter(dumpedRoutes(), fn (string $name) => Str::is($internal, $name))))->toBe([]);
});

test('sin sesión solo se vuelcan las rutas que usan las páginas públicas y de acceso', function () {
    $registered = array_keys(Route::getRoutes()->getRoutesByName());
    $sources = frontendSources();
    $files = collect(GUEST_PAGES)->flatMap(fn (string $page) => importedFiles($page, $sources))->unique();
    // La página de revisión también se abre con sesión, donde usa más rutas: por enlace, solo las suyas.
    $review = array_filter(routesUsedIn($sources['Components/Studio/StudioCollabPanel.vue'], $registered), fn (string $name) => str_starts_with($name, 'studio.link.'));
    expect($review)->not->toBeEmpty();
    $needed = $files->flatMap(fn (string $file) => routesUsedIn($sources[$file], $registered))->merge($review)->unique()->sort()->values()->all();

    expect(collect(dumpedRoutes('guest'))->sort()->values()->all())->toBe($needed);

    Ziggy::clearRoutes();
    $this->get('/login')->assertOk()->assertSee('social.redirect', false)->assertDontSee('calendar.index', false);
    Ziggy::clearRoutes();
    $this->actingAs(User::factory()->create())->get(route('calendar.index'))->assertOk()->assertSee('calendar.index', false);
});

test('quien entra en su cuenta sin recargar la página recibe las rutas que le faltan, y solo entonces', function () {
    $version = app(HandleInertiaRequests::class)->version(request());
    $inertia = ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version];

    $this->get('/register', [...$inertia, 'X-Guest-Routes' => '1'])->assertOk()->assertJsonMissingPath('props.sessionRoutes');

    $this->actingAs(User::factory()->create());
    $this->get(route('calendar.index'), $inertia)->assertOk()->assertJsonMissingPath('props.sessionRoutes');
    $routes = $this->get(route('calendar.index'), [...$inertia, 'X-Guest-Routes' => '1'])->assertOk()->json('props.sessionRoutes');
    expect(array_keys($routes))->toEqualCanonicalizing(dumpedRoutes());
});
