---
verificacion: obligatoria
---

# Verificación OAuth de Google

> Ledger canónico de la verificación de Google. Opus ha revisado el diff. Sus correcciones quedan en revisión.

## Resumen de progreso

| Fase | Completadas | Total | Estado |
| --- | --- | --- | --- |
| Fase 1 — Solicitud | 3 | 3 | completado |
| Fase 2 — Retirada de acceso | 3 | 3 | completado |
| Fase 3 — Correcciones de Opus | 1 | 1 | completado |
| Fase 4 — Segunda revisión de Opus | 1 | 1 | completado |

## Fase 1 — Solicitud

### T-01 — Reducir permisos

- **Estado**: completado

**Criterios de aceptación**

- [x] Solicitar y validar los permisos mínimos para YouTube y admitir la concesión previa de cuatro permisos.
- **Archivos**: `config/social.php`, `app/Connectors/Google/GoogleConnector.php`, `app/Connectors/Google/Analytics.php`, `tests/Feature/Connectors/Google/GoogleOAuthTest.php`, `tests/Feature/Connections/YouTubeCommentScopeTest.php`.
- RED: `GoogleOAuthTest` encontró el cuarto permiso en la URL, rechazó el nuevo conjunto, aceptó las tres concesiones incompletas con el permiso antiguo y perdió los permisos cuando Google omitió el campo `scope`. 2026-12-10.
- **Verificación**: `GoogleOAuthTest` y `YouTubeCommentScopeTest` pasaron con 12 pruebas y 46 aserciones. La verificación focal de Google, legal, publicación, primer comentario y buzón pasó con 152 pruebas y 710 aserciones.

### T-02 — Privacidad y condiciones

- **Estado**: completado

**Criterios de aceptación**

- [x] Mostrar las declaraciones de Google y YouTube en ambos idiomas en las dos páginas públicas.
- **Archivos**: `resources/views/legal/privacy.blade.php`, `resources/views/legal/terms.blade.php`, `resources/views/legal/youtube.blade.php`, `tests/Feature/Legal/LegalPagesTest.php`.
- RED: `LegalPagesTest` falló en `/privacy` y `/terms` al buscar el enlace a la sección inglesa. 2026-12-10.
- **Verificación**: la batería focal verificó el acceso público a las dos páginas, el ancla inglesa, los cuatro enlaces y la frase literal de Limited Use en ambas respuestas.

### T-03 — Material de revisión

- **Estado**: completado

**Criterios de aceptación**

- [x] Documentar la solicitud, la demostración y la transición de la cuenta.
- **Archivos**: `docs/guias/google-verificacion.md`, `docs/guias/google-cloud-picker-drive.md`, `docs/README.md`.
- TDD n/a: guía operativa. La portada pública ya incluye la descripción y el enlace a privacidad.
- **Verificación**: `routes/web.php` sirve `Welcome` en la raíz. `resources/js/Pages/Welcome.vue` muestra la descripción en la cabecera y un enlace permanente a `/privacy` en el pie. Los enlaces del índice y de la guía del Picker resuelven al nuevo fichero.

## Verificación anterior de T-01 a T-03

- `php vendor/bin/pint --test` pasó en el repositorio completo.
- `php -d memory_limit=1G vendor/bin/pest --compact` terminó con 5.308 pruebas aprobadas, 21 omitidas y 40.507 aserciones en la ejecución final (353,5 s). La repetición focal confirmó las 152 pruebas y 710 aserciones.
- El compilador de Vue confirmó que ambos enlaces del pie son incondicionales. La comprobación visual adicional con Playwright quedó pendiente porque el entorno impidió iniciar los navegadores (`spawn EPERM`).
- La verificación con una cuenta real y el envío al portal quedan pendientes del titular. El apartado 1 de la guía recoge los requisitos de revocación y retención abiertos.

## Fase 2 — Retirada de acceso

### T-04 — Revocar la concesión en Google

- **Estado**: completado

**Criterios de aceptación**

- [x] POST de formulario antes de retirar credenciales, preferencia por el refresh token, alternativa de acceso e idempotencia para invalid_token. Si falla la red o Google, registrar solo contexto seguro y terminar la desconexión.
- RED: YouTubeRevocationTest, cuatro casos sin petición registrada y dos fallos sin el warning esperado. 2026-12-10.

- **Verificación**: Pest con HTTP simulado comprueba método, destino, formulario, orden de la llamada, ambas credenciales, 400 con invalid_token, fallo de red y otro HTTP 400. Comprueba también el registro sin secretos.

### T-05 — Borrar los datos de YouTube

- **Estado**: completado

**Criterios de aceptación**

- [x] Purgar el histórico de canal/vídeo, buzón, metadatos remotos, competidores y copias derivadas. Conservar publicaciones, archivos propios y destino de programación. Aplicar el mismo borrado al invalidarse la concesión de la cadena vigente.
- RED: YouTubeRevocationTest, el snapshot seguía en account_snapshots tras la desconexión y tras invalid_grant en el scheduler. El control de error transitorio ya pasaba. 2026-12-10.

- RED: Los tres estados de cuentas antiguas fuera de la caducidad normal conservaron su snapshot. Una respuesta de Analytics recibida después de desconectar volvió a crear datos. 2026-12-10.
- RED: La observación de un objetivo de marca conservaba el valor 25. Una URL de publicación manual se quedó a null en la primera implementación. 2026-12-10.
- RED: InboxProvidersTest detectó en la primera suite completa que guardar una respuesta reutilizable del usuario fallaba por una variable de cuenta inexistente. Se recuperó la escritura original en saveReply. 2026-12-10.
- **Verificación**: Pest comprueba desconexión y refresco reales del servicio con Http::fake, conservación del post y medio, borrado de copias mixtas y reautorización al mismo destino. El barrido se ejecuta sin usuario autenticado.

### T-06 — Declaraciones públicas y retención

- **Estado**: completado

**Criterios de aceptación**

- [x] Explicar en español e inglés los plazos, el efecto de un fallo remoto y el contenido propio que se conserva. Documentar la política III.E.4 y sus pendientes operativos.

- RED: LegalPagesTest falló en /privacy y /terms al buscar la declaración de solicitud inmediata de revocación. 2026-12-10.
- **Verificación**: Pest renderiza ambas páginas en los dos idiomas. Contraste manual con III.D.1 y III.E.4 de las Developer Policies de YouTube.

## Verificación local de la retirada de acceso

- La ejecución focal de Google, OAuth de TikTok, conexiones, refresco, informes, páginas legales, competidores, snapshots y buzón pasó con 332 pruebas y 3.162 aserciones. Incluye los dos recorridos de respuestas guardadas que fallaron en la primera suite completa.
- Comando focal ejecutado desde la raíz del repositorio:

~~~powershell
php -d memory_limit=1G vendor/bin/pest --compact tests/Feature/Connectors/Google tests/Feature/Connectors/TikTok/TikTokOAuthTest.php tests/Feature/Connections tests/Feature/Jobs/RefreshTokensTest.php tests/Feature/Reports tests/Feature/Legal tests/Feature/Competitors tests/Feature/Snapshots tests/Feature/Inbox
~~~

- Comprobación final de formato: `php vendor/bin/pint --test` pasó en todo el repositorio.
- Suite final: `php -d memory_limit=1G vendor/bin/pest --compact` terminó con 5.323 pruebas aprobadas, 21 omitidas y 40.614 aserciones en 378,522 segundos.
- Validación del ledger con el script solicitado: 0 incoherencias y 0 avisos.
- Las pruebas usan la base de datos de tests, ficheros de prueba y HTTP simulado. La ejecución con el canal de demostración y la comprobación de retención de respaldos corresponden al entorno de destino.

## Revisión anterior

| Revisión | Resultado |
|---|---|
| Codex, conformidad | Comprobó la evidencia de TDD, la descripción de los usos de los tokens y el recorrido del vídeo cuando hay restricciones de visibilidad. Segundo pase sin hallazgos pendientes. |
| Codex, corrección | Comprobó la actualización del guion, la comunicación de estadísticas a los destinatarios de informes y el reproductor de YouTube incrustado. Segundo pase sin hallazgos pendientes. |
| Claude Opus | La segunda revisión dio por resueltos D1–D12 de T-07. N1–N4 y la nota C se recogen en T-08. |

## Fase 3 — Correcciones de Opus

### T-07 — Purga proporcional y revocación por canal

- **Estado**: completado

**Criterios de aceptación**

- [x] D1 y proporcionalidad. Borrar las copias con procedencia coincidente y las anteriores según marca y fecha. Renderizar Informes después. Conservar los objetivos agregados.
- [x] D2 a D4. Renovar 201 cuentas una vez, reservar la revocación remota a la última marca, avisar del alcance en la confirmación y ejecutar el HTTP fuera de la transacción también en TikTok.
- [x] D5 a D7. Fallar destinos en vuelo, reconciliar antes de reintentar y registrar la purga, los descartes y el invalid_grant.
- [x] D8 a D12. Alinear política y guía, distinguir el error de caché, usar etiqueta local, retirar el indicador antiguo de competidores y mantener youtube.readonly con su referencia.
- RED: YouTubeRevocationTest renderizó un informe en lugar de cero tras ambos disparadores. El objetivo agregado quedó a null en lugar de 25 y un informe anterior cambió a revoked. ReportsTest y FullExportTest obtuvieron null en lugar de la lista de fuentes. La prueba de selección por fuente encontró la columna ausente. 2026-12-10.
- RED: RefreshTokensTest alcanzó por tercera vez la consulta de página con 201 cuentas. TikTokOAuthTest midió nivel de transacción 2 frente al nivel inicial 1. 2026-12-10.
- RED: YouTubeRevocationTest observó una petición a Google con el canal compartido y la propiedad de marcas ausente. confirm-consumers.test.mjs recibió solo el aviso genérico de credenciales para YouTube. 2026-12-10.
- RED: Los dos destinos en vuelo siguieron publicando o procesando. La escritura autorizada en requiere_reconexion devolvió null en vez de 12 y faltaron los notice de purga e invalid_grant. 2026-12-10.
- RED: YouTubePublishTest recibió PermanentPublishException al devolver false la caché. El nombre purgado era YouTube y sobrevivió un competidor anterior a la migración. LegalPagesTest no encontró el plazo de 14 días en las dos páginas. 2026-12-10.
- TDD n/a: documentación del titular, cita de Google y conservación del permiso existente.

- RED: La prueba de objetivos encontró que el objetivo de caducidad había perdido su lectura. En el reintento real, el vídeo con la etiqueta original se recuperó, pero una búsqueda con HTTP 503 o paginación incompleta llegó a iniciar otra subida (dos pruebas rojas). El sondeo tardío intentó pasar de fallida a fallida. 2026-12-10.

- RED: La fila de YouTube activa renderizó solo Desconectar. Al renovar el acceso se perdió el inicio de la ventana histórica, un PDF seguía visible durante el render tras desconectar y una consulta fallida del estado del vídeo encontrado abrió otra subida. 2026-12-10.
- RED: La serialización de informes y ZIP exponía los identificadores internos de procedencia. 2026-12-10.
- RED: En el fallo de disco, el job de limpieza se enviaba a la cola por defecto y el worker de informes esperaba reports. 2026-12-10.
- RED: Un rollback restauró la fila del informe pero faltaba reports/rollback.csv. La eliminación física se ejecuta al confirmar la transacción. 2026-12-10.
- RED: La etiqueta de la cuenta exponía la PK 1. Ahora emplea un sufijo del UUID público. 2026-12-10.
- RED: Si TikTok rotaba el token durante el HTTP de revocación, la desconexión acababa en 500. Las conexiones y desconexiones explícitas se serializan por titular, red e identificador externo. La rotación automática no impide completar la retirada local. 2026-12-10.
- **Verificación**: Pest focal en serie, 442 pruebas aprobadas y 5.912 aserciones. Incluye autorización compartida, renovación de 201 cuentas, ambas rutas de purga, estado del índice, selección de artefactos, retirada durante el render, rollback de ficheros, reintento de limpieza y migraciones. Incluye también las comprobaciones del worker y Studio que fallaron al solapar fixtures.
- **Suite completa**: `php -d memory_limit=1G vendor/bin/pest --compact` terminó con 5.350 pruebas aprobadas, 21 omitidas y 40.756 aserciones en 409,464 s. La última ejecución se hizo en serie sobre el diff final.
- **Pint y ledger**: `php vendor/bin/pint --test` pasó en todo el repositorio. El ledger-lint solicitado devolvió 0 incoherencias y 0 avisos.
- **Frontend**: ESLint y Prettier pasaron en `resources/js/Pages/Brands/Connections.vue`. `npm run typecheck` completó TypeScript, Ziggy y Vue. `npm run test:unit` encontró `spawn EPERM` al lanzar los 117 ficheros. Ejecutados directamente, `confirm-consumers.test.mjs` pasó 19/19 y `form-and-tabs-accessibility.test.mjs` pasó 17/17.
- **Playwright**: `npx playwright test --list` enumeró 967 pruebas en 89 ficheros con `E2E_WORKERS=1` y `E2E_PORT=41857`. Estas opciones evitan el subproceso de selección de puerto que recibió EPERM. Se ejecutó el listado.

Comandos de la verificación final (PowerShell, desde la raíz):

~~~powershell
$focal = @(
    'tests/Feature/Connectors/Google', 'tests/Feature/Connectors/TikTok/TikTokOAuthTest.php',
    'tests/Feature/Connections', 'tests/Feature/Jobs/RefreshTokensTest.php', 'tests/Feature/Reports',
    'tests/Feature/Legal', 'tests/Feature/Competitors', 'tests/Feature/Snapshots', 'tests/Feature/Inbox',
    'tests/Feature/Export', 'tests/Feature/Deploy/DeployQueuesDocTest.php',
    'tests/Feature/Studio/StudioPreviewExportTest.php', 'tests/Feature/Studio/StudioImageJobsTest.php'
)
php -d memory_limit=1G vendor/bin/pest --compact @focal
php -d memory_limit=1G vendor/bin/pest --compact
php vendor/bin/pint --test
./node_modules/.bin/eslint.cmd resources/js/Pages/Brands/Connections.vue
./node_modules/.bin/prettier.cmd --check resources/js/Pages/Brands/Connections.vue
npm.cmd run typecheck
npm.cmd run test:unit
node tests/frontend/confirm-consumers.test.mjs
node tests/frontend/form-and-tabs-accessibility.test.mjs
$env:E2E_WORKERS = '1'
$env:E2E_PORT = '41857'
npx.cmd playwright test --list
~~~

## Fase 4 — Segunda revisión de Opus

### T-08 — Ventana histórica, exportación y carreras de desconexión

- **Estado**: completado

**Criterios de aceptación**

- [x] N1. Retirar las copias sin fuentes desde el primer vínculo del canal con la marca y explicarlo en ambos idiomas.
- [x] N2. Validar las fuentes iniciales del ZIP y comunicar al titular una cancelación por retirada o cambio de generación.
- [x] N3. Reconciliar un destino programado antes de subir tras una purga y reconexión.
- [x] N4. Evitar el aviso de reconexión provocado por una desconexión en curso.
- [x] C. Documentar la repercusión para otro usuario que autorizó la misma cuenta de Google.
- RED: N1, `YouTubeRevocationTest` encontró el informe generado entre la creación de la cuenta y su reautorización. `LegalPagesTest` no encontró el texto del primer vínculo en privacidad ni en condiciones. 2026-12-10.
- RED: N2, `FullExportTest` obtuvo un ZIP no descargable al añadir una cuenta y un error nulo al retirar una fuente o cambiar su generación. `YouTubeRevocationTest` también obtuvo error nulo al cancelar desde la purga. 2026-12-10.
- RED: N3, `YouTubePublishTest` obtuvo progreso nulo para ambos destinos programados, con reconciliación pendiente o con referencia externa. 2026-12-10.
- RED: N4, `YouTubeRevocationTest` observó un aviso ReconnectRequired en cada intercalado durante la revocación HTTP, tanto desde el refresco como desde la publicación. 2026-12-10.
- TDD n/a: nota operativa C en la guía del titular.
- RED: N2, `FullExportTest` leyó del ZIP el UUID del canal vinculado durante la generación. Al desconectarlo, el archivo seguía descargable. 2026-12-10.
- RED: N4, `YouTubeRevocationTest` encontró el aviso en la base de datos tras desconectar un canal ya purgado por invalid_grant. El aviso sobrevivía si el worker lo entregaba antes y reaparecía si lo entregaba después. 2026-12-10.
- **Verificación**: los 11 casos iniciales pasaron con 76 aserciones. La prueba adicional del contenido y retirada del ZIP pasó con 156 aserciones. Los dos órdenes de entrega del aviso, los dos caminos de reconexión y los controles de preferencias y cola pasaron con 6 pruebas y 83 aserciones.
- Pest focal sobre el diff final: 434 pruebas aprobadas y 6.119 aserciones. Comando reproducible desde la raíz:

~~~powershell
php -d memory_limit=1G vendor/bin/pest --compact tests/Feature/Connectors/Google tests/Feature/Connectors/TikTok/TikTokOAuthTest.php tests/Feature/Connectors/SocialAccountTest.php tests/Feature/Connections tests/Feature/Jobs/RefreshTokensTest.php tests/Feature/Reports tests/Feature/Legal tests/Feature/Competitors tests/Feature/Snapshots tests/Feature/Inbox tests/Feature/Export tests/Feature/Notifications/NotificationPreferencesTest.php
~~~

- **Suite completa**: `php -d memory_limit=1G vendor/bin/pest --compact` terminó con 5.363 pruebas aprobadas, 21 omitidas y 40.962 aserciones en 410,268 s.
- **Formato y ledger**: `php vendor/bin/pint --test` pasó en todo el repositorio. El script ledger-lint indicado por el titular devolvió 0 incoherencias y 0 avisos.

Cierre (2026-12-10, orquestador): dos pasadas de revisión adversarial con Opus 5.5 sin bloqueantes pendientes. Chromium tras D1–D12: `npm run test:unit` 1096/1096 y 58/58 E2E (brand-reporting, report-builder, report-preview-brand, bluesky, mastodon-telegram, linkedin-pinterest, inbox-triage, audit-hardening-close) en desktop, mobile y mobile-360. Pest completo tras N1–N4: 5.363 aprobadas, 21 omitidas. Rotación de respaldos ajustada a un máximo de 14 días (`deploy/backup/backup.sh`, test en `DeployScriptTest`).
