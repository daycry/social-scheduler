---
category: GOTCHA
content_origin: agent
estado: aprobado
evidencia: validated_case
fuentes:
  - docs/roadmap/2026-11-03-creative-social-suite/testing/t12/static-secure-origin/report.md
  - scripts/studio/render-input.mjs
  - tests/e2e/studio-charts.spec.ts
id: metricool.GOT-023
proposed_by: orchestrator
tags:
  - component:studio
  - topic:webcrypto
version: 1
---
# El origen sintético del renderizador necesita un contexto seguro para verificar SHA

**Síntoma.** Los gráficos funcionan en el editor local, pero el render estático en servidor termina en `failed`. El entrypoint real de Node muestra `Cannot read properties of undefined (reading 'digest')`.

**Causa observada.** El mapa cerrado de recursos se presentaba al navegador como `http://studio-renderer.invalid`. En esa navegación Chromium no expone `crypto.subtle`; el registry de datasets necesita `subtle.digest` para validar SHA. Una sonda con el registry real, el mismo JSON de 291 B y el mismo SHA falla en HTTP y resuelve cuatro filas al usar HTTPS. El bloqueo de `FontFace` por URL desde CSP no era la causa del camino de fuentes usado por la aplicación, que carga mediante `fetch` y `ArrayBuffer`.

**Qué hacer.** Usar el origen sintético `https://studio-renderer.invalid` y seguir satisfaciendo todas las solicitudes desde el mapa cerrado. Conservar CSP, comprobación SHA y política de solicitudes. Verificar el entrypoint real además de las pruebas de servicio que simulan el proceso Node.

**Evidencia.** [Diagnóstico y recibos nativos](../../../roadmap/2026-11-03-creative-social-suite/testing/t12/static-secure-origin/report.md); `scripts/studio/render-input.mjs` define hoy `STUDIO_RENDER_ORIGIN = 'https://studio-renderer.invalid'`, y la regresión integrada permanente es el escenario E2E 28.02 de `tests/e2e/studio-charts.spec.ts`. La reproducción CLI anterior falla al calcular SHA; tras cambiar solo el protocolo, SVG/PNG/PDF generan archivos reales con la misma fixture y fuente privada.
