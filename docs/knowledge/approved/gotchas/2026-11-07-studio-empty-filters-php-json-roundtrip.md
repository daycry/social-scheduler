---
category: GOTCHA
content_origin: agent
estado: aprobado
evidencia: validated_case
fuentes:
  - resources/js/Studio/document.js
  - tests/frontend/studio-document-filter-roundtrip.test.mjs
  - docs/roadmap/2026-11-03-creative-social-suite/tasks.md
id: metricool.GOT-025
proposed_by: orchestrator
tags:
  - component:studio
  - runtime:php-js
  - topic:json-roundtrip
version: 1
---
# PHP convierte filtros vacíos de objeto a lista al guardar documentos

**Síntoma.** La primera QA nativa de presentación AV guarda el documento con HTTP 200, pero al recargar el editor queda en blanco y desaparece Presentar. La consola contiene `pages.0.elements.0.filters: debe ser un objeto.`.

**Causa probada.** El JSON de recarga del editor contiene `video.filters: []`. La decodificación asociativa de PHP y su posterior codificación no conservan la identidad de `{}` vacío. El validador JS exigía un objeto incluso para los filtros vacíos. El documento exacto extraído de la traza falla; cambiando solo ese campo a `{}` valida completo. Un roundtrip real con `php -n` reproduce cuatro contextos: v1/v2, imagen y vídeo, con y sin grupo.

**Qué hacer.** Normalizar únicamente la lista vacía sin propiedades enumerables extra dentro del campo de filtros a un objeto vacío canónico. Conservar los validadores de objetos, listas no vacías, claves y rangos. Comprobar estabilidad tras guardar y reabrir y que el documento recibido no se muta.

**Evidencia.** `tests/frontend/studio-document-filter-roundtrip.test.mjs`: RED funcional 4/4 antes del cambio y GREEN 7/7; 28 vecinos puros pasan. `resources/js/Studio/document.js` normaliza hoy `filters` cuando es una lista vacía sin claves extra. La traza original y el raw de diagnóstico no están versionados (`storage/framework/testing/`). No acredita reproducción audiovisual.
