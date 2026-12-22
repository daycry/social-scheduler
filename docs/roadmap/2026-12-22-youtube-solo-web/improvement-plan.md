# Plan: YouTube, solo desde la web · 22 de diciembre de 2026

Progreso en [tasks.md](tasks.md), que es el ledger canónico. Rama y PR únicas: `feat/youtube-solo-web`.

## Punto de partida

Los datos obtenidos de YouTube salían también por el MCP, la API con claves, los webhooks y el párrafo de IA del resumen semanal, y desde fuera se podía publicar y responder en YouTube.

## Decisiones

- **YouTube se gestiona solo desde la web con sesión.** La web y la publicación en segundo plano de lo programado en ella no cambian.
- **Una sola regla:** `Network::isWebOnly()`. Las herramientas y los controladores no nombran la red.
- **Filtro explícito:** la audiencia (`App\Enums\Audience`: web o externa) se pasa como parámetro. No hay ámbitos globales ni estado por petición, y las claves de caché distinguen ambas variantes.
- **Lecturas:** se calculan sin YouTube, totales incluidos, y avisan con `web_only_networks`.
- **Peticiones que nombran o cambian YouTube:** 403 con un motivo único, sin cambios parciales. Antes se comprueba la propiedad: un recurso ajeno sigue siendo 404.
- **Informes:** cada uno guarda para quién se generó. Uno de la web solo se entrega fuera si consta que no incluye YouTube.
- **Webhooks:** no se crean eventos de YouTube y las entregas ya guardadas se cancelan al ir a enviarse.
- **Calendario por suscripción (.ics):** conserva la programación propia, también la de YouTube, sin nada de lo que responda YouTube. El estado de una publicación mixta es el de sus demás destinos y una que solo va a YouTube sale sin estado.
- **IA:** el párrafo del resumen semanal se calcula sin YouTube y el correo lo dice. Redactar textos para YouTube a partir de lo que escribe la persona sigue permitido.

## Fuera de esta iniciativa

- Repetir la comprobación dentro del bloqueo al cancelar, reprogramar, borrar, reintentar, aprobar o cambiar notas y campaña. Solo editar, programar y publicar la repiten con los destinos bloqueados: son las que reescriben los destinos. En las demás queda un margen de milisegundos si alguien añade YouTube desde la web justo en ese momento.
