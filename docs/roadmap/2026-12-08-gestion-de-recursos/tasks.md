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
| Fase 2 — Añadir archivos en publicaciones | 4 | 4 | completado |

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
- **Estado**: completado
- **Alcance**. Los selectores del compositor web solo listan recursos de la marca activa. La restricción por marca se aplica al crear, actualizar y validar en vivo. Mantienen el contrato de mismo propietario la API v1, MCP, plantillas, autolistas, reciclado, duplicado, publicación desde una exportación del Estudio (`StudioController.php:306`) y series web (`PostWorkflowController.php:112,119`). El duplicado entre marcas propias comparte en la marca destino los adjuntos que admite Recursos y conserva los demás en la copia.
- **Verificación**: Chromium del orquestador, 159/159 el 2026-12-10 en los tres tamaños de T-07. En `media-add-files` se reutilizó la imagen de la primera publicación al editar la segunda y se comprobó el orden tras recargar. MediaImportUiTest comprueba la estructura del control y sus atributos. ComposerResourcesTest verifica los errores JSON 422 por campo en el compositor y el aislamiento de las marcas. DuplicatePostTest, TargetMediaContractTest, LibraryTest, AutolistTest y RecycleServiceTest cubren duplicado, API v1, MCP, plantillas, autolistas y reciclado.
- RED: MediaImportUiTest::una entrada accesible reúne las fuentes de archivos falló con ausencia de «Añadir archivos». ComposerResourcesTest recibió 201 al vincular y 302 al adjuntar desde otra marca, esperaba 404 · 2026-12-10
- RED: composer-composables.test.mjs::a late library response falló con el archivo «ajeno» en lugar de «actual» tras cambiar de marca · 2026-12-10
- RED: ComposerResourcesTest recibió 404 en vez de 422 en creación, actualización, destino y portada. La validación en vivo de una edición histórica devolvió 404 en vez de 200. live-validation.test.mjs envió post_id indefinido y perdió los errores de campo del 422 · 2026-12-10
- RED: live-validation.test.mjs no llamó a posts/validate en un borrador con medio y sin destinos · 2026-12-10
- RED: DuplicatePostTest devolvió 302 al simular un fallo en el segundo vínculo de la copia en vez de 503 · 2026-12-10
- RED: DuplicatePostTest::un borrador sin destinos conserva todos los medios recibió el error de sesión «El archivo debe ser una imagen, vídeo o audio propio validado y listo» al duplicar un borrador con una imagen pendiente, otra lista, un PDF y una imagen inválida · 2026-12-10
- RED: DuplicatePostTest recibió 404 al duplicar el medio vinculado en origen. TargetMediaContractTest no creó la publicación en API ni MCP (MCP devolvió 404). LibraryTest no encontró el borrador y AutolistTest y RecycleServiceTest lanzaron «Recurso no encontrado» · 2026-12-10

**Criterios de aceptación**

- [x] Una imagen subida desde una publicación se puede seleccionar desde Recursos al editar una segunda publicación de la misma marca.
- [x] Elegir una imagen existente conserva el orden de los adjuntos. La selección respeta la marca activa y sus permisos.

### T-05 — Estado adjunto al borrador / disponible en Recursos

- **Descripción**: Mostrar cuándo el archivo está adjunto al borrador y cuándo se puede reutilizar en la marca. Revisar tanto la creación como la edición.
- **Estado**: completado
- **Verificación**: Chromium del orquestador, 159/159 el 2026-12-10 en los tres tamaños de T-07. En `media-add-files` se observó el estado en la fila durante la creación, después de reintentar y al recargar la edición. ComposerResourcesTest verifica los datos por adjunto y `attachment-resource-status.test.mjs` renderiza el componente con un adjunto histórico y con un UUID sin resolver.
- RED: ComposerResourcesTest::la segunda publicación conserva el orden falló con «Property [post.media.0.in_resources] does not exist» · 2026-12-10
- RED: ComposerResourcesTest::al editar, los adjuntos exclusivos de un destino falló con «Property [post.target_media_assets.0.in_resources] does not exist» · 2026-12-10
- RED: attachment-resource-status.test.mjs lanzó «Cannot read properties of undefined (reading id)» y renderizó el botón para linkable=false. ComposerResourcesTest no encontró post.media.0.linkable · 2026-12-10

**Criterios de aceptación**

- [x] En creación, la fila de un archivo distingue «Adjunto al borrador» y «Aún no está en Recursos» y muestra «Disponible en Recursos de la marca» al confirmar el vínculo.
- [x] En edición, al recargar una publicación que reutiliza dos archivos, ambas filas conservan el estado «Disponible en Recursos de la marca».

### T-06 — Reintento del vínculo con Recursos

- **Estado**: completado
- **Verificación**: En la ejecución de Chromium de T-07, `media-add-files` comprobó que el reintento conserva el texto, un adjunto y una sola transferencia. Node cubre el mismo reintento después de una importación y los errores temporales. Pest verifica el vínculo único, con dos conexiones SQLite que acceden al mismo medio, y la reversión de la copia si falla al compartir.
- RED: media-uploader.test.mjs::Studio retries a failed link falló con tres peticiones de vínculo en vez de dos tras repetir el reintento exitoso · 2026-12-10
- RED: media-uploader.test.mjs observó retry indefinido después de importar y simular el fallo del vínculo. La comprobación de estructura MediaImportUiTest tampoco encontró el registro común al terminar el sondeo · 2026-12-10
- RED: ComposerResourcesTest::dos conexiones obtuvo «database is locked» al insertar el mismo vínculo después de confirmar la segunda transacción SQLite · 2026-12-10
- RED: ComposerResourcesTest observó la consulta del medio sin lockForUpdate ni transacción propia en las dos llamadas directas a StudioAssets::attach · 2026-12-10
- RED: En MySQL 8.4.3 con REPEATABLE READ, dos procesos llamaron a StudioAssets::attach para medios distintos de la misma marca dentro de transacciones abiertas. Al sincronizarlos antes de insertar, MySQL devolvió 1213 y solo se confirmó 1 de 2 vínculos · 2026-12-10

**Criterios de aceptación**

- [x] Si la subida termina pero falla la vinculación a Recursos, el archivo permanece en el borrador. Reintentar recupera el vínculo sin retransmitir el archivo ni duplicar el adjunto.

### T-07 — Pruebas en escritorio y móvil

- **Estado**: completado
- **Verificación**: El 2026-12-10, tras las correcciones, el orquestador pasó 159/159 pruebas en Chromium en desktop, mobile y mobile-360 sobre `media-add-files`, `composer`, `composer-refresh`, `gif-picker`, `media-import`, `target-media`, `unification`, `brand-identity` y `studio-watermark-batch`. La ejecución incluye las comprobaciones del estado en Recursos tras las importaciones por URL, Drive y GIF.
- RED: playwright test --list media-add-files.spec.ts falló con «No tests found», cero casos en los tres proyectos antes de añadir el recorrido · 2026-12-10

**Criterios de aceptación**

- [x] Los recorridos de ambas fases funcionan en escritorio y móvil. Registrar pruebas ejecutadas, resultados y pendientes al finalizar cada fase.

**Cambios por fichero**

| Ficheros | Cambio |
| --- | --- |
| `EditorToolbar.vue`, `MediaSection.vue`, `MediaUploader.vue` | La sección de imágenes y vídeos concentra la subida, la elección de Recursos, URL, Drive y GIF. Se eliminó el cargador duplicado de la barra y su método exclusivo de foco. Los avisos y el progreso de las importaciones siguen visibles al plegar las opciones. |
| `MediaLibraryPicker.vue`, `Pages/Posts/Compose.vue` | El diálogo se identifica como Recursos y devuelve el foco al botón que lo abrió. Al cambiar de marca se desmontan los controles y sondeos de la anterior. |
| `AttachmentResourceStatus.vue`, `TargetMediaPanel.vue` | Estado accesible por archivo, tanto en la lista común como en los destinos. El aviso y sus acciones acompañan al adjunto. |
| `useComposer.js`, `useComposerMedia.js`, `useStudioAssetLinks.js`, `types/compose.d.ts` | Estado compartido por marca y UUID, selección ordenada, biblioteca por destino acotada a la marca y protección frente a respuestas tardías. Un vínculo confirmado o en curso evita otra llamada. |
| `routes/web.php`, `PostController.php`, `ComposerResources.php` | El POST del compositor autoriza la marca y limita el vínculo automático a los archivos seleccionables. StudioAssets::attach concentra el bloqueo y la idempotencia. El contrato de compartición explícita entre marcas propias en el Estudio sigue cubierto por sus pruebas. |
| `ComposerPostDetails.php`, `PostRequest.php`, `ValidateComposerPostRequest.php`, `useLiveValidation.js` | Consulta conjunta del estado en Recursos de los adjuntos de la publicación y sus destinos. Al guardar se comprueban los archivos comunes, los de cada destino y sus portadas. Un borrador histórico puede conservar un adjunto que ya tenía. |
| `DuplicatePostRequest.php`, `PostCampaignRequest.php`, `PostNotesRequest.php` | Migración de la validación en línea del controlador modificado. Duplicar conserva su bolsa de errores y notas y campaña conservan las reglas anteriores. |
| `ComposerResourcesTest.php`, `MediaImportUiTest.php`, `media-uploader.test.mjs`, `composer-composables.test.mjs` | Regresiones de estado, pertenencia, orden, subida y reintento. |
| `media-add-files.spec.ts`, `composer.spec.ts`, `composer-refresh.spec.ts`, `unification.spec.ts`, `media-import.spec.ts`, `gif-picker.spec.ts`, `target-media.spec.ts`, `roadmap/roadmap.spec.ts` | Dos recorridos responsive nuevos y adaptación de los recorridos previos a los controles y permisos de la marca. |

**Correcciones de Opus**

- D1–D3. El compositor devuelve los errores JSON 422 en `media`, `targets.N.media` y `targets.N.media.M.cover_id`. La validación en vivo usa el UUID del post acotado a la marca y al propietario. Guardar usa la publicación de la ruta. El planificador compartido conserva las reglas de propiedad de HEAD. La copia entre marcas comparte los adjuntos comunes, los de destino y las portadas en la transacción de creación. Las pruebas incluyen dos copias sucesivas y un fallo en el segundo vínculo.
- D4–D5. El estado admite un archivo aún sin resolver. En edición, `linkable` indica si el compositor puede añadir el archivo a Recursos. Un adjunto histórico exclusivo de otra marca se conserva y la fila oculta el botón.
- D6–D7. La subida del dispositivo y el sondeo final de URL, Drive y GIF registran el adjunto y solicitan el vínculo con el mismo UUID. El POST del compositor aplica la restricción de marca al vínculo automático. El POST del Estudio permite compartir explícitamente entre marcas del propietario. Ambos delegan el bloqueo del medio y la inserción idempotente en `StudioAssets::attach`. La prueba de contención intercala dos conexiones sobre una SQLite temporal en modo WAL.
- D8. Cada criterio de interfaz marcado tiene la evidencia Chromium indicada en su tarea. MediaImportUiTest es una prueba de estructura.

**Verificación anterior a las correcciones**

- Pest focal pasó con 211 pruebas y 1.416 aserciones. Incluye la compartición explícita del Estudio, Identidad, subidas, importación de Drive, notas y media por destino.
- La suite completa `php -d memory_limit=1G vendor/bin/pest --compact` terminó en 477,11 s con 5.294 pruebas pasadas, 21 omitidas, 40.402 aserciones y cero fallos. Pint global pasó y `ledger-lint` validó las cuatro tareas en revisión con cero incoherencias y cero avisos.
- Node pasó con 20 pruebas en `media-uploader`, `composer-composables`, `composer-media-library` y `brand-image-upload`. Pasaron `npm run typecheck`, ESLint y Prettier de los ficheros afectados.
- El listado completo de Playwright contiene 967 pruebas en 89 ficheros. La ejecución posterior de Chromium del orquestador figura en T-07.
- `npm run format:check` global señala únicamente `resources/js/Components/Studio/TemplateCard.vue` y `resources/js/Pages/Studio/Index.vue`, ya registrados en la fase 1. El bundle local de Vite se compiló con el cargador nativo y `preserveSymlinks` después del `spawn EPERM` del cargador predeterminado en Windows.

**Verificación de las correcciones (10 de diciembre de 2026)**

- Pest focal pasó con 181 pruebas y 1.165 aserciones. Node pasó 25/25 en los componentes de adjuntos, la validación en vivo, el cargador, el selector, los composables del compositor y la subida de Identidad.
- Pasaron Pint global, typecheck, ESLint y Prettier en los ficheros de la fase aplicables. El listado de Playwright pasó con un puerto explícito y un worker.
- Pest completo (`php -d memory_limit=1G vendor/bin/pest --compact`) terminó en 477,94 s con 5.302 pruebas pasadas, 21 omitidas, 40.478 aserciones y cero fallos. `ledger-lint` registró cero incoherencias y cero avisos. T-04, T-05, T-06 y T-07 siguen en revisión.

**Segunda revisión de Opus (10 de diciembre de 2026)**

- N1. El duplicado del borrador conserva los cuatro medios en orden y comparte solo la imagen lista. La inserción de un vínculo admitido sigue dentro de la transacción del duplicado. La prueba que simula un fallo en el segundo vínculo sigue verificando la reversión de la copia.
- N2. El bloqueo se toma sobre el medio. La búsqueda del vínculo usa `firstOrCreate` con el índice único de marca y medio. Repetida la prueba de T-06 en MySQL 8.4.3 con REPEATABLE READ, ambos procesos confirmaron su vínculo (2 de 2). En Pest, repetir la vinculación a una marca conserva el registro original y el vínculo de la otra marca.
- N3 y N4. T-07 recoge los nueve ficheros de pruebas ejecutados por el orquestador. El plan y T-04 documentan los puntos de entrada que conservan el contrato de mismo propietario.
- Pint global pasó. Pest focal pasó con 140 pruebas y 978 aserciones.
- Pest completo (`php -d memory_limit=1G vendor/bin/pest --compact`) terminó en 440,59 s con 5.303 pruebas pasadas, 21 omitidas, 40.486 aserciones y cero fallos. `ledger-lint` registró cero incoherencias y cero avisos. T-04, T-05, T-06 y T-07 siguen en `en-revision`.

Cierre de la fase 2 (2026-12-10): dos pasadas de revisión adversarial con Opus 5.5 (lentes A, B y C). El bloqueante D1 (duplicar en otra marca), D2–D8 y N1–N4 quedaron corregidos, sin hallazgos de seguridad. Chromium 159/159 en desktop, mobile y mobile-360 y Pest completo 5.303 pasadas, 21 omitidas, cero fallos.
