# Dependencias directas y plan de migraciones

Inventario comprobado el 22 de diciembre de 2026 con `composer outdated`, `npm outdated`, PyPI y las publicaciones de las acciones de GitHub. Todas las dependencias directas están en su última versión salvo `typescript`, que se queda en la 6.0.3 aunque existe la 7.1.2: `vue-tsc` no arranca con ella y las pruebas de Node usan una API de `typescript` que la 7 ya no ofrece. Se podrá subir cuando `vue-tsc` declare compatibilidad con la 7.

El progreso está en el [ledger](../roadmap/2026-12-22-dependencias/tasks.md).

## PHP

El mínimo es PHP 8.4: lo exigen Pest 5 y Symfony 8. Producción y CI usan la 8.5. `composer install` falla con una versión anterior.

## Passkeys y WebAuthn

`laravel/passkeys` es una versión 0.x: cada subida obliga a releer sus acciones y a repasar el [ADR-003](../knowledge/adr/ADR-003-2fa-totp-propio-y-laravel-passkeys.md). `web-auth/webauthn-lib` se declara aparte porque `app/Services/Passkeys` usa sus tipos; su rama debe coincidir con la que pide el paquete. Desde la 0.3 el identificador de usuario de una passkey nueva es texto hexadecimal, porque iOS dañaba el binario; las ya registradas se validan con el que tienen guardado.

## Inertia

`inertiajs/inertia-laravel` y `@inertiajs/vue3` comparten versión mayor y se suben juntos. `config/inertia.php` fija la carpeta `js/Pages` (con minúscula falla en Linux) y apaga el renderizado en servidor y las herramientas de desarrollo. Los fallos de visita llegan por `httpException` y `networkError`, que se atienden solo en `resources/js/Composables/serverErrors.js`; las visitas que explican su propio fallo usan `silent()`. Al publicar una versión nueva, Inertia abandona las recargas en segundo plano sin avisar: ese mismo fichero ofrece recargar la página. `form.processing` sigue en `true` dentro de `onSuccess` y `onError`.

## Python del Estudio

`requirements-studio.txt` fija versiones exactas. El despliegue no las instala: tras cambiarlas hay que ejecutar `setup-runtime.py --download-model` en el servidor y comprobarlo con `--check`.

## Tailwind

Tailwind 4 se configura en `resources/css/app.css` y se compila con `@tailwindcss/vite`; no hay `tailwind.config.js` ni PostCSS. Exige Safari 16.4, Chrome 111 o Firefox 128 como mínimo. Las utilidades viven en una capa superior a la base y a los componentes: una clase de color puesta en el elemento gana siempre a sus estados `:checked`, `:focus` u `:hover` definidos en esas capas.

## Al subir una versión mayor

Cada salto va en su rama y requiere instalación limpia de sus lockfiles, compilación, tipos, Pest y Playwright. Si falla un recorrido, se revierten juntos los manifiestos, sus lockfiles y la integración que los acompaña.

## Avisos de seguridad

`composer audit` y `npm audit` pasan sin excepciones. Antes de ignorar un aviso en `config.audit.ignore`, comprueba su rango oficial con `gh api "/advisories?cve_id=<CVE>"`: Packagist ha publicado rangos mal unidos que abarcaban versiones ya corregidas.
