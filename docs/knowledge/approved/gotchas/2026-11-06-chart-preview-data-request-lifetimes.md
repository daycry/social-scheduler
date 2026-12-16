---
category: GOTCHA
content_origin: agent
estado: aprobado
evidencia: validated_case
fuentes:
  - docs/roadmap/2026-11-03-creative-social-suite/testing/t12/errors-focused-qa1/report.md
  - resources/js/Components/Studio/StudioChartsDialog.vue
  - tests/frontend/studio-charts-dialog.test.mjs
id: metricool.GOT-019
proposed_by: orchestrator
tags:
  - component:studio
  - runtime:vue
  - topic:request-lifetime
version: 1
---
# La vista previa y la tabla del gráfico necesitan cancelaciones independientes

**Síntoma.** Al pulsar Ver datos inmediatamente después de abrir el diálogo, la vista previa aparece pero la tabla de la revisión guardada queda ausente. La primera validación real de E2E 28.03 falló al localizarla.

**Causa probada.** `viewData` y `refreshPreview` compartían secuencia y la señal del preview. El debounce de 200 ms arrancaba `refreshPreview`, invalidaba esa generación y descartaba una tabla todavía pertinente. La reproducción con Vue compilado, reloj controlado y una lectura pendiente recibe `dataTable=null` tras el tick, sin cambiar el nombre accesible ni esperar al preview.

**Qué hacer.** Dar a la lectura su propia generación y `AbortController`. Cancelar al reemplazarla, cerrar, desmontar o cambiar contexto; contrastar id, revisión y SHA antes de publicar. Los cambios de estilo y el inicio del preview conservan la lectura solicitada. Mantener también las garantías independientes del preview y del registry compartido.

**Evidencia.** Regresión permanente `tests/frontend/studio-charts-dialog.test.mjs::opening source data survives scheduled preview startup`, RED 1 → GREEN 1 y 54 tests vecinos; [fallo nativo original sellado](../../../roadmap/2026-11-03-creative-social-suite/testing/t12/errors-focused-qa1/report.md). `StudioChartsDialog.vue` mantiene hoy `dataSequence` y `dataController` propios de la lectura. No se declara aceptación E2E ni del roadmap.
