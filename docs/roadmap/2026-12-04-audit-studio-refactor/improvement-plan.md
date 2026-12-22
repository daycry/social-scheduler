---
test-plan: test-plan.md
generacion:
  inicio: 2026-12-04T00:00:00Z
  fin: 2026-12-04T00:00:00Z
  fuente: estimado        # no medido con usage-meter
  tokens_reales: { entrada: 0, salida: 0, cache_creacion: 0, cache_lectura: 0 }
  eur: null
  horas_ia: 0.00
  duracion: 0m
  ratio_usado: 300000     # default no calibrado
---

# 2026-12-04-audit-studio-refactor

> Refactor, mejora de procesos y salto de calidad del Estudio (plantillas, editor, render y MCP) a partir de la auditoría del 2026-12-04.

| | |
|---|---|
| **Fecha** | 2026-12-04 |
| **Estado** | cancelado (sustituido por [auditoria-completa](../2026-12-21-auditoria-completa/tasks.md)) |
| **Tipo** | Refactor transversal + nueva funcionalidad |
| **Prioridad** | Alta la ola A; el resto por olas |
| **Responsable** | daycry |
| **Spec** | [`spec.md`](spec.md) |
| **Auditoría** | [`audit.md`](audit.md) |
| **Evaluación** | n/a (estimación incluida en este plan) |

## Cuadro de mando

| Métrica | Estimado | Real | Confianza |
|---|---|---|---|
| Tiempo humano | **613.8h** (511.5h base +20 %) | 0h | Media |
| Tiempo IA | **69.05h** (+ 17.26h supervisión) | 0h | Baja |
| Coste | **30,690 €** + tokens (⚠️ verificar) | 0 € | Media |
| Tokens IA | **20716k** | 0 | Baja |
| Tareas | **89** en 14 fases y 5 olas | 0 | n/a |

## Olas

Cada ola se puede aprobar, ejecutar y desplegar por separado.

| Ola | Fases | Contenido | Tareas | Base (h) | Con margen (h) | Coste € (margen) |
|---|---|---|---|---|---|---|
| **A** | 1-2 | Fallos reales, señales rotas y disco del VPS | 14 | 52.5 | 63 | 3,150 |
| **B** | 3-5 | Fiabilidad de publicación, WhatsApp y CI rápida | 18 | 81.5 | 97.8 | 4,890 |
| **C** | 6-9 | Estudio: contrato del documento, plantillas, editor y lote | 24 | 159.5 | 191.4 | 9,570 |
| **D** | 10-11 | Render eficiente y MCP del Estudio | 9 | 57 | 68.4 | 3,420 |
| **E** | 12-14 | Unificación de frontend y backend, operación y cierre | 24 | 161 | 193.2 | 9,660 |
| **Total** | | | **89** | **511.5** | **613.8** | **30,690** |

## Estimación por fase

| Fase | Ola | Tareas | Base (h) | Con margen (h) | Tokens | Coste € (margen) |
|---|---|---|---|---|---|---|
| Fase 1 — Red de seguridad | A | 8 | 24.5 | 29.4 | 992k | 1,470 |
| Fase 2 — Disco y ciclo de vida del Estudio | A | 6 | 28 | 33.6 | 1134k | 1,680 |
| Fase 3 — Fiabilidad de la publicación | B | 7 | 35 | 42 | 1418k | 2,100 |
| Fase 4 — WhatsApp como red de publicación manual | B | 3 | 14 | 16.8 | 567k | 840 |
| Fase 5 — CI y verificación más rápidas | B | 8 | 32.5 | 39 | 1316k | 1,950 |
| Fase 6 — Contrato único del documento | C | 7 | 33.5 | 40.2 | 1357k | 2,010 |
| Fase 7 — Plantillas | C | 7 | 60 | 72 | 2430k | 3,600 |
| Fase 8 — Editor: precisión y biblioteca | C | 6 | 36 | 43.2 | 1458k | 2,160 |
| Fase 9 — Creación en lote | C | 4 | 30 | 36 | 1215k | 1,800 |
| Fase 10 — Render eficiente | D | 4 | 25 | 30 | 1013k | 1,500 |
| Fase 11 — API y MCP del Estudio | D | 5 | 32 | 38.4 | 1296k | 1,920 |
| Fase 12 — Frontend: una sola aplicación | E | 11 | 83 | 99.6 | 3362k | 4,980 |
| Fase 13 — Backend: duplicación y contratos | E | 6 | 53 | 63.6 | 2147k | 3,180 |
| Fase 14 — Estructura, operación y cierre | E | 7 | 25 | 30 | 1013k | 1,500 |
| **Total** | | **89** | **511.5** | **613.8** | **20716k** | **30,690** |

## Presupuesto

Supuestos: 50 €/h, margen 20 %, 300.000 tok/h (no calibrado), supervisión 25 % de las horas IA, precios de tokens ⚠️ verificar. Desarrollo base 511.5h × 50 € = 25,575 €; con margen 30,690 €.

## ⚡ Productividad IA

| | |
|---|---|
| Horas humanas | 511.5h |
| Horas IA + supervisión | 86.32h |
| Horas ahorradas | 425.18h |
| Ahorro | 83 % (×5.9) |

Las horas IA son una estimación aproximada (supuesto).

## Resumen ejecutivo

La aplicación está sana en su núcleo: la máquina de estados de publicación, el aislamiento por usuario, el despliegue y el arnés de pruebas están bien resueltos y el plan no los toca. La auditoría encontró unos cien puntos de mejora, que se agrupan en cinco ideas:

1. **Hay fallos y señales rotas que conviene arreglar ya.** El E2E nocturno lleva cinco noches en rojo sin avisar, la CI no prueba la versión de PHP de producción, una publicación manual caduca a las 24 h y las exportaciones del Estudio nunca liberan disco en el VPS.
2. **El Estudio mantiene sus reglas dos veces.** El documento se valida a mano en PHP y en JS, con divergencias reales. Declararlas una sola vez es la base para todo lo demás.
3. **Las plantillas son el mayor salto posible.** Hoy hay dos sistemas que no se hablan, sin fotos ni campos de imagen, y el tema de marca se pierde al editar. El plan los unifica, añade campos tipados y seis familias con fotografía.
4. **Al editor le faltan guías, alineación y biblioteca de elementos**, que es lo que más se nota frente a Canva en el uso diario.
5. **La mejora propuesta es la creación en lote**: una plantilla más una tabla produce las piezas y sus borradores programados. Une el Estudio con el planificador y encaja con las tarjetas de frases de aipocalipsis.

Sobre WhatsApp: no existe API oficial para publicar en canales, así que se añade como red de publicación manual asistida, apoyada en el flujo manual que ya existe.

## Objetivos

- Ningún fallo conocido abierto en publicación manual, documentos con línea de tiempo ni disco del Estudio.
- CI de un PR de código en 6 minutos o menos y E2E nocturno fiable.
- Una sola declaración de las reglas del documento, verificada por un corpus común.
- Un único sistema de plantillas con fotos, campos tipados y tema de marca persistente, igual en web, API y MCP.
- Editor con guías, alineación, formas, iconos y estilos de texto de marca.
- Creación en lote desde una tabla hasta borradores programados.
- Claude puede editar un diseño por MCP sin mover el documento entero.
- Las mismas piezas de interfaz en la parte social, el Estudio y Canva.

## Impacto y arquitectura

- **Estudio, backend:** tabla nueva `studio_templates` (sustituye a `is_template`), `studio_bulk_runs`, servicio de parches, carpetas `studio-work/`, retención de exportaciones y subespacios `Studio\{Av,Charts,Captions,Datasets,Templates,Render}`.
- **Estudio, frontend:** `document-schema.json` como fuente única, `canvas.js` partido en módulos, paneles del editor como componentes, galería de plantillas común y catálogos JSON de formas e iconos.
- **Render:** transporte por ficheros en el render estático (el de vídeo ya lo usa), miniaturas por tandas y tramos de vídeo adaptativos. El aislamiento del renderizador no cambia.
- **MCP:** herramientas nuevas (`patch_design`, `list_design_templates`, `batch_designs`) y renombrado a una convención única, sin alias. Los clientes deben reconectar.
- **Publicación:** refresco de token antes de usarlo, mapa único de colas con una cola `uploads`, códigos de error tipados y red WhatsApp solo manual.
- **CI y despliegue:** Pest en paralelo, PHP 8.5, job de migraciones contra MySQL, Larastan, lint y typecheck sobre todo el árbol, runtime del Estudio dentro de `deploy.sh`.

## Dependencias

- T-09 ← T-08
- T-11 ← T-09
- T-23 ← T-22, T-04
- T-24 ← T-23
- T-31 ← T-30
- T-34 ← T-33
- T-35 ← T-34
- T-40 ← T-36, T-35
- T-41 ← T-40
- T-42 ← T-40
- T-43 ← T-40
- T-44 ← T-42
- T-45 ← T-42
- T-46 ← T-42, T-43
- T-49 ← T-47
- T-50 ← T-47
- T-51 ← T-48
- T-52 ← T-48
- T-53 ← T-42
- T-54 ← T-53, T-43
- T-55 ← T-53
- T-56 ← T-55, T-45
- T-57 ← T-12
- T-58 ← T-57
- T-62 ← T-10
- T-63 ← T-34
- T-65 ← T-34, T-64
- T-69 ← T-66, T-67, T-68
- T-75 ← T-72
- T-76 ← T-31
- T-77 ← T-17
- T-79 ← T-77
- T-84 ← T-28, T-35, T-40

Orden recomendado dentro de la ola C: fase 6 (contrato) → fase 7 (plantillas) → fase 8 (editor, en paralelo con la 7 a partir de T-40) → fase 9 (lote).

## Criterios de aceptación globales

- [ ] E2E nocturno en verde tres noches seguidas y con aviso automático.
- [ ] La CI corre en la versión de PHP de producción y un PR de código tarda 6 minutos o menos.
- [ ] El uso de disco de `studio-exports/` se mantiene estable durante una semana en producción.
- [ ] El corpus de conformidad del documento pasa en Pest y en Node.
- [ ] Web, API y MCP listan e instancian las mismas plantillas, con campos de texto e imagen.
- [ ] Cambiar el kit de marca vuelve a tematizar un diseño ya editado.
- [ ] El editor tiene guías con imán, alinear y distribuir, formas, iconos y estilos de texto.
- [ ] Una tanda en lote produce diseños y borradores desde una tabla, en web y por MCP.
- [ ] `patch_design` cambia un texto sin enviar el documento.
- [ ] WhatsApp se puede programar como red manual, o queda documentado por qué no.
- [ ] No quedan `studioRequest`, `workflowRequest`, `StudioDialog` ni `is_template` en el código.

## Riesgos

| Riesgo | Prob. | Impacto | Mitigación |
|---|---|---|---|
| El esquema compartido del documento cambia el comportamiento de la validación | Media | Alto | El corpus de conformidad (T-33) se escribe antes y fija el comportamiento |
| La migración de `is_template` y la normalización de documentos tocan datos de producción | Media | Alto | Copia cifrada previa (ya la hace `deploy.sh`), ensayo sobre copia y job de migraciones contra MySQL (T-28) |
| Renombrar herramientas MCP rompe los clientes conectados | Alta | Medio | Un solo PR de renombrado (T-64), guía de cambios y reconexión, como en el corte a UUID |
| Tocar la máquina de estados del vídeo para limpiar intermedios | Media | Medio | Solo se liberan leases ya aceptados; lo cubren `StudioAvCleanupTest` y `StudioAvRetirementTest` |
| Mover código rompe los 56 tests que leen ficheros fuente | Alta | Bajo | Inventario previo en cada refactor y actualización en el mismo PR |
| Pest en paralelo destapa tests con estado compartido | Media | Medio | Grupo `serial` para lo que no se pueda aislar; tres ejecuciones verdes antes de darlo por bueno |
| WhatsApp: la hoja de compartir no permite elegir un canal | Media | Bajo | T-22 lo comprueba antes; el flujo de copiar, descargar y abrir el canal funciona igual |
| Meta publica una API de canales durante el plan | Baja | Bajo | El conector queda preparado para añadir un publisher sin tocar el resto |
| Las fotos de ejemplo de las plantillas no convencen | Media | Medio | Hoja de contactos revisada por el usuario antes de cerrar T-46 |
| El plan es grande y se alarga | Alta | Medio | Cinco olas independientes; la A y la B dan valor sin el resto |

## Métricas de éxito

| Métrica | Hoy | Objetivo |
|---|---|---|
| E2E nocturno | 5 de 5 en rojo, 29 fallos | Verde |
| CI de un PR de código | 10,4 min | ≤ 6 min |
| CI de un PR de documentación | 20 min (PR + main) | ≤ 2 min |
| Cobertura del typecheck | 18 % de los ficheros | 100 % menos una lista que solo baja |
| Declaraciones de las reglas del documento | 3 (PHP, JS, MCP) | 1 |
| Plantillas con fotografía | 0 | 18 (6 familias × 3 formatos) |
| Arranques de Chromium para 12 miniaturas | 12 | 1 |
| Clientes HTTP en el frontend | 3 más 6 `fetch` | 1 |

## Changelog

- 2026-12-04 — Plan creado en borrador a partir de la auditoría del mismo día. Incluye la revisión de WhatsApp pedida por el usuario durante la auditoría.
