---
category: GOTCHA
content_origin: agent
estado: aprobado
evidencia: validated_case
fuentes:
  - docs/roadmap/2026-11-03-creative-social-suite/t12-chart-axis-title-contract.md
  - resources/js/Studio/chart-renderer.js
  - tests/frontend/studio-chart-scene.test.mjs
  - tests/frontend/studio-chart-canvas.test.mjs
id: metricool.GOT-020
proposed_by: orchestrator
tags:
  - component:studio
  - runtime:fabric
  - topic:typography
version: 1
---
# Ajustar un título vertical contra las dimensiones adecuadas

**Síntoma.** Un título de eje que solicita 18 px se exporta a 8,53 px en el gráfico 800×500. El título ocupa una franja alta y estrecha, aunque se mide como línea horizontal.

**Causa probada.** El fit horizontal usa 29,76 px de ancho para una línea nativa de 62,802 px. La reducción uniforme produce 8,53 px. Rotar después de ese ajuste conserva el tamaño reducido. Intercambiar las dimensiones disponibles para la línea antes de rotarla −90° permite 18 px en la fixture y diez variantes analizadas.

**Qué hacer.** Mantener la caja semántica y centrar la línea rotada, ajustando contra alto y ancho de la franja. Conservar escala uniforme y avisos que tengan en cuenta esa orientación. No aumentar la fuente mínima a costa de overflow ni desplazar plot, barras o ticks. La transformación raíz se compone con la anotación interna.

**Evidencia.** [Contrato](../../../roadmap/2026-11-03-creative-social-suite/t12-chart-axis-title-contract.md) y pruebas públicas `studio-chart-scene` y `studio-chart-canvas`: RED 3 previo al producto, GREEN 41/41; diez hashes de escena ajenos al título permanecen iguales. `resources/js/Studio/chart-renderer.js` calcula hoy el fit con las dimensiones intercambiadas cuando `rotation === -90`. El diagnóstico F1–F3 con métricas históricas es privado y no está versionado. La medición Fabric del unit está controlada: no prueba tinta, shaping, layout nativo ni matrices compuestas.
