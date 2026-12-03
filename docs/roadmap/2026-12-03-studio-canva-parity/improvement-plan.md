---
test-plan: n/a (sin UI)   # sin pantallas nuevas: los cambios del editor se cubren con los tests de Node y de navegador existentes
generacion:
  inicio: 2026-12-03T00:00:00Z
  fin: 2026-12-03T00:00:00Z
  fuente: estimado        # no medido con usage-meter
  tokens_reales: { entrada: 0, salida: 0, cache_creacion: 0, cache_lectura: 0 }
  eur: null
  horas_ia: 0.00
  duracion: 0m
  ratio_usado: 300000     # default no calibrado
---

# 2026-12-03-studio-canva-parity

> Estudio al nivel de Canva para piezas de redes y operable por completo desde Claude vía MCP.

| | |
|---|---|
| **Fecha** | 2026-12-03 |
| **Estado** | completado |
| **Tipo** | Nueva Funcionalidad |
| **Prioridad** | Alta |
| **Responsable** | daycry |
| **Spec** | [`spec.md`](spec.md) |
| **Evaluación** | n/a |

## Cuadro de mando

| Métrica | Estimado | Real | Confianza |
|---|---|---|---|
| Tiempo humano | **91.2h** (76h base +20 %) | 0h | Media |
| Tiempo IA | **12.31h** (+ 3.08h supervisión) | 0h | Baja |
| Coste | **4,560 €** + tokens (⚠️ verificar) | 0 € | Media |
| Tokens IA | **3078k** | 0 | Baja |
| Tareas | **22** en 7 fases | 0 | n/a |

## Estimación por fase

| Fase | Tareas | Base (h) | Con margen (h) | Tokens | Coste € (margen) |
|---|---|---|---|---|---|
| Fase 1 — Vista previa por MCP (brecha 2) | 3 | 9 | 10.8 | 364k | 540 |
| Fase 2 — Importación de audio y fuentes desde URL (brecha 1) | 4 | 17 | 20.4 | 688k | 1,020 |
| Fase 3 — Pesos tipográficos 100-900 (brecha 4) | 4 | 14 | 16.8 | 567k | 840 |
| Fase 4 — Presets de formato por red (brecha 5) | 3 | 8 | 9.6 | 324k | 480 |
| Fase 5 — Dirección de entrada en animaciones slide (brecha 6) | 2 | 5 | 6.0 | 202k | 300 |
| Fase 6 — Lienzo: perspectiva, máscaras de trazado y grupos (brecha 3) | 4 | 18 | 21.6 | 729k | 1,080 |
| Fase 7 — Cierre transversal | 2 | 5 | 6.0 | 202k | 300 |
| **Total** | **22** | **76** | **91.2** | **3078k** | **4,560** |

## Presupuesto

Supuestos: 50 €/h, margen 20 %, 300.000 tok/h (no calibrado), supervisión 25 % de las horas IA, precios de tokens ⚠️ verificar. Desarrollo base 76h × 50 € = 3,800 €; con margen 4,560 €.

## ⚡ Productividad IA

| | |
|---|---|
| Horas humanas | 76h |
| Horas IA + supervisión | 12.82h |
| Horas ahorradas | 63.17h |
| Ahorro | 83 % (×5.9) |

Las horas IA son una estimación aproximada (supuesto).

## Resumen ejecutivo

El Estudio ya cubre buena parte de Canva (fuentes de marca, sombras, degradados, plantillas, animación y MP4/GIF). Para que Claude trabaje solo faltan: ver el resultado sin descargar, subir audio y fuentes por URL, pesos tipográficos, tamaños por red, la dirección de entrada `slide_*` y piezas de lienzo (perspectiva, máscaras de trazado, semántica de grupos). Se ordena por valor: lo que desbloquea la autonomía va primero.

## Objetivos

- Claude crea, previsualiza, ajusta y exporta piezas de aipocalipsis (1080×1350, 1080×1920, carruseles, animadas) sin intervención humana.
- Cada punto cierra con un diseño de prueba en producción cuyo id se comunica al usuario.

## Impacto y arquitectura

- Herramientas MCP en `app/Mcp/Tools/` (nueva `PreviewDesign`; acciones `import_url` en audio y fuentes; parámetro `preset`), registradas en `app/Mcp/Servers/SchedulerServer.php` (paginación de 30; el cliente sigue `nextCursor`).
- Servicios en `app/Services/Studio/` y `MediaUploadService`; validadores gemelos `StudioDocument.php` y `resources/js/Studio/document.js`; render en `scripts/studio/render.mjs`.
- Descarga segura única (`SafeRemoteFetcher`) para media, audio y fuentes.
- Catálogo único de presets en fichero compartido.

## Dependencias

T-04 → T-05/T-06; T-08 → T-09 → T-10; T-12 → T-13; T-15 → T-16; T-17 → T-19; las pruebas visuales de producción dependen de T-03.

## Criterios de aceptación globales

- [ ] Claude puede previsualizar un diseño o export por MCP.
- [ ] Audio y fuentes se importan desde URL pública con protecciones SSRF.
- [ ] `fontWeight` 100-900 funciona en validadores, canvas y render.
- [ ] `create_design` acepta `preset`.
- [ ] `slide_*` de entrada coincide con Canva.
- [ ] Perspectiva, máscaras de trazado y coordenadas de grupo resueltas y documentadas.
- [ ] Un diseño de prueba en producción por punto, con su id comunicado.

## Riesgos

| Riesgo | Prob. | Impacto | Mitigación |
|---|---|---|---|
| La perspectiva no es nativa en Fabric | Alta | Medio | Spike acotado en T-19 y a la cola |
| Extraer fotogramas de MP4/GIF depende del runtime AV | Media | Medio | Error claro si no está disponible; probar en producción |
| Cambiar `slide_*` y coordenadas de grupo altera diseños existentes | Media | Medio | Revisar/migrar diseños; sin compatibilidad hacia atrás |
| Cambiar `fontWeight` afecta a documentos guardados | Media | Medio | Normalización y migración de datos en T-08 |
| La descarga de URLs abre SSRF | Baja | Alto | Fetcher único con tests (T-04) |

## Métricas de éxito

Ids de diseños de prueba en producción por cada una de las siete brechas; CI en verde.

## Changelog

- 2026-12-03 — Plan creado en borrador a partir de las brechas verificadas por el usuario.
