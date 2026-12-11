---
verificacion: obligatoria
---

# Gestor de Recursos por marca

> Ledger canónico de progreso del [plan del gestor de Recursos](./improvement-plan.md). Cada fase corresponde a un PR. El cierre requiere revisión y evidencia de ejecución.

## Resumen de progreso

| Fase                               | Completadas | Total | Estado      |
| ---------------------------------- | ----------- | ----- | ----------- |
| Fase 1 — Miniaturas del compositor | 1           | 1     | completado  |
| Fase 2 — Biblioteca y carpetas     | 4           | 4     | completado  |
| Fase 3 — Búsqueda y acciones       | 3 | 3 | completado |
| Fase 4 — Integración               | 2 | 2 | completado |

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

- Cierre (2026-12-11, orquestador): dos pasadas de revisión adversarial con Opus 5.5 sin bloqueantes (M-1–M-3, m-1–m-13, N-1–N-12 corregidos o descartados con evidencia). Chromium 159/159 en desktop, mobile y mobile-360 tras las últimas correcciones; Node 1.122/1.122; Pest completo 5.470 aprobadas. Uso real de producción medido: un propietario con 0,11 GB.

## Fase 3 — Búsqueda y acciones

**Segunda revisión de Opus · 11 de diciembre de 2026.** El detalle de los rojos y su verificación figura en T-06, T-07 y T-08. Pest completo con `php -d memory_limit=1G vendor/bin/pest --compact`: 5.512 aprobadas, 21 omitidas, 42.099 aserciones y cero fallos. Pasaron Pint, typecheck, ESLint, `npm run format:check` y `git diff --check`. Ledger-lint: 0 incoherencias y 0 avisos.

Histórico de la verificación local del 11 de diciembre de 2026 en `feat/gestor-recursos-fase-3`.

**Correcciones tras Chromium y la revisión de Opus, 2026-12-11**

- E2E y A11y-1/2. Las nueve etiquetas identifican su control en el HTML renderizado. Seleccionar alterna por clic, Intro o espacio y conserva el resto. Ctrl/Cmd + flechas mueve el foco. La barra tiene rol toolbar, los resultados y la selección comparten un anuncio, y Retroceso/Cmd+Retroceso abre la misma confirmación que Supr.
- B-1/4/9/10 y T-1. El lote de borrado [A, B, P] conserva el primer éxito, registra y comunica el error interno de B y responde 404 para P pendiente. Audita cada UUID. El conflicto de diseño se refiere también al historial. Se verifica el error global MCP, la independencia del cupo de compose y el aislamiento de usos y lotes con un segundo token y recursos de ambos propietarios.
- D-1/2 y M-1. El índice revisión → medio se consulta una vez para lotes de 1 y 6 archivos. Una FK protege la revisión intercalada. La procedencia se filtra mediante exportación → medio. El backfill independiente procesa 100 filas por bloque y hasta 200 UUID por consulta, filtra por propietario y puede repetirse.
- B-2 y D-3. El detalle y «Sin usar» incluyen series, autolistas, marcas de agua pendientes o reintentables, exportaciones recientes y diseños archivados o historial. Los usos históricos son informativos al quitar un vínculo. El detalle entrega el total y los primeros 50 usos ordenados con nombres de hasta 120 caracteres.
- B-3/5/6/7/8. Batch y compositor aceptan UUID en mayúsculas. Los días se calculan en la zona de la marca y la consulta global en UTC. El detalle ofrece «Crear diseño con esta imagen», distingue red/HTTP de códec mediante el reproductor nativo y conserva el foco del diálogo tras un fallo de compose.
- Pest focal en SQLite, 100/100. Incluye ResourceDiscoveryTest, BrandKitResourcesTest, MediaProbeSecurityTest, StudioChartRendererTest y StudioRendererTest. Suite completa con `php -d memory_limit=1G vendor/bin/pest --compact`, 5.498 aprobadas, 21 omitidas, 42.059 aserciones y cero fallos.
- `migrate:fresh` pasó en SQLite temporal y en una instancia MySQL 8.4.3 aislada en Temp. ResourceDiscoveryTest pasó también en MySQL, 28/28, incluidas las dos ejecuciones del backfill sobre datos previos.
- Node focal, 50/50. Pasaron Pint, typecheck, ESLint, `npm run format:check`, build y `git diff --check`. Redocly minimal validó OpenAPI con cero errores y 135 avisos. Ledger-lint dio 0 incoherencias y 0 avisos.
- `npx playwright test --list` descubrió 997 casos en 90 archivos, incluidos los 27 de Recursos en desktop, mobile y mobile-360. Pendiente la ejecución en Chromium del usuario y la conformidad de Opus sobre el diff corregido. Repetir con `npx playwright test tests/e2e/brand-resources.spec.ts`.

**Verificación anterior a estas correcciones**

- Pest focal en serie, 428/428. Suite completa con `php -d memory_limit=1G vendor/bin/pest --compact`, 5.485 aprobadas, 21 omitidas y 41.973 aserciones. La ejecución en serie evitó la interferencia de dos procesos Pest sobre el disco de pruebas.
- Node focal, 78/78. Pasaron Pint, typecheck, ESLint, Prettier de los archivos de frontend y del ledger, `npm run format:check` y la compilación local con `npm run build`.
- SQLite temporal verificó `migrate:fresh`, la ausencia de la tabla tras el rollback de esta migración y su reaplicación. Redocly minimal validó OpenAPI con cero errores y los mismos 135 avisos que en HEAD. Se formatearon los cuatro bloques de contrato editados. El chequeo Prettier del YAML completo sigue señalando el formato histórico.
- Playwright enumeró 997 pruebas en 90 archivos. Para descubrirlas en el sandbox se usaron `E2E_WORKERS=1` y un puerto fijo. Los cuatro recorridos nuevos llevan `@responsive` y se enumeran en desktop, mobile y mobile-360. Pendientes de ejecución por el usuario y de revisión por Opus antes del cierre.
- Recorrido de aceptación y regresión del compositor: `npx playwright test tests/e2e/brand-resources.spec.ts tests/e2e/media-add-files.spec.ts --grep '@responsive'`. El caso audiovisual genera un MP3 y un MP4 con ffmpeg, reproduce ambos y comprueba el aviso al sustituir la fuente por datos incompatibles.

### T-06 — Búsqueda, filtros y orden

- **Estado**: completado
- RED: 2026-12-11 · ResourceDiscoveryTest, «sin usar excluye los logos reintentables», encontró una subconsulta de exportaciones correlacionada por UUID para cada archivo.
- Verificación (segunda revisión de Opus, 2026-12-11): «Sin usar» aplica una subconsulta independiente de logos por propietario. El caso con exportación fallida, logo nulo y exportación lista pasa en SQLite y MySQL 8.4.3.
- **Estimación**: 8 h
- **Verificación**: ResourceDiscoveryTest comprueba límites inclusivos de fecha y bytes, nombre literal, tipo, exportación, uso y orden entre web, API v1 y MCP. Cambiar el tamaño máximo invalida el cursor. En Node, temporizadores controlados y respuestas invertidas comprueban cancelación inmediata, conservación de filas y reinicio en la primera página. Redocly minimal valida el contrato.
- RED: 2026-12-11 · Chromium 165/168, tres timeouts de 60 s al buscar la etiqueta exacta Tipo. Node detectó las etiquetas sin for. Pest incluyó el extremo UTC incorrecto en el cambio a horario de verano y no encontró el índice de exportaciones.
- RED: 2026-12-11 · ResourceDiscoveryTest devolvió cuatro UUID para dos exportaciones esperadas. resource-discovery no disponía de búsqueda diferida. Al volver al filtro inicial dentro del debounce se pidió indebidamente otra página con cursor. La búsqueda literal de «recent» se descartaba junto con el orden predeterminado.

**Criterios de aceptación**

- [x] Filtrar por nombre, tipo (imagen/vídeo/audio/documento), fecha, tamaño y «sin usar» devuelve los mismos resultados y orden en web, API v1 y MCP.
- [x] Teclear en ráfaga agrupa peticiones. Cambiar consulta cancela la anterior, descarta su respuesta tardía y reinicia la paginación. Un cursor de otros filtros se rechaza.
- [x] «Origen: exportación» combina con tipo y orden y produce los mismos UUID en web, API y MCP. Un recurso referenciado por un diseño vigente no figura en «Sin usar».

### T-07 — Detalle, usos y reutilización

- **Estado**: completado
- RED: 2026-12-11 · ResourceDiscoveryTest observó «table already exists» en los dos reintentos parciales, la ausencia de studio:reindex-resources y el ID antiguo después de rewrite con y sin checkpoint. Los UUID en mayúsculas devolvieron 404 en web/API y error MCP en carpeta y sin clasificar. En resource-manager.test.mjs el diagnóstico envió HEAD en lugar de GET.
- Verificación (segunda revisión de Opus, 2026-12-11): pasan los dos reintentos parciales, dos ejecuciones consecutivas del comando sobre datos antiguos, rewrite con y sin checkpoint y los seis casos de UUID en mayúsculas. ResourceDiscoveryTest en MySQL 8.4.3: 42/42. Node focal: 32/32, incluidos GET con Range y cancelación del cuerpo. migrate:fresh pasó en SQLite y MySQL temporales.
- **Estimación**: 14 h
- **Verificación**: ResourceDiscoveryTest comprueba el reemplazo A → B, el backfill doble, la restauración de un diseño archivado y el detalle en los tres canales. El compositor recibe y muestra los adjuntos en orden. Los E2E de reproducción, aviso de códec, apertura y retorno del foco están enumerados en los tres proyectos de Chromium, pendientes de ejecución por el usuario.
- RED: 2026-12-11 · Dos pruebas Node independientes observaron que un MIME rechazado seguía recibiendo la URL y que un HTTP 404 comunicado por el reproductor como código 4 se mostraba como fallo de códec.
- RED: 2026-12-11 · La suite completa detectó una consulta de medios innecesaria en exportaciones SVG sin archivos (3 consultas frente al máximo de 2) y un acceso a media_assets en el render aislado de gráficos. MediaProbeSecurityTest recibió QueryException en lugar del conflicto de dominio al simular una FK intercalada.
- RED: 2026-12-11 · El backfill recibió SQLSTATE 23000 al encontrar el mismo UUID con distinta capitalización en dos bloques. El caso usa también referencias desaparecidas, ajenas y malformadas en las tres fuentes.
- RED: 2026-12-11 · Pest obtuvo null para series, autolista, historial y marca de agua, omitió total y no encontró la migración de datos independiente. Node no encontró el texto de creación de diseño y detectó el retorno de foco al exterior tras fallar compose.
- RED: 2026-12-11 · ResourceDiscoveryTest observó la ausencia de studio_design_resources, 404 al consultar los usos y la prop initialMedia ausente. El detalle del recurso sin clasificar usado en una publicación devolvió 404. Tras restaurar un diseño previamente desvinculado, su recurso seguía devolviendo 404.

**Criterios de aceptación**

- [x] El panel lateral reproduce con controles nativos, informa de códecs no admitidos y enumera publicaciones, diseños, kit y otras marcas autorizadas que usan el archivo.
- [x] «Usar en publicación» abre un borrador con los UUID seleccionados en el mismo orden. «Crear diseño con esta imagen» crea un diseño a partir del recurso compatible. Cerrar el detalle restaura el foco en el origen.
- [x] Backfill repetible y guardado transaccional de cada revisión mantienen la tabla diseño → recurso. Crear un diseño que usa A y guardar una revisión que lo reemplaza por B actualiza usos y «Sin usar».
- [x] «Dónde se usa» devuelve por API y MCP los mismos usos visibles que la web. Con permiso insuficiente no se expone el nombre ni el UUID de otra marca; comprobar habilidad MCP en app/Mcp/Abilities.php.

### T-08 — Operaciones en lote y protección de usos

- **Estado**: completado
- Pendiente en la [T-11 del Estudio](../2026-12-04-audit-studio-refactor/tasks.md#t-11--eliminar-definitivamente-diseños-y-exportaciones): el borrado definitivo de un diseño archivado deberá liberar también sus referencias históricas.
- RED: 2026-12-11 · ResourceDiscoveryTest encontró la revisión aún indexada inmediatamente antes de la cascada de cuenta, un 409 sin nombre ni instrucción para el diseño archivado, una poda interrumpida por «disk I/O error» y HTTP 500 al simular un bloqueo en el borrado individual.
- Verificación (segunda revisión de Opus, 2026-12-11): el borrado de cuenta libera la FK antes de la cascada. El 409 del historial identifica el diseño archivado y cómo liberar el archivo. Una excepción SQL conserva el archivo afectado y permite podar el siguiente. El bloqueo en destroy devuelve 409 y conserva el vínculo. Las cuatro suites focales de medios pasaron en SQLite (100/100).
- **Estimación**: 12 h
- **Verificación**: ResourceDiscoveryTest verifica 51 → 422, frecuencia → 429, habilidades de consulta y lote, auditoría por UUID y canal, éxitos, conflictos y protección de historial. Node comprueba clic con modificadores, intervalo, atajos y reversión del elemento protegido. La comprobación de foco, tacto y geometría a 360 px queda pendiente en Chromium.
- RED: 2026-12-11 · Al unificar la región de estado, Node detectó que un error de subida solo se anunciaba como texto oculto. El estado vuelve a mostrar el motivo visible junto al reintento de la fila. La prueba de revisión intercalada recibió 200 hasta incorporar la protección relacional.
- RED: 2026-12-11 · Pest recibió HTTP 500 para el lote mixto, 404 para UUID en mayúsculas y 429 tras diez compose. La auditoría MCP carecía del error del lote y el historial hacía seis consultas para seis elementos. Node observó que Intro abría el detalle, el clic perdía el resto de la selección y Retroceso no abría la confirmación. La barra carecía de role=toolbar.
- RED: 2026-12-11 · ResourceDiscoveryTest recibió 404 en el lote protegido y al enviar 51 UUID. MCP rechazó la acción batch. Tras desvincular un diseño archivado, borrar desde otra marca devolvió 200 en lugar de 409. MCP marcó como exitoso un lote íntegramente en conflicto. resource-manager no tenía el manejador de atajos y faltaba la selección ordenada por intervalo. Pulsar el nombre de una tarjeta dejaba el foco fuera de la selección. Los 429 de web y API carecían de Retry-After.

**Criterios de aceptación**

- [x] «Quitar de esta marca» comprueba sus usos y conserva el archivo y los demás vínculos. «Borrar el archivo» comprueba todas las protecciones globales e informa del motivo del conflicto.
- [x] Un lote mixto muestra éxitos y conflictos individuales en una región role=status. El cliente revierte solo los fallidos y conserva el foco.
- [x] Probar Supr, F2, Ctrl/Cmd+A, flechas, Intro y Esc. La edición de texto conserva sus teclas nativas y las operaciones tienen alternativas táctiles.
- [x] Un diseño vivo que usa el recurso impide «Quitar de esta marca». El 409 conserva vínculo y archivo. Verificar que la explicación de cualquier conflicto oculta nombres e identificadores de marcas no visibles.
- [x] Los tres canales admiten hasta 50 UUID, con 422 para un lote de 51. Move, unlink y delete comparten un cupo de diez lotes por minuto y solicitante, con 429 al superarlo. Compose queda fuera del cupo. Comprobar habilidades MCP y auditoría.
- Cierre (2026-12-11, orquestador): revisión adversarial de Opus 5.5 (B-1, D-1, A11y-1 y menores corregidos). Chromium 171/171 en desktop, mobile y mobile-360 (brand-resources, media-add-files, brand-identity, composer, unification, target-media, studio-watermark-batch, media-import); Node 1.139/1.139; Pest completo 5.498 aprobadas; migrate:fresh en SQLite y MySQL 8.4.

## Fase 4 — Integración

El 11 de diciembre de 2026 el orquestador registró 1.138/1.138 pruebas de Node, build correcto y 304/314 E2E de Chromium en escritorio, móvil y móvil de 360 px antes de las correcciones de Opus. La repetición registrada por el usuario pasó 320/320.

Después de las correcciones pasaron 188 pruebas focales de Node en 15 archivos y 425 de Pest con 3.603 aserciones. Pest completo con 1 GB terminó en 398,96 s con 5.526 aprobadas, 21 omitidas y 42.259 aserciones. Pasaron Pint, typecheck, ESLint, Prettier, la migración desde cero en SQLite y la comprobación de espacios del diff. OpenAPI minimal dio cero errores y 133 avisos. Playwright enumeró 1.011 casos en 90 archivos.

El ledger del gestor pasa ledger-lint con 0 incoherencias y 0 avisos. El del Estudio pasa con 0/0 al usar `--umbral-bytes 131072`. Con el umbral estándar de 60.000 bytes conserva el aviso previo de tamaño. El archivador en seco confirmó que las 14 fases contienen tareas abiertas y que no hay historial cerrado para extraer.

Las trazas de Chromium mostraron tres carreras. Guardar durante la lectura de la imagen permitía recargar sin enviar el PATCH. El diálogo de borrado tomaba el recuento anterior al traslado del diseño a la carpeta. La sustitución de foto recibía los bytes después de elegir otra capa. El diálogo de borrado y la comprobación de selección al sustituir la foto ya existían en HEAD. En presentación las aserciones de píxeles pasaron y falló la pantalla completa de la segunda ventana de audiencia. El controlador de pantalla completa también existía en HEAD. El fallo local de subtítulos fue la ausencia de pdftoppm.

Segunda revisión de Opus sobre 6dc6f750 (11 de diciembre de 2026). Pasaron BrandResourcesTest (33 pruebas), Node focal (100 pruebas), Pint, typecheck, ESLint y formato. Pest completo con 1 GB terminó en 405,71 s con 5.528 aprobadas, 21 omitidas y 42.289 aserciones. OpenAPI validó con 133 avisos y Playwright enumeró 1.011 casos en 90 archivos. El 320/320 de Chromium corresponde a la ejecución del usuario anterior a las nuevas aserciones de foco.

### T-09 — Árbol y consulta en ambos selectores

- **Estado**: completado
- **Estimación**: 6 h
- **Verificación**: BrandResourcesTest comprueba carpeta, tipo, cursor y aislamiento. Node comprueba navegación, orden, foco, deduplicación, cancelación y descarte al cambiar de marca. Playwright descubre los recorridos de subida a Campañas / Verano, búsqueda global y segunda página con teclado. Otro caso abre el compositor y el panel del Estudio y compara la URL y los parámetros de sus consultas. El usuario verificó estos recorridos en Chromium dentro de la ejecución de 320/320 en los tres tamaños. En la segunda revisión, Pest cubre PUT y complete con y sin ffprobe y los tipos fijos por carpeta. Node comprueba la protección de salida durante la transferencia. El recorrido del editor incluye nuevas aserciones de foco al ocultar, bloquear y reordenar una capa.
- RED: 2026-12-11 · BrandResourcesTest obtuvo 500 al enviar el WAV con ffprobe ausente y dos filas en vez de una en las carpetas de los selectores de audio e imagen. composer-media-library recibió un tipo de contexto nulo en Identidad y ningún indicador de subida al remontar el panel.
- RED: 2026-12-11 · studio-editor-readiness observó Capas inerte durante el reemplazo y permitió ambas salidas del editor con una transferencia activa. El guard del compositor dejó pasar la navegación con el formulario limpio y la subida activa.
- RED: 2026-12-11 · Chromium encontró cero capas al recargar. La traza muestra el clic en Guardar durante el GET del PNG y ninguna petición PATCH. El reemplazo de foto terminó después del cambio de selección. El selector mostró «Imagen no disponible» antes de procesar la cola media.
- RED: 2026-12-11 · BrandResourcesTest recibió folder_id nulo y quota en picker. StudioCollaborationTest recibió folders del dueño y cero filas con unused y origin. Node recibió MIME vacío para m4a y el selector cerraba sin consultar por las transferencias.
- RED: 2026-12-11 · BrandResourcesTest devolvió 422 al abrir una carpeta en picker y studio. Node resource-manager no encontró el explorador compartido en el compositor.

**Criterios de aceptación**

- [x] Abrir la misma subcarpeta en el selector del compositor y en el panel del Estudio presenta los recursos compatibles a través de la consulta compartida.
- [x] Buscar, cargar más, elegir y volver al origen funciona a 360 px y con teclado. Cambiar de marca descarta respuestas pendientes de la anterior.

### T-10 — Exportación explícita y carga acotada del Estudio

- **Estado**: completado
- **Estimación**: 10 h
- **Verificación**: StudioBridgeTest, StudioRendererTest y StudioAvRegistrationTest cubren registro, render y aceptación audiovisual. StudioApiMcpTest guarda un documento v2 con imagen y pista, comprueba los dos UUID entre 1.000, el cursor y las props de biblioteca. ResourceDiscoveryTest prueba por web, API y MCP el conflicto del diseño vivo, el vínculo libre y la conservación del original. StudioCollaborationTest confirma paginación y lectura con Bearer por diseño para un editor compartido y denegación para lectores y ajenos. Node verifica el reintento de guardado y la carga de recursos al recuperar revisiones. El E2E del lote guarda el segundo formato y verifica en la base de datos que solo ese formato queda vinculado. El usuario verificó este recorrido en Chromium dentro de la ejecución de 320/320 en los tres tamaños. En la segunda revisión, Node comprueba la sincronización de la revisión tras un fallo de lectura de recursos, el reintento tras dos fallos y un único guardado para dos pulsaciones de Ctrl+S durante una acción.
- RED: 2026-12-11 · studio-editor-readiness conservó la revisión 4 tras restaurar la 5 con un fallo de lectura de recursos. Dos pulsaciones de Ctrl+S durante una acción terminaron sin enviar el guardado. Con dos lecturas fallidas seguía mostrando la revisión 4 y el documento antiguo. Studio-editor-structure contó 40 declaraciones al situar la espera en la página, por lo que el guardado diferido pasó al composable.
- TDD n/a: G-6 y G-7 actualizan la evidencia, el mapa de rutas y el esquema OpenAPI.
- RED: 2026-12-11 · El lote montado carecía de la acción de guardado. get_design falló con una referencia desvinculada y su esquema omitía sort. Las rutas web antiguas seguían registradas. Las acciones de guardado y publicación aceptaron campos desconocidos con 200 y 201.
- RED: 2026-12-11 · StudioApiMcpTest recibió 1.000 recursos en get_design y kit en la biblioteca. StudioRendererTest, StudioBridgeTest y StudioAvRegistrationTest observaron un vínculo automático en vez de cero.
- RED: 2026-12-11 · get_design con view=resources seguía devolviendo el documento completo y carecía de la página media del editor compartido.
- RED: 2026-12-11 · Tras fallar el vínculo, el diálogo generó tres veces la imagen de la misma revisión. Al recuperar una revisión, Node detectó una segunda lectura pese a tener los archivos en la respuesta. Identidad devolvió 404 al cargar un kit antiguo con un logotipo desvinculado.

**Criterios de aceptación**

- [x] Completar una exportación deja intacto el número de vínculos. Guardar explícitamente en Recursos añade el vínculo de forma idempotente.
- [x] Con dos archivos usados de 1.000, editor y get_design reciben los dos referenciados, y recuperan los demás por cursor bajo demanda.
- [x] La biblioteca del Estudio abre sin props kit/assets. Tras revisión y pruebas, registrar el cierre en la [T-10 original](../2026-12-04-audit-studio-refactor/tasks.md#t-10--recursos-del-estudio-sin-autoadjuntar-desvincular-y-paginar).
- [x] Cerrar [D3 de la especificación del Estudio](../2026-12-04-audit-studio-refactor/spec.md#D3) probando también la aceptación audiovisual.
- Cierre (2026-12-11, orquestador): revisión adversarial de Opus 5.5 (cinco mayores y nueve menores corregidos). Chromium 320/320 en desktop, mobile y mobile-360 (todos los studio*.spec.ts salvo studio-captions, que requiere pdftoppm no instalado en local, más brand-resources, brand-identity, media-add-files, composer, target-media, unification y media-import); Node 1.143/1.143; Pest completo 5.526 aprobadas.

