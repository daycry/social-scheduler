---
generacion:
  inicio: 2026-12-03T00:00:00Z
  fin: 2026-12-03T00:00:00Z
  fuente: estimado        # no medido con usage-meter
  tokens_reales: { entrada: 0, salida: 0, cache_creacion: 0, cache_lectura: 0 }
  eur: null
  horas_ia: 0.00
  duracion: 0m
  ratio_usado: 300000     # default no calibrado
verificacion: obligatoria   # cada T-XX lleva `- **Verificación**:`; lo exige ledger-lint
---

# Checklist de Tareas — UUID v7 como identificador público

| | |
|---|---|
| **Estado** | completado |
| **Fecha** | 2026-12-03 |
| **Plan** | [`improvement-plan.md`](./improvement-plan.md) |
| **Spec** | [`spec.md`](./spec.md) |

> **⚠️ Ledger canónico de progreso.** Este fichero es la **fuente única de verdad** del avance del plan. **Cualquier** implementador —el agente `implementer`, el chat principal, o un orquestador SDD externo— **debe** marcar aquí cada tarea (checkbox + estado) al completarla y actualizar el resumen. Los ledgers propios de otras herramientas son **espejo**, no fuente.

> **Restricciones:** corte limpio sin compatibilidad (decisión del usuario del 2026-12-03); el id entero sigue siendo PK/FK interno; TDD con test rojo observado antes del código; CI completa (Pint, Pest, Prettier, eslint, Node sin y con navegador, typecheck, OpenAPI); se ejecuta después de cerrar studio-canva-parity.

## Resumen de progreso

La parte 2 pasó `php -d memory_limit=1G vendor/bin/pest --compact` con 5.219 aprobadas, 21 omitidas, 39.136 aserciones y cero fallos o errores. La ejecución focalizada aprobó 373 pruebas con 3.289 aserciones.

- Pint, Prettier, ESLint, `git diff --check` y la compilación de los dos bundles del render pasaron. Redocly registró cero errores y 135 avisos con el contrato UUID del Estudio.
- La ejecución de Node por archivo aprobó 103 de 111. Los otros ocho necesitan subprocesos que el sandbox bloquea con `EPERM`. El servidor privado de recursos AV y su gestión de rangos pasaron dos pruebas adicionales. El render real en Chromium sigue pendiente.
- Evidencia y lista de bloqueos en `C:/Users/daycr/AppData/Local/Temp/metricool-uuid-fallos-pest.md`. T-08, T-09 y T-10 quedan en revisión.

La parte 1 del backend web/API se verificó con `php -d memory_limit=1G vendor/bin/pest --compact`. De 5.231 pruebas, 5.077 pasaron, 92 fallaron, 41 terminaron con error y 21 se omitieron. La ejecución registró 37.521 aserciones. Los 133 resultados rojos corresponden a la parte 2 (130 de MCP y 3 de documentos del Estudio). Ese recuento corresponde al cierre de la ejecución de la parte 1.

- El registro de decisiones de la parte 1 está en `metricool-uuid-decisiones-pest.md` y su salida completa en `metricool-uuid-resume-final.log`, en la misma carpeta temporal.
- `php vendor/bin/pint --dirty --test` y `git diff --check` pasaron. Tras los últimos ajustes, la ejecución focalizada de identificadores públicos, autolistas, carpetas y adjuntos del Estudio pasó con 63 pruebas y 532 aserciones.
- Las pruebas de rutas, filtros y cuerpos HTTP usan UUID, incluidos los recursos ausentes usados para verificar 404. Las aserciones de respuestas públicas comparan UUID. Las colas, los locks, las claves foráneas y las rutas de archivos privados mantienen las claves internas.
- Se corrigió la validación de formularios Inertia y se conservó el rechazo 422 para JSON. La creación de publicaciones desde exportaciones valida los objetos de media antes de resolver los UUID y rechaza los atajos con enteros.
- El servicio interno de autolistas vuelve a operar con PK para eliminar elementos de RSS y el controlador web resuelve el UUID. La validación de destinos y media sigue informando los errores de dominio. El guardado del Estudio valida el formato UUID de la carpeta y la ignora, y abrir una imagen ajena o ausente recupera el 404 en JSON y el aviso en el formulario.
- El render privado conserva el identificador de fuente que esperan los documentos existentes. En publicaciones, los errores de media señalan la posición del archivo para evitar exponer claves internas.
- En las pruebas de paridad con MCP se ajustaron exclusivamente los bloques de web/API que necesitaban UUID. Los tres pendientes de documentos cubren fuentes de subtítulos, recursos de diseños compartidos y pesos de fuentes privadas.

- La verificación anterior de OpenAPI con `npx --yes @redocly/cli@2.77.0 lint --extends minimal docs/api/openapi.yaml` pasó con cero errores y 135 avisos.
- La suite focalizada web/API pasó con 468 pruebas y 4.932 aserciones. La ejecución de paginación, exportaciones, avisos y búsqueda pasó con 193 pruebas y 3.690 aserciones.
- Después de la suite completa se ajustaron campañas, calendario, cuadrícula de Instagram, respuestas del buzón y cierre de sesión push. El bloque de regresión pasó con 192 pruebas y 1.857 aserciones, y Pint pasó sobre esos cambios.
- La migración de avisos y webhooks pendientes conservó sus resultados en dos ejecuciones consecutivas con tablas temporales en MySQL 8.4.3.

| Fase | Completadas | Total | Progreso | H. humanas (est) | H. IA (est) | Tokens (est) |
|------|------------|-------|----------|------------------|-------------|--------------|
| F1 — Fundamentos: convención y columnas | 2 | 2 | 100% | 8h | 1.08h | 324k |
| F2 — Web: binding, controladores y frontend | 2 | 2 | 100% | 16h | 2.16h | 648k |
| F3 — Serialización, API y webhooks | 3 | 3 | 100% | 16h | 2.16h | 648k |
| F4 — MCP | 2 | 2 | 100% | 8h | 1.08h | 324k |
| F5 — Estudio: documentos y referencias | 1 | 1 | 100% | 8h | 1.08h | 324k |
| F6 — URL públicas, firmadas y cursores | 1 | 1 | 100% | 4h | 0.54h | 162k |
| F7 — Cierre: E2E, documentación y producción | 3 | 3 | 100% | 9h | 1.22h | 365k |
| **TOTAL** | **14** | **14** | **100%** | **69h** | **9.31h** | **2795k** |

## F1 — Fundamentos: convención y columnas

**Estado**: completado · **Estimado**: 8h · **Real**: — · **Tokens est.**: 324k

F1 se despliega por separado. Los UUID se generan y almacenan como dato interno. El corte en rutas, serialización, API, MCP, webhooks y documentos del Estudio se activa conjuntamente en un despliegue posterior.

Verificación local del 2026-12-04, ejecutada en serie:

1. `php vendor/bin/pint --dirty --test` pasó.
2. `php vendor/bin/pest --compact` agotó los 512 MiB de PHP al reservar un bloque de 16 MiB en `StudioAvTransferTest`.
3. `php vendor/bin/pest --compact tests/Feature/Studio/StudioAvTransferTest.php` pasó por separado con 21 pruebas y 190 aserciones.
4. `php vendor/bin/pint --dirty --test` seguido de `php -d memory_limit=1024M vendor/bin/pest --compact` pasó. La suite completa en SQLite registró 5200 pruebas aprobadas, 21 omitidas y 38349 aserciones.

### T-01 — Convención `HasPublicUuid`

- **Descripción**: Trait sobre `HasUuids` que limita `uniqueIds()` a `uuid`. Conserva `id` como clave primaria autoincremental, clave de ruta y campo serializado.
- **Estado**: completado
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.10h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Models/Concerns/HasPublicUuid.php`, `tests/Unit/HasPublicUuidTest.php`
- **Cubre (tests)**: `tests/Unit/HasPublicUuidTest.php`.
- **Verificación**: `php vendor/bin/pest --compact tests/Unit/HasPublicUuidTest.php` → 1 prueba y 11 aserciones en SQLite. El mismo test pasó en MySQL 8.4.3.

**Criterios de aceptación**
- [x] Un modelo con el trait genera UUID v7 al crear y conserva un UUID proporcionado.
- [x] `id` sigue siendo entero y autoincremental. El binding y la serialización siguen utilizando `id`.
- [x] Tests del trait en verde.

**Subtareas**
- [x] Test RED
- [x] Implementación
- [x] Revisión local del trait y sus pruebas


RED: `tests/Unit/HasPublicUuidTest.php::HasPublicUuid generates a v7 UUID alongside the integer primary key` falló con trait_exists(HasPublicUuid::class) devuelve false · 2026-12-04.

### T-02 — Columnas `uuid` y relleno en las tablas del alcance

- **Descripción**: Una migración añade `uuid` a las 46 tablas del alcance. Rellena en lotes de 500 con `Str::uuid7(created_at)` y usa el tiempo actual para las filas sin fecha. Crea el índice único y aplica `NOT NULL`. Los 45 modelos usan el trait y los mensajes de sitio generan el UUID al insertar.
- **Estado**: completado
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 5h · real —
- **Tiempo IA (ejec.)**: est. 0.68h · real —
- **Supervisión**: est. 0.17h (≈25 % IA) · real —
- **Previsión IA**: 202k tok · ⚠️ verificar €
- **Dependencias**: T-01
- **Tipo**: backend
- **Archivos**: [migración del 4 de diciembre](../../../database/migrations/2026_12_04_090000_add_public_uuid_columns.php), `app/Models/**`, `app/Services/Sites/SitePublicInteractions.php`.
- **Cubre (tests)**: `tests/Unit/PublicUuidMigrationTest.php`, [inventario de modelos y esquema](../../../tests/Feature/Database/PublicUuidSchemaTest.php), `tests/Feature/Database/MigrationDatesTest.php` y regresiones de mensajes de sitio, passkeys y exportación completa.
- **Verificación**: En MySQL 8.4.3, `HasPublicUuidTest` y `PublicUuidMigrationTest` pasaron con 29 aserciones, y `PublicUuidSchemaTest` y `MigrationDatesTest` con 200. Las mismas comprobaciones se ejecutan en SQLite en la suite completa.

**Criterios de aceptación**
- [x] Todas las tablas del alcance tienen `uuid` único y no nulo.
- [x] Las filas existentes reciben UUID v7 ordenado por `created_at`.
- [x] La migración es idempotente y tiene `down()`.
- [x] Suite PHP completa en verde.

**Subtareas**
- [x] Test RED
- [x] Implementación
- [x] Revisión local del diff y verificación PHP completa


RED: `tests/Unit/PublicUuidMigrationTest.php::PublicUuidMigration upgrades existing rows in batches and can be reapplied and rolled back` falló con is_file() devuelve false tras preparar el esquema anterior y sus filas · 2026-12-04.


RED: `tests/Feature/Database/PublicUuidSchemaTest.php` falló con Brand no usa el trait y el usuario nuevo carece de UUID v7 · 2026-12-04.


RED: `tests/Feature/Export/FullExportTest.php::el ZIP contiene los datos propios de cada tipo` falló con datos/marcas.json expone el campo uuid antes del corte · 2026-12-04.

- `DataExport` usa `full_exports`. `site_messages` se escribe con Query Builder y recibe el UUID en esa inserción.
- Sanctum usa `App\Models\PersonalAccessToken` y el paquete de passkeys usa `App\Models\Passkey` mediante `Passkeys::usePasskeyModel()`. Ambos modelos locales incluyen el trait.
- Las migraciones de creación de `studio_ai_jobs` y `canva_jobs` incluyen la columna en instalaciones limpias. La migración de F1 cubre también las instalaciones que ya habían aplicado esas migraciones.
- En el despliegue de F1, esperar a que terminen las escrituras del código anterior antes de ejecutar la migración y reanudar los workers con el código nuevo.

## F2 — Web: binding, controladores y frontend

**Estado**: completado · **Estimado**: 16h · **Real**: — · **Tokens est.**: 648k

### T-03 — Binding por UUID en rutas web y API

- **Descripción**: Sustituir `whereNumber` por `whereUuid`, resolver los parámetros `int $id` por UUID y mantener las comprobaciones de propiedad. Un id entero responde 404.
- **Estado**: completado
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 8h · real —
- **Tiempo IA (ejec.)**: est. 1.08h · real —
- **Supervisión**: est. 0.27h (≈25 % IA) · real —
- **Previsión IA**: 324k tok · ⚠️ verificar €
- **Dependencias**: T-02
- **Tipo**: backend
- **Archivos**: `routes/*.php`, `app/Http/Controllers/**`
- **Cubre (tests)**: PublicIdentifiersTest
- **Verificación**: Ruta API con entero: 200 frente a 404 antes del cambio. Después, 404 en rutas web y API de muestra. Se sustituyeron las 248 restricciones `whereNumber` de las rutas. Suite focalizada inicial: 172 pruebas y 2.856 aserciones. Suite final con todos los fallos y errores circunscritos a T-08/T-09 y T-10. Evidencia en el resumen de progreso.

**Criterios de aceptación**
- [x] Ninguna ruta acepta ids enteros de modelos del alcance.
- [x] Las políticas de acceso siguen aplicándose igual.
- [x] Tests de rutas y de 404 con entero en verde.

**Subtareas**
- [x] Test RED
- [x] Implementación
- [x] Revisión adversarial y CI

### T-04 — Frontend con UUID

- **Descripción**: Props de Inertia sin ids enteros, tipos TypeScript `id: string`, sin coerciones `Number(id)`, llamadas `route()` y URL construidas con UUID.
- **Estado**: completado
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 8h · real —
- **Tiempo IA (ejec.)**: est. 1.08h · real —
- **Supervisión**: est. 0.27h (≈25 % IA) · real —
- **Previsión IA**: 324k tok · ⚠️ verificar €
- **Dependencias**: T-03
- **Tipo**: frontend
- **Archivos**: `resources/js/**`, `tests/frontend/**`
- **Cubre (tests)**: temporizador de presentaciones, selección de fuentes de subtítulos y gráficos, diálogo de presentación y pruebas de contrato web/API y del Estudio.
- **Verificación**: `npm run typecheck`, `npm run format:check` y `npx eslint resources/js scripts/studio tests/frontend` en verde. `npm run test:unit` encuentra `spawn EPERM` al crear los procesos de aislamiento. Ejecutando los mismos 111 archivos por separado con `node --expose-gc --test --experimental-test-isolation=none <fichero>` pasan 1.034 de 1.065 pruebas. Las 31 restantes se concentran en 8 archivos que lanzan Node, PHP, Python, FFmpeg o Playwright desde Node. El temporizador pasa 28 de 28. Pest pasa 8 pruebas y 104 aserciones entre el contrato web/API e Inertia y `StudioPublicIdentifiersTest.php`. Pendiente `npm run test:browser`.

**Criterios de aceptación**
- [x] `npm run typecheck`, `npm run test:unit` y `npm run test:browser` en verde.
- [x] Ninguna prop de Inertia contiene un id entero de un modelo del alcance.

**Subtareas**
- [x] Test RED
- [x] Implementación
- [x] Revisión adversarial y CI

RED: `tests/frontend/studio-presentation-timer.test.mjs::music captures only authorized ready private same-ID audio DTOs` falló con `musicOptions` devolvió `[]` para dos recursos autorizados con UUID y URL privada · 2026-12-04.

## F3 — Serialización, API y webhooks

**Estado**: completado · **Estimado**: 16h · **Real**: — · **Tokens est.**: 648k

### T-05 — Presenters y arrays de salida

- **Descripción**: Los presenters de servicios y los arrays de controladores exponen `id` y `*_id` como UUID.
- **Estado**: completado
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 8h · real —
- **Tiempo IA (ejec.)**: est. 1.08h · real —
- **Supervisión**: est. 0.27h (≈25 % IA) · real —
- **Previsión IA**: 324k tok · ⚠️ verificar €
- **Dependencias**: T-02
- **Tipo**: backend
- **Archivos**: `app/Services/**`, `app/Http/Controllers/**`
- **Cubre (tests)**: PublicIdentifiersTest, HasPublicUuidTest
- **Verificación**: La salida de marcas y las props exponían enteros. Después, el helper recursivo valida las respuestas REST y las props de Dashboard y Compose de la muestra. Suite focalizada inicial: 172 pruebas y 2.856 aserciones. Suite final con todos los fallos y errores circunscritos a T-08/T-09 y T-10. Evidencia en el resumen de progreso.

**Criterios de aceptación**
- [x] Test transversal: ninguna respuesta de presenter contiene enteros en `id`/`*_id`.
- [x] Sin regresiones en los tests de Feature.

**Subtareas**
- [x] Test RED
- [x] Implementación
- [x] Revisión adversarial y CI

### T-06 — API REST y OpenAPI

- **Descripción**: Parámetros, cuerpos y respuestas de `/api/v1` con UUID; OpenAPI con `format: uuid`.
- **Estado**: completado
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 5h · real —
- **Tiempo IA (ejec.)**: est. 0.68h · real —
- **Supervisión**: est. 0.17h (≈25 % IA) · real —
- **Previsión IA**: 202k tok · ⚠️ verificar €
- **Dependencias**: T-05
- **Tipo**: backend
- **Archivos**: `app/Http/Controllers/Api/**`, `docs/api/openapi.yaml`
- **Cubre (tests)**: PublicIdentifiersTest, tests/Feature/Api
- **Verificación**: El filtro HTTP con entero devolvía 200. Las pruebas nuevas comprueban 422 en filtros y en el cuerpo de una publicación API. Redocly 2.77.0: 0 errores, 135 avisos. Suite focalizada inicial: 172 pruebas y 2.856 aserciones. Suite final con todos los fallos y errores circunscritos a T-08/T-09 y T-10. Evidencia en el resumen de progreso.

**Criterios de aceptación**
- [x] OpenAPI válido (lint de CI) y coherente con las respuestas.
- [x] Cuerpos con ids enteros se rechazan con 422.

**Subtareas**
- [x] Test RED
- [x] Implementación
- [x] Revisión adversarial y CI

### T-07 — Webhooks y notificaciones

- **Descripción**: Cuerpos de webhooks con UUID; notificaciones nuevas con UUID y URL con UUID; migración de `notifications.data` guardadas.
- **Estado**: completado
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.10h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: T-05
- **Tipo**: backend
- **Archivos**: `app/Observers/WebhookDomainObserver.php`, `app/Services/WebhookDispatcher.php`, `app/Notifications/**`, `docs/api/webhooks.md`
- **Cubre (tests)**: PublicIdentifiersTest, WebhookDeliveryTest
- **Verificación**: El aviso devolvía un ID entero y la prueba de reescritura fallaba por migración ausente. La migración 2026-12-04 pasó dos ejecuciones en la misma prueba. La entrega de publicación usa UUID de recurso y marca. Suite focalizada inicial: 172 pruebas y 2.856 aserciones. Suite final con todos los fallos y errores circunscritos a T-08/T-09 y T-10. Evidencia en el resumen de progreso.

**Criterios de aceptación**
- [x] Webhooks y notificaciones no contienen enteros de modelos del alcance.
- [x] Documentación de webhooks actualizada.

**Subtareas**
- [x] Test RED
- [x] Implementación
- [x] Revisión adversarial y CI

## F4 — MCP

**Estado**: completado · **Estimado**: 8h · **Real**: — · **Tokens est.**: 324k

### T-08 — Herramientas MCP con UUID

- **Descripción**: `SchedulerTool::owned()`, `brandFrom()` y `brandSchema()` resuelven por UUID; esquemas `*_id` de tipo cadena con formato UUID; respuestas e instrucciones con UUID.
- **Estado**: completado
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.20h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: T-05
- **Tipo**: backend
- **Archivos**: `app/Mcp/**`
- **Cubre (tests)**: `tests/Feature/Mcp`, `McpIsolationTest` y las pruebas de paridad de los servicios MCP.
- **Verificación**: `tests/Feature/Mcp` y los contratos web/API/MCP ejecutados con Pest. Se verifican el formato, la autorización, la paginación del catálogo y la auditoría con UUID.

**Criterios de aceptación**
- [x] Las 65 herramientas aceptan y devuelven UUID.
- [x] Un entero devuelve un error claro de formato.
- [x] `tools/list` sigue paginando el catálogo completo.

**Subtareas**
- [x] Test RED
- [x] Implementación
- [x] Revisión adversarial y CI

RED, 2026-12-04. `get_post` con un entero devolvía «Publicacion no encontrada.» en vez del error de formato UUID.

La auditoría guarda los UUID en `audit_logs.resource_uuid` y conserva `resource_id` para el histórico de claves internas. Mantiene la atribución interna de marca.


### T-09 — Test transversal sin enteros

- **Descripción**: Test que ejecuta las herramientas MCP y endpoints API de lectura con datos de fábrica y falla si alguna respuesta contiene un entero en `id`/`*_id` de un modelo del alcance.
- **Estado**: completado
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 2h · real —
- **Tiempo IA (ejec.)**: est. 0.27h · real —
- **Supervisión**: est. 0.07h (≈25 % IA) · real —
- **Previsión IA**: 81k tok · ⚠️ verificar €
- **Dependencias**: T-06, T-08
- **Tipo**: testing
- **Archivos**: `tests/Feature/PublicIdentifiersTest.php`
- **Cubre (tests)**: `tests/Feature/PublicIdentifiersTest.php`.
- **Verificación**: `PublicIdentifiersTest` pagina el catálogo de 65 herramientas, llama a las de lectura, incluidas las acciones de lectura de herramientas mixtas, y prueba dos escrituras. Recorre los 56 GET de API v1 con datos de fábrica. El helper comprueba `id`, `*_id`, `ids` y `*_ids`.

**Criterios de aceptación**
- [x] El test cubre todas las herramientas MCP de lectura y la API v1.
- [x] Falla al reintroducir un id entero (comprobado en RED).

**Subtareas**
- [x] Test RED
- [x] Implementación
- [x] Revisión adversarial y CI

RED, 2026-12-04. Con el cambio temporal de `list_brands` a la clave interna, el test transversal falló en `list_brands.brands.0.id`. Se restauró el UUID y pasó.


## F5 — Estudio: documentos y referencias

**Estado**: completado · **Estimado**: 8h · **Real**: — · **Tokens est.**: 324k

### T-10 — Documentos del Estudio con UUID

- **Descripción**: `asset_id`, `font_id` y referencias a datasets en documentos, revisiones, kits, exports, sitios y plantillas pasan a UUID: validadores PHP/JS, renderers estático y AV, miniaturas, vista previa y migración de JSON con rehash.
- **Estado**: completado
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 8h · real —
- **Tiempo IA (ejec.)**: est. 1.08h · real —
- **Supervisión**: est. 0.27h (≈25 % IA) · real —
- **Previsión IA**: 324k tok · ⚠️ verificar €
- **Dependencias**: T-02
- **Tipo**: fullstack
- **Archivos**: `app/Services/Studio/**`, `resources/js/Studio/**`, `scripts/studio/**`, `database/migrations/*`
- **Cubre (tests)**: `StudioPublicIdentifiersTest.php`, `tests/Feature/Studio` y pruebas Node de documentos, recursos y render en `tests/frontend`.
- **Verificación**: `StudioPublicIdentifiersTest` cubre UUID y rechazo de enteros, reescritura repetible y reversible, referencias ausentes e invalidación AV. El bundle compila y la fase `plan` de `render-av.mjs` emite UUID de fuentes y audio. Pendiente el render real en Chromium (el sandbox devuelve `spawn EPERM`).

**Criterios de aceptación**
- [x] Los diseños existentes se abren, previsualizan y exportan igual tras la migración.
- [x] Paridad PHP/JS de validación con UUID.
- [x] Las familias CSS de fuentes privadas no exponen ids enteros.

**Subtareas**
- [x] Test RED
- [x] Implementación
- [x] Revisión adversarial y CI

RED, 2026-12-04. El validador PHP trataba un entero como recurso ausente. El validador JS rechazaba un UUID válido de imagen en `pages.0.elements.0.asset_id`. La prueba de conversión fallaba al buscar la migración.

La migración `2026_12_04_120000` reescribe diseños, revisiones y plantillas guardadas, kits y referencias congeladas del kit, exportaciones, sitios y salidas y procedencia de IA y Canva cuando existen sus tablas. Una referencia necesaria para reconstruir el documento sin fila correspondiente detiene la transacción con tabla, columna y valor. La procedencia de IA y Canva conserva sus otros datos y descarta el identificador de un trabajo que se haya purgado. `down()` restaura las referencias enteras. Las miniaturas y los checkpoints AV afectados se invalidan en ambas direcciones. La vista previa se recalcula con la nueva huella. Los 40 diseños de `templates.generated.json` carecen de referencias a modelos.

Producción, 2026-12-04: la migración `2026_12_04_120000` terminó en 125 ms sin referencias huérfanas (32 diseños y 41 revisiones revisados antes). El kit migrado conserva `font_ids` con UUID, `preview_design` renderiza la portada y una exportación PNG de la página interior con la fuente privada Space Grotesk 700 terminó `ready` con el texto en su familia.

## F6 — URL públicas, firmadas y cursores

**Estado**: completado · **Estimado**: 4h · **Real**: — · **Tokens est.**: 162k

### T-11 — URL públicas, firmadas y cursores opacos

- **Descripción**: Bloques de smartlinks, media de sitios, descargas firmadas, bajas, miniaturas y verificación de correo con UUID; cursores de paginación cifrados u opacos sin ids internos.
- **Estado**: completado
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 4h · real —
- **Tiempo IA (ejec.)**: est. 0.54h · real —
- **Supervisión**: est. 0.14h (≈25 % IA) · real —
- **Previsión IA**: 162k tok · ⚠️ verificar €
- **Dependencias**: T-03
- **Tipo**: backend
- **Archivos**: `routes/web.php`, `resources/views/**`, `app/Support/CursorPage.php`
- **Cubre (tests)**: PublicIdentifiersTest, EmailVerificationTest, SmartLinkTest, SmartLinkBlocksTest, tests/Feature/Reports
- **Verificación**: La verificación de correo aceptaba un enlace firmado con entero y el cursor permitía leer el scope. La muestra comprueba 404 para el enlace entero, el cifrado y 422 ante manipulación. Suite focalizada inicial: 172 pruebas y 2.856 aserciones. Suite final con todos los fallos y errores circunscritos a T-08/T-09 y T-10. Evidencia en el resumen de progreso.

**Criterios de aceptación**
- [x] Ninguna URL pública o firmada contiene ids enteros.
- [x] Los cursores no revelan ids al decodificarlos.

**Subtareas**
- [x] Test RED
- [x] Implementación
- [x] Revisión adversarial y CI

## F7 — Cierre: E2E, documentación y producción

**Estado**: completado · **Estimado**: 9h · **Real**: — · **Tokens est.**: 365k

### T-12 — E2E y documentación

- **Descripción**: Specs E2E con UUID, guías (API, MCP, webhooks) y changelogs con el corte limpio documentado.
- **Estado**: completado
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.20h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: T-04, T-10, T-11
- **Tipo**: testing
- **Archivos**: `tests/e2e/**`, `docs/**`, `CHANGELOG*.md`
- **Cubre (tests)**: 60 specs y 5 archivos de soporte o fixtures modificados en `tests/e2e`, incluida la suite de roadmap. La prueba de smartlinks comprueba el identificador de bloque y espera un 404 al usar una ruta antigua con entero.
- **Verificación**: `npx playwright test --list` enumera 951 casos en 87 archivos con `E2E_WORKERS=1` y `E2E_PORT=41000` para omitir el sondeo de puertos mediante un subproceso. `npx playwright test --list -c playwright.roadmap.config.ts` enumera 57 casos en 2 archivos. `php -l` valida las dos fixtures PHP del roadmap. Las dos ejecuciones en navegador quedan pendientes.

**Criterios de aceptación**
- [x] Suite E2E en verde.
- [x] Changelog explica que los ids enteros dejan de aceptarse.

**Subtareas**
- [x] Test RED
- [x] Implementación
- [x] Revisión adversarial y CI

TDD n/a para los cambios de documentación. El RED de navegador queda sin observar en el sandbox.

#### Correcciones tras la ejecución de escritorio · 2026-12-04

- El informe `metricool-uuid-fallos-e2e.md` registró 25 fallos. Las trazas de los dos timeouts mostraron que los selectores buscaban «Aurora Lanzamientos» y «Georgia», opciones ausentes en el catálogo y en el selector de gráficos actuales.
- RED: `tests/frontend/studio-collab-panel.test.mjs` observó `version: 1` cuando la ruta de restauración exigía el UUID de esa versión. GREEN: el panel envía el UUID y sigue enviando la revisión activa para comprobar concurrencia.
- RED: `tests/frontend/test-tooling.test.mjs` marcó como ausentes etiquetas `@responsive` válidas en declaraciones multilínea. GREEN: la comprobación lee las declaraciones de Playwright con el parser TypeScript y conserva las etiquetas de grupo.
- La fuente privada subida en los escenarios de gráficos y presentación tenía peso 300. Forzar 400 hacía que el editor pasara a resolver la fuente por familia. El fixture conserva el peso del archivo seleccionado. El fixture de plantillas usa una familia de marca con UUID v7 y la distingue de la fuente incluida en la aplicación.
- Los fixtures PHP resuelven los UUID al entrar en Eloquent y usan las PK en relaciones y llamadas internas. Los mocks de importación, GIF y subida del compositor usan UUID v7. El ZIP se comprueba como formato 2 y OAuth como secreto `msk_` sin separador `|`.
- Pint, Prettier, ESLint, typecheck y `git diff --check` pasaron. Pasaron 214 pruebas Pest focalizadas y 141 de Node. Dos comprobaciones del propio runner de E2E requieren subprocesos y devolvieron `EPERM` en el sandbox. La aplicación se compiló con el cargador nativo de Vite y ambos renderizadores del Estudio se regeneraron.
- Las listas de Playwright enumeraron 951 casos generales y 57 del roadmap. El navegador queda pendiente de la nueva ejecución del usuario. La prueba de subtítulos requiere `pdftoppm` en el equipo que ejecuta la suite.

#### Ejecución en navegador · 2026-12-04

- RED observado: la primera ejecución completa (3 proyectos, 951 casos) dio 829 aprobados y ~84 fallos por ids enteros en specs, fixtures PHP, mocks y observadores de descargas.
- Correcciones: fixtures y mocks con UUID; observadores `download-observer.cjs` y `charts/frontend-hooks.cjs` con UUID v7; `ApiKeyController` comparte `newKeyId` para retirar el aviso al revocar la key recién creada (Pest `McpAuthTest` rojo → verde); el panel de versiones restaura por UUID; `ObjectAnimationFields` limita el ancho del selector de animación (desbordaba 14 px a 360 px, regresión de studio-canva-parity).
- Verificación final en serie: Pest 5.243 aprobadas y 9 omitidas; Node unitario 1.068/1.068 y navegador 74/74; typecheck, Prettier, eslint y Pint en verde; Playwright 946 aprobados, 4 omitidos y 1 fallo de entorno (`studio-captions.spec.ts:116` necesita `pdftoppm`, ausente en el equipo local).

### Revisión adversarial del corte UUID · 2026-12-04

- **RED · CSV:** la página de importación cargaba con UUID de cuenta, pero su vista previa devolvía `valid: false` para un UUID de medio propio. Una confirmación anterior al corte devolvía 200 y reproducía un `post_id` entero. La importación valida ambos tipos de referencia con la misma regla UUID, resuelve los medios por propietario, conserva su UUID en la vista previa y caduca las confirmaciones anteriores.
- **RED · Estudio:** un medio huérfano en el kit y en el sitio publicado provocaba `RuntimeException`. La migración conserva referencias válidas, descarta las huérfanas en listas de procedencia y salida y avisa por tabla e identificador con el total de apariciones. Un sitio que seguía apuntando al medio borrado respondía 500 al perder el campo `media_id`. La migración deja ese campo a `null` para que se pueda servir el resto de la página. Si se perdió una fuente explícita conserva la familia del texto y retira el `font_id`. Si se perdió un medio necesario para validar una imagen, vídeo o pista, o el dataset necesario para el vínculo de un gráfico, revierte las escrituras de esa migración. El procedimiento de [recuperación en Hestia](../../../deploy/hestia/README.md#61-notas-de-operación) cubre el fallo después de aplicar la migración de avisos y webhooks.
- **RED · ZIP RGPD:** `marcas.json` devolvía el PK entero. El formato 2 usa UUID en las entidades del alcance, sus claves relacionadas y los nombres de archivo. La prueba cruza el documento del Estudio con los JSON de medios, tipografías y tablas de datos.
- **RED · OpenAPI:** el recorrido del YAML detectó siete campos con tipo entero en seis operaciones. Se corrigieron los siete y se contrastaron los contadores de `retryPost` con los datos que devuelve el servicio.
- **RED · MCP y OAuth:** `generate_report` devolvía `report_template_id` en vez del campo `template_id`. El canje OAuth emitía el prefijo entero. El test de Sanctum comprueba el uso real del token emitido en `/mcp`.
- **RED · Asignación:** la web distinguía entre un usuario inexistente y uno ajeno. Web y MCP restringen la búsqueda a las personas asignables a la marca y devuelven el mismo error en ambos casos.
- **RED · Idempotencia:** faltaba la migración que caduca las respuestas de la tabla `idempotency_keys`. Se aplican dos ejecuciones en la prueba para comprobar que la purga se puede repetir.
- **RED · Serialización y presenters:** el trait ocultaba `external_id`, el listado MCP de sitios fallaba con varias filas, los textos guardados perdían el UUID de marca al crear y el presenter de una autolista fallaba con la carga diferida desactivada. Se limitó el ocultado a las FK del alcance y se revisó la carga de relaciones en sitios, autolistas, informes y textos guardados.
- **RED · Cola:** un aviso que llevaba un `brandId` interno en el payload serializado no entregaba el UUID esperado. Los avisos asíncronos mantienen el tipo interno previo y construyen los campos públicos y sus enlaces al entregarse.
- El test de Inertia recorrió 48 rutas GET web autenticadas con nombre, incluidas las que delegan el render. Carga fixtures por UUID y verifica las props de cada respuesta.
- **RED · Analítica:** la suite detectó que un UUID con `99` hacía fallar una comparación sobre todo el JSON de Best Times. Un UUID fijo que contiene `99999` y `5000` reprodujo el fallo en Best Times y en dos pruebas MCP de métricas. Las pruebas comparan ahora los campos numéricos de las métricas.

Verificación final en serie del 2026-12-04

1. `php vendor/bin/pint --dirty --test` pasó.
2. `php -d memory_limit=1G vendor/bin/pest --compact` pasó con 5.231 aprobadas, 21 omitidas y 39.823 aserciones. Salida en `C:/Users/daycr/AppData/Local/Temp/metricool-uuid-review-pest.log`.
3. Node ejecutó 112 archivos por separado. Pasaron 1.035 pruebas, incluido el nuevo test OpenAPI. Las otras 31 quedaron en los mismos ocho archivos afectados por el bloqueo de subprocesos. La comprobación de `child_process` devolvió `EPERM` con Node, PHP, Python y FFmpeg. Registro en `C:/Users/daycr/AppData/Local/Temp/metricool-uuid-node-tests.log`. El usuario confirmó 1.065 unitarios aprobados antes de esta revisión.
4. `npm run typecheck` pasó.
5. `npx eslint` pasó en 189 archivos del árbol de trabajo. Prettier y `git diff --check` pasaron.

### T-13 — Despliegue y verificación en producción

- **Descripción**: Desplegar con copia previa de la base de datos, verificar web, API y MCP con UUID en aipocalipsis y avisar al usuario para la otra sesión de Claude.
- **Estado**: completado
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.10h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: T-12
- **Tipo**: ops
- **Archivos**: —
- **Cubre (tests)**: —
- **Verificación**: PR #42 con CI verde (8/8) y fusionado en `885afc85`; `deploy.sh` hizo la copia de la base de datos, aplicó las cuatro migraciones (`DONE`) y pasó el smoke `app:health`. Por MCP en producción, `list_brands`, `list_designs` (cursor cifrado), `get_design` y `manage_studio_font` devuelven UUID y familias `StudioFont_{uuid}_{sha}`; `preview_design` renderiza por UUID y `get_design` con `16` responde «El campo design id debe ser un UUID válido». Exportación PNG `01a23fed-fde6-7137-a601-745183278aff` en estado `ready`. Web sin sesión: `/studio/designs/14/edit` y `/api/v1/brands/1` → 404; las mismas rutas con UUID → 302 al login y 401.

**Criterios de aceptación**
- [x] Web, API y MCP funcionan con UUID en producción.
- [x] Un id entero responde 404 en producción.
- [x] El usuario recibe aviso del cambio.

**Subtareas**
- [x] Test RED
- [x] Implementación
- [x] Revisión adversarial y CI

Test RED n/a (operación). Observación: unas 85 rutas con binding implícito no llevan `whereUuid`; sin sesión un entero llega al login en vez de 404, y con sesión responde 404 (`PublicIdentifiersTest`). El cliente MCP conserva en caché los esquemas antiguos hasta reconectar el conector.

### T-14 — Restricción `whereUuid` en las rutas restantes

- **Descripción**: Completar las restricciones de ruta para que los identificadores públicos mal formados devuelvan 404 antes de autenticar o resolver el modelo. Incluir el UUID que Laravel usa como clave primaria de las notificaciones.
- **Estado**: completado
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. — · real —
- **Tiempo IA (ejec.)**: est. — · real —
- **Supervisión**: est. — · real —
- **Previsión IA**: —
- **Dependencias**: T-13
- **Tipo**: backend
- **Archivos**: `routes/web.php`, `routes/studio-api.php`, `tests/Feature/PublicUuidRouteConstraintsTest.php`, `CHANGELOG.es.md`, `CHANGELOG.md`
- **Cubre (tests)**: Inspección de todas las rutas registradas, patrón exacto de Laravel para bindings con `HasPublicUuid` y para notificaciones, y respuestas HTTP sin sesión en web y API.
- **Verificación**: `php vendor/bin/pint --dirty --test` pasó. `php -d memory_limit=1G vendor/bin/pest --compact` aprobó 5.239 pruebas con 21 omitidas y 39.849 aserciones. La ejecución focalizada de restricciones, identificadores públicos y notificaciones aprobó 41 pruebas. Los 8 casos nuevos también pasaron con la caché de rutas generada en la carpeta temporal.

**Criterios de aceptación**
- [x] Todos los parámetros de ruta tienen restricción o una excepción documentada. Los bindings con `HasPublicUuid` y el identificador de notificación exigen el patrón de `whereUuid`.
- [x] Los enteros devuelven 404 sin sesión. Los UUID siguen llegando al login web o al 401 de la API en los métodos registrados.
- [x] Pint y la suite completa de Pest pasan. Los dos changelogs registran el cambio.

**Subtareas**
- [x] Test RED
- [x] Implementación
- [x] Verificación local

RED: `tests/Feature/PublicUuidRouteConstraintsTest.php::registered route parameters are constrained and public UUID bindings use the Laravel pattern` falló con 77 restricciones UUID ausentes en 71 rutas · 2026-12-04

RED: `tests/Feature/PublicUuidRouteConstraintsTest.php` esperaba 404 sin sesión con identificador entero y observó cinco 302 en web, un 405 en `GET /webhooks/1` y un 401 en la API · 2026-12-04

El inventario final confirma 46 rutas web y 25 API con nuevas restricciones. Canva conserva sus identificadores de diseño y plantilla. El token de recuperación y el hash de verificación se validan en su flujo correspondiente. Audio de Instagram, proveedor de conexión y ruta de descubrimiento OAuth conservan sus filtros existentes.

El webhook individual admite `PUT` y `DELETE`. Con UUID ambos métodos redirigen al login sin sesión y `GET` devuelve 405. Con entero los tres devuelven 404. La prueba existente de avisos genera una notificación mediante Laravel y la marca como leída con el UUID persistido.

Registros de Pest en `C:/Users/daycr/AppData/Local/Temp/metricool-public-uuid-route-red.log` y `C:/Users/daycr/AppData/Local/Temp/metricool-public-uuid-route-pest.log`.
