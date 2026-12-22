# Dependencias directas y plan de migraciones

Inventario comprobado el 22 de diciembre de 2026 con `composer outdated`, `npm outdated`, PyPI y las publicaciones de las acciones de GitHub. Todo está en su última versión salvo lo de esta tabla:

| Dependencia | Restricción | Bloqueada | Última |
|---|---|---|---|
| `tailwindcss` | `^3.2.1` | 3.4.19 | 4.3.5 |
| `pestphp/pest` · `pestphp/pest-plugin-laravel` | `^4.7` · `^4.1` | rama 4 | 5.5.0 · 5.0.1 (piden PHP 8.4) |
| `typescript` | `6.0.3` | 6.0.3 | 7.1.2 |

El progreso está en el [ledger](../roadmap/2026-12-22-dependencias/tasks.md).

## Passkeys y WebAuthn

`laravel/passkeys` es una versión 0.x: cada subida obliga a releer sus acciones y a repasar el [ADR-003](../knowledge/adr/ADR-003-2fa-totp-propio-y-laravel-passkeys.md). `web-auth/webauthn-lib` se declara aparte porque `app/Services/Passkeys` usa sus tipos; su rama debe coincidir con la que pide el paquete. Desde la 0.3 el identificador de usuario de una passkey nueva es texto hexadecimal, porque iOS dañaba el binario; las ya registradas se validan con el que tienen guardado.

## Inertia

`inertiajs/inertia-laravel` y `@inertiajs/vue3` comparten versión mayor y se suben juntos. `config/inertia.php` fija la carpeta `js/Pages` (con minúscula falla en Linux) y apaga el renderizado en servidor y las herramientas de desarrollo. Los fallos de visita llegan por `httpException` y `networkError`, que se atienden solo en `resources/js/Composables/serverErrors.js`; las visitas que explican su propio fallo usan `silent()`. Al publicar una versión nueva, Inertia abandona las recargas en segundo plano sin avisar: ese mismo fichero ofrece recargar la página. `form.processing` sigue en `true` dentro de `onSuccess` y `onError`.

## Python del Estudio

`requirements-studio.txt` fija versiones exactas. El despliegue no las instala: tras cambiarlas hay que ejecutar `setup-runtime.py --download-model` en el servidor y comprobarlo con `--check`.

## Migración a Tailwind 4

**Tailwind 3 → 4, 16–24 horas orientativas.** Fijar antes una línea base visual. Confirmar que el soporte contratado admite Safari 16.4+, Chrome 111+ y Firefox 128+. Migrar el plugin en `vite.config.js` o usar la integración oficial de PostCSS. Sustituir las directivas de `resources/css/app.css` y trasladar colores, tipografía, sombras y formularios de `tailwind.config.js`. Revisar los orígenes de clases en Blade y Vue, las vistas de paginación y las utilidades dinámicas. Comparar formularios, anillos de foco, bordes, diálogos, barras del editor y desbordamiento en escritorio, 375 px y 360 px. Incluir Safari 16.4, Chrome 111 y Firefox 128, como mínimos, además de las versiones que admite el proyecto. [Guía oficial de Tailwind 4](https://tailwindcss.com/docs/upgrade-guide)

La rama requiere instalación limpia de sus lockfiles, compilación, tipos, Pest y Playwright. Si falla un recorrido, se revierten juntos los manifiestos, sus lockfiles y la integración que los acompaña.

## Avisos de seguridad

`composer audit` y `npm audit` pasan sin excepciones. Antes de ignorar un aviso en `config.audit.ignore`, comprueba su rango oficial con `gh api "/advisories?cve_id=<CVE>"`: Packagist ha publicado rangos mal unidos que abarcaban versiones ya corregidas.
