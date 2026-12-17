---
category: GOTCHA
content_origin: agent
estado: aprobado
evidencia: validated_case
fuentes:
  - docs/guias/pinterest-acceso-standard.md (sección 1, tabla de respuestas comprobadas el 2026-12-14; sección 2, API Sandbox)
  - config/social.php (pinterest.scopes y pinterest.api_host / PINTEREST_API_HOST)
  - tests/Feature/Connectors/Pinterest/PinterestConnectorTest.php
  - commits efe1338c (boards:write, PR
id: metricool.GOT-026
proposed_by: orchestrator
supersedes_candidate: docs/knowledge/candidates/needs_changes/2026-12-16-pinterest-trial-y-boards-write.md
tags:
  - area:conectores
  - red:pinterest
version: 1
---
# Pinterest: crear pines exige `boards:write` y el acceso Trial no publica en producción

Comprobado el 2026-12-14 con la cuenta `aipocalipsis_oficial` y `POST /v5/pins` (registrado en `docs/guias/pinterest-acceso-standard.md`, sección 1). Dos rechazos distintos:

1. **401, código 3, «Missing: ['boards:write']».** Aunque el pin solo se añade a un tablero existente, Pinterest exige `boards:write` además de `pins:write`. El conector pide ahora `boards:read`, `boards:write`, `pins:read`, `pins:write` y `user_accounts:read`; tras cambiar los scopes, cada cuenta tiene que reconectarse.
2. **403, código 29, «Apps with Trial access may not create Pins in production».** Apareció al repetir la prueba tras reconectar con `boards:write`. Con acceso Trial solo se crean pines en la API Sandbox (`https://api-sandbox.pinterest.com`), que la app usa cuando `PINTEREST_API_HOST` apunta a ella. El sandbox tiene sus propios tableros, vacíos al empezar, sus pines no se ven en el perfil real y no tiene analítica. Para publicar de verdad hace falta el acceso Standard.

El 401 de scope sale antes y oculta la restricción de Trial: arreglar el scope no basta para publicar con una app en Trial.
