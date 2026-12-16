---
content_origin: agent
proposed_by: orchestrator
category: GOTCHA
evidencia: validated_case
fuentes:
  - resources/js/Pages/Welcome.vue (sección «Agente MCP»)
  - resources/views/legal/privacy.blade.php
  - app/Mcp/Servers/SchedulerServer.php
tags:
  - area:google-verificacion
  - red:youtube
  - area:mcp
---
# Verificación de Google: mencionar MCP, API o agentes de IA abre una revisión sobre YouTube

En la revisión de los scopes de YouTube, el Third Party Data Safety Team de Google pide aclaraciones si la portada o la política de privacidad mencionan un servidor MCP, una API o agentes de IA. Pregunta si alguno lee datos de YouTube o actúa en YouTube, si el usuario aprueba cada subida o respuesta, y pide que, si YouTube está excluido, se diga claramente en la portada y en la privacidad. Cita las políticas III.I.15 (no ofrecer un servicio de API que dé acceso a datos de YouTube), III.I.2 (consentimiento previo y expreso) y III.C.3 (control final del usuario).

En este proyecto el MCP y la API REST `api/v1` llegan a YouTube (publicar, estadísticas, comentarios), porque las herramientas no filtran por red. La aprobación humana no basta para III.I.15, porque el MCP también lee datos. La respuesta sólida es excluir YouTube de todo lo que funciona con API key y decirlo en la portada, la privacidad y la página legal de YouTube. Conviene decidirlo antes de pedir la verificación de cualquier red con políticas parecidas.
