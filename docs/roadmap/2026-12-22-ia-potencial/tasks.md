---
verificacion: obligatoria
---

# Mejora de la IA

> Ledger canónico del [plan](./improvement-plan.md).

## Resumen de progreso

| Fase | Completadas | Total | Estado |
|---|---|---|---|
| Fase 1 — Cliente y respuestas | 2 | 2 | completado |
| Fase 2 — Textos | 3 | 3 | completado |
| Fase 3 — Imágenes | 1 | 1 | completado |
| Fase 4 — Cierre | 1 | 1 | completado |

## Fase 1 — Cliente y respuestas

### T-01 — Cliente único de Claude

- **Estado**: completado
- **Verificación**: `tests/Feature/Ai/AiQuotaPolicyTest.php` y `tests/Feature/Parity/AiAssistantTest.php`: petición exacta, motivos de parada, cuota y registro con `LOG_LEVEL=warning`.

**Criterios de aceptación**

- [x] Todas las funciones usan `ClaudeClient` con el mismo modelo, esfuerzo, margen de razonamiento y tiempo de espera.
- [x] Una respuesta cortada, rechazada o fuera de esquema da un mensaje claro y nunca llega al usuario.
- [x] Toda respuesta 200 gasta cuota y un rechazo HTTP la devuelve.
- [x] El registro guarda tokens, motivo y duración, sin contenido.

### T-02 — Esquemas de respuesta

- **Estado**: completado
- **Verificación**: Tabla de esquemas en `tests/Feature/Ai/AiQuotaPolicyTest.php` y pruebas de cada función.

**Criterios de aceptación**

- [x] Cada función declara su esquema y el servidor vuelve a validar.
- [x] Ningún elemento de una lista termina en un texto largo.
- [x] Las plantillas usan un esquema fijo, sin nombres de campo del usuario.

## Fase 2 — Textos

### T-03 — Prompts por red y reglas de escritura

- **Estado**: completado
- **Verificación**: Revisión independiente del prompt generado y pruebas de sugerir, retocar, adaptar y plan.

**Criterios de aceptación**

- [x] Cada red tiene su guía y solo se envía la de las redes pedidas.
- [x] Las reglas prohíben inventar datos y las frases hechas.
- [x] Al retocar, el objetivo manda sobre la extensión y los hashtags de la guía.

### T-04 — Compositor con tres propuestas y retoque

- **Estado**: completado
- **Verificación**: `tests/Feature/Parity/AiAssistantTest.php`, `tests/Feature/Ai/AdaptContentTest.php` y `tests/e2e/ai-adapt.spec.ts`.

**Criterios de aceptación**

- [x] «Sugerir texto» ofrece hasta tres enfoques con una sola unidad de cuota.
- [x] El texto actual se puede retocar con cuatro objetivos y nada se aplica sin pulsar.
- [x] Enlaces, correos y teléfonos se enmascaran y se restauran; fechas, rangos y millares se respetan.
- [x] Una propuesta que no cabe o cambia esos datos se descarta.

### T-05 — Fechas, plan y resumen semanal

- **Estado**: completado
- **Verificación**: `tests/Feature/Ai/ContentPlanTest.php`, `tests/Feature/Ai/ProposeScheduleTest.php` y `tests/Feature/Notifications/WeeklyDigestTest.php`.

**Criterios de aceptación**

- [x] Las horas que faltan las elige el servidor, sin repetir ni caer en el pasado.
- [x] Una franja como «por la mañana» se respeta.
- [x] El resumen semanal envía los mismos datos que antes y evita consejos y causas supuestas.

## Fase 3 — Imágenes

### T-06 — Encargo de imagen por secciones

- **Estado**: completado
- **Verificación**: `tests/Feature/Studio/StudioAiTest.php`, con ambos proveedores simulados y el tamaño máximo del encargo.

**Criterios de aceptación**

- [x] El encargo separa petición, estilo, composición, reglas e identidad.
- [x] Editar y variar conservan el encuadre original.
- [x] Los trabajos en cola con el formato anterior se ejecutan.

## Fase 4 — Cierre

### T-07 — Revisión, documentación y privacidad

- **Estado**: completado
- **Verificación**: Revisión independiente con 8 hallazgos importantes y 10 menores, resueltos. Suite completa, comprobaciones estáticas y pruebas de navegador de IA en verde. Sin llamadas reales a proveedores.

**Criterios de aceptación**

- [x] La política de privacidad y los avisos dicen lo que se envía.
- [x] La documentación y los ejemplos de configuración describen el resultado final.
