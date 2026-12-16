---
category: GOTCHA
content_origin: agent
estado: aprobado
evidencia: validated_case
fuentes:
  - .claude/knowledge-services/taxonomy.json (backend kairos, fuera de Git)
  - agent-kits/shared/mcp-client.py del plugin custom-agents (sin User-Agent)
id: metricool.GOT-007
proposed_by: orchestrator
tags:
  - area:infraestructura
  - servicio:kairos
  - servicio:cloudflare
version: 1
---
# Cloudflare devuelve 403 (error 1010) a clientes Python sin User-Agent

Un servicio detrás de Cloudflare con Browser Integrity Check activo rechaza con **403, error 1010** («blocked access based on your browser's signature») las peticiones de `urllib` que no fijan `User-Agent`, porque Python envía `Python-urllib/3.x`. `curl` sí pasa. Le ocurrió al cliente MCP del plugin custom-agents contra Kairos (`https://kairos.daycry.ovh/mcp/`): `knowledge-sync --check` daba «0 de 5 capacidades sanas» y un aviso engañoso sobre `MEMORY_ALLOWED_ORIGINS`.

Diagnóstico rápido: repetir la petición con un `User-Agent` propio; si pasa a 200, es Cloudflare. Remedios: una Configuration Rule que apague Browser Integrity Check para la ruta (`starts_with(http.request.uri.path, "/mcp")`) o, mejor, que el cliente envíe su propio `User-Agent`.
