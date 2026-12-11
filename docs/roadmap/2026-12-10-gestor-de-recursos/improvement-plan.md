---
verificacion: obligatoria
---

# Gestor de Recursos por marca

Reutilizar los archivos de una marca al preparar publicaciones y diseños. El primer PR entrega la vista previa para la demo de Google. Los otros tres PR son incrementales. Las estimaciones incluyen desarrollo, TDD y verificación por tarea. El [ledger canónico](./tasks.md) recoge los estados, las pruebas y el desglose de horas.

| Fase / PR                                   | Tareas      | Estimación |
| ------------------------------------------- | ----------- | ---------: |
| 1. Miniaturas del compositor                | T-01        |       12 h |
| 2. Biblioteca por marca y carpetas          | T-02 a T-05 |       56 h |
| 3. Encontrar, reutilizar y retirar recursos | T-06 a T-08 |       34 h |
| 4. Integración del compositor y del Estudio | T-09 y T-10 |       16 h |

**Estimación total de 118 h.**

## Fase 1. Vista previa en el compositor

**T-01. 12 h · Derivados y compositor.** Al finalizar la subida, la cola `media` crea un JPEG de hasta 480 px para imágenes y un póster JPEG con ffmpeg para vídeos. `media:thumbnails --brand=<uuid> --limit=<n>` encola los históricos pendientes. El proxy comprueba propietario, marca y vínculo antes de responder, incluso con `If-None-Match`. La respuesta lleva `Cache-Control: private, max-age` y ETag. El selector usa `resource_thumbnail_url` del proxy de marca. Para las filas común y por red, el presentador entrega `thumbnail_url` del propietario o null. Esa URL identifica al medio aunque se quite de Recursos o se vuelva a elegir. Leer el JPEG conserva los vínculos existentes. La reproducción del original corresponde al panel de vista previa. Se conserva el filtro de imágenes de Identidad.

**Aceptación.** En Chromium desktop, mobile y mobile-360, seleccionar el vídeo por teclado muestra un póster diferido en la tarjeta y en las dos filas, restaura el foco y cabe a 360 px. El selector excluye audio. Un derivado ausente o erróneo deja el tipo visible, con duración cuando se conoce. Pest comprueba JPEG real, aislamiento, caché y recuperación tras fallo de ffmpeg. Node comprueba error de imagen y nombres accesibles de las acciones.

## Fase 2. Biblioteca por marca y carpetas

- **T-02. 18 h · Carpetas y migración de datos.** Crear tabla propia de carpetas por marca y propietario con UUID v7 y `parent_id`. La tabla `studio_design_folders` sigue siendo plana. Añadir `folder_id` nullable al vínculo de recurso. Máximo seis niveles y nombre único sin distinguir mayúsculas entre hermanas, también en raíz. Obtener la ruta mediante consulta de ancestros limitada a seis niveles, sin dependencias. Dentro de una transacción serializada por marca, validar ciclos y profundidad del subárbol. Borrar una carpeta ocupada exige confirmación y promueve sus vínculos y subcarpetas directas al padre. Ante colisión de nombres, abortar con conflicto. Si desaparece el destino de un movimiento, responder 409/422 con motivo y conservar la posición. Migración de datos idempotente por lotes que vincula a cada marca los medios presentes en publicaciones (comunes, por red y portadas) o diseños. Conservar vínculos y ubicaciones previos.
- **T-03. 14 h · Biblioteca única y permisos.** Web, `GET /api/v1/media` y `list_media` comparten consulta de propietario y ámbito, incluyendo imágenes, vídeos, audios y documentos. Documentar consulta y cursor en OpenAPI. Desde cada marca propia se accede a «Sin clasificar» y a «Añadir a esta marca». Solo se incluyen medios del dueño sin vínculo alguno. En el gestor, las pruebas por rol esperan 200 para el propietario y 404 para colaborador aprobador y ajeno. Contratos web/API/MCP para carpetas, mover y renombrar con auditoría y nuevas habilidades MCP en `app/Mcp/Abilities.php`. Cursores de `CursorPage` ligados a ámbito, filtros y orden con desempate único.
- **T-04. 10 h · Navegación y selector.** Abrir Recursos desde el menú de marca, con `whereUuid`, cuadrícula, lista densa, estado vacío y carga incremental. El selector del compositor pasa ya a cursor en esta fase. WAI-ARIA Tree View con `role=tree/treeitem/group`, `aria-expanded` en nodos con hijos, `aria-level`, `aria-selected` y foco gestionado. Flechas verticales recorren nodos visibles, derecha/izquierda expanden, descienden, contraen o suben al padre. Inicio/Fin, Intro y búsqueda por tecleo completan la navegación. Mantener acceso táctil, ambos temas y movimiento reducido.
- **T-05. 14 h · Subida, cuota y movimientos.** Subida a carpeta con paridad web/API/MCP y habilidad MCP específica. Reutilizar `uploadMedia()`, `MediaUploadService` y `MediaStorage`. Admitir hasta 50 archivos por lote y tres transferencias simultáneas en cliente. Mostrar uso/cuota en Recursos. Reservar la cuota por propietario al iniciar, antes de transferir bytes, con `MEDIA_QUOTA_BYTES` configurable (20 GB por defecto). Incluir reservas en curso para evitar sobreasignación y liberarlas tras cancelación. Arrastre o «Mover a…», renombrado, progreso, reintento sin retransmisión, reversión y anuncio accesible. El nombre pertenece al archivo. Al renombrarlo cambia en todas las marcas y publicaciones que lo usan. El diálogo, la API y MCP comunican este alcance.

**Aceptación.** Borrar una carpeta ocupada exige confirmar y conserva todos los recursos en el padre. Un movimiento simultáneo hacia la carpeta eliminada devuelve 409/422 y mantiene el vínculo en origen. Dos movimientos opuestos concurrentes conservan el árbol acíclico. Mover en una marca conserva el vínculo y la ubicación en la otra. Con 1.000 recursos, el gestor y el selector reciben inicialmente una página. Un lote de 51 se rechaza. Con 50 se observan como máximo tres transferencias activas. Una reserva que excede la cuota explica el límite sin iniciar el PUT. El scroll y «Cargar más» recorren los empates sin pérdidas ni duplicados. Reintentar un vínculo fallido reutiliza el UUID ya transferido.

## Fase 3. Encontrar, reutilizar y retirar recursos

- **T-06. 8 h · Búsqueda y filtros.** Buscar por nombre con debounce, cancelar y descartar respuestas tardías. Paridad de filtros por tipo, fechas, tamaño, «Origen: exportación» y «Sin usar». Este último consulta también las referencias de diseños de T-07, requisito previo para aceptar el filtro. Cambiar los filtros reinicia el cursor.
- **T-07. 14 h · Referencias, detalle y reutilización.** Mantener una tabla diseño → recurso al guardar cada revisión en la misma transacción, reemplazando el conjunto vigente de ese diseño. Backfill idempotente de diseños existentes. El índice alimenta «Sin usar», «Dónde se usa» y la protección de desvinculación de T-08. Detalle con reproductor de audio/vídeo y estado para códec incompatible. Ofrecer «Dónde se usa» por web, API y MCP con habilidad explícita, incluyendo publicaciones, diseños y kit. Solo mostrar marcas visibles para el solicitante, también en motivos de conflicto. Abrir publicación con UUID en orden o recurso compatible en el Estudio y restaurar el foco.
- **T-08. 12 h · Operaciones en lote.** Tope de 50 elementos y throttle por solicitante en web, API y MCP. Probar 51 → 422 y exceso de frecuencia → 429. «Quitar de esta marca» comprueba las referencias locales y conserva el original. «Borrar el archivo» comprueba protecciones globales. Resumir éxitos y conflictos por elemento, ocultando marcas no visibles. Añadir habilidades MCP a `app/Mcp/Abilities.php`, permisos y auditoría. Supr, F2, Ctrl/Cmd+A, flechas, Intro y Esc respetan los campos de edición.

**Aceptación.** Aplicar dos búsquedas cruzadas solo muestra la última. Conservar el orden de selección en el borrador. Un diseño vivo aparece en usos, desaparece de «Sin usar» y bloquea quitar su recurso con un motivo visible solo para quien tiene acceso. Una operación parcial conserva los archivos protegidos e identifica cada éxito y conflicto. Restaurar el foco al cerrar el detalle y anunciar el resultado con `role="status"`.

## Fase 4. Una biblioteca para el compositor y el Estudio

- **T-09. 6 h · Árbol compartido en selectores.** Reutilizar en compositor y Estudio el árbol y la consulta paginada ya entregada en Fase 2. Mantener navegación por carpeta, permisos, filtros de consumidor, selección, búsqueda y foco al volver.
- **T-10. 10 h · Exportaciones y carga del editor.** Aplicar [D3 de la especificación del Estudio](../2026-12-04-audit-studio-refactor/spec.md#D3), incluida la aceptación audiovisual. Guardar explícitamente en Recursos. Editor y `get_design` resuelven solo los recursos referenciados en el documento, también en páginas y pistas. El resto se recupera por cursor. Retirar `kit` y `assets` de la respuesta inicial de biblioteca y adaptar sus consumidores.

**Aceptación.** Con 1.000 recursos y un documento que usa dos, las dos entradas del editor entregan solo esos dos. El resto se puede encontrar en la página correspondiente. Una exportación completada crea cero vínculos automáticos y guardar explícitamente crea uno. Para cerrar la tarea original se exige también la evidencia de desvinculación de T-08.

## Verificación y continuidad

Aplicar la [Constitución](../../CONSTITUTION.md). Cada cambio de comportamiento empieza con rojo observado. Mantener servicios de dominio, FormRequest, políticas, 404 ajeno y UUID v7 públicos con `whereUuid`. Usar el proxy de marca en la cuadrícula y el derivado privado del propietario en los adjuntos. Reservar los rangos del original para la reproducción. Trabajar con las dependencias actuales y fechar cada migración con la fecha del día de su creación o una anterior. En cada PR verificar Pest, Node, tipado, Pint, ESLint, Prettier y los recorridos afectados. En fases con API actualizar `docs/api/openapi.yaml` y ejecutar lint `minimal` con cero errores. La revisión de Opus precede al cierre. WebKit/iOS queda fuera de la cobertura de Fase 1.

El plan absorbe el [punto 3 del plan de gestión de recursos](../2026-12-08-gestion-de-recursos/improvement-plan.md#propuestas-posteriores) y lo pendiente de [T-10 de la auditoría del Estudio](../2026-12-04-audit-studio-refactor/tasks.md#t-10--recursos-del-estudio-sin-autoadjuntar-desvincular-y-paginar). El seguimiento operativo de ambos continúa en este ledger.
