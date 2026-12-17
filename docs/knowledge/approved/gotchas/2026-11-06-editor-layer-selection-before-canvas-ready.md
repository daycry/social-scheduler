---
category: GOTCHA
content_origin: agent
estado: aprobado
evidencia: validated_case
fuentes:
  - docs/roadmap/2026-11-03-creative-social-suite/t12-editor-readiness-contract.md
  - docs/roadmap/2026-11-03-creative-social-suite/testing/t12/consumer-local-qa1/report.md
  - resources/js/Pages/Studio/Editor.vue
  - tests/frontend/studio-editor-readiness.test.mjs
id: metricool.GOT-021
proposed_by: orchestrator
tags:
  - component:studio
  - topic:initialization
version: 1
---
# Bloquear la interacción con capas hasta que exista el lienzo

**Síntoma.** Tras recargar un diseño, pulsar una capa puede mostrar `Cannot read properties of undefined (reading 'select')` y dejar el Inspector sin selección.

**Causa probada.** Las capas proceden del documento y ya se muestran mientras `createStudioCanvas` sigue pendiente. La asignación del adapter ocurre después del `await`; el evento de selección puede ejecutarse antes. `Editor.vue` real compilado reproduce el fallo con una factory diferida; al resolver la misma promesa, la misma capa se selecciona y el documento permanece idéntico.

**Qué hacer.** Mantener `inert` nativo en el grid mientras `ready=false`, además de los bloqueos de automatización y tipografías. Liberar el bloqueo cuando termine la inicialización. Evitar un optional chain que descarte la acción y esperas arbitrarias en las pruebas.

**Evidencia.** [Consumer 1 real, NO-PASS](../../../roadmap/2026-11-03-creative-social-suite/testing/t12/consumer-local-qa1/report.md), [contrato adoptado](../../../roadmap/2026-11-03-creative-social-suite/t12-editor-readiness-contract.md) y `tests/frontend/studio-editor-readiness.test.mjs`: RED antes del cambio; GREEN 3/3 con inicialización diferida, selección posterior y bloqueos conservados. `Editor.vue` aplica hoy `:inert="!ready || automationBusy || fontBusy || undefined"` al grid. La prueba compila script y template reales; no acredita Fabric ni la interacción nativa de `inert`.
