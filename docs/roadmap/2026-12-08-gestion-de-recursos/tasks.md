---
verificacion: obligatoria
---

# Gestión de recursos de marca

> Ledger canónico de progreso del [plan de gestión de recursos](./improvement-plan.md). La revisión y el cierre corresponden al usuario.

La biblioteca paginada corresponde a [T-10 de la auditoría del Estudio](../2026-12-04-audit-studio-refactor/tasks.md#t-10--recursos-del-estudio-sin-autoadjuntar-desvincular-y-paginar).

## Resumen de progreso

| Fase | Completadas | Total | Estado |
| --- | --- | --- | --- |
| Fase 1 — Identidad de marca | 4 | 4 | completado |
| Fase 2 — Añadir archivos en publicaciones | 0 | 4 | borrador |

## Fase 1 — Identidad de marca

### T-01 — Subir o elegir de Recursos el logotipo y la marca de agua

- **Estado**: completado
- **Verificación**: `pest --compact tests/Feature/BrandIdentityWebTest.php` pasó (2 pruebas, 68 aserciones). Rojo inicial por la ausencia del límite de píxeles en Identidad. Chromium (ejecución comunicada por el orquestador): 9/9 entre `brand-identity.spec.ts` y `studio-watermark-batch.spec.ts` en desktop, mobile y mobile-360, evidencia compartida de T-01 a T-03. La prueba sube ambos PNG, comprueba el kit vacío, reutiliza sus UUID, rechaza un recurso de otra marca del mismo dueño y verifica el número de medios, vínculos y ficheros.
- RED: BrandIdentityWebTest falló por la ausencia del límite de píxeles en Identidad · 2026-12-08.

**Criterios de aceptación**

- [x] En una marca vacía se pueden subir dos imágenes distintas, asignarlas y guardar la identidad desde la misma pantalla.
- [x] En una marca con archivos previos se pueden elegir un logo y una marca de agua sin volver a subirlos. El caso observado en Marble Party Race utiliza `logo.png` y `watermark-1920x1080.png`. Reproducirlo con una marca local de prueba.

### T-02 — Vista previa de la marca de agua

- **Descripción**: Mostrar una vista previa que responda a los cambios de posición, tamaño, margen y opacidad.
- **Estado**: completado
- **Verificación**: Rojo de Node al importar el cálculo antes de implementarlo. `node --experimental-test-isolation=none --test tests/frontend/brand-watermark-preview.test.mjs tests/frontend/composer-media-library.test.mjs` pasó (3 pruebas). Se verificaron las cinco posiciones, la opacidad, los redondeos y el encaje de una imagen vertical. El E2E comprueba los cuatro controles sobre un lienzo cuadrado y pasó en los tres tamaños de Chromium de T-01.
- RED: brand-watermark-preview.test.mjs falló al importar el cálculo de la vista previa antes de implementarlo · 2026-12-08.

**Criterios de aceptación**

- [x] Tras recargar, las imágenes y los ajustes coinciden con lo guardado. La prueba de exportación existente sigue aplicando la marca seleccionada.

### T-03 — Persistencia y pruebas

- **Estado**: completado
- **Verificación**: Pest de Identidad, marca de agua, exportación en lote y contexto de marca pasó (54 pruebas, 415 aserciones). `php -d memory_limit=1G vendor/bin/pest --compact` terminó con 5.249 pruebas pasadas, 21 omitidas, 40.032 aserciones y cero fallos. Pasaron 17 pruebas de Node, Pint y ESLint sobre el código de la fase, el tipado y la compilación local de Vite.
- RED: brand-identity.spec.ts no pudo completarse antes de la implementación (sin selector de Recursos en Identidad); la persistencia la cubre BrandIdentityWebTest · 2026-12-08.
- **Notas**: `npx playwright test --list` enumera las dos pruebas de Identidad y la de exportación en escritorio, móvil de 375 px y móvil de 360 px. El orquestador confirmó las nueve ejecuciones de Chromium en verde. Prettier pasa sobre los archivos de la fase. `npm run format:check` señala dos archivos con cambios previos del Estudio, `resources/js/Components/Studio/TemplateCard.vue` y `resources/js/Pages/Studio/Index.vue`.

**Criterios de aceptación**

- [x] En una marca vacía se pueden subir dos imágenes distintas, asignarlas y guardar la identidad desde la misma pantalla.
- [x] En una marca con archivos previos se pueden elegir un logo y una marca de agua sin volver a subirlos. El caso observado en Marble Party Race utiliza `logo.png` y `watermark-1920x1080.png`. Reproducirlo con una marca local de prueba.
- [x] Tras recargar, las imágenes y los ajustes coinciden con lo guardado. La prueba de exportación existente sigue aplicando la marca seleccionada.

### T-08 — Paridad del kit y protección de sus imágenes en Recursos

- **Estado**: completado
- **Verificación**: Antes de las correcciones de Opus, Pest focal pasó con 312 pruebas y 3.460 aserciones, incluidas las de `tests/Feature/BrandKitResourcesTest.php`. Las 12 pruebas de Node del editor, la biblioteca y la vista previa pasaron. Pasaron Pint global, ESLint de los archivos afectados, `npm run typecheck` y Redocly 2.77.0 con el perfil `minimal` de CI (135 avisos, cero errores). `npm run format:check` sigue señalando los dos archivos previos del Estudio registrados en T-03. Las seis vistas y componentes Vue revisados en esta fase pasan Prettier. El intento inicial de Chromium devolvió `spawn EPERM`. La ejecución posterior comunicada por el orquestador figura en T-01 a T-03.
- **Suite completa antes de la revisión**: `php -d memory_limit=1G vendor/bin/pest --compact` terminó con 5.271 pruebas pasadas, 21 omitidas, 40.230 aserciones y cero fallos. `ledger-lint` validó el ledger con cero incoherencias y cero avisos.
- **Cobertura**: Las pruebas escriben el kit desde los tres canales y lo releen por los otros dos. Verifican el orden y los UUID, las 30 imágenes admitidas, la 31.ª rechazada, la marca propietaria y los límites específicos de la marca de agua. El borrado se prueba con un logotipo, una marca de agua seleccionada aunque esté desactivada y otra imagen libre.
- **Caminos de borrado**: Web, API y `delete_media` usan `MediaUploadService::delete`. El borrado desde Recursos incluye `brand_id`. La biblioteca general protege los vínculos del Estudio. Los usuarios borran los medios de uno en uno. La limpieza de imágenes generadas también pasa por el servicio. Las papeleras corresponden a publicaciones y diseños.
- RED: BrandKitResourcesTest (GIF) aceptó una imagen descartada por el selector inicial. La decisión posterior n5 recupera ese formato para los logotipos · 2026-12-08.
- RED: BrandKitResourcesTest (objeto) aceptó un mapa en `logos` donde el contrato requiere una lista ordenada · 2026-12-08.
- RED: BrandKitResourcesTest (borrado) devolvió el aviso genérico del Estudio en web y API. MCP respondió 400 al invocar la herramienta de borrado ausente · 2026-12-08.
- RED: BrandKitResourcesTest (permiso de borrado desde Recursos) recibió 409 con una clave que solo tenía `media:write` en lugar de 403. El caso de pérdida del recurso entre validación y guardado creó un diseño con una referencia huérfana · 2026-12-08.
- RED: studio-editor-structure contó 40 declaraciones en Editor.vue frente al máximo de 39. La prueba de biblioteca comprobó que faltaba el borrado en el composable. La prueba original comprobaba el conflicto y la retirada de la imagen desde el editor. Esa acción corresponde ahora a T-10 · 2026-12-08.
- RED: BrandKitResourcesTest observó un 200 al intentar borrar desde Recursos una transferencia de audio todavía pendiente. Tras cambiar el disco predeterminado de subidas, la prueba de borrado encontró el fichero en su disco original · 2026-12-08.

**Correcciones de la revisión de Opus (2026-12-08)**

- M1. TDD n/a: refactor de validación y resolución de propiedad. Caracterización previa verde en MediaUploadTest e ImportDriveTest (reglas de subida, propiedad y 404 del Picker). ApiAbilitiesTest detectó 404 en vez de 403 con resolución implícita de la ruta API. La resolución explícita conserva la prioridad del permiso y de la propiedad antes de validar el cuerpo.
- M3/n6. Las tres exportaciones con el kit retirado ya daban 409 y conservaban el fichero. RED: BrandKitResourcesTest observó ValidationException con clave media_id al exportar, editar y restaurar, en vez de watermark o document.
- n1. RED: BrandKitResourcesTest recibió mensajes sin el nombre de la marca en web, API y MCP y el aviso genérico al compartir el vínculo.
- n2. RED: BrandKitResourcesTest no encontró la fila denied con el motivo en API ni MCP, y delete_media omitía la descripción irreversible. La prueba fijó también el mensaje MCP original con prefijo 403.
- n3. RED: StudioAiTest provocó un fallo al descartar una imagen y observó cero avisos. Otros dos rojos del mismo fichero reprodujeron el descarte al fallar el registro y un disco ilegible al listar resultados. Ambos conservaban la respuesta esperada y omitían el aviso.
- n4. RED: MediaUploadTest obtuvo cero llamadas AbortMultipartUpload tras cambiar el disco predeterminado.
- n5 y límite. RED: BrandKitResourcesTest recibió 422 al asignar un GIF de Recursos como logotipo. BrandIdentityWebTest no encontró identity.maxLogos.
- n7. RED: brand-image-upload.test.mjs observó que se subía una imagen fuera del límite de píxeles, que faltaba el borrado tras el rechazo y que se perdía el error de limpieza. RED adicional: la prueba de transporte de brand-image-upload.test.mjs recibió cero UUID reservados al rechazar el cierre con un 422 sin medio en la respuesta. Un fichero ilegible devolvía «Image decoding failed»; la prueba exige el aviso en español antes de reservar un medio.
- n8. RED: BrandKitResourcesTest intercaló una revisión durante el escaneo; el vínculo ya se había retirado y devolvió 422 en lugar de conservar el recurso con 409.

**Resultado de las correcciones**

| Revisión | Cambio verificado | Prueba |
| --- | --- | --- |
| M1 | MediaController y MediaApiController usan seis FormRequest. MediaListing resuelve el medio y MediaUploadService resuelve la marca del propietario. | MediaUploadTest, ImportDriveTest, ApiAbilitiesTest y BrandKitResourcesTest cubren validación, prioridad de permisos y borrado. |
| M3 y n6 | StudioAssets recibe el campo real desde StudioRenderer y StudioService. La exportación, la edición y la restauración revierten sus escrituras si desaparece el vínculo. | BrandKitResourcesTest comprueba las claves watermark/document, la ausencia de exportación nueva y la revisión y el documento conservados. Comprueba también el 409 y el fichero para pending, processing y failed después de retirar el kit. |
| n1 | MediaAsset identifica por nombre la marca del kit y la de otro vínculo a Recursos. | BrandKitResourcesTest comprueba el mensaje exacto en web, API y MCP y la conservación del fichero. |
| n2 | DeleteMedia declara IsDestructive e irreversibilidad. SchedulerTool y MediaApiController registran denied con el motivo del permiso adicional. | BrandKitResourcesTest lee los metadatos de la herramienta y las filas de audit_logs de ambos canales. |
| n3 | StudioAi registra studio.ai_discard_failed con el ID del medio y la clase de excepción en los dos caminos de limpieza. Al listar resultados omite los retirados y registra los fallos inesperados. | StudioAiTest verifica el contexto exacto, la conservación del error inicial y que un resultado ilegible permite presentar los demás. |
| n4 | MediaStorage::for selecciona el disco del medio sobre el adaptador inyectado. MediaUploadService usa el mismo disco para abortar el multipart y borrar el objeto. | MediaUploadTest verifica comando, bucket, clave y UploadId al rotar el disco. BrandKitResourcesTest verifica que el objeto homónimo del disco nuevo se conserva. |
| n5 y límite | StudioService acepta imágenes registradas como logotipos. StudioWatermark mantiene MIME, peso y píxeles para watermark.logo_id. BrandKit::MAX_LOGOS alimenta backend, MCP e Identidad por props. OpenAPI y la guía del Estudio documentan ambos usos. | BrandKitResourcesTest prueba el GIF, el tamaño y los casos 30/31. BrandIdentityWebTest verifica la prop pública y los límites de la marca de agua. |
| n7 | BrandImagePicker y brandImageUpload validan antes de subir. uploadMedia comunica el UUID reservado para limpiar también un rechazo sin medio en la respuesta. | brand-image-upload.test.mjs cubre MIME, bytes, píxeles, liberación del bitmap, archivo ilegible, rechazo posterior y error de limpieza. |
| n8 | MediaUploadService escanea el historial antes de los bloqueos, confirma coincidencias por ID y solo busca documentos posteriores a la revisión observada de cada diseño. | BrandKitResourcesTest intercala un guardado durante el escaneo y verifica el nivel de transacción de ambas consultas, el 409 y la conservación del fichero. |
| T-10 del Estudio | Se retiraron el botón y su código exclusivo de Editor.vue, useEditorLibrary.js y Studio/api.js, junto con la prueba exclusiva del botón. El único bloque del diff de Editor.vue respecto a HEAD es «Reemplazar foto». | studio-editor-library.test.mjs y studio-editor-structure.test.mjs pasan. Los borrados protegidos de Recursos siguen cubiertos por BrandKitResourcesTest. |

La pasada focal de Pest cubrió Identidad, Recursos, Media, API, MCP, identificadores públicos, IA y marca de agua (502 pruebas, 4.543 aserciones). La pasada final de StudioAiTest con los dos casos adicionales de n3 dio 39 pruebas y 247 aserciones. Node pasó 34/34 en el selector, el transporte HTTP, la biblioteca, la estructura del editor y la vista previa. Pasaron Pint global, typecheck, ESLint y Prettier de los archivos afectados. Redocly 2.77.0 con el perfil minimal validó OpenAPI con 135 avisos y cero errores. El formato global solo señaló TemplateCard.vue e Index.vue, ya registrados en T-03.

La suite final `php -d memory_limit=1G vendor/bin/pest --compact` terminó en 450,59 s con 5.285 pruebas pasadas, 21 omitidas, 40.280 aserciones y cero fallos. El ledger pasó ledger-lint con cero incoherencias y cero avisos.

**Criterios de aceptación**

- [x] Web, API v1 y MCP asignan imágenes existentes con los mismos UUID, orden de `logos`, `watermark.logo_id`, permisos por marca, tipos y máximo de 30 logotipos.
- [x] Borrar una imagen del kit informa de su uso y conserva el vínculo y el fichero en los tres canales. Tras retirarla y guardar, se puede borrar desde Recursos, igual que otra imagen libre.

Cierre de la fase 1 (2026-12-10): revisión adversarial con Opus 5.5 (lentes A, B y C) sin bloqueantes; sus 3 mayores y 8 menores corregidos. E2E en Chromium 62/62 en desktop, mobile y mobile-360 (`brand-identity.spec.ts`, `studio-watermark-batch.spec.ts`, `unification.spec.ts`, `media-import.spec.ts`). Commits `111eb8ab`, `a35c08fd` y `cdd667de` en la rama `feat/gestion-recursos-fase-1`.

## Fase 2 — Añadir archivos en publicaciones

### T-04 — Punto único «Añadir archivos»

- **Descripción**: Reunir la subida desde el dispositivo, la selección de Recursos y las importaciones disponibles bajo «Añadir archivos». Mantener las condiciones actuales de disponibilidad de cada proveedor.
- **Estado**: borrador
- **Verificación**: Pendiente de implementar la fase 2.

**Criterios de aceptación**

- [ ] Una imagen subida desde una publicación se puede seleccionar desde Recursos al editar una segunda publicación de la misma marca.
- [ ] Elegir una imagen existente conserva el orden de los adjuntos. La selección respeta la marca activa y sus permisos.

### T-05 — Estado adjunto al borrador / disponible en Recursos

- **Descripción**: Mostrar cuándo el archivo está adjunto al borrador y cuándo se puede reutilizar en la marca. Revisar tanto la creación como la edición.
- **Estado**: borrador
- **Verificación**: Pendiente de implementar la fase 2.

**Criterios de aceptación**

- [ ] Una imagen subida desde una publicación se puede seleccionar desde Recursos al editar una segunda publicación de la misma marca.
- [ ] Si la subida termina pero falla la vinculación a Recursos, el archivo permanece en el borrador. Reintentar recupera el vínculo sin retransmitir el archivo ni duplicar el adjunto.

### T-06 — Reintento del vínculo con Recursos

- **Estado**: borrador
- **Verificación**: Pendiente de implementar la fase 2.

**Criterios de aceptación**

- [ ] Si la subida termina pero falla la vinculación a Recursos, el archivo permanece en el borrador. Reintentar recupera el vínculo sin retransmitir el archivo ni duplicar el adjunto.

### T-07 — Pruebas en escritorio y móvil

- **Estado**: borrador
- **Verificación**: Pendiente de implementar la fase 2.

**Criterios de aceptación**

- [ ] Los recorridos de ambas fases funcionan en escritorio y móvil. Registrar pruebas ejecutadas, resultados y pendientes al finalizar cada fase.
