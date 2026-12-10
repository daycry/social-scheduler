---
verificacion: obligatoria
---

# Retención de datos de YouTube y navegador del Estudio

> Ledger canónico de la retención de YouTube y de la comprobación de Chromium en Hestia.

## Resumen de progreso

| Fase | Completadas | Total | Estado |
| --- | --- | --- | --- |
| Fase 1 — Retención y operativa | 3 | 3 | completado |

## Fase 1 — Retención y operativa

### T-01 — Registro, barrido y purga

- **Estado**: completado

**Criterios de aceptación**

- [x] Registrar la verificación por recurso, refrescar por lotes y eliminar al vencer. Mantener el aislamiento de cuenta, red y consentimiento.
- RED: YouTubeRetentionTest falló en los siete casos porque el comando youtube:enforce-retention no existía. 2026-12-10.
- RED: YouTubeRetentionTest retuvo el ID del canal sin verificar, trató una respuesta incompleta como retirada y conservó un comentario tras el 404 de un lote. La recogida simultánea de Analytics volvió a crear un snapshot del vídeo eliminado. 2026-12-10.
- RED: YouTubeRetentionTest también encontró un mensaje remoto y una referencia antigua en el progreso de reconciliación. El perfil público sin cuenta de origen seguía presente a los 30 días. 2026-12-10.
- RED: Una excepción del despachador abortó el comando antes de caducar los restantes recursos. El nuevo recorrido devuelve salida de error tras completar el borrado local. 2026-12-10.
- RED: La prueba de reversión encontró un índice de verificación con el mismo prefijo que la FK implícita de competidores. Esa tabla se consulta por el índice existente de la cuenta. 2026-12-10.
- **Verificación**: `php -d memory_limit=1G vendor/bin/pest --compact tests/Feature/Connectors/Google/YouTubeRetentionTest.php tests/Feature/Connectors/Google/YouTubeRevocationTest.php`. HTTP simulado, avance del reloj, desconexión durante una consulta y migración de ida y vuelta sobre SQLite.
- RED: Un destino con un diagnóstico aislado y sin ID remoto perdió el mensaje el día 25 y su informe al caducar. Las dos aserciones fallaron antes de corregir las rutas de verificación y caducidad. 2026-12-10.
- RED: Un error remoto del primer comentario conservó la fecha del día anterior en YouTubeRetentionTest. 2026-12-10.
- RED: Revisión Opus, 2026-12-10. Pest focal registró 22 aserciones fallidas y una excepción de cuenta sin capturar. La migración conservó la fecha de hace 90 días, el canal quedó con prefijo unverified tras un refresco correcto y el snapshot seguía presente el día 29. Desaparecieron informes en la limpieza de diagnósticos y competidores. Los tres estados de publicación entraron en la cola y seis escrituras dejaron la fecha a null. El comentario perdió su ID de vídeo, ambos límites de cuota descartaron el job, el cron seguía a las 00:05 y health devolvió 0 tras 26 h y un segundo.
- RED: Segunda revisión, 2026-12-10, YouTubeRetentionTest. `YouTube competitor expiry` perdió el PDF generado con KPIs de canal y competidores de Instagram. Los cuatro casos de `comment removal expires` perdieron el CSV. Ambos casos de `video removal withdraws` borraron el PDF de KPIs y dejaron vacía la tabla de informes.
- RED: El scheduler iniciado 12 días después de migrar devolvió 1 en `app:health` antes de su primera pasada. `a pending quota retry` encoló dos trabajos para el mismo lote. `publishing diagnostics expire` dejó vacía la tabla de avisos y borró una notificación local pendiente de lectura. 2026-12-10.
- RED: Un PDF histórico de destacados sobrevivió al borrado del vídeo por la comparación de objetos JSON en SQLite. El caso del destino con solo un diagnóstico y un comentario de tercero cambió el ZIP de `ready` a `expired`. 2026-12-10.
- RED: MySQL 8.4.3, instalación vacía aislada. migrate:fresh falló en 2026_12_10_160000 con SQLSTATE 42S22 / 1054 al consultar competitors.network.
- **Archivos**: `YouTubeRetentionService.php`, `VerifyYouTubeResources.php`, `YouTubeDataService.php`, migración `2026_12_10_180000`, escritores de publicación, métricas, competidores y buzón, y `routes/console.php`.

### T-02 — Política y guía

- **Estado**: completado

**Criterios de aceptación**

- [x] Publicar en ES y EN el tratamiento del histórico autorizado, del buzón y de terceros. Describir plazos y ejecución en la guía.
- RED: En la revisión, /privacy y /terms fallaron al exigir que la pérdida de autorización se describiera independientemente de la cuota en ES y EN. 2026-12-10.
- RED: LegalPagesTest falló en /privacy y /terms al buscar el plazo de verificación del vídeo. 2026-12-10.
- **Verificación**: `php vendor/bin/pest --compact tests/Feature/Legal/LegalPagesTest.php` comprueba el texto español e inglés en las dos páginas públicas.
- **Archivos**: `resources/views/legal/youtube.blade.php`, `docs/guias/google-verificacion.md` y `tests/Feature/Legal/LegalPagesTest.php`.

### T-03 — Chromium antes de mantenimiento

- **Estado**: completado

**Criterios de aceptación**

- [x] Instalar Chromium y comprobar el lanzamiento antes del mantenimiento. Incluir el paso en el ensayo en seco y documentarlo.
- RED: DeployScriptTest no encontró el paso chromium en el plan previo a artisan down. 2026-12-10.
- **Verificación**: `php vendor/bin/pest --compact tests/Feature/Deploy/DeployScriptTest.php` revisa el plan y prueba el fallo previo al mantenimiento en el ensayo con binarios simulados cuando dispone de Bash. `bash -n deploy/hestia/deploy.sh`.
- RED: DeployScriptTest no encontró una descarga acotada con timeout ni la sonda configurable. 2026-12-10.
- **Archivos**: `deploy/hestia/deploy.sh`, `deploy/hestia/README.md` y `tests/Feature/Deploy/DeployScriptTest.php`.

## Correcciones de la revisión de Opus

- **B1 y m1.** Dos actualizaciones por tabla asignan la fecha de obtención y elevan las fechas nulas o antiguas al inicio UTC del día de hace 25 días. El primer despacho registra su hora en `first_sweep_at` para dar cinco días completos a la verificación inicial. El primer barrido despacha los recursos antiguos y, una vez pasada la gracia, el vencimiento ordinario se aplica el día natural 29. Un refresco OAuth correcto acredita el consentimiento con `last_refreshed_at`. La caducidad del nombre y del alias conserva el identificador, la cuenta activa y sus publicaciones. Una respuesta completa de `channels.list` que excluye el canal sí desencadena la purga de la conexión.
- **B2 y m2b.** El bloque de competidores registra su red de origen. Hoy usa Instagram, por lo que vencer competidores de YouTube conserva los informes. Los ZIP se conservan. Los diagnósticos, los avisos y la actualización de metadatos conservan las copias. El borrado de un vídeo, comentario o canal retira las copias afectadas. Una respuesta de comentario que omite el ID del vídeo conserva la asociación anterior.
- **M1, M2 y m6.** El barrido y el worker excluyen los destinos programados y en curso. Las escrituras de referencias, progreso y errores de YouTube registran su hora. El barrido local y el despacho se ejecutan juntos a las 08:15 UTC. Cada lectura reserva una unidad de su presupuesto diario propio (`YOUTUBE_RETENTION_DAILY_UNITS`, 300 por defecto) además de los límites existentes. El worker libera el job hasta el reinicio del contador del Pacífico cuando se agota la cuota.
- **M3, m2 y m7.** El cron ejecuta el comando en segundo plano con un bloqueo de solapamiento de 120 minutos. Un fallo de cuenta queda en el log, incrementa el contador de fallos y permite seguir con la siguiente. La hora del último barrido completo se actualiza únicamente tras una pasada sin errores. `app:health` falla al superar 26 horas y cuenta desde el primer despacho mientras espera la primera pasada completa. La consulta de canales usa la PK y se ha retirado el índice redundante de cuentas. Se reutilizan las claves obtenidas en cada lote de vídeos, comentarios y competidores.
- La prueba de `channels.list` con una lista completa que contiene otro canal ya pasaba sobre el diff de partida. Es una prueba de caracterización de la purga, no un fallo nuevo.
- **Migraciones históricas.** El repositorio contiene migraciones fechadas del 15 al 24 de diciembre. El esquema anterior al día 20 solo admitía competidores de Instagram. Para que la migración ya aplicada de las 16:00 ejecute su filtro en instalaciones nuevas, `2026_12_10_155900` añade provisionalmente la columna con ese valor y `2026_12_10_160100` la retira antes de la migración multirred del día 20. Si la tabla ya tiene las columnas definitivas `network` y `external_id`, ambas operaciones son inocuas. Las migraciones históricas conservan sus nombres y contenido.
- **m3, m4 y m5.** La guía y el formulario inglés identifican los tres métodos de verificación. La política ES/EN distingue la pérdida de autorización de la falta de cuota. La sonda de Chromium usa `STUDIO_CHROMIUM_PATH` del entorno de la aplicación, comprueba los binarios y limita la descarga a 300 segundos. La guía de Hestia describe cómo conservar ambas revisiones del navegador al limpiar la caché. Los nombres y aserciones de las pruebas describen las condiciones observadas.

## Verificación local de la revisión

- `php artisan migrate:fresh --env=testing --force` completó la cadena entera en SQLite y MySQL 8.4.3, en bases aisladas bajo el directorio temporal del usuario. En el esquema MySQL multirred se probó también `up/down` de las dos migraciones de compatibilidad y `down/up` del relleno con un competidor de hace 90 días. Conservó el registro y su ID externo y aplicó el suelo del día 25. Nueve casos funcionales de retención sobre MySQL pasaron con 44 aserciones.
- Windows denegó el arranque de Git Bash con `CreateFileMapping / Win32 error 5` antes de ejecutar `bash -n`. Tree-sitter analizó el script Bash completo sin errores. La sonda Node 22 extraída del script abrió y cerró un navegador simulado con una ruta entrecomillada con espacios en el `.env` y con la configuración predeterminada. El lanzamiento del Chromium local 1255 devolvió `spawn EPERM` en este entorno. La comprobación real en Hestia queda para el despliegue autorizado.
- Una primera ejecución simultánea de Pest focal y completo produjo colisiones en los discos compartidos de `Storage::fake()`. La verificación final se ejecutó en serie. Pest focal pasó con 676 pruebas aprobadas, 7 omitidas y 7.303 aserciones. Pint pasó en todo el repositorio y `schedule:list` confirmó `15 8 * * *`.

~~~powershell
$focal = @(
    'tests/Feature/Connectors/Google', 'tests/Feature/Connections', 'tests/Feature/Jobs/RefreshTokensTest.php',
    'tests/Feature/Legal', 'tests/Feature/Deploy', 'tests/Feature/Competitors', 'tests/Feature/Inbox',
    'tests/Feature/Snapshots', 'tests/Feature/Reports', 'tests/Feature/Export', 'tests/Feature/Infra',
    'tests/Feature/FirstComment'
)
php -d memory_limit=1G vendor/bin/pest --compact @focal
php -d memory_limit=1G vendor/bin/pest --compact
~~~

- Suite completa en serie con PHP 8.3.33 y límite de 1 GiB. Pest registró **5.401 aprobadas, 21 omitidas, 41.186 aserciones y cero fallos** en 373,330 s.
- El validador solicitado `ledger-lint.py` devolvió **0 incoherencias y 0 avisos**. T-01, T-02 y T-03 siguen en `en-revision`.

## Segunda revisión de Opus · 2026-12-10

T-01, T-02 y T-03 siguen en `en-revision`. El RED de las regresiones figura en T-01. Para T-02, la fila «Copias» y la guía de operación reflejan la procedencia que usan los generadores de informes y del ZIP. TDD n/a para el cambio de prosa.

- N1 y N2. Se generaron PDF y CSV con datos del canal. El PDF mixto de KPIs y competidores de Instagram sobrevivió. En los días 25 y 29 se conservaron los KPIs de cuenta y el informe que destacaba otro vídeo, y se retiró el CSV con el vídeo borrado. Se comprobó la retirada del ZIP para comentarios propios y su conservación para comentarios de terceros por ausencia y por vencimiento.
- N3 y N4. Tras esperar doce días entre la migración y el scheduler, la salud indicó éxito y los recursos antiguos dispusieron de cinco días completos. En la cola de base de datos un trabajo liberado mantuvo el bloqueo para el mismo conjunto de IDs reordenado. Cambiar de cuenta, generación, recurso o lote permitió el despacho. Tras 24 horas pudo despacharse de nuevo.
- Diagnósticos. El aviso de fallo con metadatos de perfil caducó. Los avisos que solo contenían texto y referencias locales siguieron disponibles.
- **Verificación focal**. El comando con los directorios indicados arriba produjo 685 pruebas aprobadas, 7 omitidas y 7.394 aserciones. `php vendor/bin/pint --test` pasó en todo el repositorio.
- **Verificación completa**. `php -d memory_limit=1G vendor/bin/pest --compact` terminó con 5.410 aprobadas, 21 omitidas, 41.277 aserciones y cero fallos en 376,342 s. `ledger-lint.py` devolvió 0 incoherencias y 0 avisos.

Cierre (2026-12-10, orquestador): dos pasadas de revisión adversarial con Opus 5.5 (B1–B2, M1–M3, N1–N4 y menores corregidos). Pest completo 5.410 aprobadas, 21 omitidas. `bash -n` y `--dry-run` de `deploy.sh` correctos (paso `chromium` antes de `down`); 17/17 tests de despliegue en bash.
