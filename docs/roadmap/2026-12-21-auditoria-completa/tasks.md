---
verificacion: obligatoria
---

# Auditoría completa y refactor

> Ledger canónico del [plan](./improvement-plan.md). Cada fase corresponde a una rama y una PR. El resultado de cada hallazgo está en [audit.md](./audit.md).

## Resumen de progreso

| Fase | Completadas | Total | Estado |
|---|---|---|---|
| Fase 1 — Auditoría | 2 | 2 | completado |
| Fase 2 — Procesos | 2 | 2 | completado |
| Fase 3 — Seguridad | 1 | 1 | completado |
| Fase 4 — Interfaz | 1 | 1 | completado |
| Fase 5 — Publicación | 2 | 2 | completado |
| Fase 6 — Recursos | 2 | 2 | completado |
| Fase 7 — Plantillas | 1 | 1 | completado |
| Fase 8 — Creación en lote | 1 | 1 | completado |
| Fase 9 — Refactor posterior | 2 | 2 | completado |

## Fase 1 — Auditoría

### T-01 — Auditoría de todo el código

- **Estado**: completado
- **Verificación**: Seis informes con fichero, línea y gravedad; 132 hallazgos en `audit.md`. Plantillas y Recursos se probaron en la app local a 1440 y 390 px.

**Criterios de aceptación**

- [x] Hay hallazgos con fichero, línea y gravedad para todas las áreas.
- [x] Plantillas del Estudio y Recursos están probados en la app.

### T-02 — Cierre del plan del 4 de diciembre

- **Estado**: completado
- **Verificación**: 48 tareas hechas, 13 en parte, 25 aplazadas y 2 descartadas, cada una con su motivo en el [ledger anterior](../2026-12-04-audit-studio-refactor/tasks.md). T-10 ya estaba completada.

**Criterios de aceptación**

- [x] Cada tarea del plan anterior está hecha, absorbida, aplazada o cancelada con su motivo.

## Fase 2 — Procesos

### T-03 — Despliegue, copias y restauración

- **Estado**: completado
- **Verificación**: https://github.com/daycry/social-scheduler/pull/68. `Deploy/DeployScriptTest` y `Console/BackupVerifyTest` en verde, también en Linux. Sin probar en el VPS.

**Criterios de aceptación**

- [x] Un despliegue interrumpido no levanta la web con código y dependencias que no encajan.
- [x] La copia se restaura con contraseñas de cualquier carácter y sin restos del despliegue fallido.

### T-04 — CI y nocturno

- **Estado**: completado
- **Verificación**: https://github.com/daycry/social-scheduler/pull/67 y https://github.com/daycry/social-scheduler/pull/68. Primer nocturno entero en verde: https://github.com/daycry/social-scheduler/actions/runs/51004008377. La CI falla si se omiten más pruebas de las previstas (`Infra/CiWorkflowsTest`).

**Criterios de aceptación**

- [x] El nocturno termina y avisa si falla.
- [x] La CI usa la versión de PHP de producción y migra también en MySQL.

## Fase 3 — Seguridad

### T-05 — Cuentas, sesiones, invitados y límites

- **Estado**: completado
- **Verificación**: https://github.com/daycry/social-scheduler/pull/69. Pest 5.701 de 5.710, con 9 omitidas; Node 1.150 de 1.150. E2E de perfil, claves y OAuth correctos. Dos revisiones independientes.

**Criterios de aceptación**

- [x] Los 15 hallazgos `N-SG` están corregidos con prueba.
- [x] La confirmación de identidad no se puede eludir con la sesión sola.

## Fase 4 — Interfaz

### T-08 — Errores visibles, trabajo sin guardar y piezas comunes

- **Estado**: completado
- **Verificación**: https://github.com/daycry/social-scheduler/pull/70. Pest 5.714 de 5.723, con 9 omitidas; Node 1.269 de 1.269; E2E completo en verde en el nocturno https://github.com/daycry/social-scheduler/actions/runs/51004008377. Dos revisiones independientes. Las piezas comunes siguen en T-14.

**Criterios de aceptación**

- [x] Ninguna acción falla en silencio ni pierde lo escrito.
- [x] El vocabulario y los componentes son los mismos en toda la aplicación.

## Fase 5 — Publicación

### T-06 — Reintentos, autolistas y series

- **Estado**: completado
- **Verificación**: https://github.com/daycry/social-scheduler/pull/71. Pest 6.047 de 6.056, con 9 omitidas; Node 1.273 de 1.273. Tres revisiones independientes. Sin probar contra redes reales. Las redes que buscan por texto, como Threads, pueden confundir dos publicaciones iguales.

**Criterios de aceptación**

- [x] Reintentar no duplica en ninguna red.
- [x] Una autolista que deja de publicar avisa.

### T-07 — Colas, LinkedIn por partes y base común de conectores

- **Estado**: completado
- **Verificación**: https://github.com/daycry/social-scheduler/pull/71. Siete migraciones probadas en MySQL 8.4 con datos: suben, bajan y vuelven a subir.

**Criterios de aceptación**

- [x] Hay un único mapa de colas, y un trabajo lento no retrasa una publicación.
- [x] Los conectores comparten cliente HTTP y OAuth.

## Fase 6 — Recursos

### T-09 — Gestor y selector

- **Estado**: completado
- **Verificación**: https://github.com/daycry/social-scheduler/pull/72. Pest 6.116 de 6.125, con 9 omitidas; Node 1.306 de 1.306; 117 E2E en tres tamaños. Dos revisiones independientes.

**Criterios de aceptación**

- [x] Lo que está en uso no se borra y se dice dónde se usa.
- [x] Buscar sin carpeta elegida abarca toda la marca.

### T-10 — Selector único, importación, otra marca y caducidad

- **Estado**: completado
- **Verificación**: https://github.com/daycry/social-scheduler/pull/72. `Media/ChosenResourcesTest`, `Media/ImportToResourcesTest`, `Media/ResourceSharingTest` y `Studio/StudioExportRetentionTest`.

**Criterios de aceptación**

- [x] SmartLinks, Sitios, avatar y Canva eligen desde Recursos.
- [x] La limpieza de descargas no toca ningún archivo del usuario.

## Fase 7 — Plantillas

### T-11 — Identidad de marca, composición, galería y campos

- **Estado**: completado
- **Verificación**: https://github.com/daycry/social-scheduler/pull/73. Pest 6.284 de 6.293, con 9 omitidas; Node 1.338 de 1.338; las plantillas se comprueban en Chromium con siete paletas. Tres revisiones independientes. Un texto sobre un PNG con transparencia conserva su color aunque cambie la página.

**Criterios de aceptación**

- [x] Aplicar la identidad no deja textos ilegibles ni cambia lo elegido a mano.
- [x] La galería ofrece búsqueda, categorías y formatos.

## Fase 8 — Creación en lote

### T-12 — De una tabla a diseños y borradores con fecha

- **Estado**: completado
- **Verificación**: https://github.com/daycry/social-scheduler/pull/74. Pest 6.384 de 6.393, con 9 omitidas; Node 1.362 de 1.362; 86 E2E de lote, plantillas y Recursos en tres tamaños. Una revisión independiente.

**Criterios de aceptación**

- [x] Se cumplen los criterios de `spec-creacion-en-lote.md`.
- [x] Web, API y MCP usan el mismo servicio.

## Fase 9 — Refactor posterior

### T-13 — Disco y rendimiento del Estudio

- **Estado**: completado
- **Verificación**: https://github.com/daycry/social-scheduler/pull/75. Pest 6.419 de 6.428, con 9 omitidas; Node 1.364 de 1.364. SB-03, SB-12, SB-13 y SB-22 corregidos; SB-04 aplazado: una miniatura tarda menos de un segundo; SB-21 descartado con medidas: ahorraría entre un 2 y un 5 %. Una revisión independiente. Los cruces entre procesos se probaron a mano en MySQL 8.4 y no tienen prueba permanente.

**Criterios de aceptación**

- [x] SB-03, SB-04, SB-12, SB-13, SB-21 y SB-22 están corregidos o aplazados con motivo.

### T-14 — Piezas comunes de interfaz

- **Estado**: completado
- **Verificación**: https://github.com/daycry/social-scheduler/pull/76. Pest 6.424 de 6.433, con 9 omitidas; Node 1.416 de 1.416. FE-01, FE-02, FE-03 y FE-05 corregidos. FE-18, los sondeos, ya se corrigió en la fase 4 con `usePolling`. Una revisión independiente. Recorrido final en la app con todas las fases juntas, a 1440 y 390 px: once pantallas, usar una plantilla, crear un lote, detalle de un recurso, papelera y eliminar. Salieron dos fallos, corregidos en sus ramas con prueba: un mensaje técnico al crear un lote sin elegir columnas y una miniatura rota si faltaba su archivo. Después, Pest 6.433 de 6.442, con 9 omitidas; Node 1.416 de 1.416.

**Criterios de aceptación**

- [x] FE-01, FE-02, FE-03, FE-05 y FE-18 están corregidos o aplazados con motivo.
