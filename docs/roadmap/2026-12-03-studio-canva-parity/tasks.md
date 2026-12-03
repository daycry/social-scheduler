---
generacion:
  inicio: 2026-12-03T00:00:00Z
  fin: 2026-12-03T00:00:00Z
  fuente: estimado        # no medido con usage-meter
  tokens_reales: { entrada: 0, salida: 0, cache_creacion: 0, cache_lectura: 0 }
  eur: null
  horas_ia: 0.00
  duracion: 0m
  ratio_usado: 300000     # default no calibrado
verificacion: obligatoria   # cada T-XX lleva `- **Verificación**:`; lo exige ledger-lint
---

# Checklist de Tareas — Estudio al nivel de Canva, operable por MCP

| | |
|---|---|
| **Estado** | borrador |
| **Fecha** | 2026-12-03 |
| **Plan** | [`improvement-plan.md`](./improvement-plan.md) |
| **Spec** | [`spec.md`](./spec.md) |

> **⚠️ Ledger canónico de progreso.** Este fichero es la **fuente única de verdad** del avance del plan. **Cualquier** implementador —el agente `implementer`, el chat principal, o un orquestador SDD externo— **debe** marcar aquí cada tarea (checkbox + estado) al completarla y actualizar el resumen. Los ledgers propios de otras herramientas son **espejo**, no fuente.

> Las horas son **base** (sin el +20 % de contingencia). Orden por valor: vista previa, subidas por URL, pesos, presets, animación, lienzo y cierre. Tokens a ≈ 40,5k por hora base; horas IA = tokens / 300.000 (no calibrado).

> **Restricciones para todas las tareas:** código limpio, sin alias, shims ni compatibilidad hacia atrás (se borra lo viejo y se actualizan los usos); editor web y MCP comparten validadores y componentes; TDD con test rojo observado antes del código; la CI incluye Pint, Pest, `npm run format:check`, eslint, tests de Node sin y con navegador y typecheck; cada punto cierra con un diseño de prueba en producción cuyo id se comunica al usuario.

## Resumen de progreso

| Fase | Completadas | Total | Progreso | H. humanas (est) | H. IA (est) | Tokens (est) |
|------|------------|-------|----------|------------------|-------------|--------------|
| Fase 1 — Vista previa por MCP (brecha 2) | 2 | 3 | 67% | 9h | 1.22h | 364k |
| Fase 2 — Importación de audio y fuentes desde URL (brecha 1) | 0 | 4 | 0% | 17h | 2.29h | 688k |
| Fase 3 — Pesos tipográficos 100-900 (brecha 4) | 0 | 4 | 0% | 14h | 1.89h | 567k |
| Fase 4 — Presets de formato por red (brecha 5) | 0 | 3 | 0% | 8h | 1.08h | 324k |
| Fase 5 — Dirección de entrada en animaciones slide (brecha 6) | 0 | 2 | 0% | 5h | 0.68h | 202k |
| Fase 6 — Lienzo: perspectiva, máscaras de trazado y grupos (brecha 3) | 0 | 4 | 0% | 18h | 2.43h | 729k |
| Fase 7 — Cierre transversal | 0 | 2 | 0% | 5h | 0.68h | 202k |
| **TOTAL** | **2** | **22** | **9%** | **76h** | **10.26h** | **3078k** |

## Fase 1 — Vista previa por MCP (brecha 2)

**Estado**: en-progreso · **Estimado**: 9h · **Real**: — · **Tokens est.**: 364k

**Verificación local tras la revisión (2026-12-03)**. `php vendor/bin/pint` y luego `php vendor/bin/pest tests/Feature/Studio tests/Feature/Mcp`, en serie, terminaron con código 0. Pest registró 1233 pruebas aprobadas, 9 omitidas y 12 802 aserciones. Los casos con FFmpeg real verificaron el PNG de 8200 × 8000 y el fotograma visible de MP4 y GIF. `node --check scripts/studio/render.mjs` pasó. La prueba directa de Chromium quedó bloqueada por `spawn EPERM` en el entorno local.

### T-01 — Servicio de vista previa acotada y herramienta `preview_design`

- **Descripción**: Herramienta MCP que devuelve una página de un diseño (revisión actual o indicada) como `Response::image` en JPEG. Encola el render con `RenderStudioPreview` en `studio` y espera hasta 25 s por el resultado.
- **Estado**: completada
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.1h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Mcp/Tools/PreviewDesign.php`, `app/Mcp/Servers/SchedulerServer.php`, `app/Jobs/Studio/RenderStudioPreview.php`, `app/Services/Studio/StudioPreview.php`, `app/Services/Studio/StudioPreviewRenderer.php`, `tests/Feature/Studio/StudioPreviewMcpTest.php`
- **Cubre (tests)**: `StudioPreviewMcpTest.php` y catálogo completo en `McpNewToolsTest.php`.
- **Verificación**: suite Studio y MCP de esta fase, incluida la prueba de entrega mediante la cola y la caché de base de datos.

**Criterios de aceptación**
- [x] `preview_design` exige `designs:read` y admite los mismos diseños propios o compartidos que `get_design` (sin acceso → no encontrado).
- [x] Acepta `design_id`, `page_id` (primera página por defecto), `revision` opcional y `max_side` (1024 por defecto, rechaza valores superiores a 2048).
- [x] La respuesta es contenido de imagen (`image/jpeg`) con bytes válidos y dimensiones ≤ `max_side`.
- [x] La herramienta queda registrada en `SchedulerServer` y `tools/list` pagina el catálogo completo (30 + 30 + 5).

**Subtareas**
- [x] Test RED que pide una página y comprueba MIME, cabecera de imagen y tamaño
- [x] Implementar la herramienta sobre el render de página que usan las miniaturas
- [x] Registrar y revisar la paginación de `tools/list`

**Notas de revisión**. El worker de `database/studio` ejecuta Chromium con un solo intento y un timeout de 110 s. La petición sondea la caché cada 250 ms y puede pedir un reintento con los mismos parámetros. El candado de admisión garantiza una vista previa pendiente por usuario y el resultado se conserva diez minutos. Las revisiones podadas devuelven un error de validación. El tope de bytes del JPEG crece con `max_side` y conserva los 2 MB para miniaturas. El job borra sus temporales en `finally` y retira directorios de trabajo huérfanos de más de una hora al arrancar.

- RED: `StudioPreviewMcpTest.php` falló al llamar a `preview_design` porque la herramienta no estaba registrada (HTTP 400) · 2026-12-03.
- RED: `McpNewToolsTest.php` obtuvo 64 herramientas y esperaba 65 al recorrer el catálogo · 2026-12-03.
- RED: `StudioPreviewMcpTest.php` generó la imagen en la petición en vez de pedir reintento cuando se simuló la cola · 2026-12-03.
- RED: `StudioPreviewMcpTest.php` rechazó el diseño compartido que `get_design` permitía consultar y devolvió 409 para una revisión podada · 2026-12-03.
- RED: `StudioPreviewMcpTest.php` rechazó el JPEG de 2048 px por superar el tope de miniaturas y conservó el directorio huérfano · 2026-12-03.

### T-02 — Vista previa de un export listo (imagen o fotograma de MP4/GIF)

- **Descripción**: Extiende `preview_design` para devolver un export `ready` como imagen: PNG/JPEG/WebP reescalados y, para MP4/GIF, un fotograma en `at_ms` (0 por defecto). Una sola vía (se decide en el RED; no se duplica en `manage_design_export`).
- **Estado**: completada
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 4h · real —
- **Tiempo IA (ejec.)**: est. 0.54h · real —
- **Supervisión**: est. 0.14h (≈25 % IA) · real —
- **Previsión IA**: 162k tok · ⚠️ verificar €
- **Dependencias**: T-01
- **Tipo**: backend
- **Archivos**: `app/Mcp/Tools/PreviewDesign.php`, `app/Services/Studio/StudioPreview.php`, `app/Services/Studio/StudioPreviewRenderer.php`, `app/Services/Studio/StudioAvProcess.php`, `config/studio.php`, `tests/Feature/Studio/StudioPreviewExportTest.php`, `tests/Feature/Studio/StudioAvProcessTest.php`
- **Cubre (tests)**: PNG/JPEG/WebP, imagen de más de 64 MP, fotogramas MP4/GIF con FFmpeg real, propiedad, caducidad, limpieza, duración, ausencia de fotograma y entorno del runtime AV.
- **Verificación**: suite Studio y MCP de esta fase, con FFmpeg real para imagen grande y para MP4/GIF con cambios de color y muestreo entre fotogramas.

**Criterios de aceptación**
- [x] Un export `ready` de imagen devuelve imagen reescalada ≤ `max_side`.
- [x] Un export MP4/GIF devuelve el fotograma de `at_ms` con el FFmpeg configurado en `media.ffmpeg` o un error claro si el runtime no está disponible.
- [x] Export fuera de `ready`, ajeno o con archivo caducado → error explícito.
- [x] El render y la extracción usan archivos temporales, que se borran al terminar.

**Subtareas**
- [x] Test RED con export PNG y con export MP4 simulado
- [x] Extracción de fotograma con FFmpeg del runtime AV
- [x] Limpieza de temporales

**Notas de revisión**. Solo se previsualizan exportaciones propias. FFmpeg reescala las imágenes fuera de PHP y extrae los fotogramas con búsqueda de entrada (`-ss` antes de `-i`) y un hilo. Usa la ruta original en los discos locales y copia por streaming desde otros discos. La vista previa y el runtime AV usan `media.ffmpeg` (`FFMPEG_BINARY`).

- RED: `StudioPreviewExportTest.php` falló al solicitar vistas de PNG y MP4 porque `preview_design` no estaba registrada (HTTP 400) · 2026-12-03.
- RED: `StudioPreviewExportTest.php` rechazó el PNG de 8200 × 8000, usó una copia de un archivo local y lanzó FFmpeg con los argumentos y el binario anteriores · 2026-12-03.
- RED: `StudioAvProcessTest.php` recibió el binario de Studio en lugar del de Media y recibió la variable incluso con el ajuste de Media vacío · 2026-12-03.

### T-03 — Documentar y probar en producción la vista previa

- **Descripción**: Descripciones de herramienta, `SchedulerServer::$instructions` y `docs/guias/estudio-api-mcp.md` describen el flujo «crear → previsualizar → ajustar». Prueba real en producción con un diseño de aipocalipsis (brand 1).
- **Estado**: en-progreso
- **Clase**: documentación y prueba de aceptación en producción
- **Tiempo humano**: est. 2h · real —
- **Tiempo IA (ejec.)**: est. 0.27h · real —
- **Supervisión**: est. 0.07h (≈25 % IA) · real —
- **Previsión IA**: 81k tok · ⚠️ verificar €
- **Dependencias**: T-02
- **Tipo**: docs
- **Archivos**: `docs/guias/estudio-api-mcp.md`, `app/Mcp/Servers/SchedulerServer.php`, `app/Mcp/Tools/PreviewDesign.php`, `CHANGELOG.es.md`, `CHANGELOG.md`
- **Cubre (tests)**: —
- **Verificación**: `rg -l 'preview_design' docs/guias/estudio-api-mcp.md app/Mcp/Servers/SchedulerServer.php CHANGELOG.es.md CHANGELOG.md` → coincidencia en los cuatro archivos.

**Criterios de aceptación**
- [x] La guía explica parámetros, límites de tamaño y cuándo usar export frente a vista previa.
- [ ] Producción: desde Claude se previsualiza un diseño real y el id del diseño de prueba se comunica al usuario.

**Subtareas**
- [x] Actualizar guía, instrucciones y changelogs
- [ ] Desplegar y probar por MCP en producción (el despliegue sigue el flujo habitual)

**Notas**: TDD n/a para los cambios de documentación. Pendiente la prueba del usuario con un diseño de aipocalipsis y el ID del diseño en producción. La prueba local con Chromium real quedó bloqueada por `spawn EPERM` en Playwright.

## Fase 2 — Importación de audio y fuentes desde URL (brecha 1)

**Estado**: borrador · **Estimado**: 17h · **Real**: — · **Tokens est.**: 688k

### T-04 — Extraer el cliente de descarga segura de `MediaUploadService::importFromUrl`

- **Descripción**: Mover la descarga con protecciones SSRF (resolución, IP privadas, redirecciones, tope de tamaño y tiempo) a un colaborador reutilizable `SafeRemoteFetcher`; la importación de media lo usa. Se borra el código duplicado, sin shims.
- **Estado**: borrador
- **Clase**: cambio de comportamiento (caracterización en verde antes de tocar)
- **Tiempo humano**: est. 4h · real —
- **Tiempo IA (ejec.)**: est. 0.54h · real —
- **Supervisión**: est. 0.14h (≈25 % IA) · real —
- **Previsión IA**: 162k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: refactor
- **Archivos**: `app/Services/MediaUploadService.php`, `app/Services/SafeRemoteFetcher.php`, `tests/Feature/SafeRemoteFetcherTest.php`
- **Cubre (tests)**: —
- **Verificación**: `php artisan test --compact --filter="MediaImport|SafeRemoteFetcher"` → todos en verde, incluidos los existentes de importación de media

**Criterios de aceptación**
- [ ] Caracterización en verde de la importación de media actual antes de mover código.
- [ ] El fetcher rechaza IP privadas/loopback, esquemas no http(s), redirecciones a destinos privados y descargas por encima del tope.
- [ ] `MediaUploadService::importFromUrl` delega en el fetcher sin cambio de comportamiento observable.
- [ ] No queda lógica SSRF duplicada en el servicio (grep).

**Subtareas**
- [ ] Escribir tests de caracterización
- [ ] Extraer y reutilizar
- [ ] Borrar el código antiguo

**Notas**: Localizar el punto con `grep -n importFromUrl app/Services/MediaUploadService.php`. Clase: cambio de comportamiento.

### T-05 — Audio desde URL pública en `manage_studio_audio`

- **Descripción**: Acción `import_url` que descarga con `SafeRemoteFetcher`, valida contenido/duración/codec con `StudioAudioProbe` y registra el audio privado de la marca, sin ticket HTTP.
- **Estado**: borrador
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 5h · real —
- **Tiempo IA (ejec.)**: est. 0.68h · real —
- **Supervisión**: est. 0.17h (≈25 % IA) · real —
- **Previsión IA**: 202k tok · ⚠️ verificar €
- **Dependencias**: T-04
- **Tipo**: backend
- **Archivos**: `app/Mcp/Tools/ManageStudioAudio.php`, `app/Services/Studio/StudioAudio.php`, `app/Services/Studio/StudioAudioFiles.php`, `app/Services/Studio/StudioAudioProbe.php`, `tests/Feature/Studio/StudioAudioImportUrlTest.php`
- **Cubre (tests)**: —
- **Verificación**: `php artisan test --compact tests/Feature/Studio/StudioAudioImportUrlTest.php` → todos en verde

**Criterios de aceptación**
- [ ] `import_url` con un MP3/WAV/M4A público crea el recurso de audio y devuelve su id y duración.
- [ ] URL privada, tipo no audio, códec o duración no admitidos y tamaño excedido → error accionable y sin fichero residual.
- [ ] Respeta cuotas y permisos de marca igual que el flujo de ticket.
- [ ] El flujo con ticket HTTP sigue siendo la vía del editor web (no se toca).

**Subtareas**
- [ ] Test RED con `Http::fake` y fixture de audio
- [ ] Implementar la acción
- [ ] Revisar limpieza ante fallo

**Notas**: Patrón de registro: `StudioAudio` (complete) y el sondeo de `StudioAudioProbe`.

### T-06 — Fuentes desde URL (TTF/OTF/WOFF/WOFF2) en `manage_studio_font`

- **Descripción**: Acción `import_url` que descarga con `SafeRemoteFetcher`, sondea con `scripts/studio/font_probe.py` mediante `StudioFonts::upload` (mismo camino que base64) y registra familia/peso. El binario no pasa por el modelo.
- **Estado**: borrador
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 5h · real —
- **Tiempo IA (ejec.)**: est. 0.68h · real —
- **Supervisión**: est. 0.17h (≈25 % IA) · real —
- **Previsión IA**: 202k tok · ⚠️ verificar €
- **Dependencias**: T-04
- **Tipo**: backend
- **Archivos**: `app/Mcp/Tools/ManageStudioFont.php`, `app/Services/Studio/StudioFonts.php`, `scripts/studio/font_probe.py`, `tests/Feature/Studio/StudioFontImportUrlTest.php`
- **Cubre (tests)**: —
- **Verificación**: `php artisan test --compact tests/Feature/Studio/StudioFontImportUrlTest.php` → todos en verde

**Criterios de aceptación**
- [ ] Una URL de jsDelivr/@fontsource con WOFF2 válido crea la fuente y devuelve `font_id`, familia y peso.
- [ ] Un fichero que no es fuente o falla el sondeo → error sin registro residual.
- [ ] Acepta `family` y `weight` opcionales; si faltan se leen del sondeo.
- [ ] Los caminos base64 y URL comparten una sola función de registro (sin duplicar).

**Subtareas**
- [ ] Test RED con `Http::fake` y fuente de prueba de `tests/Fixtures`
- [ ] Implementar acción compartiendo `StudioFonts::upload`
- [ ] Cubrir WOFF/WOFF2/OTF/TTF

**Notas**: Ya hubo corrupción por base64 copiado por el modelo (fuente 1 archivada): esta vía lo evita.

### T-07 — Documentar y probar en producción las subidas por URL

- **Descripción**: Descripciones de herramienta, instrucciones del servidor y guía; prueba real: importar una fuente @fontsource y un audio desde URL en la marca 1.
- **Estado**: borrador
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.1h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: T-05, T-06
- **Tipo**: docs
- **Archivos**: `docs/guias/estudio-api-mcp.md`, `app/Mcp/Servers/SchedulerServer.php`, `app/Mcp/Tools/ManageStudioAudio.php`, `app/Mcp/Tools/ManageStudioFont.php`
- **Cubre (tests)**: —
- **Verificación**: `grep -n "import_url" docs/guias/estudio-api-mcp.md app/Mcp/Tools/ManageStudioAudio.php app/Mcp/Tools/ManageStudioFont.php` → coincidencias en los tres ficheros

**Criterios de aceptación**
- [ ] La guía recoge formatos admitidos, límites y errores.
- [ ] Producción: fuente y audio importados por URL y usados en un diseño de prueba cuyo id se comunica al usuario.

**Subtareas**
- [ ] Actualizar documentación
- [ ] Prueba en producción

**Notas**: Sustituye la advertencia de base64 de la guía por la vía de URL.

## Fase 3 — Pesos tipográficos 100-900 (brecha 4)

**Estado**: borrador · **Estimado**: 14h · **Real**: — · **Tokens est.**: 567k

### T-08 — Esquema de documento: `fontWeight` numérico en PHP y JS

- **Descripción**: Admitir `fontWeight` 100-900 (múltiplos de 100); `normal`/`bold` se normalizan a 400/700 y se borra el modelo de solo dos valores. Validadores PHP y JS comparten la misma regla.
- **Estado**: borrador
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.1h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Services/Studio/StudioDocument.php`, `resources/js/Studio/document.js`, `tests/Feature/Studio/StudioDocumentWeightTest.php`, `tests/frontend/studio-document-weight.test.mjs`
- **Cubre (tests)**: —
- **Verificación**: `php artisan test --compact tests/Feature/Studio/StudioDocumentWeightTest.php && npm run test:unit` → todos en verde

**Criterios de aceptación**
- [ ] `fontWeight` acepta 100…900; valores fuera de rango o no múltiplos de 100 se rechazan con mensaje claro.
- [ ] `normal` y `bold` se normalizan a 400 y 700 y se actualizan usos, fixtures y documentos existentes sin rama de compatibilidad.
- [ ] Paridad PHP/JS comprobada con el mismo conjunto de casos.

**Subtareas**
- [ ] Tests RED en PHP y Node
- [ ] Cambiar validadores
- [ ] Actualizar usos y fixtures (y migración de datos si hay `bold` persistido)

**Notas**: Localizar con `grep -n fontWeight app/Services/Studio/StudioDocument.php resources/js/Studio/document.js`.

### T-09 — Resolución familia + peso → `font_id` en canvas y render

- **Descripción**: El texto elige la fuente de marca cuya familia y peso coinciden (peso más cercano si no hay exacto, regla documentada); Fabric y el render (`scripts/studio/render.mjs`) cargan el fichero correcto.
- **Estado**: borrador
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 5h · real —
- **Tiempo IA (ejec.)**: est. 0.68h · real —
- **Supervisión**: est. 0.17h (≈25 % IA) · real —
- **Previsión IA**: 202k tok · ⚠️ verificar €
- **Dependencias**: T-08
- **Tipo**: fullstack
- **Archivos**: `resources/js/Studio/fonts.js`, `resources/js/Studio/canvas.js`, `scripts/studio/render.mjs`, `app/Services/Studio/StudioRenderResources.php`, `tests/frontend/studio-font-weights.test.mjs`, `tests/Feature/Studio/StudioRenderWeightTest.php`
- **Cubre (tests)**: —
- **Verificación**: `npm run test:unit && php artisan test --compact tests/Feature/Studio/StudioRenderWeightTest.php` → todos en verde

**Criterios de aceptación**
- [ ] Dos fuentes de la misma familia con pesos 300 y 800 se renderizan con el fichero correspondiente en canvas y export.
- [ ] Sin coincidencia exacta se aplica la regla del peso más cercano de CSS, documentada.
- [ ] Los recursos de render incluyen todos los pesos usados por el documento, no solo el primero.

**Subtareas**
- [ ] Tests RED de resolución
- [ ] Canvas (Fabric)
- [ ] Render y recursos

**Notas**: Patrón: `resources/js/Studio/fonts.js` y `StudioRenderResources`.

### T-10 — Selector de peso en el inspector y en MCP

- **Descripción**: El inspector ofrece los pesos disponibles de la familia elegida; `create_design`/`update_design` y `manage_brand_kit` documentan `fontWeight` numérico y su relación con `font_id`.
- **Estado**: borrador
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 4h · real —
- **Tiempo IA (ejec.)**: est. 0.54h · real —
- **Supervisión**: est. 0.14h (≈25 % IA) · real —
- **Previsión IA**: 162k tok · ⚠️ verificar €
- **Dependencias**: T-09
- **Tipo**: fullstack
- **Archivos**: `resources/js/Studio/inspector/`, `app/Mcp/Tools/CreateDesign.php`, `app/Mcp/Tools/UpdateDesign.php`, `tests/frontend/studio-inspector-weight.test.mjs`
- **Cubre (tests)**: —
- **Verificación**: `npm run test:unit && npm run lint && npm run format:check` → sin errores

**Criterios de aceptación**
- [ ] El selector lista solo pesos existentes de la familia y por defecto el 400.
- [ ] Las descripciones de herramientas mencionan pesos 100-900.

**Subtareas**
- [ ] Test RED del selector
- [ ] Implementar
- [ ] Actualizar descripciones

**Notas**: Localizar el inspector con `grep -rn fontWeight resources/js/Studio`.

### T-11 — Documentar y probar en producción los pesos

- **Descripción**: Guía actualizada; en producción, un diseño de aipocalipsis con una familia en dos pesos (p. ej. 300 y 800) previsualizado con `preview_design`.
- **Estado**: borrador
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 2h · real —
- **Tiempo IA (ejec.)**: est. 0.27h · real —
- **Supervisión**: est. 0.07h (≈25 % IA) · real —
- **Previsión IA**: 81k tok · ⚠️ verificar €
- **Dependencias**: T-10, T-03
- **Tipo**: docs
- **Archivos**: `docs/guias/estudio-api-mcp.md`
- **Cubre (tests)**: —
- **Verificación**: `grep -n "fontWeight" docs/guias/estudio-api-mcp.md` → ≥ 1 coincidencia con pesos numéricos

**Criterios de aceptación**
- [ ] Producción: diseño de prueba con dos pesos visibles, id comunicado al usuario.

**Subtareas**
- [ ] Actualizar guía
- [ ] Prueba en producción

**Notas**: Depende de T-03 para verificar visualmente.

## Fase 4 — Presets de formato por red (brecha 5)

**Estado**: borrador · **Estimado**: 8h · **Real**: — · **Tokens est.**: 324k

### T-12 — Fuente única de presets compartida web ↔ MCP

- **Descripción**: Mover la lista de `resources/js/Studio/format-presets.js` a una definición única (JSON) leída por JS y PHP; se borra la copia antigua. Incluye feed 1080×1350, story/reel 1080×1920, cuadrado 1080×1080 y carrusel.
- **Estado**: borrador
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.1h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: fullstack
- **Archivos**: `resources/js/Studio/format-presets.js`, `config/studio_presets.json`, `app/Services/Studio/StudioPresets.php`, `tests/Feature/Studio/StudioPresetsTest.php`, `tests/frontend/studio-format-presets.test.mjs`
- **Cubre (tests)**: —
- **Verificación**: `php artisan test --compact tests/Feature/Studio/StudioPresetsTest.php && npm run test:unit` → todos en verde

**Criterios de aceptación**
- [ ] PHP y JS leen el mismo fichero; un test comprueba que devuelven idénticas claves y medidas.
- [ ] No quedan listas duplicadas (grep de las medidas).

**Subtareas**
- [ ] Test RED de paridad
- [ ] Extraer a fichero único
- [ ] Actualizar el editor web

**Notas**: Ubicación del JSON a confirmar en el RED (el bundler web debe poder importarlo).

### T-13 — Parámetro `preset` en `create_design`

- **Descripción**: `create_design` acepta `preset` (clave del catálogo) como alternativa a ancho y alto; ambos a la vez o ninguno → error. El esquema expone las claves válidas.
- **Estado**: borrador
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.1h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: T-12
- **Tipo**: backend
- **Archivos**: `app/Mcp/Tools/CreateDesign.php`, `app/Services/Studio/StudioPresets.php`, `tests/Feature/Studio/StudioApiMcpTest.php`
- **Cubre (tests)**: —
- **Verificación**: `php artisan test --compact tests/Feature/Studio/StudioApiMcpTest.php` → todos en verde

**Criterios de aceptación**
- [ ] `preset: "feed"` crea un diseño 1080×1350.
- [ ] Preset desconocido → error que lista las claves válidas.
- [ ] El esquema de la herramienta expone las claves como enum generado desde el catálogo.

**Subtareas**
- [ ] Test RED
- [ ] Implementar
- [ ] Revisar el esquema

**Notas**: Patrón: esquema de `CreateDesign`.

### T-14 — Documentar y probar en producción los presets

- **Descripción**: Guía y descripción; prueba real creando una pieza `reel` 1080×1920 por preset.
- **Estado**: borrador
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 2h · real —
- **Tiempo IA (ejec.)**: est. 0.27h · real —
- **Supervisión**: est. 0.07h (≈25 % IA) · real —
- **Previsión IA**: 81k tok · ⚠️ verificar €
- **Dependencias**: T-13
- **Tipo**: docs
- **Archivos**: `docs/guias/estudio-api-mcp.md`, `app/Mcp/Tools/CreateDesign.php`
- **Cubre (tests)**: —
- **Verificación**: `grep -n "preset" docs/guias/estudio-api-mcp.md` → ≥ 1 coincidencia

**Criterios de aceptación**
- [ ] Producción: diseño creado por preset con id comunicado al usuario.

**Subtareas**
- [ ] Actualizar guía
- [ ] Prueba en producción

**Notas**: —

## Fase 5 — Dirección de entrada en animaciones slide (brecha 6)

**Estado**: borrador · **Estimado**: 5h · **Real**: — · **Tokens est.**: 202k

### T-15 — Corregir la semántica de `slide_*` en la fase `in`

- **Descripción**: En `resources/js/Studio/object-animation.js` la entrada `slide_up` viene de abajo (como Canva) y la salida `slide_up` se va hacia arriba; igual para las otras direcciones. Editor y render comparten el módulo; se actualizan tests y ejemplos, sin opción de compatibilidad.
- **Estado**: borrador
- **Clase**: cambio de comportamiento (caracterización en verde antes de tocar)
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.1h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: frontend
- **Archivos**: `resources/js/Studio/object-animation.js`, `resources/js/Studio/animation-scene.js`, `tests/frontend/studio-object-animation.test.mjs`, `tests/frontend/studio-object-animation-flows.test.mjs`
- **Cubre (tests)**: —
- **Verificación**: `npm run test:unit` → todos en verde, con el caso invertido observado en rojo antes del cambio

**Criterios de aceptación**
- [ ] Con `slide_up` en `in` la posición inicial está por debajo de la final y avanza hacia arriba; `out` se aleja hacia arriba.
- [ ] Igual para `slide_down`, `slide_left` y `slide_right`.
- [ ] Editor y render producen la misma trayectoria (test de escena compartida).

**Subtareas**
- [ ] Test RED de las cuatro direcciones y fases
- [ ] Corregir el módulo
- [ ] Actualizar tests que fijaban el comportamiento antiguo

**Notas**: Clase: cambio de comportamiento. Patrón: `resources/js/Studio/object-animation.js`.

### T-16 — Etiquetas del editor y prueba en producción

- **Descripción**: Revisar `ObjectAnimationFields.vue` para que las etiquetas describan el movimiento real, documentar y volver a exportar un MP4 de prueba.
- **Estado**: borrador
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 2h · real —
- **Tiempo IA (ejec.)**: est. 0.27h · real —
- **Supervisión**: est. 0.07h (≈25 % IA) · real —
- **Previsión IA**: 81k tok · ⚠️ verificar €
- **Dependencias**: T-15, T-03
- **Tipo**: docs
- **Archivos**: `resources/js/Studio/components/ObjectAnimationFields.vue`, `docs/guias/estudio-api-mcp.md`
- **Cubre (tests)**: —
- **Verificación**: `npm run lint && npm run format:check && npm run typecheck` → sin errores

**Criterios de aceptación**
- [ ] Las etiquetas y la guía describen la dirección de entrada y salida sin ambigüedad.
- [ ] Producción: export MP4 con `slide_up` donde el texto entra desde abajo; id comunicado al usuario.

**Subtareas**
- [ ] Ajustar etiquetas
- [ ] Documentar
- [ ] Exportar y comprobar con `preview_design`

**Notas**: Localizar el componente con `Glob **/ObjectAnimationFields.vue`.

## Fase 6 — Lienzo: perspectiva, máscaras de trazado y grupos (brecha 3)

**Estado**: borrador · **Estimado**: 18h · **Real**: — · **Tokens est.**: 729k

### T-17 — Semántica de coordenadas de hijos de grupo

- **Descripción**: Reproducir con test el caso (grupo x=80, hijos x=0 dibujado centrado) y decidir en el RED: documentar la semántica actual o corregirla para que los hijos sean relativos a la esquina superior izquierda del grupo. Aplicar en PHP, Fabric y render, sin compatibilidad.
- **Estado**: borrador
- **Clase**: cambio de comportamiento (caracterización en verde antes de tocar)
- **Tiempo humano**: est. 4h · real —
- **Tiempo IA (ejec.)**: est. 0.54h · real —
- **Supervisión**: est. 0.14h (≈25 % IA) · real —
- **Previsión IA**: 162k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: fullstack
- **Archivos**: `resources/js/Studio/canvas.js`, `resources/js/Studio/document.js`, `scripts/studio/render.mjs`, `app/Services/Studio/StudioDocument.php`, `tests/frontend/studio-group-coordinates.test.mjs`
- **Cubre (tests)**: —
- **Verificación**: `npm run test:unit` → todos en verde

**Criterios de aceptación**
- [ ] Un grupo en x=80 con un hijo en x=0 se dibuja con el hijo en x=80 en editor y export.
- [ ] Una sola semántica documentada; editor y render coinciden.
- [ ] Los diseños existentes con grupos se revisan y, si cambia su posición, se migran.

**Subtareas**
- [ ] Test RED reproduciendo el export 10
- [ ] Corregir o documentar
- [ ] Revisar diseños existentes

**Notas**: Referencia: diseño 6, export 10. Clase: cambio de comportamiento.

### T-18 — Máscaras con trazado y formas arbitrarias

- **Descripción**: Ampliar `mask.type` con `path` (trazado SVG) y formas básicas (las que defina el RED) validadas en PHP y JS, con recorte en Fabric y en el render.
- **Estado**: borrador
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.2h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: fullstack
- **Archivos**: `app/Services/Studio/StudioDocument.php`, `resources/js/Studio/document.js`, `resources/js/Studio/canvas.js`, `scripts/studio/render.mjs`, `tests/Feature/Studio/StudioMaskPathTest.php`, `tests/frontend/studio-mask-path.test.mjs`
- **Cubre (tests)**: —
- **Verificación**: `php artisan test --compact tests/Feature/Studio/StudioMaskPathTest.php && npm run test:unit` → todos en verde

**Criterios de aceptación**
- [ ] `mask: {type: "path", d: "..."}` recorta imagen y elemento en canvas y export.
- [ ] Trazados inválidos o excesivamente largos se rechazan con límite documentado.
- [ ] Paridad de validación PHP/JS.

**Subtareas**
- [ ] Tests RED
- [ ] Validadores
- [ ] Canvas y render

**Notas**: Patrón: máscaras actuales `ellipse`/`rounded_rect` en `document.js`.

### T-19 — Transformación de perspectiva

- **Descripción**: Añadir perspectiva (definir parametrización en el RED) a imagen y texto, validada en PHP/JS y aplicada en canvas y render. Si Fabric no la soporta, usar matriz de transformación documentada.
- **Estado**: borrador
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.2h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: T-17
- **Tipo**: fullstack
- **Archivos**: `app/Services/Studio/StudioDocument.php`, `resources/js/Studio/document.js`, `resources/js/Studio/canvas.js`, `scripts/studio/render.mjs`, `tests/frontend/studio-perspective.test.mjs`, `tests/Feature/Studio/StudioPerspectiveTest.php`
- **Cubre (tests)**: —
- **Verificación**: `php artisan test --compact tests/Feature/Studio/StudioPerspectiveTest.php && npm run test:unit` → todos en verde

**Criterios de aceptación**
- [ ] Un elemento con perspectiva se ve igual en editor y export (comparación de píxeles con tolerancia).
- [ ] Valores fuera de rango se rechazan con mensaje claro.
- [ ] `skewX/skewY` siguen funcionando sin regresión.

**Subtareas**
- [ ] Spike de técnica acotado (≤ 1h) y decisión
- [ ] Tests RED
- [ ] Implementación

**Notas**: Mayor riesgo técnico de la iniciativa; está al final a propósito.

### T-20 — Documentar y probar en producción el lienzo

- **Descripción**: Guía con grupos, máscaras y perspectiva; prueba real con una pieza de cada una.
- **Estado**: borrador
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 2h · real —
- **Tiempo IA (ejec.)**: est. 0.27h · real —
- **Supervisión**: est. 0.07h (≈25 % IA) · real —
- **Previsión IA**: 81k tok · ⚠️ verificar €
- **Dependencias**: T-17, T-18, T-19
- **Tipo**: docs
- **Archivos**: `docs/guias/estudio-api-mcp.md`, `docs/guias/estudio-creativo.md`
- **Cubre (tests)**: —
- **Verificación**: `grep -n "perspectiva\|mask" docs/guias/estudio-api-mcp.md` → coincidencias

**Criterios de aceptación**
- [ ] Producción: diseño de prueba con grupo, máscara de trazado y perspectiva; id comunicado al usuario.

**Subtareas**
- [ ] Actualizar guías
- [ ] Prueba en producción

**Notas**: —

## Fase 7 — Cierre transversal

**Estado**: borrador · **Estimado**: 5h · **Real**: — · **Tokens est.**: 202k

### T-21 — Consolidar descripciones MCP y guía completa

- **Descripción**: Revisar descripciones de herramientas e instrucciones del servidor para que no queden afirmaciones desfasadas (base64 de fuentes, solo `normal|bold`, ancho/alto obligatorios) y comprobar el tope de `defaultPaginationLength`.
- **Estado**: borrador
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.1h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: T-20
- **Tipo**: docs
- **Archivos**: `docs/guias/estudio-api-mcp.md`, `app/Mcp/Servers/SchedulerServer.php`, `tests/Feature/Mcp/McpNewToolsTest.php`
- **Cubre (tests)**: —
- **Verificación**: `php artisan test --compact tests/Feature/Mcp` → todos en verde

**Criterios de aceptación**
- [ ] Ninguna descripción contradice el comportamiento nuevo (grep de `base64` y `normal|bold`).
- [ ] `tools/list` devuelve todas las herramientas siguiendo `nextCursor`.

**Subtareas**
- [ ] Revisión de textos
- [ ] Test de listado completo

**Notas**: —

### T-22 — Puertas de calidad y verificación final en producción

- **Descripción**: Ejecutar Pint, Pest, `npm run format:check`, eslint, tests de Node (sin y con navegador) y typecheck; recorrido final en producción con aipocalipsis (tarjeta 1080×1350, cartel, carrusel, portada de Reel 1080×1920 y pieza animada) hecho solo por MCP.
- **Estado**: borrador
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 2h · real —
- **Tiempo IA (ejec.)**: est. 0.27h · real —
- **Supervisión**: est. 0.07h (≈25 % IA) · real —
- **Previsión IA**: 81k tok · ⚠️ verificar €
- **Dependencias**: T-21
- **Tipo**: qa
- **Archivos**: `tests/`, `docs/roadmap/2026-12-03-studio-canva-parity/tasks.md`
- **Cubre (tests)**: —
- **Verificación**: `vendor/bin/pint --test && php artisan test --compact && npm run format:check && npm run lint && npm run test:unit && npm run test:browser && npm run typecheck` → todo en verde

**Criterios de aceptación**
- [ ] Toda la CI local en verde.
- [ ] Lista de ids de diseños de prueba en producción entregada al usuario, uno por punto de cierre.

**Subtareas**
- [ ] Ejecutar puertas
- [ ] Recorrido de producción
- [ ] Cerrar el ledger

**Notas**: El despliegue y la prueba real siguen el flujo habitual.
