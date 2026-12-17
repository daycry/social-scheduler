---
category: GOTCHA
content_origin: agent
estado: aprobado
evidencia: validated_case
fuentes:
  - docs/roadmap/2026-10-19-social-scheduler/spike-report.md (TikTok)
  - app/Connectors/TikTok/TikTokPublisher.php (cabecera de clase y método api())
id: metricool.GOT-003
proposed_by: knowledge-curator
tags:
  - red:tiktok
  - area:api
version: 1
---
# TikTok: creator_info/query exige un objeto JSON vacío {}

`/v2/post/publish/creator_info/query/` responde `invalid_params` si el cuerpo es `[]`; debe enviarse el objeto `{}`. En PHP, un array vacío se serializa como `[]`: hay que forzar objeto.
