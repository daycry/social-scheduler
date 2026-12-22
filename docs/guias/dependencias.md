# Dependencias directas y plan de migraciones

Inventario comprobado el 22 de diciembre de 2026 con `composer outdated`, `npm outdated`, PyPI y las publicaciones de las acciones de GitHub. Todo está en su última versión salvo lo de esta tabla:

| Dependencia | Restricción | Bloqueada | Última |
|---|---|---|---|
| `inertiajs/inertia-laravel` · `@inertiajs/vue3` | `^2.0` · `^2.0.0` | 2.0.28 · 2.3.29 | 3.8.0 · 3.12.0 |
| `tailwindcss` | `^3.2.1` | 3.4.19 | 4.3.5 |
| `pestphp/pest` · `pestphp/pest-plugin-laravel` | `^4.7` · `^4.1` | rama 4 | 5.5.0 · 5.0.1 (piden PHP 8.4) |
| `typescript` | `6.0.3` | 6.0.3 | 7.1.2 |

El progreso está en el [ledger](../roadmap/2026-12-22-dependencias/tasks.md).

## Passkeys y WebAuthn

`laravel/passkeys` es una versión 0.x: cada subida obliga a releer sus acciones y a repasar el [ADR-003](../knowledge/adr/ADR-003-2fa-totp-propio-y-laravel-passkeys.md). `web-auth/webauthn-lib` se declara aparte porque `app/Services/Passkeys` usa sus tipos; su rama debe coincidir con la que pide el paquete. Desde la 0.3 el identificador de usuario de una passkey nueva es texto hexadecimal, porque iOS dañaba el binario; las ya registradas se validan con el que tienen guardado.

## Python del Estudio

`requirements-studio.txt` fija versiones exactas. El despliegue no las instala: tras cambiarlas hay que ejecutar `setup-runtime.py --download-model` en el servidor y comprobarlo con `--check`.

## Orden de las dos migraciones mayores

1. **Inertia 2 → 3, 12–18 horas orientativas.** Fijar una línea base de compilación y pruebas. Actualizar juntos el adaptador Laravel y el cliente Vue en una rama. El adaptador 3.7 declara PHP `^8.2.0` y Laravel `^11.35`, `^12.0` o `^13.0`. Cambiar `inertia` por `data-inertia` en el título de `resources/views/app.blade.php` y comprobar la configuración y las vistas compiladas. Las pruebas de GIF y de importación multimedia que preparan `data-page` tendrán que adaptarse al nuevo elemento JSON inicial. Revisar el manejo de errores de visita, incluido el de la apertura del editor, porque v3 sustituye Axios y cambia los eventos. Comprobar cancelación de sondeo en Informes, avisos flash en `HandleInertiaRequests`, reinicio del estado de formularios, autenticación y descarga tras navegación. [Guía oficial de Inertia 3](https://inertiajs.com/docs/v3/getting-started/upgrade-guide) · [Manifiesto de Inertia Laravel 3.7.0](https://raw.githubusercontent.com/inertiajs/inertia-laravel/v3.7.0/composer.json)
2. **Tailwind 3 → 4, 16–24 horas orientativas.** Partir de la rama aprobada de Inertia, con su propia línea base visual. Confirmar que el soporte contratado admite Safari 16.4+, Chrome 111+ y Firefox 128+. Migrar el plugin en `vite.config.js` o usar la integración oficial de PostCSS. Sustituir las directivas de `resources/css/app.css` y trasladar colores, tipografía, sombras y formularios de `tailwind.config.js`. Revisar los orígenes de clases en Blade y Vue, las vistas de paginación y las utilidades dinámicas. Comparar formularios, anillos de foco, bordes, diálogos, barras del editor y desbordamiento en escritorio, 375 px y 360 px. Incluir Safari 16.4, Chrome 111 y Firefox 128, como mínimos, además de las versiones que admite el proyecto. [Guía oficial de Tailwind 4](https://tailwindcss.com/docs/upgrade-guide)

Cada rama requiere instalación limpia de sus lockfiles, compilación, tipos, Pest y Playwright. Si falla un recorrido, se revierten juntos los manifiestos, sus lockfiles y la integración que los acompaña.

## Avisos de seguridad

`composer audit` y `npm audit` pasan sin excepciones. Antes de ignorar un aviso en `config.audit.ignore`, comprueba su rango oficial con `gh api "/advisories?cve_id=<CVE>"`: Packagist ha publicado rangos mal unidos que abarcaban versiones ya corregidas.
