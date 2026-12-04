---
test-plan: n/a (sin pantallas nuevas)   # el cambio de URL se cubre con los E2E existentes actualizados
generacion:
  inicio: 2026-12-03T00:00:00Z
  fin: 2026-12-03T00:00:00Z
  fuente: estimado        # no medido con usage-meter
  tokens_reales: { entrada: 0, salida: 0, cache_creacion: 0, cache_lectura: 0 }
  eur: null
  horas_ia: 0.00
  duracion: 0m
  ratio_usado: 300000     # default no calibrado
---

# 2026-12-03-public-uuid

> UUID v7 como único identificador visible en URL web, API, MCP, webhooks y documentos; el id entero queda interno.

| | |
|---|---|
| **Fecha** | 2026-12-03 |
| **Estado** | completado |
| **Tipo** | Refactor transversal / seguridad |
| **Prioridad** | Media (se ejecuta al cerrar studio-canva-parity: ambas tocan las herramientas MCP) |
| **Responsable** | daycry |
| **Spec** | [`spec.md`](spec.md) |
| **Evaluación** | n/a |

## Cuadro de mando

| Métrica | Estimado | Real | Confianza |
|---|---|---|---|
| Tiempo humano | **82.8h** (69h base +20 %) | 0h | Media |
| Tiempo IA | **9.32h** (+ 2.33h supervisión) | 0h | Baja |
| Tokens IA | **2795k** | 0 | Baja |
| Tareas | **13** en 7 fases | 0 | n/a |

## Estimación por fase

| Fase | Tareas | Base (h) | Tokens |
|---|---|---|---|
| F1 — Fundamentos: convención y columnas | T-01, T-02 | 8 | 324k |
| F2 — Web: binding, controladores y frontend | T-03, T-04 | 16 | 648k |
| F3 — Serialización, API y webhooks | T-05, T-06, T-07 | 16 | 648k |
| F4 — MCP | T-08, T-09 | 8 | 324k |
| F5 — Estudio: documentos y referencias | T-10 | 8 | 324k |
| F6 — URL públicas, firmadas y cursores | T-11 | 4 | 162k |
| F7 — Cierre: E2E, documentación y producción | T-12, T-13 | 9 | 365k |

## Enfoque técnico

- **Convención única.** Un trait (`HasPublicUuid`) sobre `HasUuids` que limita `uniqueIds()` a la columna `uuid`, fija `getRouteKeyName()` en `uuid` y deja `id` oculto en la serialización. Los modelos del alcance lo usan; el resto no.
- **Migraciones.** Por tabla: columna nullable (INSTANT en MySQL 8.4), relleno por lotes con `Str::uuid7($created_at)` para conservar el orden temporal, índice único y `NOT NULL`. Los documentos JSON (diseños, revisiones, kits, exports, sitios, plantillas) se reescriben con el mismo patrón recursivo y rehash que las migraciones tipográficas de studio-canva-parity.
- **Sin punto central de serialización.** Los ~45 presenters de servicios, los arrays de controladores y las props de Inertia se cambian uno a uno; un test transversal recorre respuestas de API y MCP y falla si aparece un entero en `id`/`*_id`.
- **MCP.** `SchedulerTool::owned()`, `brandFrom()` y `brandSchema()` son el embudo: resuelven por UUID; los esquemas pasan a `string` con formato UUID.
- **Corte limpio.** Sin aceptar enteros: los tests comprueban 404 con el id entero.
- **Orden.** Columnas → binding y serialización por capas → documentos del Estudio → URL públicas → E2E y producción. Cada fase despliega con su prueba en producción.

## Riesgos

| Riesgo | Mitigación |
|---|---|
| Enlaces enviados por correo (bajas de informes y resumen semanal, sin caducidad) dejan de funcionar | Decisión del usuario (corte limpio); se documenta en el changelog |
| Agentes MCP y la otra sesión de Claude con ids enteros guardados | Aviso al usuario con el despliegue; las herramientas devuelven un error claro de formato |
| Volumen del cambio (519 rutas, ~300 `route()` en Vue, 457 ficheros de test) | Fases pequeñas con CI completa y despliegue por fase |
| Documentos del Estudio mal migrados | Migración recursiva con rehash y prueba en producción con diseños reales antes de cerrar F5 |
