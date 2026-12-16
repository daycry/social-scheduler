---
category: GOTCHA
content_origin: agent
estado: aprobado
evidencia: validated_case
fuentes:
  - config/mcp.php
  - commit 95a23cf6
id: metricool.GOT-009
proposed_by: orchestrator
tags:
  - area:mcp
  - dependencia:laravel-mcp
version: 1
---
# laravel/mcp 1.4: los orígenes permitidos se leen de `mcp.allowed_origins`

Desde laravel/mcp 1.4 (que corrige un SSRF en el cliente MCP), el middleware `ValidateOrigin` del paquete lee la lista de orígenes de `config('mcp.allowed_origins')`. Si el proyecto los tenía en otro fichero de configuración, la actualización rechaza las peticiones de navegador con `Origin` aunque antes funcionaran. El proyecto los define en `config/mcp.php` desde `MCP_ALLOWED_ORIGINS` (lista separada por comas), y `McpGuard` lee la misma clave. Tras actualizar el paquete, comprobar que esa clave existe y que `config:cache` la recoge.
