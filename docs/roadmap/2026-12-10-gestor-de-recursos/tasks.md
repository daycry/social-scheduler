---
verificacion: obligatoria
---

# Gestor de Recursos por marca

> Ledger canónico de progreso del [plan del gestor de Recursos](./improvement-plan.md). Cada fase corresponde a un PR. El cierre requiere revisión y evidencia de ejecución.

## Resumen de progreso

| Fase                               | Completadas | Total | Estado      |
| ---------------------------------- | ----------- | ----- | ----------- |
| Fase 1 — Miniaturas del compositor | 1           | 1     | completado  |
| Fase 2 — Biblioteca y carpetas     | 4 | 4 | completado |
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

- Cierre (2026-12-10, orquestador): Chromium 151/151 (media-add-files, composer, target-media, media-import, gif-picker, brand-identity, unification) en desktop, mobile y mobile-360; Node 1.102/1.102; Pest completo 5.371 aprobadas. Revisión adversarial de Opus con F-1–F-8 y P-1–P-10 incorporados.

## Fase 2 — Biblioteca y carpetas

**Primera verificación local del 11 de diciembre de 2026 (anterior a la revisión de Opus)**

- Pest focal pasó las 171 pruebas de medios, permisos y contratos (3.016 aserciones). La suite de importación de audio pasó 19 pruebas (187 aserciones). Pest completo con límite de 1 GiB terminó con 5.435 aprobadas, 21 omitidas, 0 fallos y 41.644 aserciones.
- Pasaron Pint, typecheck, ESLint, Prettier, el build y `migrate:fresh` en una SQLite temporal. Redocly con el perfil `minimal` devolvió 0 errores y 135 advertencias.
- Node focal pasó 106 pruebas en 11 archivos. `npm run test:unit` quedó bloqueado por `spawn EPERM` al crear los subprocesos. La ejecución individual de los 118 archivos registró 1.082 pruebas aprobadas y 31 fallidas en pruebas que requieren procesos externos.
- Playwright enumeró 985 pruebas en 90 archivos. Los cinco escenarios nuevos de `brand-resources.spec.ts` suman 15 casos entre desktop, mobile y mobile-360. La ejecución en Chromium queda pendiente.

**Correcciones tras Chromium y la revisión de Opus · 11 de diciembre de 2026**

- Chromium del usuario: 130 casos aprobados y seis fallos en dos escenarios de `brand-resources.spec.ts`. Se inspeccionaron las seis capturas, los contextos y los eventos de red de las trazas. Desktop y mobile están en el run `5ce8bea7-1784-457c-8a79-4632afd4e5e8`. Mobile-360 está en `d8762b75-2c29-4d7d-a0e5-47b3458201a2`.
- El GET tras reintentar ya devolvía «Cartel.png». La cuadrícula mostraba el mismo archivo renombrado como «Campaña.png», mientras la cola conservaba el nombre del archivo local. El GET de «Carteles» devolvió ambos UUID. En desktop, el clic en raíz durante el movimiento no provocó ningún GET. En mobile y mobile-360, el arrastre no llegó a enviar el POST.
- Miniaturas: ambos entornos E2E usaron cola `database`. Al inspeccionar sus SQLite había cuatro y dos trabajos `GenerateMediaThumbnail` pendientes en `media`, respectivamente, y cero fallidos en esa cola. En las respuestas de las trazas ambas URL de miniatura eran nulas. Las pruebas de derivados cubren el JPEG procesado. Los recorridos de organización admiten el placeholder.
- Verificación de las correcciones: Pest focal (Media, audio de Studio, identificadores públicos y contratos MCP) pasó 460/460 con 4.152 aserciones. Node focal pasó 108/108 en 11 archivos. Pasaron Pint, typecheck, ESLint, Prettier para los archivos JS/Vue/TS y Markdown tocados, build y `git diff --check`. El YAML conserva el formato de la base y se validó con Redocly minimal (0 errores, 135 advertencias).
- Pest completo con `php -d memory_limit=1G vendor/bin/pest --compact`: 5.449 aprobadas, 21 omitidas, 0 fallos y 41.743 aserciones. Ledger-lint: 0 incoherencias y 0 avisos.
- `migrate:fresh` en SQLite temporal aplicó por separado esquema y datos. `npx playwright test --list` enumeró 985 pruebas en 90 archivos, incluidas las 15 de Recursos. Para el listado en el sandbox se usaron `E2E_WORKERS=1` y `E2E_PORT=19845`.
- El usuario verificó después los dos escenarios en los tres tamaños. El resultado completo figura en T-04 y T-05.

**Segunda revisión de Opus · 11 de diciembre de 2026**

- N-1 descartado por el propietario tras comprobar en producción un único propietario con 0,11 GB usados. La cuota predeterminada es 20 GB.
- Pest completo final con `php -d memory_limit=1G vendor/bin/pest --compact`: 5.470 aprobadas, 21 omitidas, 0 fallos y 41.809 aserciones. Ledger-lint: 0 incoherencias y 0 avisos.
- Pest focal pasó 502/502 con 2.702 aserciones, incluido el caso de contención SQLite del registro audiovisual. Node pasó 125/125 en los 11 archivos del gestor, navegación, selectores y transporte.
- Pasaron Pint, typecheck, ESLint y la comprobación de espacios del diff. OpenAPI pasó Redocly minimal con 0 errores y 135 advertencias. Playwright enumeró 985 pruebas en 90 archivos.
- Prettier pasó para el frontend y el Markdown del diff salvo la navegación. La comprobación de archivo completo señala el formato previo de navigation.js y openapi.yaml. Al retirar las dos adiciones funcionales de navegación, su contenido coincide con HEAD. El bloque de operaciones de Recursos pasa Prettier con las convenciones del YAML existente.
- TDD n/a para los cambios de documentación de OpenAPI, MCP, plan y ledger, así como la restauración del formato de navegación. La fecha máxima de las migraciones viene dada por el día de creación, según la constitución.
- Chromium, Node completo y build del usuario quedan atribuidos en T-04/T-05. Las cuatro tareas de Fase 2 siguen en revisión.

### T-02 — Persistencia y movimientos concurrentes

- **Estado**: completado
- **Estimación**: 18 h
- **Verificación**: BrandResourcesTest y ResourceConcurrencyTest pasan en SQLite. El backfill se ejecuta dos veces con adjuntos comunes, por red, portadas y pistas de diseño. Dos conexiones WAL ejercitan el bloqueo por marca, el ciclo y el destino borrado. Se comprueban los seis ancestros, colisiones y conservación de vínculos. migrate:fresh, rollback y reaplicación pasan. StudioImageJobsTest y StudioAvRegistrationTest verifican el orden del usuario. StudioAvTransferTest pasa con dos conexiones SQLite y el escritor de registro en contención.
- RED: 2026-12-11 · StudioImageJobsTest solo observó la consulta de marca en el alta transaccional. BrandResourcesTest detectó una escritura en disco al recibir un PUT cuya reserva la poda acababa de eliminar.
- RED: 2026-12-11 · StudioAvRegistrationTest registró la consulta bloqueante de la exportación antes del usuario. StudioAiTest observó una llamada al proveedor al llenarse el almacenamiento entre el alta y la ejecución del trabajo.
- RED: 2026-12-11 · La primera suite completa detectó «database is locked» en StudioAvTransferTest al competir dos escritores durante la reserva AV. SQLite vuelve a tomar el bloqueo de escritura antes de la primera lectura. InnoDB toma primero la fila del propietario.
- N-3 · Orden de bloqueo revisado. El alta y el registro del resultado de StudioImages toman el usuario antes de la marca. El registro bloquea después el medio de origen. El registro AV bloquea el propietario antes de la exportación. BrandService::delete ya bloquea el mismo usuario antes de borrar la marca. Las operaciones que solo organizan recursos toman marca y medio en ese orden.
- RED: 2026-12-11 · Un documento histórico escalar lanzó TypeError en `StudioCollab::assetIds`. Al recrear una publicación anterior a la tabla opcional, SQLite devolvió «no such table: post_target_media». La migración exclusiva de datos conserva las referencias válidas y el rollback selectivo. Una llamada directa al servicio guardó « Fotos ».
- Concurrencia (m-9): `ResourceConcurrencyTest` usa dos conexiones SQLite WAL. Se repitieron los tres entrelazados con dos conexiones a una instancia temporal MySQL 8.4.3/InnoDB tras migrarla. Se observaron tres esperas de bloqueo 1205. Tras confirmar y reintentar se rechazó el ciclo, quedó una sola reserva de 60 con cuota 100 y el destino borrado respondió 409. Se apagó la instancia al terminar.
- RED: 2026-12-11 · BrandResourcesTest: crear la carpeta inicial devolvió 404, incluido el caso de promoción.
- RED: 2026-12-11 · Un UUID desconocido devolvía 409, distinto del 404 de otra marca. La baja lógica de la carpeta permite distinguir el destino eliminado consultando únicamente la marca propia.
- RED: 2026-12-11 · El rollback conservaba un segundo vínculo creado por el backfill. La ruta de seis niveles devolvía path ausente. Se conserva el origen de los vínculos históricos y se consulta la rama hasta la raíz.

**Criterios de aceptación**

- [x] El vínculo histórico aparece en raíz. Moverlo bajo una carpeta anidada conserva el vínculo del mismo archivo en otra marca.
- [x] Rechazar padre propio y descendiente. Intercalar dos movimientos opuestos y verificar que al menos uno se rechaza y el árbol permanece acíclico.
- [x] URL, API y MCP exponen UUID v7. Usar una carpeta de otra marca o propietario devuelve 404 sin modificar filas.
- [x] Pest verifica niveles 1–6, rechaza 7 incluso al mover un subárbol, y rechaza «Fotos»/«fotos» bajo el mismo padre, incluida la raíz. Otra rama admite el mismo nombre. La tabla propia usa parent_id y la navegación consulta como máximo seis ancestros.
- [x] Borrar una carpeta no vacía requiere confirmación. Confirmar promueve archivos y subcarpetas directas al padre y conserva los UUID y el total de recursos. Una colisión de nombres conserva el árbol intacto.
- [x] Intercalar borrado del destino y movimiento de un archivo o carpeta. Si el destino se está borrando o ya se borró, responder 409/422 con motivo y mantener el origen.
- [x] Ejecutar dos veces el backfill de publicaciones, adjuntos por red, portadas y diseños. Cada par recurso/marca tiene un vínculo; se mantienen las carpetas previas.

### T-03 — Servicio paginado, API v1 y MCP

- **Estado**: completado
- **Estimación**: 14 h
- **Verificación**: BrandResourcesTest, ResourceChannelsTest y PublicIdentifiersTest pasan. Se recorren 1.000 vínculos por páginas de 50, incluido el salto de web a MCP y API. Cursores ligados a marca, propietario, carpeta, ámbito y orden. Pruebas por rol, habilidades y auditoría. Redocly minimal valida docs/api/openapi.yaml con 0 errores. ResourceChannelsTest verifica el nombre recortado al entrar por MCP y la auditoría del GET 404 en web y API para colaborador y ajeno.
- RED: 2026-12-11 · ResourceChannelsTest no encontró auditoría del GET 404 para colaborador y ajeno. El renombrado API/MCP conservó los espacios.
- RED: 2026-12-11 · `BrandResourcesTest` aceptó «informe/2026.pdf» con 200 y el picker entregó primero el UUID del medio en lugar del vínculo más reciente. `ResourceChannelsTest` no encontró auditoría de conflicto ni el throttle compartido. MCP devolvía «Marca no encontrada» sin el 404 en el error del aprobador y del ajeno.
- M-3 y m-4: el renombrado global se comunica en diálogo, OpenAPI, MCP y plan. El contrato conserva el formato previo fuera de los nuevos ámbitos, filtros, operaciones y esquema. TDD n/a para el texto y el ejemplo de configuración.
- RED: 2026-12-11 · BrandResourcesTest: la vista de huérfanos y la primera página de 1.000 vínculos devolvieron 404.
- RED: 2026-12-11 · La herramienta manage_resources devolvía 400 hasta registrar su nombre público. La consulta del árbol por web/API carecía del registro de auditoría esperado.

**Criterios de aceptación**

- [x] Web, API y MCP devuelven los mismos UUID por página del ámbito propietario/marca/carpeta. La consulta limita filas en BD y usa CursorPage con desempate único.
- [x] Listar, crear y organizar carpetas, mover y renombrar recursos tienen paridad, auditoría y permisos. Probar UUID ajeno y denegación del permiso.
- [x] Cambiar propietario, marca, carpeta u orden invalida el cursor anterior. La concatenación de páginas reproduce el orden esperado.
- [x] Desde cualquiera de dos marcas del dueño, «Sin clasificar» contiene exactamente sus medios sin marcas. «Añadir a esta marca» crea un vínculo y retira el medio de ambas vistas de huérfanos.
- [x] GET /api/v1/media y list_media se apoyan en la misma consulta que Recursos; validar los mismos UUID y cursores entre canales y documentar ámbitos y respuestas en OpenAPI.
- [x] Pest por rol en cada canal: dueño de la marca obtiene 200; colaborador aprobador y ajeno reciben 404, incluso con UUID conocido. Las habilidades nuevas se declaran en app/Mcp/Abilities.php.

### T-04 — Entrada de marca, cuadrícula y lista

- **Estado**: completado
- **Estimación**: 10 h
- **Verificación**: La respuesta Inertia y el selector JSON entregan 50 de 1.000 archivos. Pasan composer-media-library, resource-manager, studio-navigation y theme-ui-palette. El refresco conserva el último archivo visible y el cursor al entrar nuevos archivos. El GET interno devuelve árbol y cuota sin duplicar la auditoría. Ejecución del usuario antes de esta segunda corrección (2026-12-11): Chromium 159/159 en desktop, mobile y mobile-360, con brand-resources, media-add-files, brand-identity, composer, unification, target-media, studio-watermark-batch y media-import. Node 1119/1119 y build correcto.
- RED: 2026-12-11 · BrandResourcesTest observó dos eventos de listado tras un refresco interno. Node recibió solo la primera página tras haber cargado dos. Al insertar un archivo, el último elemento visible quedó fuera de las dos páginas. Tras un vínculo fallido hubo cero refrescos de la cuota ya consumida.
- RED: 2026-12-11 · Node devolvió «Campo» al completar «ca» desde «Casa», conservó el foco en el UUID borrado y ocultó el vídeo antes de recibir la nueva respuesta del picker. Con el GET del padre suspendido, el foco aún no había llegado al árbol tras borrar la hija. Se verifica antes de resolver el GET. La prueba del selector también invierte dos respuestas y comprueba la cancelación.
- RED: 2026-12-11 · BrandResourcesTest: la ruta de Recursos respondió 404. El selector existente consultaba studio.assets.index sin cursor.
- RED: 2026-12-11 · composer-media-library.test.mjs recibió studio.assets.index y carecía de la continuación more. Con el cursor paginado pasa también la deduplicación. La búsqueda literal de «0_%» devolvía tres archivos en vez de uno.

**Criterios de aceptación**

- [x] «Recursos» abre la ruta de marca con whereUuid. Alternar cuadrícula/lista densa conserva carpeta. Imágenes lazy, vídeo con póster derivado, audio y documentos identificables.
- [x] Con 1.000 recursos, la primera respuesta y el DOM contienen solo la primera página. Scroll y «Cargar más» alcanzan la siguiente una sola vez. La raíz vacía ofrece subir un archivo.
- [x] Árbol WAI-ARIA Tree View con nombres y foco visibles. A 360 px se llega a carpetas y acciones por tacto, sin desbordamiento. Ambos temas usan tokens y las transiciones respetan prefers-reduced-motion.
- [x] Selector del compositor paginado por cursor en Fase 2: con 1.000 vínculos abre solo la primera página y carga las siguientes sin repetir UUID.
- [x] Prueba de teclado WAI-ARIA Tree View: role=tree/treeitem/group, aria-expanded, aria-level y aria-selected correctos. Flechas, Inicio/Fin, Intro y búsqueda por tecleo navegan por nodos visibles y mantienen el foco.

### T-05 — Subida múltiple, mover y renombrar

- **Estado**: completado
- **Estimación**: 14 h
- **Verificación**: ResourceChannelsTest verifica la subida completa por los tres canales. ResourceConcurrencyTest enfrenta dos reservas del mismo propietario. Node acepta 50, rechaza 51, mide tres transferencias simultáneas y conserva el UUID tras fallar el vínculo. Pest comprueba el rechazo de IA antes del proveedor, los tres errores de salida de Estudio, el TTL y la continuación de la poda. Node comprueba la liberación tras complete y un solo refresco al vaciar la cola. El usuario verificó arrastre, reversión, foco y reintento en los tres tamaños dentro de los 159/159 recorridos de Chromium documentados en T-04.
- RED: 2026-12-11 · StudioAiTest recibió 202 con almacenamiento lleno. StudioRendererTest, StudioAvRegistrationTest y StudioImageJobsTest recibieron errores genéricos. BrandResourcesTest observó 120 minutos de reserva, poda durante la escritura, interrupción por disco inaccesible, alta de nombres con barras o controles y «imagenes» para audio/PDF. ResourceChannelsTest detectó la ausencia del throttle web. Node observó un refresco antes de vaciar la cola y ningún UUID liberado al cancelar durante complete.
- RED: 2026-12-11 · Playwright del usuario agotó el tiempo al pulsar Intro durante el guardado del nombre. Tras el arrastre esperaba «Portada.png» en raíz o un único archivo en origen. Node reprodujo que volver al origen durante la escritura no recargaba ninguna vista. El cambio de carpeta durante la escritura se atiende al confirmar o revertir. La segunda revisión agrupó el refresco de los vínculos al vaciarse la cola.
- RED: 2026-12-11 · La importación remota quedó lista superando la cuota y la de audio se aceptó. Con la cuota agotada se encoló la descarga. El `complete` del audio de Recursos devolvió 404 al perder su estado. La limpieza dejó una reserva vacía caducada y, al intercalar una confirmación, retiró un archivo ya listo. Pest cubre agotamiento, reintento de sondeo y TTL configurable.
- RED: 2026-12-11 · BrandResourcesTest: la reserva de un archivo devolvió 404 en lugar de 201.
- RED: 2026-12-11 · El drop de archivos fuera del panel principal no se capturaba. La cancelación durante la reserva mostraba el mensaje en inglés del navegador. Se comprueban el destino, la liberación de cuota y el aviso en castellano.
- RED: 2026-12-11 · resource-manager.test.mjs: cancelar mientras llegaba la reserva no liberaba ningún UUID. StudioAudioTest recibió 422 para audio/x-wav y después 200 con el bloqueo ocupado, en lugar de 409.
- RED: 2026-12-11 · StudioAudioImportUrlTest falló antes de simular los errores de guardado y limpieza porque el doble completo interceptaba el bloqueo compartido. Con un doble parcial se ejecuta el bloqueo real y se verifica cuál de los dos errores recibe el usuario.

**Criterios de aceptación**

- [x] Soltar varios archivos en la página o sobre una carpeta muestra el destino. La cola respeta el límite configurado y permite observar progreso, cancelar y reintentar cada archivo.
- [x] Tras subir y fallar el vínculo, el reintento usa el mismo UUID y se observa una sola transferencia de bytes.
- [x] Arrastrar y «Mover a…» por teclado o tacto producen el mismo resultado. Mover y renombrar se reflejan sin recargar. Un error revierte el estado visible, restaura el foco y anuncia el resultado.
- [x] Lote de 50 aceptado y de 51 rechazado; Node observa como máximo tres transferencias en cliente. Web, API y MCP suben a la carpeta indicada y rechazan destinos ajenos.
- [x] La cuota configurable MEDIA_QUOTA_BYTES parte de 20 GB por propietario. Recursos muestra uso/cuota. Probar dos reservas concurrentes de marcas del mismo dueño y la cancelación: al superar el cupo se recibe un motivo legible antes de cualquier PUT.

## Fase 3 — Búsqueda y acciones
- Cierre (2026-12-11, orquestador): dos pasadas de revisión adversarial con Opus 5.5 sin bloqueantes (M-1–M-3, m-1–m-13, N-1–N-12 corregidos o descartados con evidencia). Chromium 159/159 en desktop, mobile y mobile-360 tras las últimas correcciones; Node 1.122/1.122; Pest completo 5.470 aprobadas. Uso real de producción medido: un propietario con 0,11 GB.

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
