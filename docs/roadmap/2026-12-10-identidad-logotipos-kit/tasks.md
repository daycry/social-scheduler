---
verificacion: obligatoria
---

# Logotipos del kit en Identidad

> Ledger canónico de progreso de la edición de «Logotipos de marca» en Identidad.

## Resumen de progreso

| Fase | Completadas | Total | Estado |
| --- | --- | --- | --- |
| Fase 1 — Logotipos de marca | 1 | 1 | completado |

## Fase 1 — Logotipos de marca

### T-01 — Editar la lista ordenada de logotipos del kit

- **Estado**: completado
- **Verificación**:
  - `node --experimental-test-isolation=none --test tests/frontend/brand-identity-panel.test.mjs tests/frontend/theme-ui-palette.test.mjs tests/frontend/brand-image-upload.test.mjs tests/frontend/brand-watermark-preview.test.mjs` pasó 55/55 tras las correcciones.
  - ESLint y Prettier pasaron sobre BrandIdentityPanel.vue y BrandImagePicker.vue. Pasó `npm run typecheck`.
  - `npx playwright test --list --reporter=list` descubrió 967 pruebas en 89 ficheros.
- **Evidencia anterior a las correcciones**: el 2026-12-10 el orquestador confirmó `npm run test:unit` 1090/1090 y Chromium 11/11 entre `brand-identity`, `studio-automation` y `studio-watermark-batch`, con proyectos desktop, mobile y mobile-360. La verificación local anterior de Pest registró 64 pruebas y 489 aserciones de Identidad, Recursos del kit y marca de agua.
- **Evidencia de foco tras las correcciones**: en el componente Vue montado en jsdom con tres logotipos pasaron los siete destinos de foco al mover y quitar. Se comprobó el movimiento entre posiciones, la retirada de la última y la primera fila, y la lista vacía. La reproducción local en Chromium quedó pendiente por `spawn EPERM` al lanzar el navegador. El E2E actualizado comprueba el foco con `page.keyboard.press` y `toBeFocused()`.
- RED: el panel original mostraba `foto.png` en un kit vacío, renderizaba cero filas ordenadas para dos logotipos y omitía la explicación del límite · 2026-12-10.
- RED: al quitar el último candidato la marca de agua podía seguir activa. Un kit histórico enviaba un identificador ajeno al kit. El selector seguía anunciando una imagen retirada · 2026-12-10.
- RED: en el DOM, «Subir» y «Quitar» dejaban el foco en `BODY`. «Bajar» hasta el final dejaba el foco en el botón deshabilitado. La prueba del kit vacío no encontró la región de estado · 2026-12-10.
- RED: al activar la marca de agua con candidatos, el selector seguía mostrando «Elige un logotipo». Al quitar con la marca activa y el identificador nulo, Node obtuvo `enabled === true` aunque debía desactivarse · 2026-12-10.
- RED: al guardar un kit cuyo logotipo de marca de agua superaba el límite de bytes, Node recibió `primero` donde esperaba `null` · 2026-12-10.

**Criterios de aceptación**

- [x] Identidad muestra solo los logotipos del kit, con miniatura cuando está disponible, nombre, posición y contador. Explica el estado vacío y el límite de 30 logotipos.
- [x] Se pueden subir imágenes o elegirlas de Recursos, evitar duplicados, reordenarlas y quitarlas. «Guardar identidad» persiste los identificadores en el orden del borrador y la lista conserva ese orden tras recargar.
- [x] Al mover un logotipo, el foco sigue en su fila sobre una acción habilitada. Al quitarlo, pasa a «Quitar» en la fila que ocupa su lugar o en la anterior. Al vaciar la lista pasa a «Elegir de Recursos». Una región de estado permanente anuncia la posición, la retirada y los cambios de marca de agua.
- [x] Al activar la marca de agua se conserva la selección válida o se elige el primer logotipo apto. Sin candidatos, el control queda deshabilitado. Retirar el logotipo seleccionado o quitar con la marca activa sin selección deja un borrador válido. Si el logotipo guardado ya no es apto, se limpia la selección y se avisa.
- [x] Confirmar en Chromium las nuevas aserciones de teclado y selección automática tras las correcciones de Opus. Orquestador, 2026-12-10: `npm run test:unit` 1094/1094 y E2E `brand-identity`, `studio-automation` y `studio-watermark-batch` 11/11 en desktop, mobile y mobile-360.
