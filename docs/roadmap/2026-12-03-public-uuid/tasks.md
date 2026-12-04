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
| **Estado** | en-progreso |
| **Fecha** | 2026-12-03 |
| **Plan** | [`improvement-plan.md`](./improvement-plan.md) |
| **Spec** | [`spec.md`](./spec.md) |

> **⚠️ Ledger canónico de progreso.** Este fichero es la **fuente única de verdad** del avance del plan. **Cualquier** implementador —el agente `implementer`, el chat principal, o un orquestador SDD externo— **debe** marcar aquí cada tarea (checkbox + estado) al completarla y actualizar el resumen. Los ledgers propios de otras herramientas son **espejo**, no fuente.

> **Restricciones:** corte limpio sin compatibilidad (decisión del usuario del 2026-12-03); el id entero sigue siendo PK/FK interno; TDD con test rojo observado antes del código; CI completa (Pint, Pest, Prettier, eslint, Node sin y con navegador, typecheck, OpenAPI); se ejecuta después de cerrar studio-canva-parity.

## Resumen de progreso

| Fase | Completadas | Total | Progreso | H. humanas (est) | H. IA (est) | Tokens (est) |
|------|------------|-------|----------|------------------|-------------|--------------|
| F1 — Fundamentos: convención y columnas | 2 | 2 | 100% | 8h | 1.08h | 324k |
| F2 — Web: binding, controladores y frontend | 0 | 2 | 0% | 16h | 2.16h | 648k |
| F3 — Serialización, API y webhooks | 0 | 3 | 0% | 16h | 2.16h | 648k |
| F4 — MCP | 0 | 2 | 0% | 8h | 1.08h | 324k |
| F5 — Estudio: documentos y referencias | 0 | 1 | 0% | 8h | 1.08h | 324k |
| F6 — URL públicas, firmadas y cursores | 0 | 1 | 0% | 4h | 0.54h | 162k |
| F7 — Cierre: E2E, documentación y producción | 0 | 2 | 0% | 9h | 1.22h | 365k |
| **TOTAL** | **2** | **13** | **15%** | **69h** | **9.31h** | **2795k** |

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

**Estado**: borrador · **Estimado**: 16h · **Real**: — · **Tokens est.**: 648k

### T-03 — Binding por UUID en rutas web y API

- **Descripción**: Sustituir `whereNumber` por `whereUuid`, resolver los parámetros `int $id` por UUID y mantener las comprobaciones de propiedad. Un id entero responde 404.
- **Estado**: borrador
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 8h · real —
- **Tiempo IA (ejec.)**: est. 1.08h · real —
- **Supervisión**: est. 0.27h (≈25 % IA) · real —
- **Previsión IA**: 324k tok · ⚠️ verificar €
- **Dependencias**: T-02
- **Tipo**: backend
- **Archivos**: `routes/*.php`, `app/Http/Controllers/**`
- **Cubre (tests)**: —
- **Verificación**: `php artisan test --compact tests/Feature` → verde

**Criterios de aceptación**
- [ ] Ninguna ruta acepta ids enteros de modelos del alcance.
- [ ] Las políticas de acceso siguen aplicándose igual.
- [ ] Tests de rutas y de 404 con entero en verde.

**Subtareas**
- [ ] Test RED
- [ ] Implementación
- [ ] Revisión adversarial y CI

### T-04 — Frontend con UUID

- **Descripción**: Props de Inertia sin ids enteros, tipos TypeScript `id: string`, sin coerciones `Number(id)`, llamadas `route()` y URL construidas con UUID.
- **Estado**: borrador
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 8h · real —
- **Tiempo IA (ejec.)**: est. 1.08h · real —
- **Supervisión**: est. 0.27h (≈25 % IA) · real —
- **Previsión IA**: 324k tok · ⚠️ verificar €
- **Dependencias**: T-03
- **Tipo**: frontend
- **Archivos**: `resources/js/**`, `app/Http/Middleware/HandleInertiaRequests.php`
- **Cubre (tests)**: —
- **Verificación**: `npm run typecheck && npm run test:unit` → verde

**Criterios de aceptación**
- [ ] `npm run typecheck`, `npm run test:unit` y `npm run test:browser` en verde.
- [ ] Ninguna prop de Inertia contiene un id entero de un modelo del alcance.

**Subtareas**
- [ ] Test RED
- [ ] Implementación
- [ ] Revisión adversarial y CI

## F3 — Serialización, API y webhooks

**Estado**: borrador · **Estimado**: 16h · **Real**: — · **Tokens est.**: 648k

### T-05 — Presenters y arrays de salida

- **Descripción**: Los presenters de servicios y los arrays de controladores exponen `id` y `*_id` como UUID.
- **Estado**: borrador
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 8h · real —
- **Tiempo IA (ejec.)**: est. 1.08h · real —
- **Supervisión**: est. 0.27h (≈25 % IA) · real —
- **Previsión IA**: 324k tok · ⚠️ verificar €
- **Dependencias**: T-02
- **Tipo**: backend
- **Archivos**: `app/Services/**`, `app/Http/Controllers/**`
- **Cubre (tests)**: —
- **Verificación**: `php artisan test --compact --filter=PublicIdentifiers` → verde

**Criterios de aceptación**
- [ ] Test transversal: ninguna respuesta de presenter contiene enteros en `id`/`*_id`.
- [ ] Sin regresiones en los tests de Feature.

**Subtareas**
- [ ] Test RED
- [ ] Implementación
- [ ] Revisión adversarial y CI

### T-06 — API REST y OpenAPI

- **Descripción**: Parámetros, cuerpos y respuestas de `/api/v1` con UUID; OpenAPI con `format: uuid`.
- **Estado**: borrador
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 5h · real —
- **Tiempo IA (ejec.)**: est. 0.68h · real —
- **Supervisión**: est. 0.17h (≈25 % IA) · real —
- **Previsión IA**: 202k tok · ⚠️ verificar €
- **Dependencias**: T-05
- **Tipo**: backend
- **Archivos**: `app/Http/Controllers/Api/**`, `docs/api/openapi.yaml`
- **Cubre (tests)**: —
- **Verificación**: `php artisan test --compact tests/Feature/Api` → verde

**Criterios de aceptación**
- [ ] OpenAPI válido (lint de CI) y coherente con las respuestas.
- [ ] Cuerpos con ids enteros se rechazan con 422.

**Subtareas**
- [ ] Test RED
- [ ] Implementación
- [ ] Revisión adversarial y CI

### T-07 — Webhooks y notificaciones

- **Descripción**: Cuerpos de webhooks con UUID; notificaciones nuevas con UUID y URL con UUID; migración de `notifications.data` guardadas.
- **Estado**: borrador
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.10h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: T-05
- **Tipo**: backend
- **Archivos**: `app/Observers/WebhookDomainObserver.php`, `app/Services/WebhookDispatcher.php`, `app/Notifications/**`, `docs/api/webhooks.md`
- **Cubre (tests)**: —
- **Verificación**: `php artisan test --compact --filter=Webhook` → verde

**Criterios de aceptación**
- [ ] Webhooks y notificaciones no contienen enteros de modelos del alcance.
- [ ] Documentación de webhooks actualizada.

**Subtareas**
- [ ] Test RED
- [ ] Implementación
- [ ] Revisión adversarial y CI

## F4 — MCP

**Estado**: borrador · **Estimado**: 8h · **Real**: — · **Tokens est.**: 324k

### T-08 — Herramientas MCP con UUID

- **Descripción**: `SchedulerTool::owned()`, `brandFrom()` y `brandSchema()` resuelven por UUID; esquemas `*_id` de tipo cadena con formato UUID; respuestas e instrucciones con UUID.
- **Estado**: borrador
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.20h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: T-05
- **Tipo**: backend
- **Archivos**: `app/Mcp/**`
- **Cubre (tests)**: —
- **Verificación**: `php artisan test --compact tests/Feature/Mcp` → verde

**Criterios de aceptación**
- [ ] Las 65 herramientas aceptan y devuelven UUID.
- [ ] Un entero devuelve un error claro de formato.
- [ ] `tools/list` sigue paginando el catálogo completo.

**Subtareas**
- [ ] Test RED
- [ ] Implementación
- [ ] Revisión adversarial y CI

### T-09 — Test transversal sin enteros

- **Descripción**: Test que ejecuta las herramientas MCP y endpoints API de lectura con datos de fábrica y falla si alguna respuesta contiene un entero en `id`/`*_id` de un modelo del alcance.
- **Estado**: borrador
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 2h · real —
- **Tiempo IA (ejec.)**: est. 0.27h · real —
- **Supervisión**: est. 0.07h (≈25 % IA) · real —
- **Previsión IA**: 81k tok · ⚠️ verificar €
- **Dependencias**: T-06, T-08
- **Tipo**: testing
- **Archivos**: `tests/Feature/PublicIdentifiersTest.php`
- **Cubre (tests)**: —
- **Verificación**: `php artisan test --compact --filter=PublicIdentifiersTest` → verde

**Criterios de aceptación**
- [ ] El test cubre todas las herramientas MCP de lectura y la API v1.
- [ ] Falla al reintroducir un id entero (comprobado en RED).

**Subtareas**
- [ ] Test RED
- [ ] Implementación
- [ ] Revisión adversarial y CI

## F5 — Estudio: documentos y referencias

**Estado**: borrador · **Estimado**: 8h · **Real**: — · **Tokens est.**: 324k

### T-10 — Documentos del Estudio con UUID

- **Descripción**: `asset_id`, `font_id` y referencias a datasets en documentos, revisiones, kits, exports, sitios y plantillas pasan a UUID: validadores PHP/JS, renderers estático y AV, miniaturas, vista previa y migración de JSON con rehash.
- **Estado**: borrador
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 8h · real —
- **Tiempo IA (ejec.)**: est. 1.08h · real —
- **Supervisión**: est. 0.27h (≈25 % IA) · real —
- **Previsión IA**: 324k tok · ⚠️ verificar €
- **Dependencias**: T-02
- **Tipo**: fullstack
- **Archivos**: `app/Services/Studio/**`, `resources/js/Studio/**`, `scripts/studio/**`, `database/migrations/*`
- **Cubre (tests)**: —
- **Verificación**: `php artisan test --compact tests/Feature/Studio && npm run test:browser` → verde

**Criterios de aceptación**
- [ ] Los diseños existentes se abren, previsualizan y exportan igual tras la migración.
- [ ] Paridad PHP/JS de validación con UUID.
- [ ] Las familias CSS de fuentes privadas no exponen ids enteros.

**Subtareas**
- [ ] Test RED
- [ ] Implementación
- [ ] Revisión adversarial y CI

## F6 — URL públicas, firmadas y cursores

**Estado**: borrador · **Estimado**: 4h · **Real**: — · **Tokens est.**: 162k

### T-11 — URL públicas, firmadas y cursores opacos

- **Descripción**: Bloques de smartlinks, media de sitios, descargas firmadas, bajas, miniaturas y verificación de correo con UUID; cursores de paginación cifrados u opacos sin ids internos.
- **Estado**: borrador
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 4h · real —
- **Tiempo IA (ejec.)**: est. 0.54h · real —
- **Supervisión**: est. 0.14h (≈25 % IA) · real —
- **Previsión IA**: 162k tok · ⚠️ verificar €
- **Dependencias**: T-03
- **Tipo**: backend
- **Archivos**: `routes/web.php`, `resources/views/**`, `app/Support/CursorPage.php`
- **Cubre (tests)**: —
- **Verificación**: `php artisan test --compact --filter="SmartLink|Site|Signed|CursorPage"` → verde

**Criterios de aceptación**
- [ ] Ninguna URL pública o firmada contiene ids enteros.
- [ ] Los cursores no revelan ids al decodificarlos.

**Subtareas**
- [ ] Test RED
- [ ] Implementación
- [ ] Revisión adversarial y CI

## F7 — Cierre: E2E, documentación y producción

**Estado**: borrador · **Estimado**: 9h · **Real**: — · **Tokens est.**: 365k

### T-12 — E2E y documentación

- **Descripción**: Specs E2E con UUID, guías (API, MCP, webhooks) y changelogs con el corte limpio documentado.
- **Estado**: borrador
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.20h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: T-04, T-10, T-11
- **Tipo**: testing
- **Archivos**: `tests/e2e/**`, `docs/**`, `CHANGELOG*.md`
- **Cubre (tests)**: —
- **Verificación**: `npx playwright test` → verde

**Criterios de aceptación**
- [ ] Suite E2E en verde.
- [ ] Changelog explica que los ids enteros dejan de aceptarse.

**Subtareas**
- [ ] Test RED
- [ ] Implementación
- [ ] Revisión adversarial y CI

### T-13 — Despliegue y verificación en producción

- **Descripción**: Desplegar con copia previa de la base de datos, verificar web, API y MCP con UUID en aipocalipsis y avisar al usuario para la otra sesión de Claude.
- **Estado**: borrador
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.10h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: T-12
- **Tipo**: ops
- **Archivos**: —
- **Cubre (tests)**: —
- **Verificación**: `preview_design`, `get_design` y `list_posts` por MCP en producción con UUID

**Criterios de aceptación**
- [ ] Web, API y MCP funcionan con UUID en producción.
- [ ] Un id entero responde 404 en producción.
- [ ] El usuario recibe aviso del cambio.

**Subtareas**
- [ ] Test RED
- [ ] Implementación
- [ ] Revisión adversarial y CI
