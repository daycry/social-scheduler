---
generacion:
  inicio: 2026-12-04T00:00:00Z
  fin: 2026-12-04T00:00:00Z
  fuente: estimado        # no medido con usage-meter
  tokens_reales: { entrada: 0, salida: 0, cache_creacion: 0, cache_lectura: 0 }
  eur: null
  horas_ia: 0.00
  duracion: 0m
  ratio_usado: 300000     # default no calibrado
verificacion: obligatoria   # cada T-XX lleva `- **Verificación**:`; lo exige ledger-lint
---

# Checklist de Tareas — Auditoría 2026-12: refactor, procesos y Estudio

| | |
|---|---|
| **Estado** | cancelado |
| **Fecha** | 2026-12-04 |
| **Plan** | [`improvement-plan.md`](./improvement-plan.md) |
| **Spec** | [`spec.md`](./spec.md) |
| **Auditoría** | [`audit.md`](./audit.md) |

> **Plan cerrado el 2026-12-22.** No se ejecuta como estaba escrito: lo sustituye la [auditoría completa](../2026-12-21-auditoria-completa/tasks.md). Cada tarea lleva su **Resultado**: 48 hechas, 13 en parte, 25 aplazadas y 2 descartadas, más T-10, que ya estaba completada. Las casillas de los criterios quedan como estaban: no se han comprobado una a una.

> **⚠️ Ledger canónico de progreso.** Este fichero es la **fuente única de verdad** del avance del plan. **Cualquier** implementador —el agente `implementer`, el chat principal, o un orquestador SDD externo— **debe** marcar aquí cada tarea (checkbox + estado) al completarla y actualizar el resumen. Los ledgers propios de otras herramientas son **espejo**, no fuente.

> Las horas son **base** (sin el +20 % de contingencia). Tokens a ≈ 40,5k por hora base; horas IA = tokens / 300.000 (no calibrado). El campo **Origen** remite al hallazgo de [`audit.md`](./audit.md).

> **Restricciones para todas las tareas:** código limpio, sin alias, shims ni compatibilidad hacia atrás (se borra lo viejo y se actualizan los usos); Estudio y parte social comparten componentes y patrones; editor web, API y MCP comparten validadores y servicios; TDD con test rojo observado antes del código y, en los refactors, caracterización en verde antes de mover nada; la CI completa queda en verde en cada PR; 56 tests de `tests/frontend` leen ficheros fuente, así que mover código exige actualizar sus rutas en el mismo PR.

> **Olas.** A: fases 1-2 (imprescindible). B: fases 3-5. C: fases 6-9 (Estudio). D: fases 10-11. E: fases 12-14. Cada ola se aprueba por separado (decisión D1 de la spec).

## Resumen de progreso

| Fase | Completadas | Total | Progreso | H. humanas (est) | H. IA (est) | Tokens (est) |
|------|------------|-------|----------|------------------|-------------|--------------|
| Fase 1 — Red de seguridad | 0 | 8 | 0% | 24.5h | 3.31h | 992k |
| Fase 2 — Disco y ciclo de vida del Estudio | 1 | 6 | 17% | 28h | 3.78h | 1134k |
| Fase 3 — Fiabilidad de la publicación | 0 | 7 | 0% | 35h | 4.73h | 1418k |
| Fase 4 — WhatsApp como red de publicación manual | 0 | 3 | 0% | 14h | 1.89h | 567k |
| Fase 5 — CI y verificación más rápidas | 0 | 8 | 0% | 32.5h | 4.39h | 1316k |
| Fase 6 — Contrato único del documento | 0 | 7 | 0% | 33.5h | 4.52h | 1357k |
| Fase 7 — Plantillas | 0 | 7 | 0% | 60h | 8.10h | 2430k |
| Fase 8 — Editor: precisión y biblioteca | 0 | 6 | 0% | 36h | 4.86h | 1458k |
| Fase 9 — Creación en lote | 0 | 4 | 0% | 30h | 4.05h | 1215k |
| Fase 10 — Render eficiente | 0 | 4 | 0% | 25h | 3.38h | 1013k |
| Fase 11 — API y MCP del Estudio | 0 | 5 | 0% | 32h | 4.32h | 1296k |
| Fase 12 — Frontend: una sola aplicación | 0 | 11 | 0% | 83h | 11.21h | 3362k |
| Fase 13 — Backend: duplicación y contratos | 0 | 6 | 0% | 53h | 7.16h | 2147k |
| Fase 14 — Estructura, operación y cierre | 0 | 7 | 0% | 25h | 3.38h | 1013k |
| **TOTAL** | **0** | **89** | **0%** | **511.5h** | **69.05h** | **20716k** |

## Fase 1 — Red de seguridad

**Estado**: cancelado · **Ola**: A · **Estimado**: 24.5h · **Real**: — · **Tokens est.**: 992k

> Arreglar los fallos reales y recuperar las señales que hoy no avisan.

### T-01 — E2E nocturno en verde y con aviso

- **Descripción**: El nocturno lleva 5 de 5 noches en rojo. Corregir las dos regresiones del corte a UUID, separar los specs que exigen cgroup, descargar el modelo de fondos con caché y avisar cuando falle.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-04](../2026-12-21-auditoria-completa/tasks.md): nocturno en verde (ejecución 51004008377) y aviso si falla.
- **Clase**: corrección (test RED que reproduce el fallo antes del arreglo)
- **Origen**: PR-01, PR-08
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.20h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: ci
- **Archivos**: `.github/workflows/nightly.yml`, `.github/workflows/ci-failure-notify.yml`, `tests/e2e/pages.spec.ts`, `tests/e2e/studio-native-export.spec.ts`, `tests/e2e/studio-av-composite.spec.ts`, `playwright.config.ts`
- **Cubre (tests)**: La propia suite E2E en el runner hospedado.
- **Verificación**: Tres ejecuciones nocturnas seguidas en verde (`gh run list --workflow nightly.yml`).

**Criterios de aceptación**
- [ ] `pages.spec.ts:404` y `:430` pasan con UUID.
- [ ] Los specs `@native-av` se excluyen en runners sin cgroup y se listan como omitidos, no como fallos.
- [ ] Un nocturno en rojo abre una issue «Nocturno en rojo» y se cierra sola al volver a verde.
- [ ] El job e2e reutiliza la caché de apt, de Chromium y del modelo.

**Subtareas**
- [ ] Reproducir en local los dos fallos de UUID y corregirlos
- [ ] Etiquetar y excluir `@native-av`; `--download-model` con caché
- [ ] Añadir `Nightly E2E` al aviso de fallos

### T-02 — CI en la versión de PHP de producción

- **Descripción**: La CI prueba 8.4 y producción corre 8.5. Pasar todos los jobs a 8.5 y renovar la clave de caché de Composer.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-04](../2026-12-21-auditoria-completa/tasks.md): CI en PHP 8.5.
- **Clase**: proceso (sin código de aplicación)
- **Origen**: PR-04
- **Tiempo humano**: est. 1.5h · real —
- **Tiempo IA (ejec.)**: est. 0.20h · real —
- **Supervisión**: est. 0.05h (≈25 % IA) · real —
- **Previsión IA**: 61k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: ci
- **Archivos**: `.github/workflows/ci.yml`, `.github/workflows/nightly.yml`, `composer.json`
- **Cubre (tests)**: Suite completa en 8.5.
- **Verificación**: Ejecución de CI en verde con `php -v` 8.5 en el log.

**Criterios de aceptación**
- [ ] Todos los jobs usan `php-version: '8.5'`.
- [ ] La clave de caché incluye la versión de PHP.
- [ ] Queda anotada la decisión D7 sobre subir el requisito a `^8.5`.

**Subtareas**
- [ ] Cambiar versión y claves de caché
- [ ] Corregir lo que rompa en 8.5

### T-03 — Nombres de página en documentos con línea de tiempo y escape del PPTX

- **Descripción**: `StudioTimeline::validate` descarta el documento que devuelve el validador espacial, donde se limpian los nombres de página. Un nombre con caracteres de control llega al XML del PPTX.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-13](../2026-12-21-auditoria-completa/tasks.md): nombres de página limpios también con línea de tiempo.
- **Clase**: corrección (test RED que reproduce el fallo antes del arreglo)
- **Origen**: SB-07
- **Tiempo humano**: est. 1.5h · real —
- **Tiempo IA (ejec.)**: est. 0.20h · real —
- **Supervisión**: est. 0.05h (≈25 % IA) · real —
- **Previsión IA**: 61k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Services/Studio/StudioTimeline.php`, `app/Services/Studio/StudioPptxExporter.php`, `tests/Feature/Studio/StudioTimelineTest.php`
- **Cubre (tests)**: Test nuevo con un documento v2 cuyo nombre de página lleva caracteres de control.
- **Verificación**: `php vendor/bin/pest tests/Feature/Studio` en verde.

**Criterios de aceptación**
- [ ] Un documento v2 guardado por API conserva el nombre de página ya limpio.
- [ ] `esc()` del PPTX usa `ENT_DISALLOWED`.

**Subtareas**
- [ ] Test RED con documento v2
- [ ] Tomar los nombres del validador espacial
- [ ] Endurecer el escape

### T-04 — La publicación manual no vence a las 24 h

- **Descripción**: `PublishRecovery::failExpired` no excluye los destinos manuales: a las 24 h quedan «fallidos» y ya no se pueden marcar como publicados.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-06](../2026-12-21-auditoria-completa/tasks.md): la publicación manual no vence.
- **Clase**: corrección (test RED que reproduce el fallo antes del arreglo)
- **Origen**: BE-01
- **Tiempo humano**: est. 2h · real —
- **Tiempo IA (ejec.)**: est. 0.27h · real —
- **Supervisión**: est. 0.07h (≈25 % IA) · real —
- **Previsión IA**: 81k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Services/PublishRecovery.php`, `app/Services/ManualPublishService.php`, `tests/Feature/Publishing/ManualPublishTest.php`
- **Cubre (tests)**: Test que cruza destino manual y plazo de vencimiento.
- **Verificación**: `php vendor/bin/pest tests/Feature/Publishing` en verde.

**Criterios de aceptación**
- [ ] Un destino manual con más de 24 h sigue «programado» y se puede marcar como publicado.
- [ ] Pasado un plazo propio (configurable, 7 días por defecto) se cierra con un mensaje específico de publicación manual.

**Subtareas**
- [ ] Test RED
- [ ] Filtrar `manual` en `failExpired`
- [ ] Plazo y mensaje propios

### T-05 — Runtime del Estudio en el despliegue y smoke real

- **Descripción**: `deploy.sh` no instala ni comprueba Chromium ni el runtime de Python, y la salud da Chromium por bueno con cualquier carpeta. Ya causó dos averías en producción.
- **Estado**: cancelado
- **Resultado**: Hecha en parte en [T-03](../2026-12-21-auditoria-completa/tasks.md): el despliegue instala el Chromium del Estudio y comprueba que arranca; no dibuja un diseño de prueba.
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Origen**: PR-03, PR-06
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.20h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: operación
- **Archivos**: `deploy/hestia/deploy.sh`, `app/Support/HealthCheck.php`, `tests/Feature/Deploy/DeployScriptTest.php`, `tests/Feature/System/HealthCheckTest.php`
- **Cubre (tests)**: `DeployScriptTest` y test de `playwrightChromium()` con revisión desalineada.
- **Verificación**: Despliegue real: el log de `storage/logs/.deploy/` muestra el render de prueba y `curl /up` en verde.

**Criterios de aceptación**
- [ ] Tras `npm ci`, el despliegue ejecuta `npx playwright install chromium` y `setup-runtime.py --check`.
- [ ] El smoke incluye un render real de una página y `curl -fsS $APP_URL/up`.
- [ ] `app:health` falla si la revisión de Chromium no coincide con `playwright-core/browsers.json`.
- [ ] La salida del despliegue queda en un log fechado.

**Subtareas**
- [ ] Test RED de salud con revisión desalineada
- [ ] Pasos de runtime y smoke en `deploy.sh`
- [ ] Log con `tee`

### T-06 — `audit` fuera del check obligatorio y Dependabot

- **Descripción**: `composer audit` es la primera causa de rojos (7 de 22) y bloquea PR ajenos y el despliegue cuando aparece un aviso nuevo.
- **Estado**: cancelado
- **Resultado**: Descartada en [T-04](../2026-12-21-auditoria-completa/tasks.md): `audit` sigue siendo obligatorio, como pide la constitución.
- **Clase**: proceso (sin código de aplicación)
- **Origen**: PR-05
- **Tiempo humano**: est. 2h · real —
- **Tiempo IA (ejec.)**: est. 0.27h · real —
- **Supervisión**: est. 0.07h (≈25 % IA) · real —
- **Previsión IA**: 81k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: ci
- **Archivos**: `.github/workflows/ci.yml`, `.github/workflows/audit.yml`, `.github/dependabot.yml`
- **Cubre (tests)**: n/a (flujo de CI).
- **Verificación**: Un PR que no toca los lock no ejecuta `audit`; el cron diario abre issue con un aviso simulado.

**Criterios de aceptación**
- [ ] `audit` solo corre en el PR si cambian `composer.lock` o `package-lock.json`.
- [ ] Un cron diario audita `main` y abre o cierra una issue.
- [ ] Dependabot propone actualizaciones de seguridad de composer y npm.

**Subtareas**
- [ ] Filtro por rutas en el job
- [ ] Workflow diario con issue
- [ ] `dependabot.yml`

### T-07 — Reglas de ignore versionadas y ficheros ignorados fuera del índice

- **Descripción**: Las reglas viven en `.git/info/exclude` y no cubren el journal del hook: 24 ficheros sin seguimiento con citas de la conversación. 84 ficheros (49,7 MB) siguen versionados pese a estar ignorados.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-04](../2026-12-21-auditoria-completa/tasks.md): `.gitignore` versionado.
- **Clase**: proceso (sin código de aplicación)
- **Origen**: PR-14, PR-15
- **Tiempo humano**: est. 1.5h · real —
- **Tiempo IA (ejec.)**: est. 0.20h · real —
- **Supervisión**: est. 0.05h (≈25 % IA) · real —
- **Previsión IA**: 61k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: repositorio
- **Archivos**: `.gitignore`, `docs/roadmap/**/testing/**` (solo índice)
- **Cubre (tests)**: n/a.
- **Verificación**: `git status` limpio tras una sesión; `git ls-files -ci --exclude-standard` vacío.

**Criterios de aceptación**
- [ ] El journal, `.cache/` y `screenshoots/` están en `.gitignore`.
- [ ] Los 84 ficheros ignorados salen del índice sin borrarse del disco.

**Subtareas**
- [ ] Mover reglas a `.gitignore`
- [ ] `git rm --cached` de los ignorados

### T-08 — Diagnóstico de errores inesperados

- **Descripción**: 28 capturas registran solo la clase de la excepción y la recuperación de vídeo traga cinco sin log. Un error inesperado acaba 40 minutos después en «se quedó colgada» sin causa.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-06](../2026-12-21-auditoria-completa/tasks.md): los errores inesperados guardan mensaje y traza, sin credenciales.
- **Clase**: corrección (test RED que reproduce el fallo antes del arreglo)
- **Origen**: BE-05, SB-18
- **Tiempo humano**: est. 4h · real —
- **Tiempo IA (ejec.)**: est. 0.54h · real —
- **Supervisión**: est. 0.14h (≈25 % IA) · real —
- **Previsión IA**: 162k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Support/Diagnostics.php`, `app/Jobs/PublishPostTarget.php`, `app/Jobs/RefreshSocialAccount.php`, `app/Jobs/Concerns/GuardsInsightsErrors.php`, `app/Services/Studio/StudioAvRecovery.php`, `app/Services/AutolistService.php`, `app/Services/SeriesService.php`
- **Cubre (tests)**: Tests de `PublishPostTarget` y `StudioAvRecovery` que comprueban el log y el cierre del intento.
- **Verificación**: `php vendor/bin/pest tests/Feature/Publishing tests/Feature/Studio` en verde.

**Criterios de aceptación**
- [ ] Un helper único hace `report()` y registra clase, fichero, línea y mensaje saneado.
- [ ] El intento de publicación se cierra con resultado `unexpected`.
- [ ] Las carreras capturan `UniqueConstraintViolationException`, no `QueryException`.
- [ ] Los aplazamientos de la recuperación de vídeo quedan en el log y en `app:health`.

**Subtareas**
- [ ] Test RED por cada punto de captura
- [ ] Helper y sustitución de usos
- [ ] Contador de aplazamientos en salud

## Fase 2 — Disco y ciclo de vida del Estudio

**Estado**: cancelado · **Ola**: A · **Estimado**: 28h · **Real**: — · **Tokens est.**: 1134k

> Que el uso de disco del VPS deje de crecer con cada exportación y que todo se pueda borrar.

### T-09 — Limpieza de intermedios de vídeo y retención de exportaciones listas

- **Descripción**: Una exportación lista conserva para siempre el fichero local y, en vídeo, PCM, WAV y segmentos. Al aceptar el registro se liberan los intermedios; pasado el plazo se borra el fichero local y la descarga sale de la biblioteca.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-10](../2026-12-21-auditoria-completa/tasks.md): los ficheros de descarga caducan.
- **Clase**: corrección (test RED que reproduce el fallo antes del arreglo)
- **Origen**: SB-01
- **Tiempo humano**: est. 7h · real —
- **Tiempo IA (ejec.)**: est. 0.95h · real —
- **Supervisión**: est. 0.24h (≈25 % IA) · real —
- **Previsión IA**: 284k tok · ⚠️ verificar €
- **Dependencias**: T-08
- **Tipo**: backend
- **Archivos**: `app/Services/Studio/StudioAvAcceptance.php`, `app/Services/Studio/StudioAvCleanup.php`, `app/Models/Studio/DesignExport.php`, `config/retention.php`, `config/studio.php`, `app/Services/Studio/StudioExportFiles.php`
- **Cubre (tests)**: `StudioAvCleanupTest`, `StudioAvRetirementTest` y test nuevo de retención de exportaciones listas.
- **Verificación**: En producción, `du -sh storage/app/private/studio-exports` antes y después de la primera pasada.

**Criterios de aceptación**
- [ ] Al quedar `ready`, un vídeo solo conserva el fichero final.
- [ ] Una exportación lista de más de `studio.export_file_days` (30 por defecto, decisión D2) pierde el fichero local y sigue descargable desde la biblioteca.
- [ ] Una imagen de una sola página no se guarda dos veces.
- [ ] La orden de poda informa de los bytes liberados.

**Subtareas**
- [ ] Test RED de intermedios tras `ready`
- [ ] Liberar leases aceptados
- [ ] Retención y descarga desde la biblioteca

### T-10 — Recursos del Estudio: sin autoadjuntar, desvincular y paginar

El [gestor de Recursos](../2026-12-10-gestor-de-recursos/improvement-plan.md) completó esta tarea. Su [ledger](../2026-12-10-gestor-de-recursos/tasks.md) registra la consulta en T-03, la desvinculación en T-08 y la integración y el cierre en T-09 y T-10.

- **Descripción**: Cada exportación se adjunta como recurso de la marca, no se puede desvincular y la lista completa viaja en cada apertura del editor y en `get_design`.
- **Estado**: completado
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Origen**: SB-02, FE-08
- **Tiempo humano**: est. 7h · real —
- **Tiempo IA (ejec.)**: est. 0.95h · real —
- **Supervisión**: est. 0.24h (≈25 % IA) · real —
- **Previsión IA**: 284k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: full-stack
- **Archivos**: `app/Services/Studio/StudioRenderer.php`, `app/Services/Studio/StudioAvAcceptance.php`, `app/Services/Studio/StudioAssets.php`, `app/Services/Studio/StudioEditor.php`, `routes/studio.php`, `routes/studio-api.php`, `app/Mcp/Tools/AttachDesignAsset.php`, `resources/js/Studio/composables/useEditorLibrary.js`
- **Cubre (tests)**: Tests de `StudioAssets` (desvincular con y sin uso) y E2E del panel de recursos.
- **Verificación**: D3 implementada en la [Fase 4 del gestor](../2026-12-10-gestor-de-recursos/tasks.md#t-10--exportación-explícita-y-carga-acotada-del-estudio). T-03 aporta el cursor y T-08 la retirada por marca. ResourceDiscoveryTest comprueba 409 para el diseño vigente y 200 para el recurso libre en web, API y MCP. StudioApiMcpTest prueba dos archivos de 1.000. StudioBridgeTest, StudioRendererTest y StudioAvRegistrationTest verifican exportaciones e idempotencia. Chromium pasó 320/320 en la repetición del usuario en escritorio, móvil y móvil de 360 px.
- RED: 2026-12-11 · El editor y MCP cargaban la marca completa, la biblioteca recibía kit y los tres caminos de exportación creaban un vínculo automáticamente. Para desvinculación, véase el rojo observado de T-08 en el gestor.

**Criterios de aceptación**
- [x] Las exportaciones ya no crean un recurso de marca (decisión D3).
- [x] Se puede desvincular un recurso que ningún diseño vivo usa, en web, API y MCP.
- [x] El editor recibe solo los recursos que usa el documento y pagina el resto por cursor.
- [x] La biblioteca del Estudio deja de recibir `kit` y `assets`.
- [x] Cerrar la revisión y los E2E de integración en el ledger del gestor.

**Subtareas**
- [x] Test RED de desvincular
- [x] Quitar el autoadjuntado
- [x] Paginación por cursor y props mínimas
- Cierre (2026-12-11, orquestador, gestor de Recursos fase 4): revisión adversarial de Opus 5.5 (cinco mayores y nueve menores corregidos). Chromium 320/320 en desktop, mobile y mobile-360 (todos los studio*.spec.ts salvo studio-captions, que requiere pdftoppm no instalado en local, más brand-resources, brand-identity, media-add-files, composer, target-media, unification y media-import); Node 1.143/1.143; Pest completo 5.526 aprobadas.

### T-11 — Eliminar definitivamente diseños y exportaciones

- **Descripción**: Archivar es el final: un diseño archivado conserva documento, revisiones, exportaciones y miniatura para siempre.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-13](../2026-12-21-auditoria-completa/tasks.md): eliminar para siempre un diseño de la papelera.
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Origen**: SB-12
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.20h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: T-09
- **Tipo**: full-stack
- **Archivos**: `app/Services/Studio/StudioService.php`, `app/Console/Commands/PurgeTrash.php`, `app/Mcp/Tools/ManageTrash.php`, `routes/studio.php`, `routes/studio-api.php`, `resources/js/Pages/Studio/Index.vue`
- **Cubre (tests)**: Test de purga con ficheros en disco falso; E2E de la papelera de diseños.
- **Verificación**: Pest de Studio y de la papelera; E2E `studio-trash`.

**Criterios de aceptación**
- [ ] «Eliminar definitivamente» en web, API y MCP borra diseño, revisiones, exportaciones, ficheros y miniatura.
- [ ] La papelera de diseños se purga a los mismos días que la de publicaciones.
- [ ] Se puede borrar una exportación suelta.

**Subtareas**
- [ ] Test RED de purga
- [ ] Servicio y orden programada
- [ ] Interfaz con confirmación

### T-12 — Carpetas de trabajo propias y limpieza diaria

- **Descripción**: Tras un corte del worker quedan carpetas de render huérfanas. Las miniaturas trabajan dentro de `studio-exports/` usando el id del diseño como si fuera de exportación.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-13](../2026-12-21-auditoria-completa/tasks.md): miniaturas en su carpeta y limpieza tras un corte.
- **Clase**: corrección (test RED que reproduce el fallo antes del arreglo)
- **Origen**: SB-13
- **Tiempo humano**: est. 2h · real —
- **Tiempo IA (ejec.)**: est. 0.27h · real —
- **Supervisión**: est. 0.07h (≈25 % IA) · real —
- **Previsión IA**: 81k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Services/Studio/StudioRenderer.php`, `app/Services/Studio/StudioThumbnails.php`, `scripts/studio/render-input.mjs`, `app/Jobs/Studio/RenderStudioDesign.php`, `routes/console.php`
- **Cubre (tests)**: Test de la orden de limpieza y de `failed()`.
- **Verificación**: Pest de Studio y `npm run test:unit`.

**Criterios de aceptación**
- [ ] El render trabaja en `studio-work/{tipo}/{usuario}/{uuid}`.
- [ ] Una orden diaria borra las carpetas de más de una hora.
- [ ] Un trabajo fallido borra su carpeta.

**Subtareas**
- [ ] Test RED
- [ ] Rutas nuevas aceptadas por `render-input.mjs`
- [ ] Orden de limpieza

### T-13 — Tope de activas, deduplicación y límite de peticiones en exportaciones

- **Descripción**: Un doble clic crea dos exportaciones y un usuario puede encolar renders de 110 s sin límite, en la misma cola que la IA.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-05](../2026-12-21-auditoria-completa/tasks.md): tope común de exportaciones y límite de peticiones.
- **Clase**: corrección (test RED que reproduce el fallo antes del arreglo)
- **Origen**: SB-11
- **Tiempo humano**: est. 2h · real —
- **Tiempo IA (ejec.)**: est. 0.27h · real —
- **Supervisión**: est. 0.07h (≈25 % IA) · real —
- **Previsión IA**: 81k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Services/Studio/StudioRenderer.php`, `app/Services/Studio/StudioBatchExport.php`, `routes/studio.php`, `routes/studio-api.php`
- **Cubre (tests)**: Test de exportación idéntica en curso y de tope superado.
- **Verificación**: Pest de Studio en verde.

**Criterios de aceptación**
- [ ] Una exportación idéntica en curso se reutiliza.
- [ ] El tope de activas se aplica a toda exportación, no solo al lote.
- [ ] Las rutas de render llevan `throttle`.

**Subtareas**
- [ ] Test RED
- [ ] Mover huella y tope a `StudioRenderer::export`

### T-14 — Retención de webhooks y de las tablas que crecen

- **Descripción**: `webhook_events`, `webhook_deliveries` y otras ocho tablas no tienen poda.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-06](../2026-12-21-auditoria-completa/tasks.md): retención de webhooks e instantáneas; comentarios y competidores siguen sin caducar.
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Origen**: BE-09
- **Tiempo humano**: est. 4h · real —
- **Tiempo IA (ejec.)**: est. 0.54h · real —
- **Supervisión**: est. 0.14h (≈25 % IA) · real —
- **Previsión IA**: 162k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Models/WebhookEvent.php`, `app/Models/WebhookDelivery.php`, `config/retention.php`, `app/Support/Retention.php`
- **Cubre (tests)**: Test de poda por tabla.
- **Verificación**: Pest de Retention en verde; `model:prune --pretend` en producción.

**Criterios de aceptación**
- [ ] Entregas y eventos de webhook en estado terminal se podan a los días configurados.
- [ ] Cada tabla sin poda tiene en `config/retention.php` un plazo o la nota «se conserva siempre» con su motivo.

**Subtareas**
- [ ] Decidir plazos por tabla
- [ ] Test RED y `PrunesByAge`

## Fase 3 — Fiabilidad de la publicación

**Estado**: cancelado · **Ola**: B · **Estimado**: 35h · **Real**: — · **Tokens est.**: 1418k

> Menos reconexiones manuales, subidas que no se cortan y reintentos que no duplican.

### T-15 — Renovar el token antes de usarlo

- **Descripción**: Un 401 por token caducado marca la cuenta como «requiere reconexión» aunque el refresh token sea válido.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-06](../2026-12-21-auditoria-completa/tasks.md): un rechazo se renueva una vez antes de pedir la reconexión.
- **Clase**: corrección (test RED que reproduce el fallo antes del arreglo)
- **Origen**: BE-02
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.20h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Connectors/Support/TokenRefresher.php`, `app/Jobs/RefreshSocialAccount.php`, `app/Jobs/PublishPostTarget.php`, `app/Jobs/PollPublishStatus.php`, `app/Services/InboxService.php`
- **Cubre (tests)**: Tests de publicación y de inbox con token caducado y refresh válido.
- **Verificación**: Pest de Connections, Publishing e Inbox.

**Criterios de aceptación**
- [ ] Antes de publicar, sondear o leer, un token que caduca en menos de 2 minutos se renueva con el mismo lock que el refresco programado.
- [ ] Un 401 con refresh token presente se trata como transitorio y encola el refresco.
- [ ] La rotación de refresh tokens no pierde la cadena (`sameChain`).

**Subtareas**
- [ ] Test RED por punto de uso
- [ ] Extraer `ensureFresh` de `RefreshSocialAccount`
- [ ] Tratar el 401 como transitorio

### T-16 — Vídeo de LinkedIn por partes y reanudable

- **Descripción**: El vídeo (hasta 500 MB) se sube entero en un trabajo de 110 s; si no cabe, se reintenta desde cero hasta agotar intentos.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-07](../2026-12-21-auditoria-completa/tasks.md): vídeo de LinkedIn por partes.
- **Clase**: corrección (test RED que reproduce el fallo antes del arreglo)
- **Origen**: BE-03
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.20h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Connectors/LinkedIn/LinkedInPublisher.php`, `tests/Feature/Connectors/LinkedInPublisherTest.php`
- **Cubre (tests)**: Test de subida en varias pasadas con presupuesto agotado.
- **Verificación**: Pest de Connectors; smoke real cuando exista página de empresa.

**Criterios de aceptación**
- [ ] `LinkedInPublisher` implementa `StatusPoller` y guarda el progreso por parte.
- [ ] Una pasada que agota el presupuesto continúa en la siguiente sin repetir partes.

**Subtareas**
- [ ] Test RED
- [ ] Progreso por parte con `UploadPassBudget`

### T-17 — Códigos de error tipados y reintento seguro

- **Descripción**: La lista de errores «ambiguos» solo conoce el 5xx de Meta. Tras un 5xx de otra red, editar el texto puede publicar sin comprobar si ya salió.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-06](../2026-12-21-auditoria-completa/tasks.md): la duda sobre un envío es un dato del destino.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: BE-04
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.20h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Enums/PublishErrorCode.php`, `app/Services/Posts/PostTransitions.php`, `app/Connectors/**/**Client.php`
- **Cubre (tests)**: Tests de `PostTransitions` por red con 5xx y edición posterior.
- **Verificación**: Pest de Publishing y Connectors.

**Criterios de aceptación**
- [ ] Un enum único con `isAmbiguous()` e `isRatePause()` sustituye a las cadenas.
- [ ] Un 5xx de cualquier red conserva `reconcile` tras una edición.
- [ ] No queda ningún código `*_no_disponible` por red.

**Subtareas**
- [ ] Caracterizar el comportamiento actual por red
- [ ] Enum y sustitución
- [ ] Test del caso de Pinterest

### T-18 — Scheduler: publicar primero y series aisladas

- **Descripción**: La poda de media y la recuperación del Estudio corren en primer plano antes de publicar, y una excepción en una serie corta el resto.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-06](../2026-12-21-auditoria-completa/tasks.md): publicar va primero y una serie rota no para las demás.
- **Clase**: corrección (test RED que reproduce el fallo antes del arreglo)
- **Origen**: BE-07
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.10h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `routes/console.php`, `app/Services/SeriesService.php`, `app/Jobs/GenerateSeriesOccurrences.php`
- **Cubre (tests)**: Test de orden del scheduler y de aislamiento por serie.
- **Verificación**: Pest de Console y Series.

**Criterios de aceptación**
- [ ] El latido y `dispatch-due-posts` son las primeras tareas.
- [ ] Las órdenes de mantenimiento usan `runInBackground()`.
- [ ] Cada serie se genera en su propio trabajo.

**Subtareas**
- [ ] Test RED
- [ ] Reordenar y aislar

### T-19 — Mapa único de colas y cola de subidas

- **Descripción**: La cola `poll` mezcla subidas de 85 s con refresco de tokens, webhooks y avisos. Los nombres de cola están en nueve claves, más cuatro del Estudio.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-07](../2026-12-21-auditoria-completa/tasks.md): mapa único de colas.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: BE-06, SB-20
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.20h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `config/queue.php`, `config/studio.php`, `app/Jobs/**`, `app/Notifications/**`, `deploy/systemd/*.service`, `deploy/hestia/README.md`
- **Cubre (tests)**: Test estático: ningún trabajo ni notificación nombra una cola fuera del mapa.
- **Verificación**: Pest de Infra; `app:queue-probe` por cola en producción.

**Criterios de aceptación**
- [ ] Un único mapa de colas en `config/queue.php`, también para el Estudio.
- [ ] La fase de subida de `PollPublishStatus` va a `uploads`.
- [ ] Las notificaciones usan su propia cola.
- [ ] La documentación de workers refleja el mapa.

**Subtareas**
- [ ] Test estático
- [ ] Mapa y sustitución
- [ ] Unidades systemd y cron

### T-20 — Reintentos por cuota sin `failed_jobs`

- **Descripción**: Una cuota 429 agota `$tries`, deja un trabajo fallido y gasta la única alerta de la hora.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-06](../2026-12-21-auditoria-completa/tasks.md): esperar a una red que limita no acaba en trabajos fallidos.
- **Clase**: corrección (test RED que reproduce el fallo antes del arreglo)
- **Origen**: BE-08
- **Tiempo humano**: est. 2h · real —
- **Tiempo IA (ejec.)**: est. 0.27h · real —
- **Supervisión**: est. 0.07h (≈25 % IA) · real —
- **Previsión IA**: 81k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Jobs/Concerns/GuardsInsightsErrors.php`, `app/Jobs/SyncAccountComments.php`, `app/Providers/AppServiceProvider.php`
- **Cubre (tests)**: Test de trabajo liberado más veces que `$tries`.
- **Verificación**: Pest de Jobs.

**Criterios de aceptación**
- [ ] Los trabajos que liberan usan `retryUntil()` y `$maxExceptions`.
- [ ] La alerta de fallos se limita por clase de trabajo.

**Subtareas**
- [ ] Test RED
- [ ] Aplicar a los cuatro trabajos

### T-21 — Estado duradero fuera de la caché

- **Descripción**: La sesión de subida de YouTube y los cupos diarios viven en la caché; el rollback la vacía.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-07](../2026-12-21-auditoria-completa/tasks.md): subidas a medias y cupos fuera de la caché.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: BE-15
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.20h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Connectors/Google/YouTubeResumableUpload.php`, `app/Connectors/Google/YouTubeQuota.php`, `app/Services/AiAssistant.php`, `app/Support/DailyCounter.php`, `deploy/hestia/deploy.sh`
- **Cubre (tests)**: Tests de subida reanudada tras vaciar la caché y de cupo tras vaciarla.
- **Verificación**: Pest de Connectors y Ai.

**Criterios de aceptación**
- [ ] La sesión de YouTube vive en `post_targets.progress` y se borran las cinco llamadas a `forgetSession`.
- [ ] Los cupos diarios van a tabla.
- [ ] El rollback no ejecuta `cache:clear`.

**Subtareas**
- [ ] Test RED
- [ ] Mover sesión y cupos
- [ ] Ajustar rollback

## Fase 4 — WhatsApp como red de publicación manual

**Estado**: cancelado · **Ola**: B · **Estimado**: 14h · **Real**: — · **Tokens est.**: 567k

> Programar publicaciones para un canal de WhatsApp sin usar vías no oficiales.

### T-22 — Comprobación de la vía oficial y prueba de compartir en móvil

- **Descripción**: Confirmar en el changelog de la WhatsApp Business Platform que sigue sin haber API de canales y probar en Android e iOS si la hoja de compartir permite elegir un canal.
- **Estado**: cancelado
- **Resultado**: Aplazada: red nueva: es una iniciativa propia.
- **Clase**: manual (lo ejecuta o decide el usuario)
- **Origen**: F
- **Tiempo humano**: est. 2h · real —
- **Tiempo IA (ejec.)**: est. 0.27h · real —
- **Supervisión**: est. 0.07h (≈25 % IA) · real —
- **Previsión IA**: 81k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: investigación
- **Archivos**: `docs/referencia/whatsapp-canales.md`
- **Cubre (tests)**: n/a.
- **Verificación**: Documento con fecha, enlaces oficiales y resultado de la prueba en dos móviles.

**Criterios de aceptación**
- [ ] Queda escrito si existe o no una API oficial, con enlace y fecha.
- [ ] Queda escrito qué permite la hoja de compartir en Android e iOS.
- [ ] Decisión D4 registrada.

**Subtareas**
- [ ] Revisar documentación oficial
- [ ] Prueba de compartir con texto e imagen

### T-23 — Red WhatsApp solo manual: conexión, tipos y límites

- **Descripción**: Red sin API: se conecta con el nombre y el enlace del canal, sus destinos son siempre manuales y valida texto y media como las demás.
- **Estado**: cancelado
- **Resultado**: Aplazada: red nueva: es una iniciativa propia.
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Origen**: F
- **Tiempo humano**: est. 7h · real —
- **Tiempo IA (ejec.)**: est. 0.95h · real —
- **Supervisión**: est. 0.24h (≈25 % IA) · real —
- **Previsión IA**: 284k tok · ⚠️ verificar €
- **Dependencias**: T-22, T-04
- **Tipo**: full-stack
- **Archivos**: `app/Connectors/Network.php`, `app/Connectors/WhatsApp/WhatsAppConnector.php`, `app/Enums/ContentType.php`, `config/social.php`, `config/media_specs.php`, `resources/js/Pages/Brands/Connections.vue`, `resources/js/Components/Composer/TargetOptions.vue`
- **Cubre (tests)**: Tests de conexión, de destino forzado a manual y de límites; E2E de conexión y composición.
- **Verificación**: Pest de Connections y Posts; E2E `whatsapp`.

**Criterios de aceptación**
- [ ] WhatsApp aparece en Conexiones con `WHATSAPP_ENABLED` y se conecta con nombre y enlace `whatsapp.com/channel/…`, sin secretos.
- [ ] Sus destinos se guardan siempre como manuales y nunca van a la cola de publicación.
- [ ] Tipos: texto, imagen y vídeo, con límites documentados.
- [ ] Sin métricas ni inbox: la red no implementa esos contratos.

**Subtareas**
- [ ] Test RED de destino manual forzado
- [ ] Conector y tipos de contenido
- [ ] Interfaz de conexión y compositor

### T-24 — Aviso con «Compartir» desde el móvil, MCP y guía

- **Descripción**: A la hora programada llega el aviso (también por push). La página manual ofrece «Compartir» con texto y archivo, copiar, descargar y abrir el canal.
- **Estado**: cancelado
- **Resultado**: Aplazada: red nueva: es una iniciativa propia.
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Origen**: F
- **Tiempo humano**: est. 5h · real —
- **Tiempo IA (ejec.)**: est. 0.68h · real —
- **Supervisión**: est. 0.17h (≈25 % IA) · real —
- **Previsión IA**: 203k tok · ⚠️ verificar €
- **Dependencias**: T-23
- **Tipo**: full-stack
- **Archivos**: `resources/js/Pages/Posts/Manual.vue`, `app/Notifications/ManualPublishReminder.php`, `app/Mcp/Tools/ListAccounts.php`, `docs/guias/whatsapp.md`
- **Cubre (tests)**: Test de frontend del botón con y sin `navigator.share`; E2E de la página manual.
- **Verificación**: `npm run test:unit` y E2E; prueba real del usuario en el móvil.

**Criterios de aceptación**
- [ ] «Compartir» usa la hoja del sistema con texto y archivo cuando el navegador lo permite; si no, ofrece copiar, descargar y abrir el canal.
- [ ] El aviso push abre la página manual.
- [ ] `list_accounts` y `create_post` documentan WhatsApp como red manual.

**Subtareas**
- [ ] Test RED del botón
- [ ] Página manual y push
- [ ] Guía y descripción MCP

## Fase 5 — CI y verificación más rápidas

**Estado**: cancelado · **Ola**: B · **Estimado**: 32.5h · **Real**: — · **Tokens est.**: 1316k

> Bajar la CI de un PR de 10 a unos 5 minutos y cubrir todo el código con las comprobaciones.

### T-25 — Pest en paralelo

- **Descripción**: Pest en serie ocupa 407 s. `paratest` ya está instalado; lo bloquean una función global compartida y el estado de los tests de vídeo.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-04](../2026-12-21-auditoria-completa/tasks.md): Pest en paralelo.
- **Clase**: proceso (sin código de aplicación)
- **Origen**: PR-02
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.20h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: ci
- **Archivos**: `tests/Pest.php`, `tests/Support/**`, `tests/Feature/Workflow/ApprovalTest.php`, `tests/Feature/Studio/StudioAv*Test.php`, `.github/workflows/ci.yml`, `composer.json`
- **Cubre (tests)**: La suite completa, en paralelo y en el grupo `serial`.
- **Verificación**: Tres ejecuciones de CI seguidas en verde con el paso de tests por debajo de 150 s.

**Criterios de aceptación**
- [ ] Ninguna función global de test vive en un fichero de test.
- [ ] Los tests con estado compartido están en el grupo `serial`.
- [ ] La CI ejecuta la suite en paralelo y luego el grupo `serial`.
- [x] Pint corre en un job propio.

**Subtareas**
- [ ] Mover funciones globales a `tests/Support`
- [ ] Marcar el grupo `serial`
- [ ] Ajustar la CI y medir

**Notas (2026-12-21)**: Rama `fix/procesos-auditoria`. No hace falta grupo `serial`: cada proceso tiene su carpeta temporal y su entorno, y la suite entera pasa en paralelo (5.583 aprobados, 9 omitidos, PHP 8.3 y 8.5). `wfSig()`, la única función que usaban dos ficheros, está en `tests/Pest.php`. Pint tiene su propio job (`pint`). Pendiente: medir en la CI.

### T-26 — Saltar la suite en PR solo de documentación

- **Descripción**: Un PR de un fichero de documentación paga 20 minutos de CI.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-04](../2026-12-21-auditoria-completa/tasks.md): la documentación no ejecuta la suite en las PR.
- **Clase**: proceso (sin código de aplicación)
- **Origen**: PR-07
- **Tiempo humano**: est. 2h · real —
- **Tiempo IA (ejec.)**: est. 0.27h · real —
- **Supervisión**: est. 0.07h (≈25 % IA) · real —
- **Previsión IA**: 81k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: ci
- **Archivos**: `.github/workflows/ci.yml`
- **Cubre (tests)**: n/a.
- **Verificación**: Un PR solo de `docs/` termina en menos de 1 minuto con el check `tests` en verde.

**Criterios de aceptación**
- [x] Un job `changes` decide si hay código.
- [x] El agregador `tests` acepta `skipped` cuando solo hay documentación.
- [x] `deploy.sh` sigue aceptando ese commit.

**Subtareas**
- [x] Job `changes`
- [x] Condiciones en los jobs y en el agregador

**Notas (2026-12-21)**: Rama `fix/procesos-auditoria`. Un push a `main` ejecuta siempre toda la suite, porque `deploy.sh` se fía del check de ese commit. Pendiente: verlo en una PR real.

### T-27 — Caché de apt y Chromium en todos los jobs

- **Descripción**: El paso de Chromium sigue lanzando apt contra el mirror en cada ejecución.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-04](../2026-12-21-auditoria-completa/tasks.md): caché en los trabajos de CI.
- **Clase**: proceso (sin código de aplicación)
- **Origen**: PR-08
- **Tiempo humano**: est. 1.5h · real —
- **Tiempo IA (ejec.)**: est. 0.20h · real —
- **Supervisión**: est. 0.05h (≈25 % IA) · real —
- **Previsión IA**: 61k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: ci
- **Archivos**: `scripts/ci/apt-install.sh`, `.github/workflows/ci.yml`
- **Cubre (tests)**: n/a.
- **Verificación**: Diez ejecuciones seguidas sin rojo de infraestructura.

**Criterios de aceptación**
- [x] `--with-deps` reutiliza la caché de paquetes.
- [x] Ningún job descarga Chromium si la caché acierta.

**Subtareas**
- [x] Configurar `Dir::Cache::Archives` global
- [ ] Comprobar aciertos de caché

**Notas (2026-12-21)**: Rama `fix/procesos-auditoria`. También en el nocturno. Pendiente: comprobar los aciertos en la CI.

### T-28 — Migraciones contra MySQL en CI

- **Descripción**: El MySQL del job `php` arranca y no se usa; las migraciones nunca corren contra el motor de producción.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-04](../2026-12-21-auditoria-completa/tasks.md): migraciones en MySQL en cada PR.
- **Clase**: proceso (sin código de aplicación)
- **Origen**: PR-09
- **Tiempo humano**: est. 2h · real —
- **Tiempo IA (ejec.)**: est. 0.27h · real —
- **Supervisión**: est. 0.07h (≈25 % IA) · real —
- **Previsión IA**: 81k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: ci
- **Archivos**: `.github/workflows/ci.yml`
- **Cubre (tests)**: `migrate` y `migrate:fresh` contra MySQL.
- **Verificación**: Job `migrate-mysql` en verde y 29 s menos en el job `php`.

**Criterios de aceptación**
- [x] El job `php` no levanta MySQL.
- [ ] Un job paralelo migra contra la versión de MySQL de producción y forma parte del check `tests`.

**Subtareas**
- [ ] Confirmar motor y versión de producción
- [x] Job nuevo

**Notas (2026-12-21)**: Rama `fix/procesos-auditoria`. Job `migrations-mysql` con MySQL 8.0, la versión mínima admitida; las 125 migraciones entran en MySQL 8.4.3 en local. Pendiente: confirmar el motor y la versión de producción.

### T-29 — Comando único de verificación local

- **Descripción**: No hay un comando ni un hook que diga qué ejecutar antes del PR, y `composer test` agota la memoria.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-04](../2026-12-21-auditoria-completa/tasks.md): `composer check` reúne las comprobaciones.
- **Clase**: proceso (sin código de aplicación)
- **Origen**: PR-11
- **Tiempo humano**: est. 2h · real —
- **Tiempo IA (ejec.)**: est. 0.27h · real —
- **Supervisión**: est. 0.07h (≈25 % IA) · real —
- **Previsión IA**: 81k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: proceso
- **Archivos**: `composer.json`, `phpunit.xml`, `.githooks/pre-push`, `CLAUDE.md`, `docs/guias/testing.md`
- **Cubre (tests)**: n/a.
- **Verificación**: `composer check` y `composer test` terminan en local sin opciones extra.

**Criterios de aceptación**
- [x] `composer test` funciona con el límite de memoria en `phpunit.xml`.
- [x] `composer check` ejecuta Pint, lint, formato y typecheck.
- [ ] `CLAUDE.md` dice qué ejecutar antes de abrir un PR.
- [ ] Un `pre-push` versionado llama a `composer check`.

**Subtareas**
- [x] Script y límite de memoria
- [ ] Hook y documentación

**Notas (2026-12-22)**: Rama `fix/procesos-auditoria`. `composer check` existe y está documentado en `docs/guias/testing.md`. Sin hook `pre-push`, por decisión de la revisión. Pendiente: la línea de `CLAUDE.md`.

### T-30 — ESLint y Prettier sobre todo el JavaScript

- **Descripción**: Lint y formato solo cubren `.vue`. Quedan fuera 113 `.js`, los scripts de render y los tests.
- **Estado**: cancelado
- **Resultado**: Hecha en parte en [T-14](../2026-12-21-auditoria-completa/tasks.md): ESLint y Prettier cubren los `.js` de la aplicación; los scripts y las pruebas siguen fuera.
- **Clase**: proceso (sin código de aplicación)
- **Origen**: PR-12, FE-07
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.20h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: frontend
- **Archivos**: `eslint.config.cjs`, `eslint-suppressions.json`, `.prettierrc`, `package.json`, `.git-blame-ignore-revs`
- **Cubre (tests)**: n/a.
- **Verificación**: `npm run lint` y `npm run format:check` en verde sobre todo el árbol.

**Criterios de aceptación**
- [ ] ESLint cubre `resources/js`, `scripts` y `tests` con las reglas recomendadas y `no-unused-vars`.
- [ ] Prettier formatea `.js`, `.mjs`, `.ts` y el `<script>` de los `.vue`.
- [ ] El commit de formato está en `.git-blame-ignore-revs`.
- [ ] Las supresiones iniciales quedan en `eslint-suppressions.json` y solo pueden bajar.

**Subtareas**
- [ ] Ampliar ESLint con línea base
- [ ] Commit único de formato

### T-31 — Typecheck por exclusión

- **Descripción**: El typecheck cubre una lista blanca de 37 ficheros (18 %). Ya dejó pasar un fallo a producción.
- **Estado**: cancelado
- **Resultado**: Aplazada: el typecheck sigue por lista; ampliarlo no corrige ningún fallo conocido.
- **Clase**: proceso (sin código de aplicación)
- **Origen**: PR-10, FE-07
- **Tiempo humano**: est. 8h · real —
- **Tiempo IA (ejec.)**: est. 1.08h · real —
- **Supervisión**: est. 0.27h (≈25 % IA) · real —
- **Previsión IA**: 324k tok · ⚠️ verificar €
- **Dependencias**: T-30
- **Tipo**: frontend
- **Archivos**: `tsconfig.frontend.json`, `resources/js/types/**`
- **Cubre (tests)**: Test Node que falla si la lista de exclusiones crece.
- **Verificación**: `npm run typecheck` en verde.

**Criterios de aceptación**
- [ ] `include` es `resources/js/**/*` y lo pendiente está en una lista `exclude` explícita.
- [ ] `Pages/Studio/**` y `Components/Studio/**` entran en esta tarea.
- [ ] Un test impide añadir exclusiones nuevas.

**Subtareas**
- [ ] Invertir el alcance y medir errores
- [ ] Corregir el Estudio
- [ ] Test de la lista

### T-32 — Análisis estático de PHP con baseline

- **Descripción**: No hay análisis estático sobre 75.000 líneas de PHP.
- **Estado**: cancelado
- **Resultado**: Aplazada: pide una dependencia nueva.
- **Clase**: proceso (sin código de aplicación)
- **Origen**: PR-13
- **Tiempo humano**: est. 5h · real —
- **Tiempo IA (ejec.)**: est. 0.68h · real —
- **Supervisión**: est. 0.17h (≈25 % IA) · real —
- **Previsión IA**: 203k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `composer.json`, `phpstan.neon`, `phpstan-baseline.neon`, `.github/workflows/ci.yml`
- **Cubre (tests)**: n/a.
- **Verificación**: Job `phpstan` en verde y dentro del check `tests`.

**Criterios de aceptación**
- [ ] Larastan en nivel 5 con baseline generado.
- [ ] El job forma parte del check obligatorio.
- [ ] El baseline solo puede bajar.

**Subtareas**
- [ ] Instalar y generar baseline
- [ ] Job de CI

## Fase 6 — Contrato único del documento

**Estado**: cancelado · **Ola**: C · **Estimado**: 33.5h · **Real**: — · **Tokens est.**: 1357k

> Que PHP y JS interpreten las mismas reglas del documento, declaradas una sola vez.

### T-33 — Corpus de conformidad PHP y JS

- **Descripción**: Colección de documentos válidos e inválidos con el resultado esperado, ejecutada por Pest y por los tests de Node. Es la red de seguridad del resto de la fase.
- **Estado**: cancelado
- **Resultado**: Aplazada: las divergencias comprobadas en plantillas tienen casos comunes en PHP y JS; el resto no ha dado fallos.
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Origen**: SB-06
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.20h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: full-stack
- **Archivos**: `tests/Fixtures/studio/conformance/*.json`, `tests/Feature/Studio/StudioDocumentConformanceTest.php`, `tests/frontend/studio-document-conformance.test.mjs`
- **Cubre (tests)**: El propio corpus.
- **Verificación**: Ambas suites ejecutan el mismo corpus; las divergencias conocidas quedan listadas como pendientes.

**Criterios de aceptación**
- [ ] El corpus cubre cada tipo de elemento, límites, relleno, sombra, máscara, perspectiva, línea de tiempo y gráficos.
- [ ] Las seis divergencias de SB-06 tienen caso propio.
- [ ] Cada caso declara si es válido y la ruta del error.

**Subtareas**
- [ ] Diseñar el formato del corpus
- [ ] Escribir casos por tipo
- [ ] Ejecutores en Pest y Node

### T-34 — Esquema declarativo compartido

- **Descripción**: Límites, enumerados, claves por tipo y rangos pasan a `document-schema.json`, leído por los dos validadores como ya se hace con los presets y la biblioteca de fuentes.
- **Estado**: cancelado
- **Resultado**: Aplazada: refactor grande sin fallo detrás.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: SB-06
- **Tiempo humano**: est. 12h · real —
- **Tiempo IA (ejec.)**: est. 1.62h · real —
- **Supervisión**: est. 0.41h (≈25 % IA) · real —
- **Previsión IA**: 486k tok · ⚠️ verificar €
- **Dependencias**: T-33
- **Tipo**: full-stack
- **Archivos**: `resources/js/Studio/document-schema.json`, `resources/js/Studio/document.js`, `app/Services/Studio/StudioDocument.php`, `app/Services/Studio/StudioTimeline.php`, `resources/js/Studio/timeline.js`
- **Cubre (tests)**: El corpus de conformidad y los tests existentes de documento.
- **Verificación**: Corpus en verde en ambos lados; Pest de Studio y `npm run test:unit`.

**Criterios de aceptación**
- [ ] Ningún límite ni enumerado del documento está escrito en dos sitios.
- [ ] Añadir una propiedad a un tipo exige tocar solo el esquema y su interpretación.
- [ ] Las rutas de error coinciden en PHP y JS.

**Subtareas**
- [ ] Extraer el esquema
- [ ] Intérprete en JS
- [ ] Intérprete en PHP

### T-35 — Normalización y valores por defecto en un solo sitio

- **Descripción**: PHP valida sin normalizar y JS rellena valores por defecto. Un documento creado por MCP se guarda incompleto y el PHP repite valores por defecto dispersos.
- **Estado**: cancelado
- **Resultado**: Aplazada: depende de T-34.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: SB-06
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.20h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: T-34
- **Tipo**: full-stack
- **Archivos**: `app/Services/Studio/StudioDocument.php`, `app/Services/Studio/StudioAutomation.php`, `resources/js/Studio/document.js`, `database/migrations/*_normalize_studio_documents.php`
- **Cubre (tests)**: Corpus con la salida normalizada esperada.
- **Verificación**: Corpus y Pest de Studio; migración probada sobre una copia de producción.

**Criterios de aceptación**
- [ ] Ambos validadores devuelven el mismo documento normalizado.
- [ ] El límite de 2 MiB se mide sobre el documento normalizado en ambos.
- [ ] Una migración normaliza los documentos guardados.
- [ ] Se borran los valores por defecto dispersos de `StudioAutomation`.

**Subtareas**
- [ ] Salida esperada en el corpus
- [ ] Normalizar en PHP
- [ ] Migración de datos

### T-36 — Ids nuevos en una sola función

- **Descripción**: Hay tres implementaciones; la de plantillas no recorre grupos ni reenlaza conectores.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-11](../2026-12-21-auditoria-completa/tasks.md): las copias usan una sola función de identificadores.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: SB-10
- **Tiempo humano**: est. 1.5h · real —
- **Tiempo IA (ejec.)**: est. 0.20h · real —
- **Supervisión**: est. 0.05h (≈25 % IA) · real —
- **Previsión IA**: 61k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Services/Studio/StudioDocument.php`, `app/Services/Studio/StudioTemplates.php`, `app/Services/Studio/StudioAutomation.php`
- **Cubre (tests)**: Test con grupo y conector.
- **Verificación**: Pest de Studio.

**Criterios de aceptación**
- [ ] `StudioDocument::withFreshIds()` es la única función de PHP.
- [ ] Una plantilla con grupo y conector se instancia con ids nuevos y el conector enlazado.

**Subtareas**
- [ ] Test RED
- [ ] Unificar y borrar duplicados

### T-37 — Autoguardado ligero

- **Descripción**: Cada autoguardado lee cuatro veces la fila con el documento y lo devuelve entero.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-13](../2026-12-21-auditoria-completa/tasks.md): el autoguardado baja de 19 a 13 consultas y el documento viaja una vez.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: SB-05
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.10h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: full-stack
- **Archivos**: `app/Services/Studio/StudioService.php`, `app/Http/Controllers/Studio/StudioController.php`, `resources/js/Studio/composables/useStudioSave.js`
- **Cubre (tests)**: Test de número de consultas y de forma de la respuesta.
- **Verificación**: Pest de Studio; E2E de autoguardado.

**Criterios de aceptación**
- [ ] El autoguardado responde `revision`, `updated_at` y fuentes, sin documento.
- [ ] La fila con `document` se lee una sola vez.
- [ ] La revisión anterior se consulta sin su documento.

**Subtareas**
- [ ] Test RED de consultas
- [ ] Respuesta mínima y cliente

### T-38 — Caché de recursos y fuentes inmutables

- **Descripción**: Imágenes, vídeos y fuentes se sirven con `no-store`; la fuente se lee entera y se resume en cada petición.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-13](../2026-12-21-auditoria-completa/tasks.md): caché privada con ETag.
- **Clase**: corrección (test RED que reproduce el fallo antes del arreglo)
- **Origen**: SB-17
- **Tiempo humano**: est. 2h · real —
- **Tiempo IA (ejec.)**: est. 0.27h · real —
- **Supervisión**: est. 0.07h (≈25 % IA) · real —
- **Previsión IA**: 81k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Services/Studio/StudioAssets.php`, `app/Services/Studio/StudioFonts.php`
- **Cubre (tests)**: Test de cabeceras y de respuesta 304.
- **Verificación**: Pest de Studio.

**Criterios de aceptación**
- [ ] Recursos y fuentes responden con `immutable` y `ETag`, y `304` cuando procede.
- [ ] La fuente se sirve por stream; el hash se verifica solo al subir.

**Subtareas**
- [ ] Test RED
- [ ] Cabeceras y stream

### T-39 — Consultas repetidas al abrir el editor

- **Descripción**: Abrir el editor pide kit y fuentes dos veces; las automatizaciones validan el mismo documento hasta tres veces.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-13](../2026-12-21-auditoria-completa/tasks.md): el editor no repite consultas.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: SB-23
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.10h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Services/Studio/StudioEditor.php`, `app/Services/Studio/StudioService.php`, `app/Services/Studio/StudioAutomation.php`, `app/Services/Studio/StudioFonts.php`
- **Cubre (tests)**: Test de número de consultas al abrir el editor.
- **Verificación**: Pest de Studio.

**Criterios de aceptación**
- [ ] Abrir el editor consulta kit y fuentes una vez.
- [ ] Un documento validado por el servicio no se vuelve a validar al crear.

**Subtareas**
- [ ] Test RED de consultas
- [ ] Pasar el contexto resuelto

## Fase 7 — Plantillas

**Estado**: cancelado · **Ola**: C · **Estimado**: 60h · **Real**: — · **Tokens est.**: 2430k

> Un único sistema de plantillas, con fotos, campos tipados y tema de marca que sobrevive a la edición.

### T-40 — Modelo único de plantilla y siembra del catálogo

- **Descripción**: Tabla `studio_templates` con ámbito (sistema, usuario, marca), categoría, descripción, formato, miniatura, documento, esquema de campos y roles de tema. El catálogo compilado se siembra ahí; `is_template` desaparece.
- **Estado**: cancelado
- **Resultado**: Hecha en parte en [T-11](../2026-12-21-auditoria-completa/tasks.md): catálogo y plantillas propias en la misma galería y en la API; siguen en dos almacenes.
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Origen**: A-01, A-04, SB-08
- **Tiempo humano**: est. 12h · real —
- **Tiempo IA (ejec.)**: est. 1.62h · real —
- **Supervisión**: est. 0.41h (≈25 % IA) · real —
- **Previsión IA**: 486k tok · ⚠️ verificar €
- **Dependencias**: T-36, T-35
- **Tipo**: full-stack
- **Archivos**: `database/migrations/*_create_studio_templates_table.php`, `app/Models/Studio/DesignTemplate.php`, `app/Services/Studio/Templates/TemplateCatalog.php`, `app/Services/Studio/StudioTemplates.php`, `app/Console/Commands/SyncStudioTemplates.php`, `deploy/hestia/deploy.sh`
- **Cubre (tests)**: Tests de siembra idempotente, de ámbitos y de migración de `is_template`.
- **Verificación**: Pest de Studio; migración sobre copia de producción.

**Criterios de aceptación**
- [ ] Web, API y MCP listan e instancian plantillas con el mismo servicio.
- [ ] El despliegue sincroniza el catálogo de sistema de forma idempotente.
- [ ] Los diseños con `is_template` migran a plantillas de usuario y la columna se borra.
- [ ] Una plantilla de marca la ven los colaboradores de esa marca; una de usuario, todas sus marcas.

**Subtareas**
- [ ] Test RED de siembra y ámbitos
- [ ] Tabla, modelo y servicio
- [ ] Migración de datos y borrado de `is_template`

### T-41 — Tema por roles persistente

- **Descripción**: Los roles de color y fuente se guardan con el diseño, anclados al id del elemento, para que «aplicar kit» vuelva a tematizar tras editar.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-11](../2026-12-21-auditoria-completa/tasks.md): papeles de color y fuente en el documento.
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Origen**: A-03, SB-09
- **Tiempo humano**: est. 7h · real —
- **Tiempo IA (ejec.)**: est. 0.95h · real —
- **Supervisión**: est. 0.24h (≈25 % IA) · real —
- **Previsión IA**: 284k tok · ⚠️ verificar €
- **Dependencias**: T-40
- **Tipo**: full-stack
- **Archivos**: `app/Services/Studio/StudioService.php`, `app/Services/Studio/StudioAutomation.php`, `app/Services/Studio/StudioTemplateTheme.php`, `resources/js/Studio/template-catalog/theme.js`, `resources/js/Studio/templates.js`
- **Cubre (tests)**: Tests de aplicar kit tras reordenar y borrar capas; fixtures compartidos PHP y JS.
- **Verificación**: Pest de Studio y `npm run test:unit`.

**Criterios de aceptación**
- [ ] Un diseño nacido de plantilla conserva sus roles tras reordenar, duplicar o borrar capas.
- [ ] Cambiar el kit y aplicar recalcula tinta legible y alfas derivados.
- [ ] Un elemento editado a mano pierde su rol y no se vuelve a tematizar.

**Subtareas**
- [ ] Test RED tras reordenar
- [ ] Enlaces por id
- [ ] Regla de pérdida de rol

### T-42 — Campos tipados de texto e imagen

- **Descripción**: Cada campo declara clave, tipo, etiqueta, valor por defecto y si es obligatorio. El tipo imagen marca un elemento `image` como hueco con su máscara y recorte.
- **Estado**: cancelado
- **Resultado**: Hecha en parte en [T-12](../2026-12-21-auditoria-completa/tasks.md): los lotes rellenan textos e imágenes; no hay tipo de campo en la plantilla.
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Origen**: A-02
- **Tiempo humano**: est. 10h · real —
- **Tiempo IA (ejec.)**: est. 1.35h · real —
- **Supervisión**: est. 0.34h (≈25 % IA) · real —
- **Previsión IA**: 405k tok · ⚠️ verificar €
- **Dependencias**: T-40
- **Tipo**: full-stack
- **Archivos**: `app/Services/Studio/Templates/TemplateFields.php`, `app/Services/Studio/StudioAutomation.php`, `resources/js/Components/Studio/TemplateInstanceDialog.vue`, `resources/js/Components/Studio/Inspector.vue`, `resources/js/Studio/document-schema.json`
- **Cubre (tests)**: Tests de instanciar con campos opcionales, por defecto y de imagen; E2E del diálogo.
- **Verificación**: Pest de Studio; E2E `studio-templates`.

**Criterios de aceptación**
- [ ] Instanciar acepta un subconjunto de campos; los que faltan usan su valor por defecto.
- [ ] Un campo de imagen se rellena con un archivo de la biblioteca y respeta máscara y encuadre.
- [ ] El inspector permite marcar un texto o una imagen como campo y ponerle etiqueta.
- [ ] Los campos también se detectan en celdas de tabla.

**Subtareas**
- [ ] Test RED de campos opcionales y de imagen
- [ ] Esquema de campos y sustitución
- [ ] Diálogo e inspector

### T-43 — Galería de plantillas en la biblioteca y en el editor

- **Descripción**: Un componente de galería con búsqueda, categoría, formato y ámbito, usado en la biblioteca y en una pestaña nueva del editor para añadir una página desde plantilla.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-11](../2026-12-21-auditoria-completa/tasks.md): galería propia.
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Origen**: A-05
- **Tiempo humano**: est. 8h · real —
- **Tiempo IA (ejec.)**: est. 1.08h · real —
- **Supervisión**: est. 0.27h (≈25 % IA) · real —
- **Previsión IA**: 324k tok · ⚠️ verificar €
- **Dependencias**: T-40
- **Tipo**: frontend
- **Archivos**: `resources/js/Components/Studio/TemplateGallery.vue`, `resources/js/Pages/Studio/Index.vue`, `resources/js/Pages/Studio/Editor.vue`, `resources/js/Components/Studio/TemplatePreview.vue`
- **Cubre (tests)**: Test de frontend de filtros; E2E de añadir página desde plantilla en desktop, 375 y 360.
- **Verificación**: `npm run test:unit`; E2E `studio-templates`.

**Criterios de aceptación**
- [ ] La galería muestra plantillas de sistema, de marca y propias con miniatura.
- [ ] En el editor, elegir una plantilla añade sus páginas adaptadas al tamaño del diseño.
- [ ] Las miniaturas de plantillas de usuario vienen del servidor; las de sistema se cachean por kit.

**Subtareas**
- [ ] Test RED de filtros
- [ ] Componente y uso en la biblioteca
- [ ] Pestaña del editor

### T-44 — Guardar y publicar plantillas con metadatos

- **Descripción**: «Guardar como plantilla» pide categoría, descripción y ámbito, genera miniatura y deja editar la plantilla después.
- **Estado**: cancelado
- **Resultado**: Hecha en parte en [T-11](../2026-12-21-auditoria-completa/tasks.md): categorías y formatos; sin publicar plantillas propias como de sistema.
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Origen**: A-04
- **Tiempo humano**: est. 5h · real —
- **Tiempo IA (ejec.)**: est. 0.68h · real —
- **Supervisión**: est. 0.17h (≈25 % IA) · real —
- **Previsión IA**: 203k tok · ⚠️ verificar €
- **Dependencias**: T-42
- **Tipo**: full-stack
- **Archivos**: `resources/js/Pages/Studio/Editor.vue`, `app/Services/Studio/Templates/TemplateCatalog.php`, `routes/studio.php`, `routes/studio-api.php`
- **Cubre (tests)**: Tests de permisos por ámbito; E2E de guardar plantilla.
- **Verificación**: Pest de Studio; E2E `studio-templates`.

**Criterios de aceptación**
- [ ] Una plantilla se guarda como propia o de marca, con categoría y descripción.
- [ ] Se puede renombrar, recategorizar, actualizar desde un diseño y borrar.
- [ ] Solo el propietario de la marca publica plantillas de marca.

**Subtareas**
- [ ] Test RED de permisos
- [ ] Formulario y servicio

### T-45 — Plantillas en API y MCP

- **Descripción**: Listar plantillas con sus campos y crear un diseño desde cualquiera, sin exigir `revision`.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-11](../2026-12-21-auditoria-completa/tasks.md): catálogo en API y MCP.
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Origen**: SB-16
- **Tiempo humano**: est. 4h · real —
- **Tiempo IA (ejec.)**: est. 0.54h · real —
- **Supervisión**: est. 0.14h (≈25 % IA) · real —
- **Previsión IA**: 162k tok · ⚠️ verificar €
- **Dependencias**: T-42
- **Tipo**: backend
- **Archivos**: `app/Mcp/Tools/ListDesignTemplates.php`, `app/Mcp/Tools/CreateDesign.php`, `app/Mcp/Tools/ManageDesign.php`, `app/Http/Controllers/Studio/StudioApiController.php`, `docs/modulos/mcp.md`, `docs/api/openapi.yaml`
- **Cubre (tests)**: `StudioApiMcpTest` y catálogo de herramientas.
- **Verificación**: Pest de Studio y Mcp; prueba por MCP en producción.

**Criterios de aceptación**
- [ ] `list_design_templates` devuelve clave, nombre, categoría, formato, ámbito y campos.
- [ ] `create_design` acepta `template` con `fields` para cualquier ámbito.
- [ ] La API REST tiene las mismas dos operaciones.
- [ ] Guía y OpenAPI actualizadas.

**Subtareas**
- [ ] Test RED
- [ ] Herramienta y endpoints
- [ ] Documentación

### T-46 — Seis familias nuevas con fotografía

- **Descripción**: Familias con hueco de imagen: retrato con cita, producto destacado, portada de Reel con foto, collage de tres, antes y después con fotos y anuncio a sangre. En los tres formatos y con las reglas de la dirección de arte.
- **Estado**: cancelado
- **Resultado**: Aplazada: contenido nuevo, no corrección.
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Origen**: A-02
- **Tiempo humano**: est. 14h · real —
- **Tiempo IA (ejec.)**: est. 1.89h · real —
- **Supervisión**: est. 0.47h (≈25 % IA) · real —
- **Previsión IA**: 567k tok · ⚠️ verificar €
- **Dependencias**: T-42, T-43
- **Tipo**: diseño
- **Archivos**: `resources/js/Studio/template-catalog/photo.js`, `resources/js/Studio/templates.js`, `tests/frontend/studio-template-quality.browser.test.mjs`, `docs/roadmap/2026-12-04-audit-studio-refactor/templates-art-direction.md`
- **Cubre (tests)**: Test de calidad (texto dentro de su caja, zona segura, contraste sobre foto) con tres kits.
- **Verificación**: Hoja de contactos revisada por el usuario; `npm run test:browser`.

**Criterios de aceptación**
- [ ] Seis familias × tres formatos, con imagen de ejemplo original (decisión D5).
- [ ] El texto sobre foto mantiene contraste 4,5:1 con velo o banda.
- [ ] Pasan el test de calidad con las paletas originales y tres kits.
- [ ] Una plantilla por familia probada en producción con el kit de aipocalipsis.

**Subtareas**
- [ ] Dirección de arte de las seis familias
- [ ] Composición y test de calidad
- [ ] Hoja de contactos y prueba en producción

## Fase 8 — Editor: precisión y biblioteca

**Estado**: cancelado · **Ola**: C · **Estimado**: 36h · **Real**: — · **Tokens est.**: 1458k

> Que colocar y alinear elementos sea tan cómodo como en Canva y que haya algo más que cuatro formas.

### T-47 — Partir `createStudioCanvas` por responsabilidad

- **Descripción**: Un cierre de 512 líneas mezcla selección, portapapeles, conectores, vídeo, dibujo y zoom. Se parte en módulos antes de añadir funciones.
- **Estado**: cancelado
- **Resultado**: Aplazada: solo estructura.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: A-10
- **Tiempo humano**: est. 8h · real —
- **Tiempo IA (ejec.)**: est. 1.08h · real —
- **Supervisión**: est. 0.27h (≈25 % IA) · real —
- **Previsión IA**: 324k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: frontend
- **Archivos**: `resources/js/Studio/canvas.js`, `resources/js/Studio/canvas/{selection,clipboard,connectors,media,drawing,viewport}.js`, `tests/frontend/studio-*.test.mjs`
- **Cubre (tests)**: Tests existentes de canvas en Node y navegador.
- **Verificación**: `npm run test:unit` y `npm run test:browser`; E2E del editor.

**Criterios de aceptación**
- [ ] `canvas.js` queda como ensamblador y ningún módulo supera 250 líneas.
- [ ] La interfaz del adaptador no cambia.
- [ ] Los tests que leen el fuente se actualizan a las rutas nuevas.

**Subtareas**
- [ ] Inventario de tests que leen el fuente
- [ ] Extraer módulo a módulo con la suite en verde

### T-48 — Partir `Editor.vue` en paneles

- **Descripción**: 1.436 líneas con tres paneles y siete diálogos en línea.
- **Estado**: cancelado
- **Resultado**: Aplazada: solo estructura.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: A-11
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.20h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: frontend
- **Archivos**: `resources/js/Pages/Studio/Editor.vue`, `resources/js/Components/Studio/{ElementsPanel,AssetsPanel,PagePanel,PageStrip}.vue`
- **Cubre (tests)**: E2E del editor y tests de frontend de paneles.
- **Verificación**: E2E `studio-*` en los tres tamaños.

**Criterios de aceptación**
- [ ] `Editor.vue` baja de 600 líneas.
- [ ] Cada panel es un componente con props y eventos tipados.
- [ ] Los `data-testid` existentes se conservan.

**Subtareas**
- [ ] Extraer paneles
- [ ] Extraer diálogos

### T-49 — Guías inteligentes con imán

- **Descripción**: Al mover o redimensionar aparecen guías contra los bordes y centros de la página, la zona segura del preset y los demás elementos, con imán.
- **Estado**: cancelado
- **Resultado**: Aplazada: mejora del editor, no elegida en esta ronda.
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Origen**: A-06
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.20h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: T-47
- **Tipo**: frontend
- **Archivos**: `resources/js/Studio/canvas/guides.js`, `resources/js/Studio/canvas.js`, `resources/js/Components/Studio/EditorToolbar.vue`
- **Cubre (tests)**: Test de navegador: un elemento arrastrado a 4 px del centro queda centrado.
- **Verificación**: `npm run test:browser`; E2E del editor.

**Criterios de aceptación**
- [ ] Imán a centro y bordes de página, zona segura y otros elementos.
- [ ] Se desactiva con una tecla modificadora y con un conmutador.
- [ ] Las guías nunca se guardan ni se exportan.
- [ ] Se evalúa primero la extensión `aligning_guidelines` incluida en Fabric 7.4.0.

**Subtareas**
- [ ] Evaluar la extensión de Fabric
- [ ] Test RED de imán
- [ ] Conmutador y zona segura

### T-50 — Alinear y distribuir

- **Descripción**: Seis alineaciones y dos distribuciones sobre la selección o respecto a la página.
- **Estado**: cancelado
- **Resultado**: Aplazada: mejora del editor, no elegida en esta ronda.
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Origen**: A-07
- **Tiempo humano**: est. 5h · real —
- **Tiempo IA (ejec.)**: est. 0.68h · real —
- **Supervisión**: est. 0.17h (≈25 % IA) · real —
- **Previsión IA**: 203k tok · ⚠️ verificar €
- **Dependencias**: T-47
- **Tipo**: frontend
- **Archivos**: `resources/js/Studio/geometry-align.js`, `resources/js/Components/Studio/AlignBar.vue`, `resources/js/lib/shortcuts.js`
- **Cubre (tests)**: Tests unitarios de geometría con elementos rotados; E2E.
- **Verificación**: `npm run test:unit`; E2E del editor.

**Criterios de aceptación**
- [ ] Con un elemento, alinea respecto a la página; con varios, respecto a la selección.
- [ ] Distribuir reparte el espacio en horizontal y vertical.
- [ ] Funciona con elementos rotados usando su caja envolvente.
- [ ] Cada operación es un solo paso de deshacer.

**Subtareas**
- [ ] Test RED de geometría
- [ ] Barra y atajos

### T-51 — Biblioteca de formas e iconos

- **Descripción**: Catálogo de formas como trazados (flechas, bocadillos, sellos, cintas, estrella, polígono, corazón) y un juego de iconos con licencia libre, con búsqueda.
- **Estado**: cancelado
- **Resultado**: Aplazada: mejora del editor, no elegida en esta ronda.
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Origen**: A-08
- **Tiempo humano**: est. 8h · real —
- **Tiempo IA (ejec.)**: est. 1.08h · real —
- **Supervisión**: est. 0.27h (≈25 % IA) · real —
- **Previsión IA**: 324k tok · ⚠️ verificar €
- **Dependencias**: T-48
- **Tipo**: frontend
- **Archivos**: `resources/js/Studio/shape-library.json`, `resources/js/Studio/icon-library.json`, `resources/js/Components/Studio/ElementsPanel.vue`, `app/Services/Studio/StudioShapeLibrary.php`, `docs/referencia/licencias.md`
- **Cubre (tests)**: Test de que cada forma e icono valida como elemento `path`; E2E de insertar.
- **Verificación**: `npm run test:unit`, Pest de Studio y E2E.

**Criterios de aceptación**
- [ ] Al menos 30 formas y 150 iconos, insertables como elementos `path` normales.
- [ ] Búsqueda por nombre en español.
- [ ] MCP puede insertar una forma o icono por clave.
- [ ] La licencia del juego de iconos queda documentada.

**Subtareas**
- [ ] Elegir y documentar el juego de iconos
- [ ] Catálogos JSON compartidos
- [ ] Panel con búsqueda

### T-52 — Estilos de texto de marca

- **Descripción**: Tres botones (titular, subtítulo, cuerpo) que toman fuentes, pesos y color del kit de la marca.
- **Estado**: cancelado
- **Resultado**: Aplazada: mejora del editor, no elegida en esta ronda.
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Origen**: A-09
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.10h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: T-48
- **Tipo**: frontend
- **Archivos**: `resources/js/Components/Studio/ElementsPanel.vue`, `resources/js/Studio/text-styles.js`
- **Cubre (tests)**: Test unitario de resolución de estilos con y sin kit.
- **Verificación**: `npm run test:unit`; E2E del editor.

**Criterios de aceptación**
- [ ] Cada estilo usa la fuente de marca de su rol y un tamaño proporcional al lienzo.
- [ ] Sin kit, usa la biblioteca tipográfica por defecto, no Arial.

**Subtareas**
- [ ] Test RED
- [ ] Botones y resolución

## Fase 9 — Creación en lote

**Estado**: cancelado · **Ola**: C · **Estimado**: 30h · **Real**: — · **Tokens est.**: 1215k

> Mejora propuesta: una plantilla más una tabla de datos produce las piezas y sus borradores programados.

### T-53 — Servicio de lote: plantilla + tabla → diseños

- **Descripción**: A partir de una plantilla, una tabla de datos y un mapa columna → campo, crea un diseño por fila en una carpeta, con tope, validación previa y huella para no duplicar.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-12](../2026-12-21-auditoria-completa/tasks.md): servicio de lotes.
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Origen**: A-12
- **Tiempo humano**: est. 10h · real —
- **Tiempo IA (ejec.)**: est. 1.35h · real —
- **Supervisión**: est. 0.34h (≈25 % IA) · real —
- **Previsión IA**: 405k tok · ⚠️ verificar €
- **Dependencias**: T-42
- **Tipo**: backend
- **Archivos**: `app/Services/Studio/StudioBulkCreate.php`, `app/Jobs/Studio/RunStudioBulkCreate.php`, `app/Models/Studio/StudioBulkRun.php`, `database/migrations/*_create_studio_bulk_runs_table.php`
- **Cubre (tests)**: Tests de mapa incompleto, fila inválida, tope, reintento idempotente y campos de imagen por nombre de archivo.
- **Verificación**: Pest de Studio.

**Criterios de aceptación**
- [ ] Hasta 200 filas por tanda, en cola, con progreso consultable.
- [ ] Una fila inválida no detiene la tanda y queda listada con su motivo.
- [ ] Repetir la misma tanda no duplica diseños.
- [ ] Las columnas de imagen aceptan el identificador de un archivo de la biblioteca.

**Subtareas**
- [ ] Test RED de mapa y fila inválida
- [ ] Servicio y trabajo con progreso
- [ ] Huella de idempotencia

### T-54 — Asistente de lote en la web

- **Descripción**: Cuatro pasos: plantilla, tabla, emparejar columnas con campos (con propuesta automática por nombre) y vista previa de tres filas antes de generar.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-12](../2026-12-21-auditoria-completa/tasks.md): asistente web.
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Origen**: A-12
- **Tiempo humano**: est. 8h · real —
- **Tiempo IA (ejec.)**: est. 1.08h · real —
- **Supervisión**: est. 0.27h (≈25 % IA) · real —
- **Previsión IA**: 324k tok · ⚠️ verificar €
- **Dependencias**: T-53, T-43
- **Tipo**: frontend
- **Archivos**: `resources/js/Components/Studio/BulkCreateDialog.vue`, `resources/js/Pages/Studio/Index.vue`, `routes/studio.php`
- **Cubre (tests)**: Test de frontend del emparejado; E2E del asistente en los tres tamaños.
- **Verificación**: `npm run test:unit`; E2E `studio-bulk`.

**Criterios de aceptación**
- [ ] El emparejado propone columnas por coincidencia de nombre.
- [ ] La vista previa renderiza tres filas reales.
- [ ] El progreso se ve sin recargar y enlaza a la carpeta creada.

**Subtareas**
- [ ] Test RED del emparejado
- [ ] Asistente y progreso

### T-55 — Del lote a borradores programados

- **Descripción**: Exporta cada diseño de la tanda y crea un borrador por pieza con texto tomado de una columna, cuentas elegidas y cadencia (cada N días a una hora, o los mejores horarios).
- **Estado**: cancelado
- **Resultado**: Hecha en [T-12](../2026-12-21-auditoria-completa/tasks.md): borradores con fecha.
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Origen**: A-12
- **Tiempo humano**: est. 8h · real —
- **Tiempo IA (ejec.)**: est. 1.08h · real —
- **Supervisión**: est. 0.27h (≈25 % IA) · real —
- **Previsión IA**: 324k tok · ⚠️ verificar €
- **Dependencias**: T-53
- **Tipo**: full-stack
- **Archivos**: `app/Services/Studio/StudioBulkPosts.php`, `app/Services/Posts/PostPlanner.php`, `resources/js/Components/Studio/BulkScheduleStep.vue`
- **Cubre (tests)**: Tests de cadencia, de límites por red y de aprobación; E2E del paso final.
- **Verificación**: Pest de Studio y Posts; E2E `studio-bulk`.

**Criterios de aceptación**
- [ ] Cada pieza queda como borrador con su media, texto y fecha propuesta.
- [ ] Nada se programa sin que el usuario confirme en el planificador.
- [ ] Los textos que superan el límite de una red quedan marcados.
- [ ] Respeta el flujo de aprobación de la marca.

**Subtareas**
- [ ] Test RED de cadencia
- [ ] Exportación en lote y borradores
- [ ] Paso de programación

### T-56 — Lote por MCP y documentación

- **Descripción**: Herramienta para lanzar una tanda desde una tabla existente o filas en línea y consultar su progreso.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-12](../2026-12-21-auditoria-completa/tasks.md): API y MCP documentados.
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Origen**: A-12
- **Tiempo humano**: est. 4h · real —
- **Tiempo IA (ejec.)**: est. 0.54h · real —
- **Supervisión**: est. 0.14h (≈25 % IA) · real —
- **Previsión IA**: 162k tok · ⚠️ verificar €
- **Dependencias**: T-55, T-45
- **Tipo**: backend
- **Archivos**: `app/Mcp/Tools/BatchDesigns.php`, `docs/modulos/mcp.md`, `docs/usuario/estudio-lote.md`
- **Cubre (tests)**: Tests de la herramienta y del catálogo.
- **Verificación**: Pest de Mcp; tanda real de aipocalipsis en producción.

**Criterios de aceptación**
- [ ] `batch_designs` acepta plantilla, tabla o filas, mapa y opción de borradores.
- [ ] Devuelve el identificador de la tanda y su progreso.
- [ ] Guía de usuario y de MCP escritas.
- [ ] Tanda de prueba en producción con sus ids comunicados al usuario.

**Subtareas**
- [ ] Test RED
- [ ] Herramienta
- [ ] Guías y prueba en producción

## Fase 10 — Render eficiente

**Estado**: cancelado · **Ola**: D · **Estimado**: 25h · **Real**: — · **Tokens est.**: 1013k

> Menos memoria y menos arranques de Chromium por pieza.

### T-57 — Recursos por fichero en el render estático

- **Descripción**: El render estático pasa los recursos en base64 por la entrada estándar. Se adopta el modelo del render de vídeo: ficheros en la carpeta del intento y un manifiesto pequeño.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-13](../2026-12-21-auditoria-completa/tasks.md): la memoria de PHP baja de 130 a 4 MB con 46 MB de imágenes.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: SB-03
- **Tiempo humano**: est. 10h · real —
- **Tiempo IA (ejec.)**: est. 1.35h · real —
- **Supervisión**: est. 0.34h (≈25 % IA) · real —
- **Previsión IA**: 405k tok · ⚠️ verificar €
- **Dependencias**: T-12
- **Tipo**: backend
- **Archivos**: `app/Services/Studio/StudioRenderResources.php`, `app/Services/Studio/StudioRenderer.php`, `scripts/studio/render.mjs`, `scripts/studio/render-input.mjs`, `scripts/studio/static-renderer.mjs`, `app/Services/Canva/CanvaJobs.php`
- **Cubre (tests)**: `StudioRendererTest`, `StudioRenderWeightTest` y `tests/studio_runtime`.
- **Verificación**: Pest de Studio y runtime; pico de memoria medido antes y después con 64 MB de recursos.

**Criterios de aceptación**
- [ ] Ningún recurso viaja en base64.
- [ ] Se conservan la validación de hash y tamaño y el aislamiento del renderizador.
- [ ] La salida se escribe a disco, no vuelve por CDP.
- [ ] La subida a Canva usa stream.

**Subtareas**
- [ ] Medir el pico actual
- [ ] Manifiesto y servidor de ficheros
- [ ] Salida a disco

### T-58 — Miniaturas por tandas

- **Descripción**: Una visita al listado puede arrancar 12 Chromium. Un trabajo por marca renderiza la tanda con un solo proceso y un contexto por diseño.
- **Estado**: cancelado
- **Resultado**: Aplazada: una miniatura tarda menos de un segundo; la tanda no compensa todavía.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: SB-04
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.20h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: T-57
- **Tipo**: backend
- **Archivos**: `scripts/studio/render.mjs`, `app/Jobs/Studio/RenderStudioThumbnail.php`, `app/Services/Studio/StudioThumbnails.php`
- **Cubre (tests)**: Test de tanda con un diseño que falla sin afectar al resto.
- **Verificación**: Pest de Studio; tiempo de 12 miniaturas medido antes y después.

**Criterios de aceptación**
- [ ] Doce miniaturas arrancan un solo Chromium.
- [ ] El fallo de un diseño no impide las demás.
- [ ] Cada diseño usa un contexto de navegador propio.

**Subtareas**
- [ ] Modo lista en `render.mjs`
- [ ] Trabajo por marca

### T-59 — Vista previa en fichero y espera corta

- **Descripción**: La vista previa espera hasta 25 s dentro de la petición y guarda varios MB en la caché de base de datos.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-13](../2026-12-21-auditoria-completa/tasks.md): vista previa en fichero y 10 s de espera como máximo.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: SB-22
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.10h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Services/Studio/StudioPreview.php`, `app/Jobs/Studio/RenderStudioPreview.php`, `app/Mcp/Tools/PreviewDesign.php`
- **Cubre (tests)**: `StudioPreviewMcpTest`.
- **Verificación**: Pest de Studio y Mcp.

**Criterios de aceptación**
- [ ] El resultado se guarda como fichero y en caché solo su ruta.
- [ ] La petición espera 5 s como máximo y responde «pendiente» con el contrato de reintento actual.

**Subtareas**
- [ ] Test RED
- [ ] Fichero y espera

### T-60 — Tramos de vídeo adaptativos

- **Descripción**: Cada tramo de 2 s arranca Chromium y carga el proyecto: unos 30 arranques por minuto de vídeo.
- **Estado**: cancelado
- **Resultado**: Descartada en [T-13](../2026-12-21-auditoria-completa/tasks.md): medido: ahorraría entre un 2 y un 5 % por tramo.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: SB-21
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.20h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `resources/js/Studio/audiovisual-plan.js`, `scripts/studio/av-video.mjs`, `app/Services/Studio/StudioAvQueue.php`
- **Cubre (tests)**: Tests de plan audiovisual con tramos variables y de checkpoints.
- **Verificación**: `npm run test:unit`, runtime; tiempo de un vídeo de 60 s medido antes y después.

**Criterios de aceptación**
- [ ] El primer tramo mide el tiempo por fotograma y los siguientes se dimensionan hasta el presupuesto de 85 s.
- [ ] Los checkpoints siguen siendo válidos.
- [ ] El modelo de leases no cambia.

**Subtareas**
- [ ] Medir el tiempo actual
- [ ] Tramo adaptativo en el plan

## Fase 11 — API y MCP del Estudio

**Estado**: cancelado · **Ola**: D · **Estimado**: 32h · **Real**: — · **Tokens est.**: 1296k

> Que Claude edite un diseño sin mover el documento entero y que web, API y MCP hablen igual.

### T-61 — Un controlador de diseños para web y API

- **Descripción**: Dos controladores con doce métodos idénticos y semánticas cruzadas en exportaciones.
- **Estado**: cancelado
- **Resultado**: Aplazada: solo estructura: ambos controladores usan los mismos servicios.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: SB-15
- **Tiempo humano**: est. 7h · real —
- **Tiempo IA (ejec.)**: est. 0.95h · real —
- **Supervisión**: est. 0.24h (≈25 % IA) · real —
- **Previsión IA**: 284k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Http/Controllers/Studio/StudioDesignController.php`, `routes/studio.php`, `routes/studio-api.php`, `resources/js/Studio/api.js`, `docs/api/openapi.yaml`
- **Cubre (tests)**: Tests de contrato de ambas entradas; `openapi` en CI.
- **Verificación**: Pest de Studio y Api; job `openapi`.

**Criterios de aceptación**
- [ ] Un solo controlador sirve web y API con el mismo sobre JSON.
- [ ] `POST …/exports` significa lo mismo en ambos lados.
- [ ] El lote de exportación existe también en la API.
- [ ] Se borran los dos controladores antiguos.

**Subtareas**
- [ ] Fijar el sobre único
- [ ] Unificar rutas y cliente
- [ ] OpenAPI

### T-62 — `get_design` con `include`

- **Descripción**: `get_design` copia `StudioEditor::api` y devuelve documento, kit, todos los recursos e historial de exportaciones.
- **Estado**: cancelado
- **Resultado**: Hecha en parte en [T-13](../2026-12-21-auditoria-completa/tasks.md): un único presentador en API y MCP; sin `include`.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: SB-14, SB-16
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.10h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: T-10
- **Tipo**: backend
- **Archivos**: `app/Mcp/Tools/GetDesign.php`, `app/Services/Studio/StudioEditor.php`
- **Cubre (tests)**: `StudioApiMcpTest`.
- **Verificación**: Pest de Studio y Mcp.

**Criterios de aceptación**
- [ ] La herramienta delega en el servicio.
- [ ] Por defecto devuelve el documento y los recursos que usa; `include` añade kit, recursos o exportaciones.

**Subtareas**
- [ ] Test RED del tamaño de respuesta
- [ ] Delegar y parámetro `include`

### T-63 — `patch_design`: edición parcial por id

- **Descripción**: Operaciones `set`, `add`, `remove` y `reorder` por id de elemento o página, aplicadas sobre el documento bloqueado y validadas con el validador común.
- **Estado**: cancelado
- **Resultado**: Aplazada: ampliación de MCP, no corrección.
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Origen**: SB-16
- **Tiempo humano**: est. 10h · real —
- **Tiempo IA (ejec.)**: est. 1.35h · real —
- **Supervisión**: est. 0.34h (≈25 % IA) · real —
- **Previsión IA**: 405k tok · ⚠️ verificar €
- **Dependencias**: T-34
- **Tipo**: backend
- **Archivos**: `app/Services/Studio/StudioPatch.php`, `app/Mcp/Tools/PatchDesign.php`, `app/Http/Controllers/Studio/StudioDesignController.php`, `docs/modulos/mcp.md`
- **Cubre (tests)**: Tests por operación, de conflicto de revisión y de operación inválida sin efecto parcial.
- **Verificación**: Pest de Studio y Mcp; edición real por MCP en producción.

**Criterios de aceptación**
- [ ] Cambiar un texto o un color no exige enviar el documento.
- [ ] Las operaciones son atómicas: si una falla, no se aplica ninguna.
- [ ] Respeta el bloqueo optimista por revisión.
- [ ] Disponible en API y MCP.

**Subtareas**
- [ ] Test RED por operación
- [ ] Servicio de parches
- [ ] Herramienta, endpoint y guía

### T-64 — Convención única de herramientas MCP

- **Descripción**: Dos convenciones de nombre, herramientas solapadas, listados sin cursor, marcas que no se aceptan por nombre y `get_report` con permiso de escritura.
- **Estado**: cancelado
- **Resultado**: Aplazada: cambiaría nombres que ya usan los clientes conectados.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: BE-18, SB-16
- **Tiempo humano**: est. 8h · real —
- **Tiempo IA (ejec.)**: est. 1.08h · real —
- **Supervisión**: est. 0.27h (≈25 % IA) · real —
- **Previsión IA**: 324k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Mcp/Tools/**`, `app/Mcp/Support/**`, `app/Mcp/Abilities.php`, `app/Mcp/Servers/SchedulerServer.php`, `docs/modulos/mcp.md`
- **Cubre (tests)**: Test estático de convención sobre el catálogo completo.
- **Verificación**: Pest de Mcp; reconexión de los clientes MCP documentada.

**Criterios de aceptación**
- [ ] Toda acción usa snake_case y `enum`.
- [ ] Todo listado usa `CursorPage` y toda herramienta con marca acepta su nombre.
- [ ] Existe `reports:read`.
- [ ] Los auxiliares salen de `Tools/`.
- [ ] Hay lote de exportación y borrado de diseños y exportaciones por MCP.
- [ ] Sin alias: se documenta la reconexión.

**Subtareas**
- [ ] Test estático de convención
- [ ] Renombrar y completar
- [ ] Guía de cambios para clientes

### T-65 — Esquema MCP generado del esquema compartido

- **Descripción**: `StudioPayload` describe a mano un subconjunto del documento: tercera copia de las reglas.
- **Estado**: cancelado
- **Resultado**: Aplazada: depende de T-34.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: SB-16
- **Tiempo humano**: est. 4h · real —
- **Tiempo IA (ejec.)**: est. 0.54h · real —
- **Supervisión**: est. 0.14h (≈25 % IA) · real —
- **Previsión IA**: 162k tok · ⚠️ verificar €
- **Dependencias**: T-34, T-64
- **Tipo**: backend
- **Archivos**: `app/Mcp/Tools/StudioPayload.php`, `resources/js/Studio/document-schema.json`
- **Cubre (tests)**: Test de que el esquema MCP coincide con el compartido.
- **Verificación**: Pest de Mcp.

**Criterios de aceptación**
- [ ] El esquema y la descripción del documento en MCP se generan de `document-schema.json`.
- [ ] No queda ninguna regla del documento en prosa escrita a mano.

**Subtareas**
- [ ] Test RED
- [ ] Generador

## Fase 12 — Frontend: una sola aplicación

**Estado**: cancelado · **Ola**: E · **Estimado**: 83h · **Real**: — · **Tokens est.**: 3362k

> Las mismas piezas en la parte social, el Estudio y Canva.

### T-66 — Cliente HTTP único y `useAsyncAction`

- **Descripción**: Tres clientes, seis `fetch` crudos y el bloque de carga y error copiado unas 25 veces.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-14](../2026-12-21-auditoria-completa/tasks.md): `lib/http.js` y `useRequest`.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: FE-01
- **Tiempo humano**: est. 7h · real —
- **Tiempo IA (ejec.)**: est. 0.95h · real —
- **Supervisión**: est. 0.24h (≈25 % IA) · real —
- **Previsión IA**: 284k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: frontend
- **Archivos**: `resources/js/lib/http.js`, `resources/js/Composables/useAsyncAction.js`, `resources/js/Studio/api.js`, `resources/js/Composables/useWorkflow.js`, páginas que los usan
- **Cubre (tests)**: `http.test.mjs` y tests de las páginas migradas.
- **Verificación**: `npm run test:unit`; E2E de Studio, Canva, Series y Approvals.

**Criterios de aceptación**
- [ ] `requestJson` es el único cliente; se borran `studioRequest` y `workflowRequest`.
- [ ] Los errores 422, 429 y de red se muestran igual en toda la app.
- [ ] Las peticiones se cancelan al desmontar.

**Subtareas**
- [ ] `useAsyncAction` con test
- [ ] Migrar por páginas
- [ ] Borrar los clientes antiguos

### T-67 — `TitledDialog` común

- **Descripción**: Un motor de diálogo y cinco carcasas con tres opacidades de fondo.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-14](../2026-12-21-auditoria-completa/tasks.md): `DialogShell` en toda la aplicación.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: FE-05
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.20h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: frontend
- **Archivos**: `resources/js/Components/TitledDialog.vue`, `resources/js/Components/Studio/StudioDialog.vue`, `resources/css/app.css`, unos 20 diálogos
- **Cubre (tests)**: `base-dialog.test.mjs` y `studio-common-controls.test.mjs`.
- **Verificación**: `npm run test:unit`; E2E con axe.

**Criterios de aceptación**
- [ ] `StudioDialog` se mueve a `Components/TitledDialog.vue` y se actualizan los usos.
- [ ] Todos los diálogos con título usan la misma carcasa y el mismo fondo.
- [ ] No queda la cadena literal de clases repetida.

**Subtareas**
- [ ] Mover y renombrar
- [ ] Migrar diálogos

### T-68 — `usePopover` para los desplegables

- **Descripción**: Ocho desplegables hechos a mano; cuatro no cierran al hacer clic fuera.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-08](../2026-12-21-auditoria-completa/tasks.md): desplegables con una pieza común.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: FE-06
- **Tiempo humano**: est. 5h · real —
- **Tiempo IA (ejec.)**: est. 0.68h · real —
- **Supervisión**: est. 0.17h (≈25 % IA) · real —
- **Previsión IA**: 203k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: frontend
- **Archivos**: `resources/js/Composables/usePopover.js`, `resources/js/Components/Dropdown.vue`, ocho componentes
- **Cubre (tests)**: Test de clic exterior, Escape y retorno de foco.
- **Verificación**: `npm run test:unit`; E2E del compositor.

**Criterios de aceptación**
- [ ] Los ocho cierran con clic exterior y Escape y devuelven el foco.
- [ ] Se borran los `onOutside` y `onTab` locales.

**Subtareas**
- [ ] Extraer de `Dropdown.vue`
- [ ] Migrar los ocho

### T-69 — Biblioteca del Estudio y Canva con las piezas comunes

- **Descripción**: Menús con `<details>`, chips sin `aria-pressed`, campos, avisos, estados vacíos y sondeos propios.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-08](../2026-12-21-auditoria-completa/tasks.md): sondeos, estados y tarjetas comunes.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: FE-04, FE-18
- **Tiempo humano**: est. 7h · real —
- **Tiempo IA (ejec.)**: est. 0.95h · real —
- **Supervisión**: est. 0.24h (≈25 % IA) · real —
- **Previsión IA**: 284k tok · ⚠️ verificar €
- **Dependencias**: T-66, T-67, T-68
- **Tipo**: frontend
- **Archivos**: `resources/js/Pages/Studio/Index.vue`, `resources/js/Pages/Canva/Index.vue`, `resources/js/Components/LoadMoreButton.vue`, `resources/js/types/canva.d.ts`
- **Cubre (tests)**: E2E de studio y canva en los tres tamaños, con axe.
- **Verificación**: E2E `studio-library` y `canva`.

**Criterios de aceptación**
- [ ] Menú de tarjeta con `Dropdown`; filtros con `aria-pressed`; campos con `.field`.
- [ ] Canva usa `FlashBanner`, `EmptyState` y `StatusBadge`.
- [ ] Los sondeos usan `usePolling`.
- [ ] Props de Canva tipadas.

**Subtareas**
- [ ] Biblioteca del Estudio
- [ ] Canva

### T-70 — `useResourceForm` en los CRUD en línea

- **Descripción**: El mismo formulario de alta y edición en cuatro páginas, con comportamientos distintos.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-14](../2026-12-21-auditoria-completa/tasks.md): `useCrudForm` en las cuatro páginas.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: FE-02
- **Tiempo humano**: est. 5h · real —
- **Tiempo IA (ejec.)**: est. 0.68h · real —
- **Supervisión**: est. 0.17h (≈25 % IA) · real —
- **Previsión IA**: 203k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: frontend
- **Archivos**: `resources/js/Composables/useResourceForm.js`, `resources/js/Components/BrandScopeSelect.vue`, `Pages/{Goals,Webhooks,SavedTexts,Campaigns}/Index.vue`
- **Cubre (tests)**: Test del composable; E2E de las cuatro páginas.
- **Verificación**: `npm run test:unit`; E2E.

**Criterios de aceptación**
- [ ] Las cuatro páginas avisan antes de descartar cambios y mueven el foco al editar.
- [ ] El selector de marca es un componente común.

**Subtareas**
- [ ] Composable con test
- [ ] Migrar las cuatro

### T-71 — Calendario: tarjeta única y agrupado por mapa

- **Descripción**: La tarjeta está copiada en tres vistas y cada celda filtra todos los ítems.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-14](../2026-12-21-auditoria-completa/tasks.md): tarjeta común en semana y mes, y publicaciones agrupadas una vez.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: FE-03
- **Tiempo humano**: est. 7h · real —
- **Tiempo IA (ejec.)**: est. 0.95h · real —
- **Supervisión**: est. 0.24h (≈25 % IA) · real —
- **Previsión IA**: 284k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: frontend
- **Archivos**: `resources/js/Pages/Calendar/Index.vue`, `resources/js/Components/Calendar/{CalendarItemCard,CalendarWeek,CalendarMonth,CalendarList}.vue`, `resources/js/Components/ApprovalBadge.vue`
- **Cubre (tests)**: Test del agrupado; E2E de calendario, incluido 375.
- **Verificación**: `npm run test:unit`; E2E `calendar` en los tres tamaños.

**Criterios de aceptación**
- [ ] Una sola tarjeta con densidad.
- [ ] Los ítems se agrupan una vez por render.
- [ ] La vista de mes es usable a 375 px.
- [ ] La insignia de aprobación se comparte con el compositor.

**Subtareas**
- [ ] Agrupado con test
- [ ] Tarjeta y vistas
- [ ] E2E a 375

### T-72 — `MediaPicker` único

- **Descripción**: Cinco formas de elegir un archivo; dos solo ven los últimos 50 o 100, sin miniatura.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-10](../2026-12-21-auditoria-completa/tasks.md): un único selector de Recursos.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: FE-11
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.20h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: frontend
- **Archivos**: `resources/js/Components/MediaPicker.vue`, `app/Http/Controllers/SiteController.php`, `app/Http/Controllers/SmartLinkController.php`, páginas que eligen media
- **Cubre (tests)**: Test del selector; E2E de Sitios, SmartLinks, Canva y compositor.
- **Verificación**: `npm run test:unit`; E2E.

**Criterios de aceptación**
- [ ] Un diálogo con miniaturas, búsqueda, filtro por tipo y paginación por cursor.
- [ ] Sitios y SmartLinks pueden elegir cualquier imagen de la biblioteca.
- [ ] Se borran las props `images` de los dos controladores.

**Subtareas**
- [ ] Componente
- [ ] Migrar los cinco usos

### T-73 — Carga: diálogos diferidos, Inter local y rutas filtradas

- **Descripción**: El compositor es un trozo de 182 KB, Inter se pide a Google y cada HTML lleva las 513 rutas.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-14](../2026-12-21-auditoria-completa/tasks.md): Inter local, rutas filtradas y diálogos diferidos.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: FE-09, FE-12, FE-13, FE-20
- **Tiempo humano**: est. 5h · real —
- **Tiempo IA (ejec.)**: est. 0.68h · real —
- **Supervisión**: est. 0.17h (≈25 % IA) · real —
- **Previsión IA**: 203k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: frontend
- **Archivos**: `resources/js/Pages/Posts/Compose.vue`, `resources/js/Pages/Studio/Index.vue`, `resources/views/app.blade.php`, `resources/css/app.css`, `app/Http/Middleware/SecurityHeaders.php`, `config/ziggy.php`, `resources/js/app.js`, `vite.config.js`
- **Cubre (tests)**: Test de CSP sin orígenes de Google; test de rutas excluidas.
- **Verificación**: Tamaños de `public/build/manifest.json` antes y después; Pest de Security.

**Criterios de aceptación**
- [ ] Los paneles que se abren por clic se cargan bajo demanda.
- [ ] Inter se sirve en local y la CSP no abre Google Fonts.
- [ ] Las rutas de API, MCP y webhooks no viajan en el HTML.
- [ ] La entrada global no importa el catálogo de fuentes del Estudio.

**Subtareas**
- [ ] Carga diferida
- [ ] Fuente local y CSP
- [ ] `config/ziggy.php`

### T-74 — Formato, paginación, tablas y títulos comunes

- **Descripción**: Formato de números y fechas disperso, cuatro paginaciones, once tablas con ocho estilos y títulos escritos a mano.
- **Estado**: cancelado
- **Resultado**: Hecha en parte en [T-08](../2026-12-21-auditoria-completa/tasks.md): fechas y paginación principal comunes; quedan tablas y títulos propios.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: FE-14, FE-15, FE-19, FE-20
- **Tiempo humano**: est. 9h · real —
- **Tiempo IA (ejec.)**: est. 1.22h · real —
- **Supervisión**: est. 0.30h (≈25 % IA) · real —
- **Previsión IA**: 365k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: frontend
- **Archivos**: `resources/js/lib/format.js`, `resources/js/Components/{Pagination,ClientPagination,PageHeader}.vue`, `resources/css/app.css`, `tailwind.config.js`, unas 40 páginas
- **Cubre (tests)**: `format.test.mjs`; E2E existentes.
- **Verificación**: `npm run test:unit`; E2E completo.

**Criterios de aceptación**
- [ ] Un solo texto para el valor nulo y una sola constante de idioma.
- [ ] Las fechas usan la zona de la marca.
- [ ] Inbox y contactos de sitios usan la paginación común.
- [ ] Clases `.data-table`, `.page-title` y `.section-title`.
- [ ] Los ayudantes puros viven en `lib/` y Tailwind mira los `.js`.

**Subtareas**
- [ ] Formato
- [ ] Paginación
- [ ] Tablas y títulos

### T-75 — Bloques de Sitios y SmartLinks

- **Descripción**: Diez editores de bloque en 670 líneas de plantilla y la carcasa duplicada entre dos páginas.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-08](../2026-12-21-auditoria-completa/tasks.md): `BlockCard` común.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: FE-10
- **Tiempo humano**: est. 12h · real —
- **Tiempo IA (ejec.)**: est. 1.62h · real —
- **Supervisión**: est. 0.41h (≈25 % IA) · real —
- **Previsión IA**: 486k tok · ⚠️ verificar €
- **Dependencias**: T-72
- **Tipo**: frontend
- **Archivos**: `resources/js/Pages/Sites/Edit.vue`, `resources/js/Pages/SmartLinks/Index.vue`, `resources/js/Components/Blocks/BlockShell.vue`, `resources/js/Components/Sites/blocks/*.vue`, `resources/js/Composables/useBlockList.js`
- **Cubre (tests)**: `sites.spec.ts` y `smartlinks-blocks.spec.ts`.
- **Verificación**: E2E de Sitios y SmartLinks en los tres tamaños.

**Criterios de aceptación**
- [ ] Un componente por tipo de bloque.
- [ ] La carcasa y la lógica de mover y quitar son comunes.
- [ ] `Sites/Edit.vue` baja de 300 líneas.

**Subtareas**
- [ ] `useBlockList` y `BlockShell`
- [ ] Un componente por bloque

### T-76 — Partir `useComposer` y la confirmación de Plan

- **Descripción**: `useComposer` es una función de 572 líneas, el fichero con más cambios del frontend, fuera del typecheck. `Posts/Plan.vue` mezcla la confirmación idempotente con la interfaz.
- **Estado**: cancelado
- **Resultado**: Aplazada: solo estructura; el compositor gana pruebas en esta ronda.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: FE-16, FE-17
- **Tiempo humano**: est. 14h · real —
- **Tiempo IA (ejec.)**: est. 1.89h · real —
- **Supervisión**: est. 0.47h (≈25 % IA) · real —
- **Previsión IA**: 567k tok · ⚠️ verificar €
- **Dependencias**: T-31
- **Tipo**: frontend
- **Archivos**: `resources/js/Composables/useComposer.js`, `resources/js/Composables/composer/{useComposerTargets,useComposerSchedule,useComposerSubmit,useComposerTexts,useComposerPreview}.js`, `resources/js/Composables/useIdempotentSubmit.js`, `resources/js/Pages/Posts/Plan.vue`
- **Cubre (tests)**: `composer-composables.test.mjs` y `composer*.spec.ts`.
- **Verificación**: `npm run test:unit` y `npm run typecheck`; E2E del compositor.

**Criterios de aceptación**
- [ ] `useComposer` queda como ensamblador de cinco composables tipados.
- [ ] La confirmación idempotente es un composable reutilizable.
- [ ] El recuento de texto por red se comparte entre compositor y plan.

**Subtareas**
- [ ] Caracterizar con los tests actuales
- [ ] Extraer uno a uno
- [ ] Idempotencia de Plan

## Fase 13 — Backend: duplicación y contratos

**Estado**: cancelado · **Ola**: E · **Estimado**: 53h · **Real**: — · **Tokens est.**: 2147k

> Que añadir una red o un caso de uso toque un solo sitio.

### T-77 — Cliente HTTP común de conectores y lectura de media

- **Descripción**: LinkedIn y Pinterest tienen clientes gemelos, la validación del host de subida está escrita seis veces y leer la media, otras seis.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-07](../2026-12-21-auditoria-completa/tasks.md): cliente y lectura de media comunes.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: BE-10, BE-22
- **Tiempo humano**: est. 8h · real —
- **Tiempo IA (ejec.)**: est. 1.08h · real —
- **Supervisión**: est. 0.27h (≈25 % IA) · real —
- **Previsión IA**: 324k tok · ⚠️ verificar €
- **Dependencias**: T-17
- **Tipo**: backend
- **Archivos**: `app/Connectors/Support/ApiClient.php`, `app/Connectors/Support/MediaFile.php`, `app/Connectors/{LinkedIn,Pinterest}/*Client.php`, publishers
- **Cubre (tests)**: Tests de conectores existentes y test del cliente común.
- **Verificación**: Pest de Connectors.

**Criterios de aceptación**
- [ ] Cada red aporta solo su tabla de estado a excepción.
- [ ] `assertHost` y la lectura de media existen una vez, con un solo código de error.

**Subtareas**
- [ ] Caracterizar con `Http::fake`
- [ ] Cliente común y migración

### T-78 — OAuth2 común

- **Descripción**: Canje y refresco repetidos en cinco conectores, con divergencias en la caducidad.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-07](../2026-12-21-auditoria-completa/tasks.md): OAuth 2.0 común.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: BE-11
- **Tiempo humano**: est. 4h · real —
- **Tiempo IA (ejec.)**: est. 0.54h · real —
- **Supervisión**: est. 0.14h (≈25 % IA) · real —
- **Previsión IA**: 162k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Connectors/Support/OAuth2Tokens.php`, cinco conectores
- **Cubre (tests)**: Tests de canje y refresco por red, con caducidad 0 y ausente.
- **Verificación**: Pest de Connectors y Connections.

**Criterios de aceptación**
- [ ] Una sola función de petición de token y un solo cálculo de caducidad.
- [ ] Los cinco conectores tratan igual una caducidad 0 o ausente.

**Subtareas**
- [ ] Test RED de caducidad
- [ ] Extraer y migrar

### T-79 — Cliente de TikTok y capa única en Meta y Google

- **Descripción**: TikTok no tiene cliente y su publisher tiene 612 líneas. Meta y Google tienen dos capas HTTP con tablas de error distintas.
- **Estado**: cancelado
- **Resultado**: Hecha en parte en [T-07](../2026-12-21-auditoria-completa/tasks.md): Meta y Google, una capa; TikTok sigue con la suya.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: BE-12, BE-13
- **Tiempo humano**: est. 10h · real —
- **Tiempo IA (ejec.)**: est. 1.35h · real —
- **Supervisión**: est. 0.34h (≈25 % IA) · real —
- **Previsión IA**: 405k tok · ⚠️ verificar €
- **Dependencias**: T-77
- **Tipo**: backend
- **Archivos**: `app/Connectors/TikTok/{TikTokClient,TikTokChunkedUpload,TikTokPostInfo}.php`, `app/Connectors/Meta/MetaConnector.php`, `app/Connectors/Meta/GraphClient.php`, `app/Connectors/Google/**`
- **Cubre (tests)**: Tests de TikTok, Meta y YouTube existentes.
- **Verificación**: Pest de Connectors; smoke real de TikTok, Facebook e Instagram.

**Criterios de aceptación**
- [ ] `TikTokPublisher` baja de 250 líneas.
- [ ] `MetaConnector` usa `GraphClient` y `GraphErrors`.
- [ ] Google traduce errores en un solo sitio.

**Subtareas**
- [ ] TikTok
- [ ] Meta
- [ ] Google

### T-80 — Contrato de opciones por red

- **Descripción**: Normalización, errores y capacidades por red están repartidos en tres ficheros; web y API difieren.
- **Estado**: cancelado
- **Resultado**: Aplazada: sin fallo detrás.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: BE-14
- **Tiempo humano**: est. 7h · real —
- **Tiempo IA (ejec.)**: est. 0.95h · real —
- **Supervisión**: est. 0.24h (≈25 % IA) · real —
- **Previsión IA**: 284k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Connectors/Contracts/PostOptionsSchema.php`, `app/Services/Posts/PostPlanner.php`, `app/Services/AccountPresenter.php`, `app/Http/Controllers/PostController.php`
- **Cubre (tests)**: Tests de `PostPlanner` y de capacidades iguales en web, API y MCP.
- **Verificación**: Pest de Posts, Api y Mcp.

**Criterios de aceptación**
- [ ] Cada red registra su esquema de opciones.
- [ ] Web, API y MCP reciben el mismo mapa de capacidades.
- [ ] Añadir una red no toca `PostPlanner`.

**Subtareas**
- [ ] Contrato y registro
- [ ] Migrar redes
- [ ] Unificar capacidades

### T-81 — Errores de dominio y reglas de validación compartidas

- **Descripción**: La traducción de errores está escrita tres veces con respuestas distintas, y las reglas de validación, en tres estilos que ya divergen.
- **Estado**: cancelado
- **Resultado**: Hecha en parte en [T-07](../2026-12-21-auditoria-completa/tasks.md): validación común en la bandeja y traducción única de errores por canal.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: BE-16, BE-17
- **Tiempo humano**: est. 10h · real —
- **Tiempo IA (ejec.)**: est. 1.35h · real —
- **Supervisión**: est. 0.34h (≈25 % IA) · real —
- **Previsión IA**: 405k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Exceptions/DomainValidationException.php`, `bootstrap/app.php`, `app/Support/DomainErrorTranslator.php`, `app/Validation/*Rules.php`, controladores y herramientas MCP
- **Cubre (tests)**: Tests de paridad de respuesta entre web, API y MCP para los mismos errores.
- **Verificación**: Pest completo.

**Criterios de aceptación**
- [ ] Se borran los 27 `catch` idénticos.
- [ ] API y MCP devuelven el mismo código para el mismo error.
- [ ] Las reglas de inbox y posts viven en una clase por recurso.
- [ ] Un filtro inválido da error en MCP igual que en la API.

**Subtareas**
- [ ] Tests de paridad
- [ ] Excepción y traductor
- [ ] Clases de reglas

### T-82 — Partir Inbox, IA, Autolistas y Media

- **Descripción**: Cuatro servicios de 570 a 730 líneas con varias responsabilidades cada uno; doce policies repetidas.
- **Estado**: cancelado
- **Resultado**: Aplazada: solo estructura.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: BE-19, BE-20, BE-21, BE-23
- **Tiempo humano**: est. 14h · real —
- **Tiempo IA (ejec.)**: est. 1.89h · real —
- **Supervisión**: est. 0.47h (≈25 % IA) · real —
- **Previsión IA**: 567k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Services/Inbox/**`, `app/Services/Ai/**`, `app/Services/Autolists/**`, `app/Services/Media/**`, `app/Policies/OwnedResourcePolicy.php`
- **Cubre (tests)**: Suites de Inbox, Ai, Autolists y Media existentes.
- **Verificación**: Pest completo.

**Criterios de aceptación**
- [ ] Ninguna clase resultante supera 300 líneas.
- [ ] La sincronización del inbox carga los comentarios existentes en una consulta por publicación.
- [ ] Las policies heredan de una base común.
- [ ] `RouteLimits` sale de `app/`.

**Subtareas**
- [ ] Inbox con la consulta por lote
- [ ] IA
- [ ] Autolistas y Media
- [ ] Policies

## Fase 14 — Estructura, operación y cierre

**Estado**: cancelado · **Ola**: E · **Estimado**: 25h · **Real**: — · **Tokens est.**: 1013k

> Dejar ordenados los espacios de nombres, las migraciones, el runbook y la documentación.

### T-83 — Subespacios de nombres del Estudio

- **Descripción**: 69 clases en un espacio plano; el conflicto 409 no es uniforme.
- **Estado**: cancelado
- **Resultado**: Aplazada: solo estructura.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: SB-24
- **Tiempo humano**: est. 4h · real —
- **Tiempo IA (ejec.)**: est. 0.54h · real —
- **Supervisión**: est. 0.14h (≈25 % IA) · real —
- **Previsión IA**: 162k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Services/Studio/{Av,Charts,Captions,Datasets,Templates,Render}/**`
- **Cubre (tests)**: Suite de Studio.
- **Verificación**: Pest de Studio y Larastan.

**Criterios de aceptación**
- [ ] Las familias viven en su subespacio, sin alias.
- [ ] Las automatizaciones lanzan `StudioDesignConflict`.

**Subtareas**
- [ ] Mover por familias
- [ ] Unificar el conflicto

### T-84 — Volcado de esquema y migraciones con fecha real

- **Descripción**: Catorce migraciones con fecha futura obligan a comprobar `hasColumn` en las nuevas.
- **Estado**: cancelado
- **Resultado**: Hecha en parte en [T-04](../2026-12-21-auditoria-completa/tasks.md): una prueba impide nuevas migraciones con fecha futura; las ya aplicadas se quedan.
- **Clase**: refactor (caracterización en verde antes de mover código)
- **Origen**: SB-19
- **Tiempo humano**: est. 5h · real —
- **Tiempo IA (ejec.)**: est. 0.68h · real —
- **Supervisión**: est. 0.17h (≈25 % IA) · real —
- **Previsión IA**: 203k tok · ⚠️ verificar €
- **Dependencias**: T-28, T-35, T-40
- **Tipo**: backend
- **Archivos**: `database/schema/mysql-schema.sql`, `database/migrations/**`, `app/Services/Studio/StudioDocumentMigration.php`
- **Cubre (tests)**: Job `migrate-mysql` y suite completa sobre el volcado.
- **Verificación**: Volcado comparado con producción; CI en verde.

**Criterios de aceptación**
- [ ] Las migraciones arrancan de un volcado verificado contra producción.
- [ ] No queda ningún `Schema::hasColumn` defensivo.
- [ ] `StudioDocumentMigration` sale de `app/` o se borra.

**Subtareas**
- [ ] Volcado y comparación
- [ ] Limpiar defensas

### T-85 — Runbook único, tag por despliegue y changelog por versión

- **Descripción**: La documentación de despliegue está duplicada y se contradice; no hay tags ni versiones.
- **Estado**: cancelado
- **Resultado**: Hecha en parte en [T-03](../2026-12-21-auditoria-completa/tasks.md): un único runbook; sin etiqueta por despliegue.
- **Clase**: proceso (sin código de aplicación)
- **Origen**: PR-16, PR-18
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.20h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: operación
- **Archivos**: `deploy/hestia/README.md`, `docs/modulos/despliegue.md`, `deploy/systemd/README.md`, `deploy/hestia/deploy.sh`, `CHANGELOG.md`, `CHANGELOG.es.md`
- **Cubre (tests)**: `DeployScriptTest`.
- **Verificación**: Un despliegue real crea el tag y corta la sección del changelog.

**Criterios de aceptación**
- [ ] `deploy/hestia/README.md` es la única fuente; el resto enlaza.
- [ ] Todas las rutas hablan de PHP 8.5.
- [ ] Cada despliegue crea un tag y una sección fechada en el changelog.
- [ ] `deploy.sh` carga un `deploy.env` local y no tiene rama `sudo`.

**Subtareas**
- [ ] Deduplicar documentación
- [ ] Tag y corte de changelog
- [ ] `deploy.env`

### T-86 — Índices de documentación con test y archivo de ledgers

- **Descripción**: Índices con 6 y 19 documentos sin enlazar, cifras escritas a mano y un ledger cerrado de 5.698 líneas sin archivar.
- **Estado**: cancelado
- **Resultado**: Hecha en parte en [T-04](../2026-12-21-auditoria-completa/tasks.md): índices al día; los ledgers antiguos no se archivan.
- **Clase**: proceso (sin código de aplicación)
- **Origen**: PR-19, PR-15
- **Tiempo humano**: est. 4h · real —
- **Tiempo IA (ejec.)**: est. 0.54h · real —
- **Supervisión**: est. 0.14h (≈25 % IA) · real —
- **Previsión IA**: 162k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: documentación
- **Archivos**: `docs/README.md`, `docs/RAG-INDEX.md`, `README.md`, `docs/guias/testing.md`, `tests/frontend/docs-index.test.mjs`, `docs/roadmap/README.md`
- **Cubre (tests)**: Test que falla si un documento no está en los índices.
- **Verificación**: `npm run test:unit`.

**Criterios de aceptación**
- [ ] Todo documento de `modulos`, `guias`, `referencia` y `usuario` está en ambos índices.
- [ ] No quedan recuentos de tests escritos a mano.
- [ ] El ledger de `audit-hardening` está archivado.
- [ ] Norma de evidencias: informe y manifiesto en el repositorio, binarios como artefacto.

**Subtareas**
- [ ] Test de índices
- [ ] Archivar y norma

### T-87 — Ensayo de rollback y destino remoto de copias

- **Descripción**: El rollback solo está probado en seco y las dos copias diarias están en el mismo disco del VPS.
- **Estado**: cancelado
- **Resultado**: Aplazada: necesita el VPS y un destino externo: lo decide el dueño.
- **Clase**: manual (lo ejecuta o decide el usuario)
- **Origen**: PR-17
- **Tiempo humano**: est. 2h · real —
- **Tiempo IA (ejec.)**: est. 0.27h · real —
- **Supervisión**: est. 0.07h (≈25 % IA) · real —
- **Previsión IA**: 81k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: operación
- **Archivos**: `deploy/hestia/README.md`, `.env` de producción
- **Cubre (tests)**: n/a.
- **Verificación**: Tabla de verificación del runbook con fecha y resultado.

**Criterios de aceptación**
- [ ] Rollback real ensayado con un commit inocuo.
- [ ] `BACKUP_DEST` remoto configurado y `BACKUP_HEALTH=true`.

**Subtareas**
- [ ] Ensayo
- [ ] Destino remoto

### T-88 — Decisiones de repositorio

- **Descripción**: El repositorio es público y `CONTINUE-HERE.md` publica dominio, cuentas y horarios de copias. Hay 39 ramas fusionadas sin borrar.
- **Estado**: cancelado
- **Resultado**: Hecha en parte en [T-04](../2026-12-21-auditoria-completa/tasks.md): `CONTINUE-HERE.md` sale del repositorio; quedan ramas fusionadas sin borrar.
- **Clase**: manual (lo ejecuta o decide el usuario)
- **Origen**: PR-20
- **Tiempo humano**: est. 1h · real —
- **Tiempo IA (ejec.)**: est. 0.14h · real —
- **Supervisión**: est. 0.03h (≈25 % IA) · real —
- **Previsión IA**: 41k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: repositorio
- **Archivos**: `CONTINUE-HERE.md`, ajustes del repositorio en GitHub
- **Cubre (tests)**: n/a.
- **Verificación**: Decisión D6 anotada y aplicada.

**Criterios de aceptación**
- [ ] Visibilidad decidida.
- [x] `CONTINUE-HERE.md` contiene solo el estado vigente. (Borrado el 2026-12-21; lo vigente está en `docs/`.)
- [ ] Borrado de rama al fusionar activado y ramas antiguas purgadas.

**Subtareas**
- [ ] Decidir
- [ ] Aplicar

### T-89 — Cierre: documentación, changelog y retro

- **Descripción**: Actualizar módulos y guías, sincronizar el changelog, pasar la spec a implementada y hacer la retro con real frente a estimado.
- **Estado**: cancelado
- **Resultado**: Hecha en [T-02](../2026-12-21-auditoria-completa/tasks.md): este cierre.
- **Clase**: proceso (sin código de aplicación)
- **Origen**: —
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.10h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: documentación
- **Archivos**: `docs/modulos/estudio.md`, `docs/modulos/mcp.md`, `CHANGELOG.md`, `CHANGELOG.es.md`, `docs/roadmap/CALIBRATION.md`, `retro.md`
- **Cubre (tests)**: n/a.
- **Verificación**: Criterio de cierre de la spec cumplido punto por punto.

**Criterios de aceptación**
- [ ] Documentación al día.
- [ ] Changelog generado desde el ledger.
- [ ] Retro escrita y fila en `CALIBRATION.md`.

**Subtareas**
- [ ] Documentación
- [ ] Changelog
- [ ] Retro
