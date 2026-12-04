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
| **Estado** | completada |
| **Fecha** | 2026-12-03 |
| **Plan** | [`improvement-plan.md`](./improvement-plan.md) |
| **Spec** | [`spec.md`](./spec.md) |

> **⚠️ Ledger canónico de progreso.** Este fichero es la **fuente única de verdad** del avance del plan. **Cualquier** implementador —el agente `implementer`, el chat principal, o un orquestador SDD externo— **debe** marcar aquí cada tarea (checkbox + estado) al completarla y actualizar el resumen. Los ledgers propios de otras herramientas son **espejo**, no fuente.

> Las horas son **base** (sin el +20 % de contingencia). Orden por valor: vista previa, subidas por URL, pesos, presets, animación, lienzo y cierre. Tokens a ≈ 40,5k por hora base; horas IA = tokens / 300.000 (no calibrado).

> **Restricciones para todas las tareas:** código limpio, sin alias, shims ni compatibilidad hacia atrás (se borra lo viejo y se actualizan los usos); editor web y MCP comparten validadores y componentes; TDD con test rojo observado antes del código; la CI incluye Pint, Pest, `npm run format:check`, eslint, tests de Node sin y con navegador y typecheck; cada punto cierra con un diseño de prueba en producción cuyo id se comunica al usuario.

## Resumen de progreso

| Fase | Completadas | Total | Progreso | H. humanas (est) | H. IA (est) | Tokens (est) |
|------|------------|-------|----------|------------------|-------------|--------------|
| Fase 1 — Vista previa por MCP (brecha 2) | 3 | 3 | 100% | 9h | 1.22h | 364k |
| Fase 2 — Importación de audio y fuentes desde URL (brecha 1) | 4 | 4 | 100% | 17h | 2.29h | 688k |
| Fase 3 — Pesos tipográficos 100-900 (brecha 4) | 4 | 4 | 100% | 14h | 1.89h | 567k |
| Fase 4 — Presets de formato por red (brecha 5) | 3 | 3 | 100% | 8h | 1.08h | 324k |
| Fase 5 — Dirección de entrada en animaciones slide (brecha 6) | 2 | 2 | 100% | 5h | 0.68h | 202k |
| Fase 8 — Plantillas de sistema de calidad (ampliación) | 4 | 4 | 100% | 22h | 2.98h | 890k |
| Fase 6 — Lienzo: perspectiva, máscaras de trazado y grupos (brecha 3) | 4 | 4 | 100% | 18h | 2.43h | 729k |
| Fase 7 — Cierre transversal | 2 | 2 | 100% | 5h | 0.68h | 202k |
| **TOTAL** | **26** | **26** | **100%** | **98h** | **13.24h** | **3968k** |

## Fase 1 — Vista previa por MCP (brecha 2)

**Estado**: completada · **Estimado**: 9h · **Real**: — · **Tokens est.**: 364k

**Verificación local tras la revisión (2026-12-03)**. `php vendor/bin/pint` y luego `php vendor/bin/pest tests/Feature/Studio tests/Feature/Mcp`, en serie, terminaron con código 0. Pest registró 1233 pruebas aprobadas, 9 omitidas y 12 802 aserciones. Los casos con FFmpeg real verificaron el PNG de 8200 × 8000 y el fotograma visible de MP4 y GIF. `node --check scripts/studio/render.mjs` pasó. La prueba directa de Chromium quedó bloqueada por `spawn EPERM` en el entorno local.

### T-01 — Servicio de vista previa acotada y herramienta `preview_design`

- **Descripción**: Herramienta MCP que devuelve una página de un diseño (revisión actual o indicada) como `Response::image` en JPEG. Encola el render con `RenderStudioPreview` en `studio` y espera hasta 25 s por el resultado.
- **Estado**: completado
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
- **Estado**: completado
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
- **Estado**: completado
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
- [x] Producción: desde Claude se previsualiza un diseño real y el id del diseño de prueba se comunica al usuario.

**Subtareas**
- [x] Actualizar guía, instrucciones y changelogs
- [x] Desplegar y probar por MCP en producción (el despliegue sigue el flujo habitual)

**Notas**. TDD n/a para los cambios de documentación. Producción (2026-12-03, deploy 17157188): preview_design por MCP devolvió la página 1 del diseño 4 (640 px) y del diseño 6 (768 px) y el fotograma at_ms=1500 de la exportación 8 (MP4); IDs comunicados al usuario.

## Fase 2 — Importación de audio y fuentes desde URL (brecha 1)

**Estado**: completada · **Estimado**: 17h · **Real**: — · **Tokens est.**: 688k

**Verificación PHP (2026-12-03)**. Pint pasó con `--dirty` y `--dirty --test`. Studio y MCP registraron 1256 pruebas aprobadas, 9 omitidas y 13 078 aserciones. La regresión de media, incluido el cliente cURL real, registró 308 pruebas aprobadas y 1466 aserciones.

**Verificación Python (2026-12-03)**. Los 2 casos de `test_font_probe.py` pasaron con el runtime de Estudio. El comando de CI de `unittest discover` encontró `WinError 5` en los temporales de Windows. Al repetir la suite con los temporales bajo `C:/Users/daycr/AppData/Local/Temp`, pasaron 19 casos, se omitieron 9 y falló el test existente del supervisor audiovisual de Windows. La sonda devolvió un límite de memoria de 0 en vez de 3 GiB.

**Correcciones de revisión (2026-12-03)**. Audio y fuentes comparten dos slots atómicos de `import_url` por usuario. El límite devuelve un 429 antes de hacer HTTP. La descarga síncrona usa un plazo de 30 s que se comparte entre redirecciones. La cola de media conserva su presupuesto por pasada y usa la fórmula de `SafeRemoteFetcher::passSeconds()`. Los temporales de descarga y de salida del sondeo tipográfico se crean con prefijo completo, UUID y apertura exclusiva. El test de fuentes comprueba las rutas de entrada y salida que recibió el sondeo. Los fallos de limpieza se reportan y la importación conserva su error original. `fetch()` devuelve ruta, nombre, MIME y tamaño. Audio rechaza `mime` y `size` en `import_url`. Las instrucciones MCP vuelven a enumerar las operaciones y referencias de fuentes privadas, incluida la importación por URL.

**Control de regresión de limpieza**. En Windows, al omitir el borrado se detectaron los seis archivos residuales de descarga fallida, la salida del sondeo y la entrada descargada de una fuente. Se restauraron los tres `unlink`. Las pruebas focalizadas registraron 77 aprobadas y 585 aserciones.

**Verificación tras las correcciones**. En serie, `php vendor/bin/pint --dirty --test` pasó y `php vendor/bin/pest tests/Feature/Studio tests/Feature/Mcp tests/Feature/Media tests/Feature/Ui/MediaImportUiTest.php --compact` registró 1561 pruebas aprobadas, 9 omitidas y 14 501 aserciones. La rotación de `MediaProbeSecurityTest.php` con FFmpeg real pasó también de forma aislada, con 7 aserciones.

### T-04 — Extraer el cliente de descarga segura de `MediaUploadService::importFromUrl`

- **Descripción**: Mover la descarga con protecciones SSRF (resolución, IP privadas, redirecciones, tope de tamaño y tiempo) a un colaborador reutilizable `SafeRemoteFetcher`; la importación de media lo usa. Se borra el código duplicado, sin shims.
- **Estado**: completado
- **Clase**: refactor (caracterización en verde antes y después)
- **Tiempo humano**: est. 4h · real —
- **Tiempo IA (ejec.)**: est. 0.54h · real —
- **Supervisión**: est. 0.14h (≈25 % IA) · real —
- **Previsión IA**: 162k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: refactor
- **Archivos**: `app/Services/MediaUploadService.php`, `app/Services/SafeRemoteFetcher.php`, fuentes de `app/Services/Media/`, `app/Services/Canva/CanvaSource.php`, `app/Jobs/ImportRemoteMedia.php`, pruebas de `tests/Feature/Media/`.
- **Cubre (tests)**: `MediaImportCharacterizationTest.php`, `SafeRemoteFetcherTest.php` y regresión de las importaciones web, MCP y por cola.
- **Verificación**: `php vendor/bin/pest tests/Feature/Media tests/Feature/Ui/MediaImportUiTest.php tests/Feature/Mcp/Tools/McpImportMediaTest.php --compact` → 308 pruebas aprobadas.

**Criterios de aceptación**
- [x] Caracterización en verde de la importación de media actual antes de mover código.
- [x] El fetcher rechaza IP privadas/loopback, esquemas no http(s), redirecciones a destinos privados y descargas por encima del tope.
- [x] `MediaUploadService::importFromUrl` delega en el fetcher sin cambio de comportamiento observable.
- [x] No queda lógica SSRF duplicada en el servicio (grep).

**Subtareas**
- [x] Escribir tests de caracterización
- [x] Extraer y reutilizar
- [x] Borrar el código antiguo

**Notas**. TDD n/a por refactor. La caracterización inicial pasó con 6 pruebas y 22 aserciones antes de mover el código. Después del cambio, los 19 casos de caracterización y del fetcher pasaron. El transporte conserva la reanudación por rangos y la validación por salto. La búsqueda de DNS, rangos y fijación de IP en `MediaUploadService.php` no encontró coincidencias.

- RED: `SafeRemoteFetcherTest.php` falló al resolver el nuevo servicio antes de extraerlo · 2026-12-03.
- RED: `SafeRemoteFetcherTest.php` devolvió `headers`, no encontró el temporal por el prefijo truncado de Windows y continuó con HTTP pese a agotar el plazo durante la resolución · 2026-12-03.

### T-05 — Audio desde URL pública en `manage_studio_audio`

- **Descripción**: Acción `import_url` que descarga con `SafeRemoteFetcher`, valida contenido/duración/codec con `StudioAudioProbe` y registra el audio privado de la marca, sin ticket HTTP.
- **Estado**: completado
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 5h · real —
- **Tiempo IA (ejec.)**: est. 0.68h · real —
- **Supervisión**: est. 0.17h (≈25 % IA) · real —
- **Previsión IA**: 202k tok · ⚠️ verificar €
- **Dependencias**: T-04
- **Tipo**: backend
- **Archivos**: `app/Mcp/Tools/ManageStudioAudio.php`, `app/Services/Studio/StudioAudio.php`, `app/Services/Studio/StudioAudioFiles.php`, `app/Services/Studio/StudioAudioProbe.php`, `tests/Feature/Studio/StudioAudioImportUrlTest.php`, `tests/Support/StudioAudioR2.php`, `tests/Fixtures/audio/`.
- **Cubre (tests)**: `StudioAudioImportUrlTest.php`, con sondeo real, limpieza y un doble del protocolo R2.
- **Verificación**: `php vendor/bin/pest tests/Feature/Studio tests/Feature/Mcp`. Incluye los 13 casos de `StudioAudioImportUrlTest.php` y la regresión del flujo de ticket.

**Criterios de aceptación**
- [x] `import_url` con un MP3/WAV/M4A público crea el recurso de audio y devuelve su id y duración.
- [x] URL privada, tipo no audio, códec o duración no admitidos y tamaño excedido → error accionable y sin fichero residual.
- [x] Respeta cuotas y permisos de marca igual que el flujo de ticket.
- [x] El flujo con ticket HTTP sigue siendo la vía del editor web (no se toca).

**Subtareas**
- [x] Test RED con `Http::fake` y fixture de audio
- [x] Implementar la acción
- [x] Revisar limpieza ante fallo

**Notas**. URL y ticket comparten el alta de marca, los límites y la finalización con FFprobe. El importador escribe en R2 mediante un PUT con timeout y sin multipart. Los casos con R2 verifican publicación privada y limpieza tras un error de escritura.

- RED: `StudioAudioImportUrlTest.php` rechazó el parámetro `url` antes de existir la acción · 2026-12-03.
- RED: El caso de R2 comprobó que la escritura inicial no fijaba timeout ni reintentos por petición · 2026-12-03.
- RED: El caso AAC en un contenedor MP4 genérico se rechazó antes de llegar al sondeo · 2026-12-03.
- RED: `StudioAudioImportUrlTest.php` inició HTTP con los dos slots ocupados, configuró un timeout de 74,99 s, admitió metadatos de subida y sustituyó el error de guardado por el de limpieza · 2026-12-03.

### T-06 — Fuentes desde URL (TTF/OTF/WOFF/WOFF2) en `manage_studio_font`

- **Descripción**: Acción `import_url` que descarga con `SafeRemoteFetcher` y usa el mismo registro y sondeo de `StudioFonts` que la subida base64. Devuelve la familia y el peso. El binario no pasa por el modelo.
- **Estado**: completado
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 5h · real —
- **Tiempo IA (ejec.)**: est. 0.68h · real —
- **Supervisión**: est. 0.17h (≈25 % IA) · real —
- **Previsión IA**: 202k tok · ⚠️ verificar €
- **Dependencias**: T-04
- **Tipo**: backend
- **Archivos**: `app/Mcp/Tools/ManageStudioFont.php`, `app/Services/Studio/StudioFonts.php`, `tests/Feature/Studio/StudioFontImportUrlTest.php`, `tests/Fixtures/fonts/StudioFixture.otf`, `tests/Fixtures/fonts/StudioFixture.woff`.
- **Cubre (tests)**: `StudioFontImportUrlTest.php`, con TTF/OTF/WOFF/WOFF2, metadatos, paridad con base64 y limpieza.
- **Verificación**: `php vendor/bin/pest tests/Feature/Studio tests/Feature/Mcp`. Incluye los 10 casos de `StudioFontImportUrlTest.php` con el sondeo Python real.

**Criterios de aceptación**
- [x] Una URL de jsDelivr/@fontsource con WOFF2 válido crea la fuente y devuelve `font_id`, familia y peso.
- [x] Un fichero que no es fuente o falla el sondeo → error sin registro residual.
- [x] Acepta `family` y `weight` opcionales; si faltan se leen del sondeo.
- [x] Los caminos base64 y URL comparten una sola función de registro (sin duplicar).

**Subtareas**
- [x] Test RED con `Http::fake` y fuente de prueba de `tests/Fixtures`
- [x] Implementar acción compartiendo el registro de `StudioFonts`
- [x] Cubrir WOFF/WOFF2/OTF/TTF

**Notas**. El sondeo Python existente normaliza los cuatro formatos. Los casos MCP lo ejecutan con fuentes de prueba locales. El mismo registro atiende URL, web y base64, y la respuesta incluye `font.id` para usar como `font_id`.

- RED: `StudioFontImportUrlTest.php` recibió «El valor seleccionado en action no es válido» y la exigencia de `font_id` antes de existir la acción · 2026-12-03.
- RED: `StudioFontImportUrlTest.php` inició HTTP con los dos slots ocupados y configuró un timeout de 74,99 s · 2026-12-03.
- RED: `StudioFontsTest.php` observó un nombre de salida `stu*.tmp` en el sondeo y el error de limpieza sustituyó al de guardado · 2026-12-03.

### T-07 — Documentar y probar en producción las subidas por URL

- **Descripción**: Descripciones de herramienta, instrucciones del servidor y guía; prueba real: importar una fuente @fontsource y un audio desde URL en la marca 1.
- **Estado**: completado
- **Clase**: documentación y prueba de aceptación en producción
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.1h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: T-05, T-06
- **Tipo**: docs
- **Archivos**: `docs/guias/estudio-api-mcp.md`, `app/Mcp/Servers/SchedulerServer.php`, `app/Mcp/Tools/ManageStudioAudio.php`, `app/Mcp/Tools/ManageStudioFont.php`, `CHANGELOG.es.md`, `CHANGELOG.md`
- **Cubre (tests)**: comprobación de la guía, el catálogo existente y los changelogs.
- **Verificación**: `rg -l 'import_url' docs/guias/estudio-api-mcp.md app/Mcp/Servers/SchedulerServer.php app/Mcp/Tools/ManageStudioAudio.php app/Mcp/Tools/ManageStudioFont.php CHANGELOG.es.md CHANGELOG.md` → coincidencias en los seis archivos.

**Criterios de aceptación**
- [x] La guía recoge formatos admitidos, límites y errores.
- [x] Producción: fuente y audio importados por URL y usados en un diseño de prueba cuyo id se comunica al usuario.

**Subtareas**
- [x] Actualizar documentación, instrucciones de MCP y changelogs
- [x] Prueba en producción

**Notas**. TDD n/a para documentación.

Producción (2026-12-03, deploy a701791d): manage_studio_font import_url creó la fuente 4 (Orbitron 400, @fontsource vía jsDelivr) y manage_studio_audio import_url el audio 69 (MP3 6,2 s, Wikimedia, dominio público); diseño de prueba 7 (reel con ambos), preview_design correcto y export 11 MP4 con h264 + aac de 5 s.

## Fase 3 — Pesos tipográficos 100-900 (brecha 4)

**Estado**: completada · **Estimado**: 14h · **Real**: — · **Tokens est.**: 567k

**Correcciones de revisión (2026-12-03).** El inspector conserva el peso al cambiar de familia del sistema y parte del peso actual para buscar la cara de marca más cercana. El selector de peso de gráficos y subtítulos vuelve a resolver por familia. Fabric registra la cara con su peso real y solicita el peso superior cuando procede, también en el render estático y AV. Las plantillas y la aplicación del kit conservan la familia y el peso del texto. El historial registra los usos implícitos y protege también los archivos incorporados después de guardar. La versión del catálogo invalida las vistas previas y miniaturas de la marca. PHP y JS comparten el fixture de resolución. El test de navegador usa dos WOFF2 estáticos, comprueba los píxeles y vuelve a la ruta de exportación de producción.

**Verificación de la revisión.** Pint, Prettier, typecheck y ESLint pasaron. Pest Studio/Mcp dio 1281 aprobados y 9 omitidos. El runner de Node encontró `EPERM` al abrir subprocesos. La ejecución por archivo dio 925 aprobados, incluidos los 126 unitarios de los archivos modificados, y 31 fallos en pruebas que requieren lanzar subprocesos. La aplicación y los dos renderers se recompilaron con la API de Vite, carga nativa y `preserveSymlinks`. Tanto la suite de navegador como el arranque directo de Chromium quedaron bloqueados con `spawn EPERM`. La comprobación de píxeles y la aceptación en producción de T-11 siguen pendientes.

### T-08 — Esquema de documento: `fontWeight` numérico en PHP y JS

- **Descripción**: Admitir `fontWeight` 100-900 (múltiplos de 100); `normal`/`bold` se normalizan a 400/700 y se borra el modelo de solo dos valores. Validadores PHP y JS comparten la misma regla.
- **Estado**: completado
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.1h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: backend
- **Archivos**: `app/Services/Studio/StudioDocument.php`, `resources/js/Studio/document.js`, `resources/js/Studio/font-weights.js`, `database/migrations/2026_12_03_180000_normalize_studio_font_weights.php`, validadores de gráficos y subtítulos, plantillas y fixtures.
- **Cubre (tests)**: `StudioDocumentWeightTest.php`, `studio-document-weight.test.mjs`, `StudioChartSpecTest.php` y `studio-chart-spec.test.mjs`.
- **Verificación**: Pest comprueba los nueve pesos, los rechazos, la conversión de diseños y revisiones, las huellas AV y la caducidad de miniaturas. Node comprueba los mismos valores, los defaults y los estilos de gráfico y subtítulos.

**Criterios de aceptación**
- [x] `fontWeight` acepta 100…900 y rechaza valores fuera de rango o ajenos a los múltiplos de 100.
- [x] La migración convierte `normal` y `bold` en 400 y 700. Las plantillas del sistema y los fixtures activos ya usan pesos numéricos.
- [x] Paridad PHP/JS comprobada con el mismo conjunto de casos.

**Subtareas**
- [x] Tests RED en PHP y Node
- [x] Cambiar validadores
- [x] Actualizar usos y fixtures y migrar datos

- RED: `StudioDocumentWeightTest.php` y `studio-document-weight.test.mjs` rechazaron 100 y los subtítulos rechazaron 800 · 2026-12-03.
- RED: `studio-chart-spec.test.mjs` devolvió `normal` en vez de 400. `studio-advanced-document.test.mjs` serializó 800 como `bold` · 2026-12-03.
- RED: `StudioDocumentWeightTest.php` observó cadenas en diseños y revisiones y una miniatura histórica que seguía vigente · 2026-12-03.
- RED: `StudioDocumentWeightTest.php` encontró pesos numéricos tras `down()`, un error JSON sin tabla ni ID y exportaciones AV cacheadas que seguían activas · 2026-12-03.
- Revisión: el rollback convierte los pesos menores de 600 a `normal` y los demás a `bold`, con pérdida de los pesos intermedios. Ambas direcciones recalculan las huellas y retiran los checkpoints AV antiguos para que el reintento planifique de nuevo.

### T-09 — Resolución familia + peso → `font_id` en canvas y render

- **Descripción**: El texto elige la fuente de marca cuya familia y peso coinciden (peso más cercano si no hay exacto, regla documentada); Fabric y el render (`scripts/studio/render.mjs`) cargan el fichero correcto.
- **Estado**: completado
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 5h · real —
- **Tiempo IA (ejec.)**: est. 0.68h · real —
- **Supervisión**: est. 0.17h (≈25 % IA) · real —
- **Previsión IA**: 202k tok · ⚠️ verificar €
- **Dependencias**: T-08
- **Tipo**: fullstack
- **Archivos**: `resources/js/Studio/{fonts,canvas,previews}.js`, `app/Services/Studio/{StudioFonts,StudioEditor,StudioSharedFiles,StudioRenderResources,StudioAvProcess}.php`, `scripts/studio/render-av.mjs`. `render.mjs` usa el mismo adaptador de Fabric a través del bundle del renderer.
- **Cubre (tests)**: `studio-font-weights.test.mjs`, `StudioRenderWeightTest.php`, `StudioFontImportUrlTest.php`, `studio-advanced-rendering.test.mjs` y `studio-renderer.browser.test.mjs`.
- **Verificación**: Pest verifica los recursos de ambos pesos, el aislamiento de marca, el catálogo del editor y el listado MCP. Node verifica la selección exacta, el desempate y `font_id`. Los dos casos Chromium quedan escritos. Su ejecución local se bloqueó con `spawn EPERM`.

**Criterios de aceptación**
- [x] Canvas y export reciben el archivo correspondiente para los pesos 300 y 800 de una misma familia. Validación visual con Chromium pendiente.
- [x] Sin peso exacto, se elige el más cercano por distancia absoluta y, en empate, el más pesado. Regla documentada.
- [x] Los recursos de render incluyen todos los pesos seleccionados por el documento.

**Subtareas**
- [x] Tests RED de resolución
- [x] Canvas (Fabric)
- [x] Render, miniaturas, vista previa y recursos

- RED: `studio-font-weights.test.mjs` obtuvo solo el ID explícito. `StudioRenderWeightTest.php` omitió los pesos seleccionados por familia y no encontró un peso fuera de la primera página del catálogo. Los metadatos AV también omitían los pesos implícitos · 2026-12-03.
- RED: `studio-font-weights.test.mjs` emitió 400 para un texto que pedía 700. Las pruebas PHP y JS del kit y las plantillas conservaron el ID del archivo regular. `StudioFontsTest.php` encontró ausente el uso implícito y permitió con 204 eliminar un peso añadido después. `StudioPreviewMcpTest.php` reutilizó un render cacheado y `StudioThumbnailsTest.php` mantuvo vigente la URL de la miniatura tras agregar una fuente · 2026-12-03.

### T-10 — Selector de peso en el inspector y en MCP

- **Descripción**: El inspector ofrece los pesos disponibles de la familia elegida; `create_design`/`update_design` y `manage_brand_kit` documentan `fontWeight` numérico y su relación con `font_id`.
- **Estado**: completado
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 4h · real —
- **Tiempo IA (ejec.)**: est. 0.54h · real —
- **Supervisión**: est. 0.14h (≈25 % IA) · real —
- **Previsión IA**: 162k tok · ⚠️ verificar €
- **Dependencias**: T-09
- **Tipo**: fullstack
- **Archivos**: `resources/js/Components/Studio/Inspector.vue`, `app/Mcp/Tools/{CreateDesign,UpdateDesign,ManageBrandKit,ManageStudioFont}.php`, `app/Mcp/Servers/SchedulerServer.php`
- **Cubre (tests)**: `studio-inspector-weight.test.mjs` y el recorrido paginado de `StudioApiMcpTest.php`.
- **Verificación**: los dos casos de Node comprueban opciones, default y cambio de peso. Pest comprueba las cuatro descripciones, las instrucciones y el número de herramientas.

**Criterios de aceptación**
- [x] El selector muestra los pesos de la familia privada y los nueve del sistema. Empieza en 400 o en el peso disponible más cercano.
- [x] Las descripciones de herramientas mencionan pesos 100-900 y la precedencia de `font_id`.

**Subtareas**
- [x] Test RED del selector
- [x] Implementar
- [x] Actualizar descripciones

- RED: `studio-inspector-weight.test.mjs` convirtió `family:Atlas` en `:Atlas` y carecía de opciones de peso. `StudioApiMcpTest.php` encontró una descripción sin `fontWeight` · 2026-12-03.
- RED: `studio-inspector-weight.test.mjs` cambió 700 a 400 (Georgia) y a 300 (Atlas). `studio-captions-panel.test.mjs` y `studio-charts-dialog.test.mjs` mantuvieron el archivo 400 al seleccionar 800 · 2026-12-03.

### T-11 — Documentar y probar en producción los pesos

- **Descripción**: Guía actualizada; en producción, un diseño de aipocalipsis con una familia en dos pesos (p. ej. 300 y 800) previsualizado con `preview_design`.
- **Estado**: completada
- **Clase**: documentación y prueba de aceptación en producción
- **Tiempo humano**: est. 2h · real —
- **Tiempo IA (ejec.)**: est. 0.27h · real —
- **Supervisión**: est. 0.07h (≈25 % IA) · real —
- **Previsión IA**: 81k tok · ⚠️ verificar €
- **Dependencias**: T-10, T-03
- **Tipo**: docs
- **Archivos**: `docs/guias/estudio-api-mcp.md`, `docs/roadmap/2026-11-03-creative-social-suite/document-contract.md`, `docs/api/openapi.yaml`, `CHANGELOG.es.md`, `CHANGELOG.md`
- **Cubre (tests)**: contrato, ejemplos MCP y notas sin publicar en ambos idiomas.
- **Verificación**: `rg -n 'fontWeight' docs/guias/estudio-api-mcp.md` localiza los ejemplos numéricos y la regla de selección. El usuario realiza la prueba en producción.

**Criterios de aceptación**
- [x] La guía y el contrato documentan pesos numéricos, resolución de familia y prioridad de `font_id`.
- [x] Producción: diseño de prueba con dos pesos visibles, id comunicado al usuario.

- Producción (2026-12-03, deploy e8071474): fuentes 7 (Space Grotesk 300) y 8 (700) importadas por URL; el diseño 8 usa 300, 700 y 900 sin `font_id` y `preview_design` muestra los tres pesos (900 con el fichero 700 y negrita sintética).

**Subtareas**
- [x] Actualizar guía
- [x] Prueba en producción

**Notas**. TDD n/a para documentación. Pendiente el ID de la prueba de aipocalipsis en producción.

**Verificación local de la fase (2026-12-03)**

| Comando | Resultado |
|---|---|
| `php vendor/bin/pint --dirty --test` | Correcto. Los tres archivos PHP nuevos también pasan Pint dirigido. |
| `php vendor/bin/pest tests/Feature/Studio tests/Feature/Mcp --compact` | 1272 pasaron, 9 omitidos, 13 214 aserciones. |
| `npm run test:unit` | El runner no pudo crear los subprocesos de test (`spawn EPERM`). Lanzamiento directo por archivo con `--experimental-test-isolation=none`: 913 pasaron y 31 quedaron bloqueados al intentar lanzar otros procesos. Pasaron los tests nuevos de pesos. |
| `npm run format:check` | Correcto. Se aplicó `npx prettier --write` a los tres `.vue` modificados. |
| `npx eslint` sobre los archivos modificados `.vue`, `.js` y `.mjs` | Correcto. El repo no tiene configuración ESLint para los fixtures `.ts` de Playwright. |
| `npm run typecheck` | Correcto. |
| Chromium en los dos tests nuevos | Bloqueado con `spawn EPERM`. Los casos quedan en `studio-advanced-rendering.test.mjs` y `studio-renderer.browser.test.mjs`. |

## Fase 4 — Presets de formato por red (brecha 5)

**Estado**: completada · **Estimado**: 8h · **Real**: — · **Tokens est.**: 324k

### T-12 — Fuente única de presets compartida web ↔ MCP

- **Descripción**: Mover la lista de `resources/js/Studio/format-presets.js` a una definición única (JSON) leída por JS y PHP; se borra la copia antigua. Incluye feed 1080×1350, story/reel 1080×1920, cuadrado 1080×1080 y carrusel.
- **Estado**: completado
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.1h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: fullstack
- **Archivos**: `resources/js/Studio/format-presets.json`, `app/Services/Studio/StudioPresets.php`, `resources/js/Components/Studio/FormatPresetSelect.vue`, páginas y diálogos de Studio, catálogo de plantillas.
- **Cubre (tests)**: `StudioPresetsTest.php` compara el catálogo PHP con el importado por Node. `studio-format-presets.test.mjs`, `studio-common-controls.test.mjs` y `studio-templates.test.mjs` comprueban tamaños, márgenes, selector, lote y plantillas.
- **Verificación**: Node ejecutó en verde los casos de catálogo, selector y plantillas. El diálogo de lote conserva los tres tamaños seleccionados por defecto y permite elegir un formato por tamaño.

**Criterios de aceptación**
- [x] PHP y JS leen el mismo fichero. Pest comprueba la igualdad de las claves, medidas, etiquetas y márgenes.
- [x] El catálogo de Studio tiene una fuente de datos. Se eliminó `format-presets.js` y las plantillas consultan los tamaños por clave.
- [x] Nuevo diseño y redimensionado usan el mismo selector y conservan la opción de editar las dimensiones.

**Subtareas**
- [x] Test RED de paridad
- [x] Extraer a fichero único
- [x] Actualizar el editor web

- RED: `StudioPresetsTest.php` y `studio-format-presets.test.mjs` detectaron que faltaba el JSON compartido. Node también comprobó que los dos formularios carecían del selector común y que `event-live` no exponía la zona segura · 2026-12-03.
- RED: `studio-common-controls.test.mjs` detectó que se perdían los formatos por defecto del lote al sustituir las claves, que se podían seleccionar tamaños duplicados y que variantes dejaba elegir un decimotercer formato · 2026-12-03.

### T-13 — Parámetro `preset` en `create_design`

- **Descripción**: `create_design` acepta `preset` como alternativa a `document.width` y `document.height`. Las dimensiones explícitas deben coincidir con el preset. Sin preset, se requieren las dos dimensiones.
- **Estado**: completado
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.1h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: T-12
- **Tipo**: backend
- **Archivos**: `app/Mcp/Tools/CreateDesign.php`, `app/Mcp/Tools/StudioPayload.php`, `app/Services/Studio/StudioPresets.php`, `tests/Feature/Studio/StudioApiMcpTest.php`.
- **Cubre (tests)**: creación por preset, dimensiones coincidentes, parciales, contradictorias y ausentes, errores por clave no válida y descubrimiento de las opciones en `tools/list`.
- **Verificación**: Pest comprueba la creación con revisión 1, el tamaño resuelto, la conservación de páginas y la publicación de las claves y sus tamaños.

**Criterios de aceptación**
- [x] `preset: "instagram_feed"` crea un diseño de 1080 × 1350.
- [x] Un preset desconocido devuelve un error con las claves válidas.
- [x] El esquema expone un enum generado desde el catálogo y la descripción incluye el tamaño de cada clave.
- [x] Se aceptan dimensiones explícitas coincidentes y se rechazan los conflictos. Sin preset se exigen ambas dimensiones.

**Subtareas**
- [x] Test RED
- [x] Implementar
- [x] Revisar el esquema

- RED: `StudioApiMcpTest.php` devolvió error en `document.width` al omitir dimensiones con preset, aceptó claves desconocidas y tamaños contradictorios y detectó que el esquema carecía de `preset` · 2026-12-03.

### T-14 — Documentar y probar en producción los presets

- **Descripción**: Guía, descripción e instrucciones MCP. La prueba en producción consiste en crear una pieza de 1080 × 1920 con `instagram_reel`.
- **Estado**: completada
- **Clase**: documentación y prueba de aceptación en producción
- **Tiempo humano**: est. 2h · real —
- **Tiempo IA (ejec.)**: est. 0.27h · real —
- **Supervisión**: est. 0.07h (≈25 % IA) · real —
- **Previsión IA**: 81k tok · ⚠️ verificar €
- **Dependencias**: T-13
- **Tipo**: docs
- **Archivos**: `docs/guias/estudio-api-mcp.md`, `app/Mcp/Tools/CreateDesign.php`, `app/Mcp/Servers/SchedulerServer.php`, `CHANGELOG.es.md`, `CHANGELOG.md`.
- **Cubre (tests)**: `StudioApiMcpTest.php` verifica la descripción de la herramienta y las instrucciones de `initialize`.
- **Verificación**: la guía recoge 16 claves y tamaños, con los cuatro márgenes en píxeles y una petición de ejemplo para Reel.

**Criterios de aceptación**
- [x] Guía, descripciones MCP, instrucciones del servidor y notas de cambios actualizadas.
- [x] Producción: diseño creado por preset con id comunicado al usuario.

- Producción (2026-12-03, deploy d519eecc): `create_design` con `preset: instagram_reel` y sin dimensiones creó el diseño 9 a 1080×1920.

**Subtareas**
- [x] Actualizar guía
- [x] Prueba en producción

- RED: `StudioApiMcpTest.php` detectó que `initialize` no explicaba cómo elegir `preset` o las dimensiones del documento · 2026-12-03.
- TDD n/a para la prosa de la guía y los changelogs. El usuario realiza la prueba en producción.

## Fase 5 — Dirección de entrada en animaciones slide (brecha 6)

**Estado**: completada · **Estimado**: 5h · **Real**: — · **Tokens est.**: 202k

### T-15 — Corregir la semántica de `slide_*` en la fase `in`

- **Descripción**: En `resources/js/Studio/object-animation.js` la entrada `slide_up` viene de abajo (como Canva) y la salida `slide_up` se va hacia arriba; igual para las otras direcciones. Editor y render comparten el módulo; se actualizan tests y ejemplos, sin opción de compatibilidad.
- **Estado**: completado
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.1h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: frontend
- **Archivos**: `resources/js/Studio/object-animation.js`, `resources/js/Studio/templates-social.js`, `tests/frontend/studio-object-animation.test.mjs`, `tests/frontend/studio-object-animation-flows.test.mjs`, `tests/frontend/studio-templates.test.mjs`.
- **Cubre (tests)**: cuatro direcciones al inicio, mitad y final de cada fase, trayectoria del editor y del render offline, y entradas de plantillas de eventos y lanzamientos.
- **Verificación**: Node ejecutó en verde las ocho combinaciones de dirección y fase. El test de escena compartida comparó cinco instantes del editor y del render offline.

**Criterios de aceptación**
- [x] Con `slide_up`, la entrada parte desde abajo y sube. La salida se aleja hacia arriba.
- [x] `slide_down`, `slide_left` y `slide_right` también se mueven en la dirección indicada en ambas fases.
- [x] Editor y render offline producen la misma trayectoria en el test de escena compartida.

**Subtareas**
- [x] Test RED de las cuatro direcciones y fases
- [x] Corregir el módulo
- [x] Actualizar tests que fijaban el comportamiento antiguo

- RED: `studio-object-animation.test.mjs` observó que las cuatro entradas arrancaban en el lado contrario al esperado. En `slide_up`, el desplazamiento inicial era −0,25 y se esperaba +0,25. Las cuatro salidas ya pasaban · 2026-12-03.
- RED: `studio-object-animation-flows.test.mjs` observó `top = -25` al inicio de la escena, frente a los 65 px esperados. `studio-templates.test.mjs` detectó que las claves antiguas cambiarían el origen de las entradas de las plantillas · 2026-12-03.

### T-16 — Etiquetas del editor y prueba en producción

- **Descripción**: Revisar `ObjectAnimationFields.vue` para que las etiquetas describan el movimiento real, documentar y volver a exportar un MP4 de prueba.
- **Estado**: completada
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 2h · real —
- **Tiempo IA (ejec.)**: est. 0.27h · real —
- **Supervisión**: est. 0.07h (≈25 % IA) · real —
- **Previsión IA**: 81k tok · ⚠️ verificar €
- **Dependencias**: T-15, T-03
- **Tipo**: docs
- **Archivos**: `resources/js/Components/Studio/ObjectAnimationFields.vue`, `docs/guias/estudio-api-mcp.md`, `CHANGELOG.es.md`, `CHANGELOG.md`.
- **Cubre (tests)**: `studio-common-controls.test.mjs` monta el componente y comprueba las ocho etiquetas de entrada y salida.
- **Verificación**: Node ejecutó en verde el test de etiquetas. La guía incluye un ejemplo v2 y una comprobación por fotogramas del MP4.

**Criterios de aceptación**
- [x] Las etiquetas y la guía describen la dirección de entrada y salida sin ambigüedad.
- [x] Producción: export MP4 con `slide_up` donde el texto entra desde abajo; id comunicado al usuario.

- Producción (2026-12-03, deploy d519eecc): export 12 (MP4 del diseño 9): `preview_design` a 0,4 s muestra el texto por debajo de la guía y a 2 s centrado en ella.

**Subtareas**
- [x] Ajustar etiquetas
- [x] Documentar
- [x] Exportar y comprobar con `preview_design`

- RED: `studio-common-controls.test.mjs` encontró «Deslizar desde/hacia arriba» en la entrada donde debía mostrar «Deslizar hacia arriba (entra desde abajo)» · 2026-12-03.
- TDD n/a para la prosa de la guía y los changelogs. El usuario realiza la exportación MP4 en producción.

**Verificación local de las fases 4 y 5 (2026-12-03)**

| Comando | Resultado |
|---|---|
| `php vendor/bin/pint --dirty --test` | Correcto. Los dos PHP nuevos también pasan Pint dirigido. |
| `php vendor/bin/pest tests/Feature/Studio tests/Feature/Mcp --compact` | 1294 pasaron, 9 omitidos, 13 561 aserciones. Incluye la paridad PHP/Node y el recuento MCP de 65 herramientas. |
| `npm run test:unit` | El runner recibió `spawn EPERM`. Con `--experimental-test-isolation=none` y un proceso de Node por fichero, pasaron 941 pruebas, incluidos todos los casos modificados. Los otros 31 casos dependen de lanzar subprocesos. |
| `npm run build` | Vite recibió `spawn EPERM` en `net use` al empaquetar su configuración. `node node_modules/vite/bin/vite.js build --configLoader native` compiló la app y `node scripts/studio/build.mjs` generó ambos renderers. |
| `npm run test:browser` | Ejecutado después de compilar ambos renderers. El sandbox impidió iniciar los 13 archivos de test con `spawn EPERM`. El intento directo de `chromium.launch` devolvió el mismo error. |
| `npm run format:check` | Correcto. |
| `npm run typecheck` | Correcto, incluidos los tres E2E actualizados. |
| `npx eslint --max-warnings 0` | Correcto sobre los `.vue`, `.js` y `.mjs` modificados. |

## Fase 8 — Plantillas de sistema de calidad (ampliación del usuario, se ejecuta tras la Fase 5)

**Estado**: completada · **Estimado**: 22h · **Real**: — · **Tokens est.**: 890k

> Pedido por el usuario el 2026-12-03 («buenas plantillas y de calidad»). Dirección de arte en [`templates-art-direction.md`](./templates-art-direction.md). No se copian plantillas ni recursos de Canva: el conector de Canva no da acceso a su biblioteca y su licencia no permite redistribuirlas.

### T-23 — Biblioteca tipográfica del Estudio (OFL) idéntica en editor y render

- **Descripción**: Empaquetar las familias OFL de la dirección de arte desde paquetes `@fontsource`/`@fontsource-variable` y cargarlas desde los mismos ficheros en el editor (FontFace), el render estático, el AV, las miniaturas y `preview_design`. El selector de familias muestra la biblioteca y las fuentes de la marca. Georgia, Verdana, Trebuchet MS y Times New Roman salen del selector y una migración las sustituye en los documentos por su equivalente (serif → Lora, sans → Inter).
- **Estado**: completada
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.2h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: T-08, T-09
- **Tipo**: fullstack
- **Archivos**: `resources/js/Studio/font-library.json`, módulos de fuentes y selectores del Estudio, render estático y AV, `StudioFontLibrary.php`, `StudioTypographyMigration.php`, migración `2026_12_03_180200_replace_studio_legacy_font_families.php`, herramientas y guía MCP.
- **Cubre (tests)**: `studio-font-library.test.mjs`, `studio-font-library.browser.test.mjs`, `StudioFontLibraryTest.php` y pruebas existentes de pesos y selectores.
- **Verificación**: Vite emitió 21 WOFF2 latinos idénticos byte a byte a los instalados y compiló los dos renderers. Pest verificó la validación sin subidas, la migración recursiva de diseños y revisiones, las huellas AV y el rollback. Chromium devolvió `spawn EPERM` antes de comparar glifos y verificar el SVG.

**Criterios de aceptación**
- [x] Las familias de la biblioteca están disponibles en todas las marcas sin subirlas, con sus pesos reales.
- [x] El render del servidor no depende de fuentes instaladas en el sistema para esas familias.
- [x] Ningún documento guardado conserva Georgia, Verdana, Trebuchet MS ni Times New Roman tras la migración.
- [x] MCP documenta las familias disponibles.

**Subtareas**
- [x] Ejecutar el test de navegador que compara los glifos con Arial y verifica los bytes WOFF2 embebidos en SVG.
- [x] Empaquetar y servir la biblioteca
- [x] Selector y migración

- RED: `studio-font-library.test.mjs` detectó que faltaba el catálogo, obtuvo la familia del sistema `Inter` y registró cero caras al solicitar los dos estilos · 2026-12-03.
- RED: `StudioFontLibraryTest.php` detectó que MCP omitía los rangos y que faltaba la migración de familias · 2026-12-03.
- Los selectores agrupan las familias por categoría y por marca. Una cara privada activa de la misma familia tiene prioridad. El render estático, el AV, las miniaturas y la vista previa sirven únicamente los WOFF2 de la lista del catálogo. Las plantillas actuales usan Arial como familia de sistema predeterminada.

### T-24 — Arnés de calidad de plantillas

- **Descripción**: Script de hoja de contactos con el render real y test automático por plantilla: se crea, valida y renderiza; ningún texto desborda su caja ni la zona segura del preset; contraste mínimo de cada texto sobre su fondo real con el kit por defecto y con un kit oscuro.
- **Estado**: completada
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 4h · real —
- **Tiempo IA (ejec.)**: est. 0.54h · real —
- **Supervisión**: est. 0.14h (≈25 % IA) · real —
- **Previsión IA**: 162k tok · ⚠️ verificar €
- **Dependencias**: T-12
- **Tipo**: testing
- **Archivos**: `scripts/studio/template-sheet.mjs`, `tests/frontend/studio-template-quality.browser.test.mjs`
- **Cubre (tests)**: `studio-template-sheet.test.mjs` y `studio-template-quality.browser.test.mjs`.
- **Verificación**: Node validó la selección por clave, todas las páginas y la aplicación del kit. Vite compiló el módulo de medición. La ejecución en Chromium quedó bloqueada con `spawn EPERM`.

**Criterios de aceptación**
- [x] El script genera una hoja de contactos de todo el catálogo.
- [x] El test falla si un texto desborda, invade la zona segura o no llega al contraste mínimo.

**Subtareas**
- [x] Script de hoja de contactos
- [x] Test de calidad

- RED: `studio-template-sheet.test.mjs` detectó que faltaba el generador de hojas de contactos · 2026-12-03.
- El script genera `template-sheet.png` desde el render real y admite `--key` y `--kit`. El test mide las cajas con Fabric y usa la máscara de los glifos para la zona segura y para comparar el PNG con el fondo efectivo. La lista de excepciones del catálogo actual se estimó con las cajas, la reserva Arial y la composición de colores. Queda por confirmarla en Chromium y generar el PNG.

**Verificación del orquestador (2026-12-03)**: `npm run build` y `npm run test:browser` en Chromium real: 68/68 tras renombrar en `studio-advanced-rendering.test.mjs` la familia privada de prueba (Space Grotesk pasó a ser de la biblioteca); `studio-font-library.browser.test.mjs` y `studio-template-quality.browser.test.mjs` en verde. Se restauró la migración de pesos ya ejecutada en producción a su versión desplegada (no se modifican migraciones ejecutadas).

**Verificación local de T-23 y T-24 (2026-12-03)**

| Comando | Resultado |
|---|---|
| `php vendor/bin/pint --dirty --test` | Correcto. Los nuevos archivos PHP también pasaron Pint dirigido. |
| `php vendor/bin/pest tests/Feature/Studio tests/Feature/Mcp --compact` | 1.296 aprobadas, 9 omitidas, 13.585 aserciones. |
| Node unitario por archivo | 108 archivos, 946 pruebas aprobadas y 31 fallos en pruebas que lanzan subprocesos. El diagnóstico directo devolvió `EPERM` con Node, npx, Python y FFmpeg. Los nuevos unitarios de biblioteca y hoja de contactos pasaron. |
| `npm run format:check` | Correcto. |
| `npm run typecheck` | Correcto. |
| `npx eslint` sobre el JavaScript, MJS y Vue tocados | Correcto. |
| Tests de navegador | Ambos se iniciaron por archivo y Chromium devolvió `spawn EPERM`. Quedan pendientes el SVG y los píxeles de la biblioteca, la hoja de contactos de 64 plantillas y 78 páginas y la comprobación de sus excepciones. |

### T-25 — Catálogo nuevo de plantillas de sistema

- **Descripción**: Sustituir el catálogo actual por las 12 familias de la dirección de arte en cuadrado, feed y story/reel (carrusel: 3 páginas en feed) y las plantillas de presentación y vídeo, con campos editables, ranuras de kit, zona segura y animación de entrada en stories y reels. Se borra el generador anterior sin compatibilidad.
- **Estado**: completada
- **Clase**: cambio de comportamiento (test RED escrito antes del código)
- **Tiempo humano**: est. 9h · real —
- **Tiempo IA (ejec.)**: est. 1.22h · real —
- **Supervisión**: est. 0.3h (≈25 % IA) · real —
- **Previsión IA**: 365k tok · ⚠️ verificar €
- **Dependencias**: T-23, T-24
- **Tipo**: frontend
- **Archivos**: `resources/js/Studio/templates.js`, `resources/js/Studio/template-catalog/`, `resources/js/Studio/templates.generated.json`, `scripts/studio/build-templates.mjs`, `app/Services/Studio/StudioTemplates.php`, `app/Mcp/Tools/CreateDesign.php` y [guía de MCP](../../guias/estudio-api-mcp.md#plantillas-de-sistema).
- **Cubre (tests)**: `studio-templates.test.mjs`, `studio-template-sheet.test.mjs`, `studio-template-quality.browser.test.mjs`, `studio-templates.spec.ts`, `StudioTemplatesCatalogTest.php` y `StudioApiMcpTest.php`.
- **Verificación**: Pint, Pest Studio/MCP, Node por archivo, Prettier, typecheck y ESLint. Quedan pendientes el arnés de Chromium y la revisión de la hoja de contactos por el usuario.
- **Changelog**: El Estudio reúne 40 plantillas en 12 familias editoriales con composiciones por formato, campos editables y entradas escalonadas en historias. `create_design` acepta una clave del catálogo y aplica el kit de marca.

**Criterios de aceptación**
- [x] Las 12 familias existen en los formatos indicados y pasan el arnés de calidad.
- [x] Cada plantilla declara sus campos editables y adopta el kit de la marca.
- [x] Stories y reels llevan entrada escalonada; feed es estático.
- [x] MCP crea diseños del catálogo con `create_design(template)` y mantiene las 65 herramientas.
- [x] La revisión visual de la hoja de contactos no deja defectos abiertos.

**Subtareas**
- [x] Tests RED del catálogo
- [x] Familias 1-6
- [x] Familias 7-12 y presentación/vídeo
- [x] Proyección del kit, catálogo compilado, integración MCP y documentación
- [x] Revisión visual e iteración

**Evidencia TDD · 2026-12-03**

- RED: `studio-templates.test.mjs` encontró 64 plantillas frente a las 40 esperadas. `aurora-launch` carecía del titular nombrado. La prueba de los dos kits falló porque `editorial-cuadrado` no existía y la de compilación devolvió «falta el catálogo compilado».
- RED: `StudioApiMcpTest.php` devolvió «El campo document es obligatorio» al crear por `template`. También aceptaba la combinación con `document` e ignoraba `template` en `tools/list`.
- GREEN: 6 unitarias dirigidas de catálogo y hoja de contactos y 9 pruebas PHP dirigidas. La validación PHP cubre los 40 documentos, 46 páginas y los dos kits.
- TDD n/a para la prosa de la guía y los changelogs.

**Verificación local · 2026-12-03**

| Comando | Resultado |
|---|---|
| `php vendor/bin/pint --dirty --test` | Correcto, incluidos los dos servicios nuevos en la comprobación dirigida. |
| `php vendor/bin/pest tests/Feature/Studio tests/Feature/Mcp --compact` | 1.300 aprobadas, 9 omitidas, 11.176 aserciones. |
| Node unitario por archivo | 108 archivos, 943 pruebas aprobadas y 31 fallos asociados al lanzamiento de subprocesos en ocho archivos. Los tests del catálogo y la selección de la hoja pasaron. |
| `npm run format:check` y `npm run typecheck` | Correctos. TypeScript incluye la cobertura E2E actualizada. |
| `npx eslint --max-warnings 0` | Correcto sobre JS, MJS y Vue tocados. El proyecto comprueba TS con typecheck. |
| Compilación | Catálogo y renderers correctos. Vite compiló la app en un directorio temporal con `--configLoader native`. El cargador predeterminado devuelve `spawn EPERM` al consultar unidades de red de Windows. |
| Playwright `--list` | Cuatro casos E2E enumerados con un worker y puerto explícito. Pendiente su ejecución con Chromium. |
| Métricas tipográficas con FreeType y fuentes empaquetadas | 242 cajas en 46 páginas, medidas con la familia original y en 13 escenarios de sustitución. El texto más ajustado ocupó el 88,5 % del ancho reservado. |
| Arnés y hoja de contactos | Chromium devolvió `spawn EPERM` antes de abrir la primera página. Quedan pendientes la prueba de píxeles y la revisión visual. |

**Iteración visual 1 · 2026-12-03**

- RED: `studio-templates.test.mjs` detectó 51 textos bajo el mínimo en historia y 14 en cuadrado y feed. También fallaron el alineado de cifra y unidad y la comprobación del tachado y el sello de oferta.
- GREEN: 10 pruebas Node de catálogo y hoja de contactos y 36 pruebas PHP de catálogo e integración. Prettier, ESLint y compilación del catálogo correctos.
- FreeType midió 251 cajas en 46 páginas con la tipografía original, los dos kits del arnés y 13 sustituciones individuales. La caja más ajustada ocupó el 89,9 % de su ancho. En las 14 páginas de historia, el mayor hueco geométrico estimado fue de 242 de 1330 px útiles.
- El módulo del arnés de calidad compiló en memoria. La prueba de píxeles y la nueva revisión de la hoja de contactos siguen pendientes.

**Iteración visual 2 · 2026-12-03**

- RED: `studio-templates.test.mjs` midió −84 px entre la caja de «La bici gana» y «68», encontró las comillas de `cita-historia` debajo del titular y detectó titulares sin espacio para dos líneas. En la prueba de pares, el solapamiento expresamente permitido todavía se notificaba.
- RED: `studio-templates.test.mjs` detectó cruces entre «Insignia VS» y «Opción A» en `versus-historia` y entre los dos precios en `oferta-historia`.
- GREEN: 15 pruebas Node de catálogo y hoja de contactos y 36 pruebas PHP de catálogo e integración. Prettier, ESLint, compilación de la aplicación y regeneración byte a byte del catálogo correctos.
- FreeType comprobó 251 capas de texto en las 46 páginas con cada uno de los dos kits y con las fuentes de origen. La separación estimada entre titular y cifra en `dato-historia` fue de 73,6 px en los tres casos.
- El arnés de líneas de Fabric compiló en memoria. Chromium devolvió `spawn EPERM` al arrancar. La comprobación de píxeles y la revisión visual siguen pendientes.

**Iteración 3 · Kit de marca · 2026-12-03**

- RED: `studio-template-palette.test.mjs`, `studio-templates.test.mjs`, `StudioTemplatesCatalogTest.php` y `StudioApiMcpTest.php` devolvieron `#ff2d9b` como papel de aipocalipsis en lugar de `#04060f`. La prueba de roles también obtuvo `#04060f` como tinta en lugar de `#ffffff`.
- GREEN: 23 pruebas Node de paleta, catálogo y hoja de contactos. Pest Studio/MCP terminó con 1.302 aprobadas, 9 omitidas y 11.272 aserciones. Prettier, ESLint, Pint y TypeScript correctos. El catálogo regenerado coincide byte a byte con su compilación.
- El arnés verificó los fondos de las 46 páginas con tres kits y con las paletas de origen. Se comprobaron 1.020 combinaciones de tinta y superficie declarada, con un mínimo de 4,70:1. La prueba de píxeles sigue pendiente. Playwright devolvió `spawn EPERM` y el arranque alternativo de Chromium falló al navegar con un error de acceso denegado en Mojo.

**Revisión visual del orquestador (2026-12-03)**: tres iteraciones sobre la hoja de contactos del render real. (1) Historias recompuestas a toda la altura útil con tamaños mínimos por rol; «68%» compacto; oferta con precio tachado y sello mayor. (2) Titular de «El dato» en historia sin pisar la cifra, comillas de «Cita» abriendo la frase y comprobación de solapamiento de textos en el arnés. (3) Kit aplicado por rol y no por posición: con la paleta de aipocalipsis las piezas salen con fondo #04060f, texto blanco y acentos #00ff88/#00d4ff (antes, fondo rosa #ff2d9b). Verificación local: Pint, Pest Studio + MCP (1302), node unit (991), navegador con Chromium (69, incluido el arnés con tres kits), Prettier, typecheck y eslint.

### T-26 — Plantillas de marca recreadas y prueba en producción

- **Descripción**: Recrear por MCP los dos diseños propios del usuario en Canva como plantillas de su marca: «LIBRE Instagram post» en aipocalipsis (marca 1) y «Tu historia - WHICH COLOR WINS?» en Marble party race (marca 2), y previsualizar en producción una plantilla de sistema por familia aplicada con el kit de aipocalipsis.
- **Estado**: completada
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.1h (≈25 % IA) · real —
- **Previsión IA**: 120k tok · ⚠️ verificar €
- **Dependencias**: T-25
- **Tipo**: docs
- **Archivos**: —
- **Cubre (tests)**: —
- **Verificación**: `preview_design` en producción de cada plantilla; ids comunicados al usuario

**Criterios de aceptación**
- [x] «LIBRE» existe como plantilla de aipocalipsis (marca 1) y «WHICH COLOR WINS?» como plantilla de Marble party race (marca 2), y ambas se previsualizan bien.
- [x] Una plantilla por familia se aplica con el kit de aipocalipsis y se previsualiza sin defectos.

**Subtareas**
- [x] Recrear las dos plantillas de marca
- [x] Prueba en producción

**Correcciones tras probar el catálogo con aipocalipsis (2026-12-03)**

- **Peso de una familia compartida.** Inter 400 en «Una señal en la noche.» y «Elige tu pausa ideal.» tomaba la cara privada Inter 700. PHP y JS eligen cara privada de peso exacto, biblioteca si cubre el peso y, por último, la privada más cercana. Un `font_id` explícito fija el archivo. La migración invalida las miniaturas y vistas previas cacheadas de las marcas con familias activas en común con la biblioteca.
- **Roles del kit.** `create_design(template)`, la creación en el editor y las miniaturas de plantillas aplican display y texto con las mismas reglas de disponibilidad y espacio. En `neon-feed`, Titular usa Orbitron 700 y Apoyo usa Inter 400 de la biblioteca. Las cifras condensadas conservan su fuente cuando el kit solo aporta tipografía de texto.
- **Bloque inferior de `dato-historia`.** Las cajas dejan 40 px después de la barra y 20 px entre textos. La llamada termina en y=1579. Se regeneró el catálogo publicado.
- RED: `StudioRenderWeightTest.php` registró la cara privada de Inter para peso 400 y `studio-font-weights.test.mjs` devolvió el ID 9 en vez de seleccionar la biblioteca · 2026-12-03.
- RED: `StudioApiMcpTest.php` y `studio-templates.test.mjs` obtuvieron Unbounded 700 para Titular en vez de Orbitron 700 · 2026-12-03.
- RED: `studio-templates.test.mjs` midió 9 px entre barra y Apoyo en vez de al menos 40 px · 2026-12-03.

**Verificación local en serie (2026-12-04).** Pint pasó. Pest Studio/MCP registró 1354 aprobadas, 9 omitidas y 11 472 aserciones. Node por archivo registró 1032 aprobadas de 1063 en 111 archivos. Los 31 fallos dependen de procesos hijos bloqueados por el sandbox. Prettier, typecheck y ESLint de los archivos tocados pasaron. `npm run build` regeneró el catálogo y se detuvo al cargar la configuración de Vite con `spawn EPERM`. El script de Studio compiló los bundles estático y AV antes de ejecutar Playwright, que se detuvo al lanzar Chromium con `spawn EPERM`. Queda pendiente la comprobación visual en navegador.

- Producción (2026-12-04, deploys 692815e6 y 7bdc5efe): plantillas de marca «LIBRE» (plantilla 14 en aipocalipsis, ejemplo 16) y «WHICH COLOR WINS?» (plantilla 17 en Marble party race, ejemplo 19), instanciadas con `manage_design instantiate`. Una plantilla de sistema por familia aplicada con el kit de aipocalipsis: diseños 21-32 (editorial, neón, cita, dato, lista, versus, antes/después, evento, oferta, reseña, carrusel educativo y suizo), revisados en hoja de contactos: fondo neutro oscuro, texto blanco, acentos #00ff88/#00d4ff, Orbitron en titulares de familias neutras y textos de apoyo sin negrita.

## Fase 6 — Lienzo: perspectiva, máscaras de trazado y grupos (brecha 3)

**Estado**: completada · **Estimado**: 18h · **Real**: — · **Tokens est.**: 729k

**Verificación local (2026-12-03)**. Pint `--dirty --test` pasó. Pest Studio/MCP registró 1339 pruebas aprobadas, 9 omitidas y 11 363 aserciones. Node, ejecutado por archivo, registró 1006 aprobadas de 1037 en 111 archivos. Los 31 fallos de ocho archivos dependen de procesos hijos bloqueados por el sandbox. Se comprobó `EPERM` al lanzar Node, PHP, Python y FFmpeg desde Node. Los casos unitarios nuevos y la regresión del lienzo de gráficos pasaron. También pasaron Prettier, `npm run typecheck`, ESLint de los archivos tocados y la compilación en memoria de los bundles estático y AV. `ledger-lint` devolvió las mismas 11 incoherencias preexistentes que en `HEAD`, fuera de la Fase 6.

**Aceptación visual verificada (2026-12-03)**: el orquestador reconstruyó los bundles y ejecutó `npm run test:browser` con Chromium real (73/73), que compara posiciones en editor, exportación estática y AV, recorte de formas y fotogramas y píxeles de la perspectiva. T-17 a T-19 completadas; T-20 sigue en progreso hasta la prueba en producción.

**Correcciones de la revisión (2026-12-03)**. La migración de grupos guarda un punto de control con la misma operación de persistencia que una edición. API y MCP devuelven 409 si reciben la revisión anterior, incluso si el contenido obsoleto incluye una máscara de línea. El historial y las huellas AV se actualizan en su sitio. El rollback registra otro punto de control al invertir las coordenadas. El procedimiento Hestia indica cómo revertir la migración antes del código. La migración tipográfica llama directamente al servicio común con `restartAll: true`. TDD n/a para el refactor tipográfico y la documentación. Las dos pruebas de tipografía pasaron antes y después del refactor.

**Verificación tras la revisión (2026-12-03)**. Pasaron en serie `pint --dirty --test` y Pest Studio, MCP y Database con 1352 pruebas aprobadas, 9 omitidas y 11 421 aserciones. Node por archivo registró 1019 pruebas aprobadas de 1050 en 111 archivos. Los 31 fallos de ocho archivos dependen del lanzamiento de procesos hijos, con `EPERM` confirmado al intentar lanzar Node, PHP, FFmpeg y `cmd.exe`. Pasaron los 106 casos dirigidos de geometría, corpus de validación, perspectiva, Inspector y regresiones de gráficos. Cerraron la serie `npm run format:check`, `npm run typecheck` y ESLint de los archivos tocados, todos con código 0.

### T-17 — Semántica de coordenadas de hijos de grupo

- **Descripción**: Medir el `x` y el `y` de cada hijo desde la esquina superior izquierda de su grupo inmediato en editor, render y serialización.
- **Estado**: completada
- **Clase**: cambio de comportamiento (caracterización en verde antes de tocar)
- **Tiempo humano**: est. 4h · real —
- **Tiempo IA (ejec.)**: est. 0.54h · real —
- **Supervisión**: est. 0.14h (≈25 % IA) · real —
- **Previsión IA**: 162k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: fullstack
- **Archivos**: `canvas.js`, los validadores `document.js` y `StudioDocument.php`, `2026_12_03_180300_rebase_studio_group_coordinates.php` y `StudioDocumentMigration.php`.
- **Cubre (tests)**: `studio-geometry.test.mjs`, `StudioGroupCoordinatesTest.php` y el caso de grupos anidados de `studio-advanced-rendering.test.mjs`.
- **Verificación**: cálculo con Fabric real y migración recursiva en SQLite. Pendiente comprobar posición de píxeles en editor, exportación estática y fotograma AV.

**Criterios de aceptación**
- [x] Un grupo en x=80 con un hijo en x=0 se dibuja con el hijo en x=80 en editor y export.
- [x] Una sola semántica documentada; editor y render coinciden.
- [x] Los diseños, plantillas guardadas y revisiones con grupos se migran conservando la posición.

**Subtareas**
- [x] Test RED reproduciendo la geometría del export 10.
- [x] Aplicar y documentar el origen en la esquina superior izquierda.
- [x] Escribir y probar la migración de ambas tablas y el recálculo de huellas AV.

**Notas**. Referencia de producción: diseño 6, export 10. Fabric mantiene sus coordenadas internas centradas. Al cargar se resta la mitad de la caja del grupo, incluido su grosor de marco. Al guardar se suma el mismo desplazamiento. La migración suma ese desplazamiento en cada nivel y reescribe los hashes de revisión y las huellas AV vinculadas. Invalida miniaturas afectadas y reinicia el trabajo AV afectado cuando ya había iniciado fases. Los dos bundles de servidor importan el mismo `canvas.js` que usa el editor.

- Caracterización verde: `studio-geometry.test.mjs` y `studio-advanced-document.test.mjs` pasaron sus 10 casos antes de cambiar Fabric. El grupo fijo conservó su plano centrado anterior.
- RED: `studio-geometry.test.mjs::a child at zero starts at the top-left` obtuvo el centro del hijo en `[140,70]` y esperaba `[90,40]` · 2026-12-03.
- RED: `StudioGroupCoordinatesTest.php` obtuvo `[32000,-5]` en la revisión histórica en vez de `[48000,25.5]` para el grupo del caso sin borde · 2026-12-03.
- RED: `studio-geometry.test.mjs::a Fabric group frame stroke` obtuvo `[92,42]` y esperaba `[90,40]` al incluir un grosor de 4 px · 2026-12-03.
- RED: `StudioGroupCoordinatesTest.php::group coordinate migration records a checkpoint` obtuvo revisión 2 y esperaba 3. `group coordinate migration rejects stale writes` obtuvo HTTP 200 en API y éxito en MCP · 2026-12-03.
- RED: `studio-geometry.test.mjs::updateSelection preserves child matrices` cambió la traslación X de 176.212 a 269.084 al editar el ancho y a 190.143 al editar `strokeWidth` · 2026-12-03.
- La comprobación de equivalencia lee los mismos documentos heredado y migrado que Pest y compara las matrices de cada hijo en Fabric. También se comprueba que ancho y grosor conservan la matriz del hijo al editar y reabrir un grupo con sesgo y volteo.

- Verificación del orquestador (2026-12-03): `npm run build` y `npm run test:browser` con Chromium real, 73/73 en verde (incluida la comparación de matrices de Fabric antes y después de la migración y los recortes y la perspectiva en el render).


### T-18 — Máscaras con trazado y formas arbitrarias

- **Descripción**: Ampliar `mask.type` con `path` (trazado SVG) y formas básicas (las que defina el RED) validadas en PHP y JS, con recorte en Fabric y en el render.
- **Estado**: completada
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.2h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: ninguna
- **Tipo**: fullstack
- **Archivos**: `StudioDocument.php`, `StudioMaskPath.php`, `document.js`, `mask-path.js`, `masks.js`, `canvas.js` e `Inspector.vue`.
- **Cubre (tests)**: casos compartidos en `studio-geometry-validation.json` ejecutados por `StudioGeometryValidationTest.php` y `studio-geometry-validation.test.mjs`. Píxeles de imagen, formas y vídeo en `studio-advanced-rendering.test.mjs` y `studio-timeline.browser.test.mjs`.
- **Verificación**: validadores y posición local del `clipPath` en Node. Pendiente ejecutar los casos de píxeles.

**Criterios de aceptación**
- [x] `mask: {type: "path", d: "..."}` recorta imagen y elemento en canvas y export.
- [x] Trazados inválidos o excesivamente largos se rechazan con límite documentado.
- [x] Paridad de validación de máscaras PHP/JS con el mismo corpus.

**Subtareas**
- [x] Tests RED.
- [x] Validadores.
- [x] Adaptador compartido y controles de máscara.

**Notas**. Se conservan `ellipse` y `rounded_rect`. El RED incorpora `path`, `star` (3–12 puntas, radio interior 0.2–0.9), `polygon` (3–12 lados) y `heart`. Se admiten en imágenes, vídeos y formas simples. `d` usa píxeles locales de la caja, admite hasta 20 000 caracteres y se dibuja como un `Path` de Fabric. Los fotogramas de vídeo invalidan la caché del recorte durante la reproducción y la búsqueda.

- Caracterización verde: `StudioFontsTest.php` aceptó la máscara elíptica y `studio-advanced-document.test.mjs` conservó el radio y la eliminación. El inspector conservó la selección y eliminación de las dos formas originales.
- RED: `StudioGeometryValidationTest.php` y `studio-geometry-validation.test.mjs` rechazaron la máscara de trazado en vídeo y los tres tipos de forma nuevos · 2026-12-03.
- RED: `studio-geometry-validation.test.mjs` obtuvo `clipPath` indefinido en lugar del centro local `[-19,-13]`. El arco SVG de radio cero omitió el segmento a `[20,4]` · 2026-12-03.
- RED: `studio-inspector-weight.test.mjs` emitió `radius` para trazado, estrella, polígono y corazón en lugar de sus parámetros · 2026-12-03.
- RED: el corpus compartido de `StudioGeometryValidationTest.php` y `studio-geometry-validation.test.mjs` aceptó máscaras de línea y operandos fuera de rango, y dio un error de longitud para `d` numérico. PHP rechazó `mask: {}` en `.mask` en lugar de `.mask.type` · 2026-12-03.
- RED: `StudioGroupCoordinatesTest.php::group coordinate migration removes line masks` encontró `mask` en la línea migrada · 2026-12-03.
- PHP y JS acotan los operandos del trazado y comparten la ruta de error para la máscara vacía y el mensaje de `d` no textual. El Inspector usa la misma lista de tipos que JS y la migración limpia las máscaras de línea de diseños y revisiones.

- Verificación del orquestador (2026-12-03): `npm run build` y `npm run test:browser` con Chromium real, 73/73 en verde (incluida la comparación de matrices de Fabric antes y después de la migración y los recortes y la perspectiva en el render).


### T-19 — Transformación de perspectiva

- **Descripción**: Añadir perspectiva (definir parametrización en el RED) a imagen y texto, validada en PHP/JS y aplicada en canvas y render. Si Fabric no la soporta, usar matriz de transformación documentada.
- **Estado**: completada
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 6h · real —
- **Tiempo IA (ejec.)**: est. 0.81h · real —
- **Supervisión**: est. 0.2h (≈25 % IA) · real —
- **Previsión IA**: 243k tok · ⚠️ verificar €
- **Dependencias**: T-17
- **Tipo**: fullstack
- **Archivos**: `StudioDocument.php`, `document.js`, `perspective.js`, `canvas.js`, `exports.js` e `Inspector.vue`.
- **Cubre (tests)**: `StudioGeometryValidationTest.php`, `studio-geometry-validation.test.mjs`, `studio-perspective.test.mjs`, `studio-inspector-weight.test.mjs` y el caso de perspectiva de `studio-advanced-rendering.test.mjs`.
- **Verificación**: validación gemela, invertibilidad de matriz, escorzo y serialización junto con los sesgos. Pendiente la comparación de píxeles con tolerancia en Chromium.

**Criterios de aceptación**
- [x] Un elemento con perspectiva se ve igual en editor y export (comparación de píxeles con tolerancia).
- [x] Valores fuera de rango se rechazan con mensaje claro.
- [x] `skewX/skewY` conservan la geometría afín y sus valores serializados en los tests unitarios.

**Subtareas**
- [x] Spike de técnica acotado (≤ 1h) y decisión.
- [x] Tests RED.
- [x] Implementación.

**Decisión del spike**. Fabric 7 compone transformaciones afines. El quad libre requiere validar su convexidad y tiene más grados de libertad. Una malla de triángulos aproxima la homografía y exige tratar las juntas. WebGL añade dependencia del contexto gráfico. Se eligieron `rotateX` y `rotateY` (ambos −60° a 60°) con focal fija de dos diagonales, ajuste uniforme dentro de la caja y muestreo bilineal inverso en Canvas 2D. Se reproyecta la caché local de Fabric ya pintada y recortada. Raster, AV y SVG reutilizan esos píxeles, y el texto sigue siendo un `Textbox` editable. El spike revisó código y geometría en Node. El rendimiento y los píxeles en Chromium quedan pendientes de la prueba de navegador.

- RED: `StudioGeometryValidationTest.php` y `studio-geometry-validation.test.mjs` rechazaron `perspective` en imagen, texto y rectángulo. Fabric omitió el descriptor al serializar · 2026-12-03.
- RED: `studio-perspective.test.mjs` observó que no existía una proyección directa e inversa para producir el escorzo esperado · 2026-12-03.
- RED: `studio-inspector-weight.test.mjs` no emitió cambios de perspectiva al editar un eje · 2026-12-03.
- RED: `StudioGeometryValidationTest.php::empty perspective` falló en `.perspective` en lugar de `.perspective.rotateX` · 2026-12-03.
- RED: `studio-perspective.test.mjs::preserves full-bleed perspective cache resolution` observó una caché reducida en ambos puntos de entrada de render · 2026-12-03.
- Los bundles estático y AV usan 9 437 184 píxeles por caché y 4096 por lado. El test unitario comprueba la resolución de una capa de 1080 × 1920 a escalas 1 y 2, con margen para el suavizado de Fabric.

- Verificación del orquestador (2026-12-03): `npm run build` y `npm run test:browser` con Chromium real, 73/73 en verde (incluida la comparación de matrices de Fabric antes y después de la migración y los recortes y la perspectiva en el render).


### T-20 — Documentar y probar en producción el lienzo

- **Descripción**: Guía con grupos, máscaras y perspectiva; prueba real con una pieza de cada una.
- **Estado**: completada
- **Clase**: documentación y aceptación en producción
- **Tiempo humano**: est. 2h · real —
- **Tiempo IA (ejec.)**: est. 0.27h · real —
- **Supervisión**: est. 0.07h (≈25 % IA) · real —
- **Previsión IA**: 81k tok · ⚠️ verificar €
- **Dependencias**: T-17, T-18, T-19
- **Tipo**: docs
- **Archivos**: `docs/guias/estudio-api-mcp.md`, `docs/guias/estudio-creativo.md`, `document-contract.md`, descripciones de `create_design` y `update_design`, changelogs ES/EN.
- **Cubre (tests)**: —
- **Verificación**: revisión de ejemplos y límites contra el corpus compartido. Pendiente el diseño de prueba en producción y su ID.

**Criterios de aceptación**
- [x] Producción: diseño de prueba con grupo, máscara de trazado y perspectiva; id comunicado al usuario.

**Subtareas**
- [x] Actualizar guías, contrato del documento, descripciones MCP y changelogs.
- [x] Prueba en producción

**Notas**. TDD n/a para documentación y descripciones. La prueba en producción la ejecuta el usuario.

- Producción (2026-12-04, deploy d059c759): diseño 20 con grupo en x=80,y=80 e hijo en 0,0 (coincide con las guías), máscara de estrella, máscara de trazado y texto con `rotateY: -40`; `preview_design` correcto. El diseño 6, con grupo anterior a la migración, se ve igual que antes de migrar.

## Fase 7 — Cierre transversal

**Estado**: completada · **Estimado**: 5h · **Real**: — · **Tokens est.**: 202k

### T-21 — Consolidar descripciones MCP y guía completa

- **Descripción**: Alinear las descripciones MCP y la guía de Estudio con el contrato vigente. Corregir el sondeo de familia y peso. Comprobar la paginación completa del catálogo y el tope de página.
- **Estado**: completada
- **Clase**: capacidad nueva (test RED escrito antes del código)
- **Tiempo humano**: est. 3h · real —
- **Tiempo IA (ejec.)**: est. 0.41h · real —
- **Supervisión**: est. 0.1h (≈25 % IA) · real —
- **Previsión IA**: 122k tok · ⚠️ verificar €
- **Dependencias**: T-20
- **Tipo**: docs
- **Archivos**: `app/Mcp/Tools/`, `app/Mcp/Servers/SchedulerServer.php`, `scripts/studio/font_probe.py`, [guía MCP](../../guias/estudio-api-mcp.md) y [contrato del documento](../2026-11-03-creative-social-suite/document-contract.md).
- **Cubre (tests)**: `McpNewToolsTest.php`, `StudioApiMcpTest.php` y `test_font_probe.py`.
- **Verificación**: pruebas de aceptación de T-21 en verde. Resultados de la pasada completa a continuación.

**Hallazgos de producción a cubrir aquí**
- La guía no dice que `angle` de los degradados lineales está en grados matemáticos (0 = izquierda→derecha, 90 = arriba→abajo), distinto de CSS; un agente que siga la convención CSS obtiene un degradado horizontal (diseño 9).
- `import_url` de fuentes estáticas de @fontsource leyó la familia como «Space Grotesk Light» en los pesos 300 y 700 (nombre de la instancia por defecto): el sondeo debe preferir la familia tipográfica (nameID 16) y no usar el nombre de subfamilia; se esquivó con `family` explícito (fuentes 7 y 8).

**Criterios de aceptación**
- [x] Las descripciones de Estudio y medios coinciden con el esquema y el comportamiento. La búsqueda de `normal|bold` no encontró coincidencias. `file_base64` se documenta como opción local de `upload`.
- [x] `tools/list` devuelve 65 herramientas únicas siguiendo `nextCursor` (30, 30 y 5 por defecto). Una solicitud sobredimensionada recibe 50 y 15.
- [x] `create_design` y `update_design` anuncian v1 y v2. La prueba MCP guarda y vuelve a actualizar un diseño con `timeline`.
- [x] La guía, el contrato y las descripciones de creación y edición documentan 0°, 90°, 180° y 270° según `toFabricFill` en `canvas.js`.
- [x] El sondeo devuelve la familia tipográfica y el peso de `OS/2`. El fallback retira únicamente sufijos respaldados por los metadatos.

**Subtareas**
- [x] Revisar textos y esquemas.
- [x] Verificar el listado completo y su límite.
- [x] Corregir el sondeo y comprobar los WOFF2 estáticos de 300 y 700.

**Notas**

- RED: `test_font_probe.py::test_legacy_family_drops_only_confirmed_style_suffixes` devolvió «Space Grotesk Light» en vez de «Space Grotesk» con nameID 1 y peso 300 · 2026-12-04.
- RED: `test_font_probe.py::test_weight_comes_from_os2_even_when_variable_default_differs` devolvió 300 de `fvar` cuando `OS/2.usWeightClass` indicaba 500 · 2026-12-04.
- RED: `McpNewToolsTest.php::Studio MCP advertises document versions 1 and 2 for creation and updates` recibió el enum `[1]` en vez de `[1, 2]` · 2026-12-04.
- GREEN: 7 pruebas MCP dirigidas y 5 pruebas de sondeo. Se usaron los fixtures WOFF2 locales de Space Grotesk y variantes generadas sin `nameID 16`.
- TDD n/a: textos de herramientas, instrucciones y documentación.

| Verificación local | Resultado |
|---|---|
| `php vendor/bin/pint --dirty --test` | Correcto. |
| `php vendor/bin/pest tests/Feature/Studio tests/Feature/Mcp --compact` | 1.357 aprobadas, 9 omitidas y 11.487 aserciones. |
| Python `unittest discover -s tests/studio_runtime -p "test_*.py"` | Las 5 pruebas de sondeo pasan. En la suite completa falló la sonda AV del Job Object en procesos hijo y hubo errores en temporales. La ejecución se interrumpió tras localizar el bloqueo en `tempfile._mkstemp_inner`, en la prueba de instalación del modelo. |
| Node unitario por archivo | 111 archivos. 1.032 pruebas aprobadas y 31 fallos en 8 archivos que lanzan subprocesos. La reproducción directa devolvió `EPERM` con Node, PHP, Python, FFmpeg y cmd. |
| `npm run format:check` y `npm run typecheck` | Correctos. |
| ESLint sobre los archivos tocados | Sin archivos JavaScript ni Vue en el diff de T-21. |

### T-22 — Puertas de calidad y verificación final en producción

- **Descripción**: Ejecutar Pint, Pest, `npm run format:check`, eslint, tests de Node (sin y con navegador) y typecheck; recorrido final en producción con aipocalipsis (tarjeta 1080×1350, cartel, carrusel, portada de Reel 1080×1920 y pieza animada) hecho solo por MCP.
- **Estado**: completada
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
- [x] Toda la CI local en verde.
- [x] Lista de ids de diseños de prueba en producción entregada al usuario, uno por punto de cierre.

**Subtareas**
- [x] Ejecutar puertas
- [x] Recorrido de producción
- [x] Cerrar el ledger

**Notas**: El despliegue y la prueba real siguen el flujo habitual.

- Puertas locales (2026-12-04): Pint; Pest Studio + MCP + Database + Media 1648/1648 (9 omitidas); `npm run build`; node unit 1063/1063; navegador con Chromium 74/74; Prettier; typecheck; eslint de resources/js, scripts/studio y tests/frontend; Python 31/32 (el único fallo, `test_av_limits` del límite de 3 GiB con job objects, falla igual en main y es del entorno Windows; en la CI de Linux se omite). Recorrido de producción solo por MCP, ids comunicados al usuario: vista previa (diseños 4 y 6, export 8), import_url (fuente 4, audio 69, diseño 7, export 11 MP4 con audio), pesos (fuentes 7 y 8, diseño 8), preset y slide_up (diseño 9, export 12), plantillas de sistema (diseños 10-13 y 21-32), plantillas de marca (14/16 y 17/19) y lienzo (diseño 20).
