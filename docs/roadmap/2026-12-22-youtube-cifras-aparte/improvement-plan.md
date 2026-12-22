# Plan: cifras de YouTube aparte · 22 de diciembre de 2026

Progreso en [tasks.md](tasks.md), que es el ledger canónico. Rama y PR únicas: `feat/youtube-cifras-aparte`. Se despliega solo con el visto bueno del usuario.

## Punto de partida

La web sumaba las cifras de YouTube con las de las demás redes en el resumen, los informes, los CSV, el correo semanal, las campañas y otros cálculos, y numeraba los puestos de los canales competidores. Las normas de la API de YouTube no lo permiten y piden distinguir lo que calcula la aplicación.

## Decisiones

- **Una sola regla:** `Network::standsAlone()`. Es distinta de `isWebOnly()`, que decide quién ve la red y no cómo se suma.
- **Los totales de la web coinciden con los del MCP y la API.** La forma de las respuestas externas no cambia.
- **Cada canal por separado:** tampoco se suman dos canales de la misma marca o de marcas distintas.
- **Un único aviso:** `Network::metricsNotice()`, junto a las cifras en la web, los informes, los CSV y el correo.
- **Competidores:** se conserva el orden por métrica y se quitan los puestos.
- **Sin borrar datos recogidos.** Una migración vacía la última lectura de los objetivos de toda la marca, que podía sumar YouTube, para que se calcule de nuevo.

## Fuera de esta iniciativa

- Los informes y el panel de una campaña hacen unas consultas más por cada canal, como ya hacían los informes por cada red.
- Las mejores horas y las etiquetas de YouTube juntan las publicaciones de todos los canales de la marca. Hoy ninguna marca tiene más de uno.
- Las propuestas de reciclado se siguen ordenando por engagement, también las que solo tienen YouTube. Son publicaciones propias y no se suman.
