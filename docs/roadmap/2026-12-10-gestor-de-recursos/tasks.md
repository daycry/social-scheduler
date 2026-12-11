---
verificacion: obligatoria
---

# Gestor de Recursos por marca

> Ledger canónico de progreso del [plan del gestor de Recursos](./improvement-plan.md). Cada fase corresponde a un PR. El cierre requiere revisión y evidencia de ejecución.

## Resumen de progreso

| Fase                               | Completadas | Total | Estado      |
| ---------------------------------- | ----------- | ----- | ----------- |
| Fase 1 — Miniaturas del compositor | 1           | 1     | completado  |
| Fase 2 — Biblioteca y carpetas     | 0           | 4     | borrador    |
| Fase 3 — Búsqueda y acciones       | 0           | 3     | borrador    |
| Fase 4 — Integración               | 0           | 2     | borrador    |

## Fase 1 — Miniaturas del compositor

### T-01 — Vista previa para la demo

- **Estado**: completado
- **Estimación**: 12 h
- **Verificación**: Pest completo con `php -d memory_limit=1G vendor/bin/pest --compact`: 5.371 aprobadas, 21 omitidas y 0 fallos (41.134 aserciones). Pest focal: 92/92 (820 aserciones) en MediaThumbnails, MediaUpload, ComposerResources, MediaImportUi, BrandIdentityWeb, TargetMedia y StudioAudio. Node focal: 75/75 en compositor, subida, estado de adjuntos, Identidad y paleta. Build de producción correcto.
- `php vendor/bin/pint --test`, `npm run typecheck`, ESLint de Vue/JS y `./node_modules/.bin/prettier --check` de los archivos editados pasan. La configuración de ESLint del repositorio cubre Vue/JS; el E2E TypeScript pasa typecheck. Ledger-lint: 0 incoherencias y 0 avisos.
- `npx playwright test --list` enumera 970 pruebas en 89 ficheros. La ejecución previa del usuario dio 145/148 en Chromium, con T-106 fallando en los tres tamaños. T-106 ahora observa la fila del adjunto, espera el JPEG de la cola y comprueba la procedencia en `post_media` y el vínculo en `studio_assets`. El intento local del recorrido corregido terminó con `spawn EPERM` antes de abrir Chromium.
- RED: 2026-12-10 · `MediaThumbnailsTest`: el PUT no encoló GenerateMediaThumbnail, faltó thumbnail_url en imagen y vídeo y no existía media:thumbnails.
- RED: 2026-12-10 · histórico con --limit=1: un fallo de ffmpeg hacía que el siguiente lote volviera a seleccionar el mismo archivo. Pest no observó el job del segundo recurso. Se priorizan archivos sin fallos y después los reintentos más antiguos.
- RED: 2026-12-10 · `media-uploader.test.mjs`: al vincular un adjunto con derivado disponible, thumbnail_url era undefined.
- RED: 2026-12-10 · T-106. Pest recibió null para la miniatura de un adjunto independiente con JPEG disponible, tanto de subida como de URL. En Node, volver a elegir el archivo por red conservó el null anterior. El selector tampoco distinguía el proxy de marca de la URL privada del adjunto.
- RED: 2026-12-10 · `MediaThumbnailsTest` con cola síncrona. El GET ya entregaba la URL del JPEG generado mientras la respuesta del PUT todavía indicaba null.
- RED: 2026-12-10 · Node recibió null al elegir para una red un archivo común cuyo JPEG ya figuraba en Recursos. Una respuesta de vinculación anterior al JPEG también sobrescribía la miniatura disponible con null.
- RED: 2026-12-10 · Quitar el archivo común devolvía a la fila por red sus metadatos antiguos y perdía el JPEG de ese mismo medio.
- RED: 2026-12-10 · `composer-media-library.test.mjs`: cinco fallos. El filtro devolvió [5, 6, 7], faltaron el póster diferido y el manejo de error, y ambas filas solicitaron /original.

**Criterios de aceptación**

- [x] El PUT de imagen o vídeo listo encola el derivado en media. El comando admite --brand y --limit. Una avería de ffmpeg deja el original listo, registra el motivo y permite reintentar.
- [x] El proxy de marca autentica el vínculo y el propietario antes del 304. Sirve un JPEG de hasta 480 px con ETag y caché privada. Colaborador, ajeno y otra marca obtienen 404.
- [x] Selector y filas común/por red cargan el JPEG mediante img lazy. Sin derivado o tras error muestran el tipo, con duración visible si se conoce. Node comprueba mover/quitar, el filtro de Identidad y la ausencia de audio dentro de botones.
- [x] Las filas usan la URL privada del mismo medio al guardar, importar, subir y volver a elegirlo. El selector usa el proxy de marca. El propietario puede leer el JPEG de un adjunto independiente sin crear un vínculo en Recursos.
- [x] Chromium desktop, mobile y mobile-360 comprueban póster, audio filtrado, foco y anchura. Si falta ffmpeg se omite con motivo. WebKit/iOS queda fuera de esta fase.

## Fase 2 — Biblioteca y carpetas
- Cierre (2026-12-10, orquestador): Chromium 151/151 (media-add-files, composer, target-media, media-import, gif-picker, brand-identity, unification) en desktop, mobile y mobile-360; Node 1.102/1.102; Pest completo 5.371 aprobadas. Revisión adversarial de Opus con F-1–F-8 y P-1–P-10 incorporados.

### T-02 — Persistencia y movimientos concurrentes

- **Estado**: borrador
- **Estimación**: 18 h
- **Verificación**: Pest de migración, aislamiento y movimientos cruzados con dos conexiones de base de datos.
- RED: pendiente de ejecutar antes de implementar.

**Criterios de aceptación**

- [ ] El vínculo histórico aparece en raíz. Moverlo bajo una carpeta anidada conserva el vínculo del mismo archivo en otra marca.
- [ ] Rechazar padre propio y descendiente. Intercalar dos movimientos opuestos y verificar que al menos uno se rechaza y el árbol permanece acíclico.
- [ ] URL, API y MCP exponen UUID v7. Usar una carpeta de otra marca o propietario devuelve 404 sin modificar filas.
- [ ] Pest verifica niveles 1–6, rechaza 7 incluso al mover un subárbol, y rechaza «Fotos»/«fotos» bajo el mismo padre, incluida la raíz. Otra rama admite el mismo nombre. La tabla propia usa parent_id y la navegación consulta como máximo seis ancestros.
- [ ] Borrar una carpeta no vacía requiere confirmación. Confirmar promueve archivos y subcarpetas directas al padre y conserva los UUID y el total de recursos. Una colisión de nombres conserva el árbol intacto.
- [ ] Intercalar borrado del destino y movimiento de un archivo o carpeta. Si el destino se está borrando o ya se borró, responder 409/422 con motivo y mantener el origen.
- [ ] Ejecutar dos veces el backfill de publicaciones, adjuntos por red, portadas y diseños. Cada par recurso/marca tiene un vínculo; se mantienen las carpetas previas.

### T-03 — Servicio paginado, API v1 y MCP

- **Estado**: borrador
- **Estimación**: 14 h
- **Verificación**: Pest parametrizado por canal con 1.000 vínculos, valores de orden repetidos, cursores ajenos y permisos. Lint OpenAPI minimal.
- RED: pendiente de ejecutar antes de implementar.

**Criterios de aceptación**

- [ ] Web, API y MCP devuelven los mismos UUID por página del ámbito propietario/marca/carpeta. La consulta limita filas en BD y usa CursorPage con desempate único.
- [ ] Listar, crear y organizar carpetas, mover y renombrar recursos tienen paridad, auditoría y permisos. Probar UUID ajeno y denegación del permiso.
- [ ] Cambiar propietario, marca, carpeta u orden invalida el cursor anterior. La concatenación de páginas reproduce el orden esperado.
- [ ] Desde cualquiera de dos marcas del dueño, «Sin clasificar» contiene exactamente sus medios sin marcas. «Añadir a esta marca» crea un vínculo y retira el medio de ambas vistas de huérfanos.
- [ ] GET /api/v1/media y list_media se apoyan en la misma consulta que Recursos; validar los mismos UUID y cursores entre canales y documentar ámbitos y respuestas en OpenAPI.
- [ ] Pest por rol en cada canal: dueño de la marca obtiene 200; colaborador aprobador y ajeno reciben 404, incluso con UUID conocido. Las habilidades nuevas se declaran en app/Mcp/Abilities.php.

### T-04 — Entrada de marca, cuadrícula y lista

- **Estado**: borrador
- **Estimación**: 10 h
- **Verificación**: Pest de ruta y primera página, Node de paginación y theme-ui-palette, E2E responsive de navegación, foco y carga incremental.
- RED: pendiente de ejecutar antes de implementar.

**Criterios de aceptación**

- [ ] «Recursos» abre la ruta de marca con whereUuid. Alternar cuadrícula/lista densa conserva carpeta. Imágenes lazy, vídeo con póster derivado, audio y documentos identificables.
- [ ] Con 1.000 recursos, la primera respuesta y el DOM contienen solo la primera página. Scroll y «Cargar más» alcanzan la siguiente una sola vez. La raíz vacía ofrece subir un archivo.
- [ ] Árbol WAI-ARIA Tree View con nombres y foco visibles. A 360 px se llega a carpetas y acciones por tacto, sin desbordamiento. Ambos temas usan tokens y las transiciones respetan prefers-reduced-motion.
- [ ] Selector del compositor paginado por cursor en Fase 2: con 1.000 vínculos abre solo la primera página y carga las siguientes sin repetir UUID.
- [ ] Prueba de teclado WAI-ARIA Tree View: role=tree/treeitem/group, aria-expanded, aria-level y aria-selected correctos. Flechas, Inicio/Fin, Intro y búsqueda por tecleo navegan por nodos visibles y mantienen el foco.

### T-05 — Subida múltiple, mover y renombrar

- **Estado**: borrador
- **Estimación**: 14 h
- **Verificación**: Node de cola con transporte controlado y E2E responsive con fallo inyectado al vincular y al mover.
- RED: pendiente de ejecutar antes de implementar.

**Criterios de aceptación**

- [ ] Soltar varios archivos en la página o sobre una carpeta muestra el destino. La cola respeta el límite configurado y permite observar progreso, cancelar y reintentar cada archivo.
- [ ] Tras subir y fallar el vínculo, el reintento usa el mismo UUID y se observa una sola transferencia de bytes.
- [ ] Arrastrar y «Mover a…» por teclado o tacto producen el mismo resultado. Mover y renombrar se reflejan sin recargar. Un error revierte el estado visible, restaura el foco y anuncia el resultado.
- [ ] Lote de 50 aceptado y de 51 rechazado; Node observa como máximo tres transferencias en cliente. Web, API y MCP suben a la carpeta indicada y rechazan destinos ajenos.
- [ ] La cuota configurable MEDIA_QUOTA_BYTES parte de 20 GB por propietario. Recursos muestra uso/cuota. Probar dos reservas concurrentes de marcas del mismo dueño y la cancelación: al superar el cupo se recibe un motivo legible antes de cualquier PUT.

## Fase 3 — Búsqueda y acciones

### T-06 — Búsqueda, filtros y orden

- **Estado**: borrador
- **Estimación**: 8 h
- **Verificación**: Node con temporizadores y respuestas invertidas, Pest de paridad con combinaciones de filtros y lint OpenAPI minimal.
- RED: pendiente de ejecutar antes de implementar.

**Criterios de aceptación**

- [ ] Filtrar por nombre, tipo (imagen/vídeo/audio/documento), fecha, tamaño y «sin usar» devuelve los mismos resultados y orden en web, API v1 y MCP.
- [ ] Teclear en ráfaga agrupa peticiones. Cambiar consulta cancela la anterior, descarta su respuesta tardía y reinicia la paginación. Un cursor de otros filtros se rechaza.
- [ ] «Origen: exportación» combina con tipo y orden y produce los mismos UUID en web, API y MCP. Un recurso referenciado por un diseño vigente no figura en «Sin usar».

### T-07 — Detalle, usos y reutilización

- **Estado**: borrador
- **Estimación**: 14 h
- **Verificación**: Pest de usos y aislamiento, E2E responsive de reproductor, códec incompatible y apertura de compositor y Estudio.
- RED: pendiente de ejecutar antes de implementar.

**Criterios de aceptación**

- [ ] El panel lateral reproduce con controles nativos, informa de códecs no admitidos y enumera publicaciones, diseños, kit y otras marcas autorizadas que usan el archivo.
- [ ] «Usar en publicación» abre un borrador con los UUID seleccionados en el mismo orden. «Abrir en el Estudio» abre el recurso compatible. Cerrar el detalle restaura el foco en el origen.
- [ ] Backfill repetible y guardado transaccional de cada revisión mantienen la tabla diseño → recurso. Crear un diseño que usa A y guardar una revisión que lo reemplaza por B actualiza usos y «Sin usar».
- [ ] «Dónde se usa» devuelve por API y MCP los mismos usos visibles que la web. Con permiso insuficiente no se expone el nombre ni el UUID de otra marca; comprobar habilidad MCP en app/Mcp/Abilities.php.

### T-08 — Operaciones en lote y protección de usos

- **Estado**: borrador
- **Estimación**: 12 h
- **Verificación**: Pest de conflictos por ámbito en web/API/MCP, auditoría y lint OpenAPI minimal. E2E responsive con selección múltiple y reversión parcial.
- RED: pendiente de ejecutar antes de implementar.

**Criterios de aceptación**

- [ ] «Quitar de esta marca» comprueba sus usos y conserva el archivo y los demás vínculos. «Borrar el archivo» comprueba todas las protecciones globales e informa del motivo del conflicto.
- [ ] Un lote mixto muestra éxitos y conflictos individuales en una región role=status. El cliente revierte solo los fallidos y conserva el foco.
- [ ] Probar Supr, F2, Ctrl/Cmd+A, flechas, Intro y Esc. La edición de texto conserva sus teclas nativas y las operaciones tienen alternativas táctiles.
- [ ] Un diseño vivo que usa el recurso impide «Quitar de esta marca». El 409 conserva vínculo y archivo. Verificar que la explicación de cualquier conflicto oculta nombres e identificadores de marcas no visibles.
- [ ] Los tres canales aplican límite de 50 y throttle por solicitante: 51 devuelve 422 sin cambios y superar el ritmo devuelve 429. Comprobar habilidades MCP y auditoría.

## Fase 4 — Integración

### T-09 — Árbol y consulta en ambos selectores

- **Estado**: borrador
- **Estimación**: 6 h
- **Verificación**: Node del árbol compartido, E2E responsive del compositor, Identidad y panel del Estudio con varias carpetas y páginas.
- RED: pendiente de ejecutar antes de implementar.

**Criterios de aceptación**

- [ ] Abrir la misma subcarpeta en el selector del compositor y en el panel del Estudio presenta los recursos compatibles a través de la consulta compartida.
- [ ] Buscar, cargar más, elegir y volver al origen funciona a 360 px y con teclado. Cambiar de marca descarta respuestas pendientes de la anterior.

### T-10 — Exportación explícita y carga acotada del Estudio

- **Estado**: borrador
- **Estimación**: 10 h
- **Verificación**: Pest de exportación normal y audiovisual, props Inertia, get_design y biblioteca. E2E de guardado explícito. Reunir evidencia de T-03, T-08 y T-09 al cerrar la tarea original.
- RED: pendiente de ejecutar antes de implementar.

**Criterios de aceptación**

- [ ] Completar una exportación deja intacto el número de vínculos. Guardar explícitamente en Recursos añade el vínculo de forma idempotente.
- [ ] Con dos archivos usados de 1.000, editor y get_design reciben los dos referenciados, y recuperan los demás por cursor bajo demanda.
- [ ] La biblioteca del Estudio abre sin props kit/assets. Tras revisión y pruebas, registrar el cierre en la [T-10 original](../2026-12-04-audit-studio-refactor/tasks.md#t-10--recursos-del-estudio-sin-autoadjuntar-desvincular-y-paginar).
- [ ] Cerrar [D3 de la especificación del Estudio](../2026-12-04-audit-studio-refactor/spec.md#D3) probando también la aceptación audiovisual.
