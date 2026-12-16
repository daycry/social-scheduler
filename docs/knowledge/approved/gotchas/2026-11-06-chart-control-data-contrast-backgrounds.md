---
category: GOTCHA
content_origin: agent
estado: aprobado
evidencia: validated_case
fuentes:
  - docs/roadmap/2026-11-03-creative-social-suite/testing/t12/select-contrast-diagnostic/report.md
  - docs/roadmap/2026-11-03-creative-social-suite/testing/t12/errors-focused-qa3/report.md
  - resources/js/Components/Studio/StudioChartsDialog.vue
id: metricool.GOT-018
proposed_by: orchestrator
tags:
  - component:studio
  - runtime:chromium
  - topic:accessibility
version: 1
---
# Contraste comprobable en selects y datos desplazados del diálogo

**Síntoma.** El primer axe del modal de gráficos devolvía cero violaciones y 16 nodos de contraste incompleto: tres selects por imagen de fondo, doce celdas y un status por depender del fondo del diálogo fuera de su rectángulo visible.

**Causa probada.** Dos efectos independientes en la versión instalada: la flecha CSS impide determinar el fondo del select; el primer fondo opaco del grupo de datos era el diálogo y no abarcaba todos los textos desplazados. La sonda reconstruida con CSS real reproduce 12 nodos incompletos, baja a 10 al usar select nativo, a 2 al dar fondo blanco a la sección de datos y a 0 al combinar ambas medidas.

**Qué hacer.** Mantener el select nativo sin imagen de fondo y hacer explícito el mismo blanco heredado en la sección que agrupa tabla, navegación y status. Conservar colores, contenido, opciones, scroll y foco. En la prueba local el control gana 1 px de alto; no afirmar igualdad geométrica total. Mantener completas las reglas y la exigencia de `incomplete` vacío.

**Evidencia.** [Diagnóstico nativo de 4 estados](../../../roadmap/2026-11-03-creative-social-suite/testing/t12/select-contrast-diagnostic/report.md) y [errors 3](../../../roadmap/2026-11-03-creative-social-suite/testing/t12/errors-focused-qa3/report.md). Tras el cambio, el primer axe real del modal tiene `violations` e `incomplete` vacíos y el flujo supera teclado y foco. `StudioChartsDialog.vue` usa hoy `appearance-auto bg-none` en el select. No se atribuye aceptación del escenario completo.
