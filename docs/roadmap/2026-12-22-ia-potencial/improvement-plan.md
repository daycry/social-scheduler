# Plan de mejora de la IA · 22 de diciembre de 2026

Progreso en [tasks.md](tasks.md), que es el ledger canónico. Rama y PR únicas: `feat/ia-potencial`.

## Punto de partida

Las diez funciones de texto con Claude compartían un cliente mínimo. Pedían JSON en el prompt y lo buscaban en la respuesta, no miraban por qué terminaba y tenían presupuestos que no contaban el razonamiento. Los prompts apenas distinguían redes y el compositor ofrecía una sola propuesta sin poder retocarla.

## Decisiones

- **Modelo:** Claude Sonnet 5.6 para todo, por decisión del usuario tras comparar con Haiku 5.5 en diez casos. Los dos acertaron las tareas mecánicas; Sonnet redacta mejor.
- **Razonamiento:** esfuerzo `low`, configurable, con un margen propio de tokens.
- **Respuestas:** siempre con esquema JSON y validadas otra vez en el servidor. En las listas, una propiedad corta sigue al texto largo, como recomienda la documentación de Anthropic para que la lista no se corte tras el primer elemento. Los esquemas son fijos.
- **Horas del plan:** cuando el usuario no las indica, las elige el servidor con sus mejores horas. Esa analítica no se envía a la IA.
- **YouTube:** la IA recibe los mismos datos que antes. Queda pendiente la decisión del usuario sobre la respuesta a Google.
- **Imágenes:** se envían la guía de estilo y la paleta en lugar de la voz. El encargo va tal como se escribe.

## Fuera de esta iniciativa

- Usar publicaciones propias como ejemplo de voz: exige permiso del usuario y cambiar la política de privacidad.
- Medir calidad y tiempos con llamadas reales: se hará con uso real, con el registro `storage/logs/ai.log`.
