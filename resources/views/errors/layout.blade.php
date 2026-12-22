{{-- Página de error sin sesión, base de datos ni recursos compilados: debe poder mostrarse aunque falle cualquiera de ellos. --}}
<!DOCTYPE html>
<html lang="es">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">
        <title>@yield('title') - {{ config('app.name', 'Social Scheduler') }}</title>
        <link rel="icon" type="image/svg+xml" href="/favicon.svg">
        <style>
            :root { color-scheme: light dark; --fondo: #f8fafc; --panel: #fff; --borde: #e2e8f0; --texto: #0f172a; --suave: #475569; --accion: #4338ca; --sobre-accion: #fff; }
            @media (prefers-color-scheme: dark) {
                :root { --fondo: #0a1020; --panel: #131b2e; --borde: #334155; --texto: #f1f5f9; --suave: #cbd5e1; --accion: #a5b4fc; --sobre-accion: #0a1020; }
            }
            * { box-sizing: border-box; }
            body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 1rem; background: var(--fondo); color: var(--texto); font: 1rem/1.5 system-ui, sans-serif; }
            main { width: 100%; max-width: 28rem; padding: 2rem 1.5rem; border: 1px solid var(--borde); border-radius: .75rem; background: var(--panel); }
            .codigo { margin: 0; font-size: .875rem; color: var(--suave); }
            h1 { margin: .25rem 0 .75rem; font-size: 1.5rem; line-height: 1.25; }
            p { margin: 0 0 1.5rem; color: var(--suave); }
            a { display: inline-block; padding: .625rem 1rem; border-radius: .5rem; background: var(--accion); color: var(--sobre-accion); font-weight: 600; text-decoration: none; }
            a:focus-visible { outline: 3px solid var(--texto); outline-offset: 2px; }
        </style>
    </head>
    <body>
        <main>
            <p class="codigo">Error {{ $exception->getStatusCode() }}</p>
            <h1>@yield('title')</h1>
            <p>@yield('message')</p>
            <a href="/">Ir al inicio</a>
        </main>
    </body>
</html>
