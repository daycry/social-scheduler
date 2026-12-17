---
content_origin: agent
proposed_by: orchestrator
category: GOTCHA
evidencia: validated_case
fuentes:
  - config/social.php (pinterest.scopes)
  - tests/Feature/Connectors/Pinterest/PinterestConnectorTest.php
  - docs/guias/pinterest-acceso-standard.md
  - commits efe1338c y fc6edd33 (PR #61)
tags:
  - area:conectores
  - red:pinterest
---
# Pinterest: crear pines exige `boards:write` y el acceso Trial no publica en producción

Dos rechazos distintos al crear un pin con `POST /v5/pins`:

1. **401, código 3, «Missing: ['boards:write']».** Aunque el pin solo se añade a un tablero existente, Pinterest exige `boards:write` además de `pins:write`. El conector pide ahora `boards:read`, `boards:write`, `pins:read`, `pins:write` y `user_accounts:read`; tras cambiar los scopes, cada cuenta tiene que reconectarse.
2. **403, código 29, «Apps with Trial access may not create Pins in production».** Con acceso Trial solo se pueden crear pines en la API Sandbox (`https://api-sandbox.pinterest.com`, `PINTEREST_API_HOST`). El sandbox tiene sus propios tableros, vacíos al empezar, y sus pines no se ven en el perfil real. Para publicar de verdad hace falta el acceso Standard, que se pide con un vídeo de demostración grabado contra el sandbox.

No confundir el primero con el segundo: el 401 de scope sale antes y oculta la restricción de Trial.
