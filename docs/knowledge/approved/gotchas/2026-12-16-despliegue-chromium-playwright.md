---
category: GOTCHA
content_origin: agent
estado: aprobado
evidencia: validated_case
fuentes:
  - deploy/hestia/deploy.sh (verify_chromium y cambio de node_modules)
  - scripts/studio/*.mjs
  - commit 3e36dae7 (render del Estudio en producción)
id: metricool.GOT-008
proposed_by: orchestrator
tags:
  - area:despliegue
  - area:estudio
version: 1
---
# Despliegue: el render del Estudio necesita el Chromium de la misma versión de Playwright

El render del Estudio (`scripts/studio/*.mjs`) carga `playwright` desde `node_modules` en tiempo de ejecución. Si un despliegue cambia la versión de Playwright del lock y no instala su Chromium, todas las exportaciones estáticas fallan en producción aunque los tests pasen. Ocurrió en producción: el render cargaba el Playwright anterior, que no casaba con el Chromium instalado, y fallaron todas las exportaciones de imagen y miniaturas (commit 3e36dae7, que además hace que `deploy.sh` traslade también `node_modules`).

`deploy.sh` ejecuta ahora `verify_chromium` antes de entrar en mantenimiento: `npx playwright install chromium` con `PLAYWRIGHT_SKIP_BROWSER_GC=1` (para conservar el navegador de la versión en servicio por si hay rollback) y un `chromium.launch()` de prueba con `STUDIO_CHROMIUM_PATH`. Si falla, el despliegue se para sin tocar la versión en servicio. Cualquier otro binario nativo del render se debe comprobar igual.
