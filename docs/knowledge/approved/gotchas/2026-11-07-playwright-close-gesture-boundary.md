---
category: GOTCHA
content_origin: agent
estado: aprobado
evidencia: validated_case
fuentes:
  - docs/roadmap/2026-11-03-creative-social-suite/testing/t12/presentation-native-2026-11-07/close-boundary-proof.json
  - tests/frontend/studio-presentation-close-observer.test.mjs
  - tests/e2e/studio-presentation-media.spec.ts
id: metricool.GOT-024
proposed_by: orchestrator
tags:
  - component:studio
  - runtime:playwright
  - topic:observation-boundary
version: 1
---
# La marca de cierre debe seguir al gesto real, no al inicio de la automatización

**Síntoma.** El caso nativo de presentación AV rechaza cinco eventos de reproducción supuestamente posteriores al cierre, aunque los medios terminan pausados.

**Causa probada.** La prueba registra `performance.now()` antes de llamar al clic de Playwright. Las esperas de visibilidad, estabilidad y desplazamiento ocurren después de esa marca; la reproducción sigue siendo legítima durante ellas. La traza sitúa los cinco eventos rechazados al menos 35,084 ms antes de `performing click action`. La regresión pura ejecuta el bloque real del spec y reproduce la confusión con un evento a 10 ms durante una espera de 50 ms.

**Qué hacer.** Armar un listener de captura sobre el botón sin marcar aún el cierre. Registrar tiempo e índice de eventos cuando llegue el clic confiable, antes del handler existente; verificar que esa marca ocurrió. Mantener la comprobación temporal y añadir la frontera de índice para detectar eventos posteriores con el mismo timestamp. No borrar eventos ni tomar el corte después de resolver el clic: ocultaría carreras reales durante el cierre.

**Evidencia.** `tests/frontend/studio-presentation-close-observer.test.mjs` ejecuta el bloque real de `tests/e2e/studio-presentation-media.spec.ts` y el helper de captura. RED del falso positivo previo y RED de resolución temporal igual; GREEN 6/6 puro. [Prueba temporal original](../../../roadmap/2026-11-03-creative-social-suite/testing/t12/presentation-native-2026-11-07/close-boundary-proof.json). El spec comprueba hoy que la marca de cierre procede de un clic confiable (`close?.trusted`).
