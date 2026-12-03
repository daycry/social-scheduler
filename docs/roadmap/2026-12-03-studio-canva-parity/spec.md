---
spec: studio-canva-parity
descripcion: Que el Estudio haga lo mismo que Canva para piezas de redes y que Claude lo opere entero por MCP.
estado: implementada
creado: 2026-12-03
plan: improvement-plan.md
---

# Estudio al nivel de Canva, operable por MCP

> **Plan:** [`improvement-plan.md`](improvement-plan.md) · **Ledger:** [`tasks.md`](tasks.md)

## Contexto y objetivo

Marca de referencia: aipocalipsis (brand_id 1): tarjetas de frases 1080×1350, carteles de canciones, carruseles, portadas de Reel 1080×1920 y piezas animadas. Objetivo: que Claude cree y entregue estas piezas solo, por el servidor MCP (`app/Mcp/Tools/`), con el mismo editor y validadores que la web.

## Ya verificado en producción (2026-12-03, fuera de alcance)

- Crear/editar diseños, kit de marca, fuentes propias por `font_id`, sombras apiladas, degradado radial, export JPEG/PNG/WebP.
- Imagen como fondo/elemento con opacidad y filtros, máscara elíptica, rotación, `path`, grupos y varias páginas (diseño 6, export 10).
- Plantillas `{{campo}}` + `manage_design instantiate` (plantilla 5 → diseño 6).
- Animación por objeto (schema_version 2) y export MP4/GIF (diseño 4, exports 7 y 8; PR #26).

## Requisitos (brechas)

1. **Subidas por URL.** `import_url` para audio (`manage_studio_audio`) y fuentes TTF/OTF/WOFF/WOFF2 (`manage_studio_font`), reutilizando las protecciones SSRF de `import_media_from_url` y el sondeo `scripts/studio/font_probe.py`.
2. **Vista previa.** Herramienta que devuelve imagen (`Response::image`) de una página/revisión y de un export listo (fotograma para MP4/GIF), con tamaño acotado.
3. **Lienzo.** Perspectiva, máscaras de trazado y formas, y semántica de coordenadas de hijos de grupo definida.
4. **Pesos tipográficos** 100-900 enlazados al `font_id` por familia y peso, en PHP, JS, canvas y render.
5. **Presets** (`preset` en `create_design`) con catálogo único compartido con la web.
6. **`slide_*` de entrada** con la dirección de Canva.
7. **Documentación MCP** actualizada tras cada punto.

## Restricciones

Código limpio sin alias ni compatibilidad hacia atrás; editor y MCP comparten validadores; TDD con rojo observado; CI completa (Pint, Pest, format:check, eslint, Node con y sin navegador, typecheck).

## Orden por valor

2 → 1 → 4 → 5 → 6 → 3 → cierre.

## Criterio de cierre

Por punto: un diseño de prueba en producción cuyo id se comunica al usuario.
