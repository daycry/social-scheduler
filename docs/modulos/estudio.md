# Estudio: editor, colaboración, tipografías, audio, datasets y exportaciones

Estudio crea diseños gráficos, tablas, presentaciones y vídeo por marca y los reutiliza en publicaciones. Esta página es el mapa del módulo; el detalle de la API y el MCP está en la [guía de API y MCP](../guias/estudio-api-mcp.md) y el uso paso a paso en la [guía del editor](../guias/estudio-creativo.md). Todo está probado en local con simulaciones; el despliegue del VPS sigue pendiente (CS-M-07 y CS-M-08 en [pendientes manuales](../referencia/pendientes-manuales.md)).

Mientras abre el editor, el Estudio informa del progreso. El editor confirma «Diseño creado» cuando se abre. Si la apertura falla, el diseño sigue guardado y el foco pasa a «Abrir diseño» para reintentar con el mismo diseño. Si el servidor rechaza el formulario, el diálogo conserva los datos introducidos y muestra el error con el componente común de avisos.

## Piezas

| Pieza | Dónde |
|---|---|
| Rutas web | `routes/studio.php`, `studio-images.php`, `studio-captions.php`, `studio-collab.php`, `studio-datasets.php`, `studio-ai.php`, `studio-bulk.php` |
| Rutas API v1 | `routes/studio-api.php` y sus ficheros `*-api.php` ([OpenAPI](../api/openapi.yaml)) |
| Validación | `app/Http/Requests/Studio/`: los FormRequests que comparten los controladores web y API (`ListDesignsRequest`, `FolderNameRequest`, `EditorRequest`...) |
| Servicios | `app/Services/Studio/` (`StudioService`, `StudioEditor` con los datos con que se abre un diseño en web y API, `StudioCollab`, `StudioRenderer`, `StudioAi`...) |
| Modelos | `app/Models/Studio/` |
| Jobs | `app/Jobs/Studio/` (`RenderStudioDesign`, `ProcessStudioImage`, `RunStudioAiJob` en la cola `studio-render`; `ProcessStudioAvPhase` y `AdvanceStudioBulkRun` en la cola `studio`) |
| Configuración | `config/studio.php` |
| MCP | `list_designs`, `get_design`, `create_design`, `update_design`, `manage_design`, `batch_designs`, `manage_design_folder`, `attach_design_asset`, `manage_brand_kit`, `export_design`, `manage_design_export`, `manage_design_captions`, `manage_design_collaboration`, `manage_studio_font`, `manage_studio_audio`, `manage_studio_dataset`, `process_studio_image` y `generate_studio_image` ([MCP](mcp.md)) |

## Editor

El editor reutiliza el plan de la línea de tiempo para su duración, el inicio de cada página y la división de clips. Los enlaces de las tablas se generan con las rutas web nombradas de Ziggy.

Cada diseño pertenece a una marca y a un usuario. El editor guarda un documento propio versionado (páginas, capas, grupos, formas, texto, imágenes, vídeo, tablas y gráficos) con control optimista por `revision`: un conflicto devuelve 409 y conserva el trabajo local. Puedes partir de una plantilla integrada o de una plantilla propia con campos `{{campo}}`. El kit de marca (paleta, tipografías, logos, guía y voz) se aplica de forma trazable; también hay redimensionado y variantes. Formatos de documento: lienzos sociales, documentos A4, pizarras, presentaciones y gráficos.

### Catálogo de plantillas

**Plantillas de diseño** (`/studio/templates`) es una vista propia del menú del Estudio. Arriba está el catálogo, con una tarjeta por diseño y un selector de formato. La búsqueda mira el nombre, la categoría, la descripción y el formato, sin distinguir tildes, y se combina con el filtro por categoría. Debajo, **Tus plantillas** lista las de la marca. Al pulsar una se abre «Usar plantilla», donde se rellenan los campos, se elige el tamaño y se avisa de los campos vacíos. Para modificarla, usa «Editar plantilla» en su menú. Una plantilla propia se crea en el editor con «Guardar como plantilla». Con «Dejar de ser plantilla», en el mismo menú, sale de esa sección y sigue en «Mis diseños»; su contenido no cambia y no se crea una revisión.

Hay 42 plantillas integradas de 14 diseños. La mayoría existe en Feed 4:5, Cuadrado 1:1 e Historia 9:16; los carruseles, la portada y la agenda de presentación y el título de vídeo tienen un solo formato. Las fotos de ejemplo se sustituyen por las tuyas.

Al seleccionar una plantilla se abre una copia editable adaptada a la paleta y las tipografías del kit. El primer tipo de letra se usa en los titulares y el segundo en los textos. Si la fuente de marca es más ancha que la original, el cuerpo se reduce hasta un mínimo; si aun así no cabe, ese texto conserva la fuente de la plantilla.

El catálogo vive en `resources/js/Studio/template-catalog/` y se compila en `resources/js/Studio/templates.generated.json`, que leen el navegador y `StudioTemplates.php`. Después de cambiar una plantilla o una regla del tema ejecuta `npm run studio:templates`: genera el catálogo y las huellas con las que las pruebas comparan el resultado de JavaScript y de PHP. Al crear el diseño, el servidor valida el mismo documento que utiliza el editor.

**Identidad de marca.** Un diseño creado desde una plantilla guarda en el propio documento el papel de cada color y de cada fuente (`theme` en el documento, la página y el elemento). Los papeles viajan con el elemento al duplicar, copiar, usar una plantilla o crear variantes. «Aplicar identidad de marca» vuelve a calcular con ellos los colores y los tamaños de letra para el kit actual. Un color o una fuente que hayas cambiado a mano deja de seguir a la marca. Las tablas y los gráficos reciben también la identidad. Los colores que nadie ha elegido (los iniciales del editor o los que puso el kit anterior) se asignan por función: la cabecera y la primera serie toman el acento, y los textos y fondos, la tinta y el papel. Los elegidos a mano solo cambian si eran colores del kit anterior. Volver a poner un color inicial del editor después de aplicar un kit también es elegirlo. Si un texto o una serie a mano dejaran de leerse sobre el relleno nuevo, se conservan los dos.

En un diseño sin papeles, los colores y las fuentes se sustituyen por los del kit. Después se corrigen los textos y las figuras que hayan perdido contraste y se reduce el cuerpo de los textos que ya no caben. Cada corrección guarda en `theme` el color de la marca, así que al cambiar otra vez de kit se parte de él y no del corregido. Un texto sobre una foto o un vídeo conserva sus colores, porque ahí no se puede medir el contraste. También los conserva una figura translúcida que cubra parte de la foto, como el velo que oscurece el fondo de un titular. Sobre un color, lo translúcido se mide mezclado con lo que tiene debajo. Cada texto se mide en su centro, tenga o no giro y esté o no en un grupo. Si no cambia nada, el editor lo dice y no se crea una revisión. También avisa cuando algún texto conserva su fuente porque la de la marca no cabe.

Los filtros de diseños, audio, datasets y tipografías buscan texto literal con `whereLikeEscaped`. Los caracteres `%`, `_` y `!` se pueden buscar como parte de un nombre.

Los diálogos de Studio usan el componente modal nativo compartido. Tab y Mayús+Tab recorren los controles del diálogo activo. Escape cierra el diálogo cuando la acción lo permite. Al cerrar, el foco vuelve al control que lo abrió si sigue disponible. Si hay dos diálogos abiertos, el teclado actúa sobre el que está encima.

Las flechas recorren las pestañas de herramientas y del inspector. Tab entra en el panel activo. Cuando un campo tiene un error, el control identifica su mensaje. En el selector de marca, Escape cierra el desplegable y devuelve el foco al botón que lo abrió.

### Animaciones por objeto

En los documentos de versión 2, cada elemento (también dentro de grupos) admite `animation` con una fase `in`, `out` o ambas. Cada fase lleva `type` (`fade`, `slide_left`, `slide_right`, `slide_up`, `slide_down` o `zoom`), `duration` (0,1 a 10 s), `delay` opcional y `easing` opcional (`linear`, `ease_in`, `ease_out` o `ease_in_out`, que es el valor por defecto). En fases completas, el retardo va de 0 a 3600 s y la suma de retardos y duraciones debe caber en la vida del objeto. La entrada empieza tras el retardo contado desde el inicio de la ventana y la salida termina ese tiempo antes del final. El objeto es transparente antes de la entrada y después de la salida. Los deslizamientos recorren el 25 % de la página con fundido y el zoom parte del 50 % del tamaño. Un diseño sin `animation` se renderiza igual que antes, y los documentos de versión 1 la rechazan.

La función pura `animationState`, en `resources/js/Studio/object-animation.js`, sirve a la previsualización, al render de servidor (MP4/GIF y fotogramas en Chromium) y a la exportación de imágenes en el instante elegido. `StudioTimeline.php` valida el mismo esquema. El panel de la línea de tiempo muestra y permite editar la entrada y la salida. La duración inicial de una fase nueva es 0,5 s o lo que quepa, con un mínimo de 0,1 s.

Al dividir un clip, ambas mitades conservan la opacidad, el desplazamiento y la escala del objeto en cada instante, incluidos los tramos transparentes y los hijos de un grupo. Una fase recortada guarda `clipped: true`, mantiene su duración original y ajusta su `delay` respecto al borde correspondiente. El retardo puede ir de −10 a 3600 s y situar parte o toda la curva fuera del clip. Solo cuenta el tramo de influencia dentro de la ventana para comprobar que entrada y salida caben. Al acortar un clip desde el panel se descartan las fases que dejan de caber.

Un hijo de grupo se anima dentro de la intersección de su ventana con la del grupo. Al desagrupar, solo se hereda el tramo de la fase del grupo que tiene efecto en esa ventana, con su anclaje original. Si la fase compite con la del hijo o ambas se solapan, se prioriza la del hijo y el editor muestra un aviso. Un zoom de grupo se conserva en un hijo centrado y se traslada como fundido a los hijos descentrados. El editor también avisa en ese caso y cuando la opacidad conjunta puede cambiar al separar varias capas visibles.

Regla de los instantes: una salida estática (miniatura del listado, exportación en lote, PPTX, PNG/JPG/WebP de servidor o del navegador) que no recibe un instante explícito muestra el diseño **en reposo**: entradas completadas y salidas sin empezar (`animationState` con `settled`), sin tocar las ventanas `timing`. Solo con un instante explícito (`frame_times` o el fotograma escrito en el diálogo Exportar) se aplica la animación en ese instante. En el diálogo Exportar el campo «Fotograma» queda vacío si el cabezal sigue en 0 («vacío = diseño en reposo») y se rellena con el instante del cabezal si lo moviste.

## Diseños y aprobadores de marca

Un aprobador invitado ve los diseños activos de esa marca en **Compartidos conmigo**. Puede abrirlos, comentar y
decidir en **Aprobaciones**. Para editar necesita una invitación específica al diseño con el rol de editor.
El propietario conserva la gestión de accesos y puede decidir sus propias solicitudes, como en publicaciones.
Si una persona reúne los permisos de editor y aprobador, puede editar y decidir. Un aprobador puede resolver sus propios hilos.
Al eliminar el comentario inicial de un hilo se eliminan también sus respuestas, igual que con el rol de comentarista.

Desde el menú del diseño, el propietario elige **Solicitar aprobación**. La solicitud aparece junto a las de
publicaciones y se registra un aviso para los aprobadores. Cada decisión corresponde a una revisión. Si el diseño cambia,
el propietario solicita aprobar la revisión actual. Las decisiones sobre una revisión anterior conservan el comentario
y se muestran con su revisión en **Tus decisiones recientes** hasta que se abra otra solicitud. Las decisiones de
diseño se hacen en la bandeja web. Las acciones REST y MCP de aprobación conservan su contrato de publicaciones.

## Miniaturas del listado (T-35)

El listado muestra el total de diseños que coinciden con los filtros actuales. Al pasar de página conserva la búsqueda, la carpeta y las opciones de plantillas y papelera.

`QueryCountTest` mide las consultas del listado al pasar de 2 a 16 diseños con miniaturas listas y pendientes. Usa una caché en memoria y simula la cola de renderizado, cuyo almacenamiento puede generar consultas propias. Fuera de producción, Eloquent detecta la carga implícita de relaciones en colecciones.

Cada diseño del listado muestra su primera página reducida (480 px en el lado mayor, JPEG). `StudioThumbnails` la genera **bajo demanda**: al listar, un diseño sin miniatura vigente encola `RenderStudioThumbnail` en la cola `studio` (único por diseño, como mucho 12 por listado) y el listado enseña el hueco con el nombre hasta que está lista (cada fila trae `thumbnail_status`: `ready`, `pending`, `failed` u `off`, y solo se recarga unas pocas veces mientras haya alguna `pending`). La miniatura se **cachea por revisión** (`studio_designs.thumbnail_path` y `thumbnail_revision`) y editar la **invalida** sin renderizar nada: el autoguardado no espera a Chromium. Generarla no cambia `revision` ni `updated_at`, un render fallido (o un job que el worker mata por tiempo: `failed()`) aplaza esa revisión 10 minutos y la anterior se borra al regenerar. Al borrar la cuenta se borran del disco las miniaturas, las vistas previas y las exportaciones renderizadas del usuario. Se sirve con una URL firmada temporal (`studio/thumbnails/{design}/{owner}`, misma política que las descargas). `STUDIO_THUMBNAILS=false` las desactiva (sin Chromium en el servidor) y la papelera no las genera. Requiere el worker de `studio` y Chromium (CS-M-08).

Miniaturas y vistas previas trabajan en `studio-previews/{usuario}` (`StudioPreviewFiles`), fuera de las exportaciones. Cada trabajo borra su carpeta al terminar. Si el worker se corta, `studio:prune-previews` la borra pasada una hora, junto con las vistas previas de `preview_design`, que duran diez minutos. Las carpetas de exportación sin dueño las borra `studio:prune-exports` a las 24 horas.

## Papelera de diseños

**Mover a papelera** conserva el diseño entero y se puede deshacer; los diseños no se borran solos con el tiempo. Desde **Papelera de diseños**, su propietario puede elegir **Eliminar para siempre**, que no se puede deshacer. Lo hace `StudioDesignRemoval` para la web, la API (`DELETE /designs/{design}/permanent`) y el MCP (`manage_design` con `delete_forever` y `confirm: true`).

| Se elimina | Se conserva |
|---|---|
| Documento, revisiones, comentarios, enlaces, accesos compartidos, miniatura y descargas | Archivos de Recursos, publicaciones hechas con él, copias y lotes |

Una exportación en curso se cancela y no deja archivos. Un PPTX, PDF, SVG o ZIP que solo existía como descarga se pierde. Un lote sigue con la copia del documento que guardó al crearse; si estaba exportando el diseño eliminado, esa fila falla con el motivo y al reintentarla se crea otro diseño.

## Carpetas (T-33)

Cada marca tiene sus carpetas de diseños. En `/studio`, «Gestionar carpetas» (diálogo común del estudio, accesible con teclado) permite renombrarlas y borrarlas, y el menú de cada tarjeta ofrece «Mover a carpeta» (también «Sin carpeta»). Mover es organización, no contenido: no crea revisión y la carpeta solo cambia con su endpoint: **ningún guardado cambia la carpeta** (el editor ya no la envía y el servidor ignora `folder_id` al actualizar), así que guardar o exportar con el editor abierto no deshace un «Mover a carpeta» ni falla si la carpeta se borró. En el diálogo, Esc dentro del campo de renombrar cancela solo el renombrado, el foco va al campo al empezar y vuelve al botón al terminar. **Política al borrar:** los diseños de una carpeta borrada (activos, plantillas y archivados) no se borran ni piden destino: pasan a «Sin carpeta», y la confirmación dice cuántos. Solo el propietario administra carpetas; un recurso ajeno o de otra marca responde 404 o 422 igual que uno inexistente.

| Superficie | Renombrar | Mover diseño | Borrar |
|---|---|---|---|
| Web | `PATCH /studio/folders/{folder}` | `PATCH /studio/designs/{design}/folder` | `DELETE /studio/folders/{folder}` |
| API (`designs:write`) | `PATCH /api/v1/design-folders/{folder}` | `PATCH /api/v1/designs/{design}/folder` | `DELETE /api/v1/design-folders/{folder}` |
| MCP `manage_design_folder` | `rename` | `move` (sin `folder_id` = «Sin carpeta») | `delete` |

El listado de carpetas incluye `designs_count` (diseños activos) y el borrado devuelve `designs_moved`.

## Colaboración (T-13)

En las pestañas de colaboración, las flechas mueven el foco y cambian de panel. Inicio y Fin llevan a la primera y la última pestaña. Tab entra en la pestaña seleccionada.

Roles `reader`, `commenter` y `editor` por invitación por email a un usuario registrado y con el correo verificado (sin verificar, la invitación no concede nada y un acceso previo queda en suspenso), o enlaces de lectura o comentario con token revocable (SHA-256 en base de datos, caducidad opcional de hasta un año). Comentarios en hilo, historial de versiones con restauración y copia propia. No hay edición en tiempo real: un conflicto se resuelve recargando o guardando como copia. Los invitados no exportan ni aplican el kit; solo el propietario. La copia que guarda un invitado pertenece a quien es propietario del original, que recibe un aviso; bajar de rol a esa persona en el original se lo baja también en ellas (subirlo no las cambia) y retirar el acceso al original lo retira también de las copias que esa persona creó a partir de él. Sin acceso la respuesta es 404; con acceso insuficiente, 403. API: `/api/v1/designs/{design}/shares|links|comments|versions|copies`; MCP: `manage_design_collaboration`.

## Tipografías (T-10)

Se suben TTF, OTF, WOFF o WOFF2 de hasta 8 MiB a una marca (`design-fonts`, `manage_studio_font`) y se normalizan con fontTools. Quedan en el disco `STUDIO_FONT_DISK` (por defecto `local`) y se pueden archivar, restaurar o borrar (si ningún diseño las referencia). Límites compartidos por la web, la API y MCP: 20 subidas o importaciones por minuto y usuario, `STUDIO_FONTS_MAX_PER_BRAND` (100) tipografías por marca contando las archivadas, y su tamaño suma en la cuota `MEDIA_QUOTA_BYTES`. El render usa también las fuentes instaladas en el servidor; escribir un nombre de familia no la instala.

Al borrar una tipografía, la transacción comprueba las referencias y elimina la fila. El almacenamiento borra los bytes tras confirmar la transacción externa. Si el disco falla, la cola `media` reintenta la limpieza. Un rollback conserva la fila y su archivo.

La eliminación de fondo guarda y valida la imagen generada antes de bloquear filas de base de datos. La transacción registra la media, su vínculo con la marca y el estado del trabajo juntos. Si falla el registro, el worker limpia el objeto preparado.

## Audio y vídeo (T-11)

Las pistas de audio son recursos privados por marca: se sube con un ticket (PUT binario local o URL prefirmada, hasta 100 MiB), se sondea (duración y códec) y solo entonces se usa en `timeline.audio_tracks`. Los vídeos del lienzo se recortan, hay mezcla y subtítulos manuales (SRT y WebVTT, hasta 5000 cues). Las exportaciones MP4 y GIF se renderizan con Node, FFmpeg y Chromium en la cola **`studio`**, con su propio worker y límites de memoria ([despliegue](despliegue.md#worker-de-la-cola-studio-mp4-y-gif)). No hay voz sintética; la traducción de subtítulos usa el asistente de IA (ver más abajo).

La recuperación audiovisual recorre las copias en retirada, los espacios huérfanos, los trabajos terminales y los pendientes en fases acotadas por un mismo plazo. Las reservas de disco se comprueban en `StudioAvStore` con el espacio de trabajo bloqueado dentro de la transacción. El registro de la copia final usa la misma contabilidad que el render.

Los ocho casos de Pest que renderizan de verdad (Node + FFmpeg + Chromium) se omiten salvo con `STUDIO_AV_NATIVE_TEST=1`; el job nocturno `native-av` los ejecuta cada noche y en local se lanzan con `STUDIO_AV_NATIVE_TEST=1 php artisan test --filter=StudioAv` (ver [guía de testing](../guias/testing.md)).

## Datasets y gráficos (T-12)

Tablas privadas versionadas por marca (`datasets`, `manage_studio_dataset`): hasta 1000 filas y 100 columnas, importación de CSV/TSV (25 MB) o JSON tipado (52 MB), revisiones inmutables y exportación por enlace privado con bearer. Alimentan gráficos del lienzo y una vista de presentación con herramientas de audiencia. XLSX y las fuentes conectadas no están implementados.

## Exportaciones

El editor usa todo el ancho disponible del área autenticada. El historial de edición, el guardado de revisiones y la reproducción de la cronología tienen estados separados. El editor carga cada diálogo cuando se abre por primera vez. La exportación en el navegador carga `pdf-lib` al generar un PDF. Las descargas de subtítulos usan un módulo independiente. La cabecera del editor delega sus acciones a `EditorToolbar`. `usePresentation` conserva las notas y prepara la vista de presentación tras detener la reproducción y guardar la revisión. `useChartFlow` coordina los diálogos de datos y gráficos y libera la caché de tablas cuando cambia el diseño. `useEditorCanvas` controla el lienzo y la
cronología. `useEditorDialogs` monta y cierra los diálogos diferidos. `useEditorDesignOperations` reúne el guardado, la
restauración y las variantes del diseño. `useEditorLibrary` encola las selecciones de archivos mientras se ocupa el lienzo,
las sube en orden y conserva por separado los intentos de audio recuperables. Si cambia la marca o el diseño,
la vista se desactiva y pide volver a abrir el diseño. El editor anterior deja de aceptar cambios y de enviar guardados.

| Formato | Cómo | Cola |
|---|---|---|
| PNG, JPEG, WebP, SVG | Render con Chromium; varias páginas en ZIP | `media` |
| PDF | Páginas rasterizadas (no es un PDF vectorial editable) | `media` |
| PPTX | Una diapositiva por página con la imagen renderizada (T-35); el texto **no** es editable | `media` |
| MP4, GIF | Timeline audiovisual, trabajos reanudables | `studio` |

**Archivos privados.** `StudioFileResponse` entrega las imágenes, los vídeos, el audio y las tipografías con `Cache-Control: private, no-cache` y un `ETag`. El navegador guarda el archivo y pregunta antes de cada uso. El servidor comprueba el permiso siempre: si se conserva y el archivo es el mismo responde `304` sin abrirlo, y si se ha retirado responde `404`. Las páginas por enlace (`/d/{token}`) mantienen `no-store`. El resumen SHA-256 de una tipografía se comprueba al subirla y al renderizar, no en cada descarga.

**Render estático.** `StudioRenderer` coordina la revisión, el render y el estado del trabajo. `StudioRenderResources` reúne los recursos privados de las páginas seleccionadas. `StudioExportFiles` valida, empaqueta y limpia los archivos de cada intento.

**PowerPoint (T-35).** `format: "pptx"` (diálogo de exportación, API `POST designs/{id}/exports`, MCP `export_design`) renderiza cada página como PNG con el mismo Chromium, las empaqueta en un `.pptx` y borra los PNG: el resultado se descarga desde la lista de exportaciones y **no** entra en la biblioteca ni admite «Crear borrador». Cada página es una diapositiva (1 px = 9525 EMU) y su tamaño respeta el rango de PowerPoint (de 1 a 56 pulgadas por lado): un diseño demasiado grande se reduce y uno demasiado estrecho se centra con bandas, sin deformar la imagen. Los caracteres de control de los nombres se eliminan al guardar el diseño y al escribir el XML. **Decisión: texto no editable.** Las capas del estudio (grupos, tipografías propias, gráficos, efectos) no tienen un equivalente fiel en las formas de PowerPoint; convertirlas daría un resultado distinto al diseño, así que se prefiere la imagen fiel. `StudioPptxExporter` genera el OOXML a mano y `App\Support\Zip\ZipWriter` (el único escritor ZIP de la aplicación, también usado por la exportación de datos) lo empaqueta sin `ext-zip` ni dependencias nuevas (no se añadió `phpoffice/phppresentation`). Pruebas: `StudioPptxExportTest` abre el paquete con un lector ZIP/OOXML propio (firmas, CRC, XML bien formado y relaciones). **Abrirlo en PowerPoint y en Keynote o Google Slides es el manual M-11.**

Cada exportación queda vinculada a la revisión guardada. Los archivos de las exportaciones nuevas aparecen en **Recursos › Sin clasificar** hasta que los guardas en la marca. Las exportaciones anteriores que ya estaban vinculadas conservan su vínculo. **Guardar en Recursos** vincula explícitamente los archivos listos a la marca y **Usar en publicación** crea un borrador de la marca con ellos (nunca publica solo). Quitar fondo usa un modelo local (IS-Net `isnet-general-use`, Apache-2.0) con Python; no se descarga nada durante una petición. **Calidad y límites:** IS-Net recorta bien sujetos destacados (personas, productos, animales) sobre fondos distintos; es menos fino en bordes complejos (pelo, transparencias, sujetos del mismo color que el fondo), a cambio de necesitar ~1 GiB de RAM y tardar 1–3 s en CPU por imagen. La imagen se reduce a 1024×1024 para inferir y la máscara se reescala al tamaño original (máx. 16 millones de píxeles y 30 MiB, PNG/JPEG/WebP estáticos). Requisitos de servidor y paso de actualización en [despliegue](despliegue.md).

**Caducidad de las descargas.** El fichero de descarga vive en `studio-exports` (disco `local`), aparte de la biblioteca, y no cuenta en la cuota. Se puede descargar durante `STUDIO_EXPORT_FILES_DAYS` días desde que la exportación está lista (30; `0` = no caduca). Solo caduca si el archivo se puede recuperar: porque todos sus archivos siguen en Recursos, o porque el diseño no está archivado y su revisión existe. Si no, se conserva sin límite. La fecha sale junto a **Descargar** («Disponible hasta el…») y en la API y el MCP como `download_expires_at` (`null` si no caduca). El plazo cuenta desde `ready_at`, que no cambia al reutilizar la exportación. Después `download_url` es `null`, `download_notice` indica si el archivo sigue en Recursos o hay que volver a exportar, y un enlace antiguo responde 410. `studio:prune-exports` (diario, 04:20) borra el fichero una hora más tarde, para que terminen los enlaces ya firmados. También libera el espacio de trabajo del MP4 o GIF y las carpetas sin dueño de más de 24 horas. La exportación sigue en el historial y sus imágenes o vídeos de Recursos no cambian. La poda del historial conserva la revisión de una descarga borrada sin copia completa en Recursos. **Exportar en lote** reutiliza un formato mientras sus archivos sigan en Recursos, aunque su descarga haya caducado. Una carpeta que no se puede borrar se registra (`studio.export_folder_not_deleted`) y se cuenta como aplazada.

Un borrador creado con **Usar en publicación** conserva la exportación de origen aunque todavía no tenga destinos. **Editar en el Estudio** abre el diseño en la misma marca. En el diálogo de exportación, **Actualizar publicación** reemplaza los archivos procedentes del diseño, conserva los adjuntos independientes y vuelve al mismo post. El texto alternativo sigue a su página cuando se cambia el orden o la selección. Si una exportación de vídeo combinada impide conservar descripciones o portadas, el editor avisa para que se revisen los adjuntos en el compositor. Si la publicación ya salió o está en curso, el editor muestra un aviso y la exportación queda en el historial del diseño. **Crear borrador con esta exportación** permite reutilizar el archivo ya preparado. Si se elimina la exportación, se conservan los archivos adjuntos y el compositor deja de mostrar el enlace al diseño. Un enlace antiguo sigue abriendo el diseño y el editor avisa si el vínculo caducó.

Las imágenes y los vídeos subidos desde el compositor aparecen en **Recursos** de la marca. Si el vínculo falla, el archivo sigue en el compositor y, cuando el error lo permite, el aviso ofrece un reintento durante la edición. **Abrir en el Estudio**, desde el compositor o una plantilla de la biblioteca, abre el diseño de esa imagen en una pestaña nueva. Pulsar de nuevo el mismo control abre ese diseño mientras siga disponible. Si se ha enviado a la papelera, vuelve a crear un diseño con la misma imagen.

**Coste de un guardado.** El editor envía el documento una vez: la base de datos lo copia de la fila del diseño a la de la revisión, y el servidor no vuelve a leerlo ni lo devuelve (`StudioService::saved`). La API y el MCP sí devuelven el diseño completo.

**Historial de revisiones.** Los guardados explícitos («Guardar ahora», Ctrl+S, al salir del editor), restaurar y aplicar un kit que cambie algo crean una revisión. Un autoguardado del mismo autor dentro del intervalo mínimo (`STUDIO_REVISION_MIN_INTERVAL`, 300 s) sustituye a la revisión de autoguardado anterior: la nueva conserva la fecha de la sustituida y la anterior se marca `superseded_at` (no aparece en el historial pero sigue sirviendo de base para exportar a quien esté parado sobre ella; por diseño y autor solo se conserva una sustituida, la siguiente sustitución borra la anterior, y la poda elimina la que quede pasados 15 min); nunca sustituye puntos de control explícitos, la revisión 1 ni una revisión fijada por una exportación no terminada, y los números no se reutilizan. `model:prune` conserva las últimas N revisiones de cada diseño y la última de cada día, y borra el resto (salvo las fijadas por exportaciones no terminadas) junto con sus usos de tipografía (una tipografía solo usada por historial podado se puede borrar). Si un cliente desfasado exporta o usa en publicación una revisión que ya no existe porque se fusionó o se podó, el servidor responde 409 («El diseño ha cambiado desde que lo abriste», con la revisión actual y el autor, como un conflicto de guardado, también por API/MCP) y el editor abre el diálogo de conflicto para recargar o guardar como copia.

## Marca de agua y exportación en lote (T-91)

**Marca de agua por marca.** El kit de marca (`studio_brand_kits.watermark`, JSON) guarda `enabled`, `logo_id` (uno de los logotipos del kit, PNG/JPEG/WebP de hasta 8 MB), `position` (`top-left`, `top-right`, `bottom-left`, `bottom-right`, `center`), `opacity` (5–100 %), `size` (5–50 % del ancho de la imagen) y `margin` (0–20 % del lado menor). Se edita en **Marcas → Identidad**. El Estudio enlaza a esa misma ficha, en `/brands/{brand}?tab=identity`. El contrato `PUT brands/{id}/studio/brand-kit` y la herramienta MCP `manage_brand_kit` siguen vigentes. En el guardado, un logotipo ajeno, inexistente o que no esté en los logotipos del kit se rechaza (422 con `watermark.logo_id`), y no se puede quitar del kit un logotipo que la marca de agua activa usa. Solo admite **logotipo**: no hay marca de agua de texto (haría falta una tipografía en el servidor).

**Dónde se aplica.** En las exportaciones PNG, JPEG y WebP que renderiza el servidor (`StudioRenderer`: API `POST designs/{id}/exports`, MCP `export_design` y el lote). La exportación pide `watermark` opcional: omitido manda la marca de la marca (se aplica si está activa), `false` la desactiva y `true` la fuerza aunque esté desactivada (422 si no hay logotipo o el formato es SVG, PDF, PPTX, MP4 o GIF). Los ajustes se **fijan en `options.watermark` al crear la exportación**, así que cambiar el kit después no altera un render ya encolado. `StudioWatermark` superpone el logotipo con GD sobre el fichero que dejó Chromium, antes de registrar la exportación (no hay un segundo renderizador); el tope es `studio.watermark.max_pixels` (25 Mpx) y un fallo deja la exportación en `failed` sin ficheros huérfanos. **Diálogo Exportar.** Con la marca de agua activa, la exportación PNG/JPEG/WebP del diálogo (guardar en Recursos, publicar, descargar) se prepara en el servidor con este mismo camino, conserva el selector de fotograma de los documentos animados y «Usar en publicación» abre el panel de exportación en segundo plano, donde se prepara la imagen y luego se pulsa «Crear borrador» (igual que con vídeo o PPTX); el diálogo indica si la imagen lleva marca y se puede desmarcar para esa exportación (entonces se renderiza en el navegador, sin marca). Con marca y JPEG/WebP, Chromium entrega un PNG sin pérdida y GD codifica una sola vez con la calidad pedida. Un JPEG con marca aplana la transparencia sobre blanco, como el render sin marca; WebP conserva el alfa. El tope de `studio.export.max_file_bytes` (64 MB) se mide sobre el fichero final, no sobre el PNG intermedio (acotado por `studio.watermark.max_pixels`).

**Exportación en lote.** **Exportar en lote** (editor, propietario) o `POST studio/designs/{design}/batch-export` (`StudioBatchExport`) crea **una exportación de imagen por formato** (hasta `studio.batch.max_formats`, 8): cuadrado, 4:5, 3:4, historia, horizontal… o cualquier tamaño entre 40 y 8000 px. Cada una guarda `options.fit` y se renderiza con el mismo `RenderStudioDesign`, en la cola `studio-render` (sin worker nuevo): el documento de la revisión se ajusta al lienzo con la misma lógica que **Cambiar tamaño** (`StudioAutomation::resize`, modos `contain`, `cover` y `canvas`) sin crear diseños ni revisiones. Cada fichero queda en el historial con las dimensiones pedidas y lleva la marca de agua si está activa. El propietario puede añadirlo a la marca con **Guardar en Recursos**. Con varias páginas, cada formato genera un fichero por página.

**Idempotencia y recuperación.** Cada exportación lleva una huella en `options.batch` (diseño, revisión, páginas, tipo de archivo, formato, modo, calidad y marca de agua). Repetir el lote (doble clic, reintento tras un corte) **reutiliza** las exportaciones en curso o listas cuyos ficheros siguen en la biblioteca y solo crea las que fallaron, se cancelaron o cuyo fichero se borró: no hay duplicados ni ficheros huérfanos (un fallo de render limpia lo que generó ese intento, igual que cualquier exportación). La creación es atómica: si un formato no valida, no se crea ninguno. Los lotes del mismo diseño se serializan con un bloqueo del diseño, y un usuario no puede tener más de `studio.batch.max_active` (24) exportaciones en curso. Ese tope es común (`StudioExportCapacity`): también lo aplican exportar y reintentar desde la web, la API y el MCP, que responden 422 con el motivo. En la web, exportar, reintentar y lanzar un lote comparten además un límite de 30 peticiones por minuto (`throttle:studio-exports`). La API responde 202 con `exports` (en el orden de los formatos pedidos), `created` y `reused`; el diálogo consulta el historial hasta que terminan y ofrece **Reintentar los fallidos**.

## Creación en lote

**Crear en lote** convierte una tabla en un diseño por fila y, si se pide, en un borrador de publicación por diseño. Se abre desde el menú de un diseño o de una plantilla propia y desde el editor; los lotes ya creados están en **Lotes**, en la portada del Estudio.

**Los cuatro pasos.** *Datos*: pegar celdas, subir un CSV o elegir una tabla de la marca, de 1 a 100 filas (`STUDIO_BULK_MAX_ROWS`). *Qué cambia*: qué columna rellena cada texto, campo `{{así}}` o imagen; el servidor propone las parejas por nombre. *Publicaciones*, opcional: cuentas, columna del texto y fecha propuesta por columna, cada N días o en días de la semana. *Revisión*: las tres primeras filas dibujadas de verdad y los problemas y avisos de cada fila, que se corrigen ahí mismo. Si la marca tiene marca de agua, lo dice y deja quitarla en ese lote. Una recarga recupera el trabajo en esa pestaña.

**Qué se crea.** Los diseños van a una carpeta nueva con el nombre del lote y salen de la revisión vigente al confirmar. La imagen nueva cubre el hueco como **Reemplazar foto**. Los borradores llevan la imagen exportada, el texto y la fecha en la hora de la marca; nada se programa ni se publica solo. Sin publicaciones, el formato es PNG; con ellas, JPEG, salvo que una red no lo admita o que el diseño tenga fondo transparente y todas acepten PNG. Si la imagen supera el peso que admite la red, la fila la exporta otra vez, una sola, en JPEG de menor calidad.

**Textos largos.** `BulkTextFit` reduce la letra hasta que el texto cabe en su hueco: su caja y lo que quede libre hasta la capa de debajo o el borde de la página. No baja del 60 % del tamaño original; si ni así cabe, la fila lleva el aviso `text_overflow` y se puede crear igual. Se aplica a todas las filas, y la vista previa y el diseño creado salen del mismo cálculo. Las letras se miden con las fuentes del catálogo; Arial se mide como Montserrat, algo más ancha, y las fuentes propias de la marca con una estimación, así que puede avisar de un texto que cabe justo.

**Estados.** El lote pasa por `pending`, `processing` y `completed` o `cancelled`. Cada fila, por `pending`, `exporting`, `ready`, `failed` o `cancelled`. Una fila con problemas no detiene al resto: queda `failed` con su motivo y se corrige o reintenta desde el lote. Cancelar detiene lo que falta y conserva lo creado.

**Sin duplicados.** `request_key` identifica la petición: repetirla devuelve el mismo lote. Cada fila guarda el diseño, la exportación y el borrador que ya tiene, y un reintento sigue desde ahí.

**Proceso.** `AdvanceStudioBulkRun` avanza el lote en la cola `studio` y las imágenes se exportan en `studio-render`, respetando el tope de exportaciones activas de la cuenta: si está lleno, el lote espera. Una exportación que lleva una hora sin avanzar se cancela y su fila falla con el motivo. `studio:recover-bulk` reanuda cada minuto los lotes parados. Cada cuenta puede tener 3 lotes activos (`STUDIO_BULK_MAX_ACTIVE_RUNS`). Los lotes terminados se borran a los 90 días (`RETENTION_STUDIO_BULK_RUNS_DAYS`); sus diseños y borradores se conservan.

**Límites.** No admite diseños con línea de tiempo, ni rellena tablas o gráficos por fila. Las fechas propuestas llegan hasta 2037. La marca de agua admite diseños de hasta 25 megapíxeles. El código está en `app/Services/Studio/Bulk/`, y en la web en `resources/js/Studio/bulk.js` y `resources/js/Pages/Studio/Bulk/`. El contrato de API y MCP está en la [guía](../guias/estudio-api-mcp.md#crear-diseños-en-lote).

## Traducción de subtítulos (T-35)

En el panel de subtítulos, «Traducir subtítulos con IA» pide al **asistente de IA ya configurado** (`AiAssistant`, Claude: misma clave, modelo y cuota diaria) una propuesta de traducción. Está **desactivada sin clave**: la UI muestra el mismo aviso que el resto de textos con IA («Textos con IA: no configurado…») y no se envía nada. Los textos solo se envían cuando el usuario pulsa «Traducir con IA», como dato en un JSON; son hasta 100 subtítulos y 12.000 caracteres por petición (el panel los trocea). Correos, enlaces y teléfonos **no salen del servidor**: `StudioCaptionMasker` los sustituye por marcadores numerados (`⟦1⟧`), guarda el mapa solo durante la petición y los restaura en la traducción; si la IA pierde o inventa un marcador, la respuesta se rechaza. La detección de teléfonos pide de 9 a 15 cifras y deja pasar cifras con separador de millares, años y rangos. El `max_tokens` cubre el JSON de salida de cada subtítulo y una respuesta cortada o inválida **no consume cuota** y se explica. La respuesta se valida con un esquema estricto (mismos ids, mismo orden, texto de hasta 500 caracteres) y es una **propuesta** que se muestra entera (con scroll): el usuario la revisa y elige «Aplicar traducción» (cambia solo los textos; los tiempos no se tocan), descargarla como SRT/VTT o descartarla. Entrada: `StudioCaptions::translate()` vía la acción `translate_captions` de `POST brands/{brand}/studio/ai-text` (web y API v1, `designs:ai`); el MCP no la expone. Sigue fuera el reconocimiento de voz (ASR), a la espera de elegir proveedor.

## Más módulos del estudio

- [IA del estudio](estudio-ia.md): generar y editar imágenes con OpenAI y Google, cuotas.
- [Canva](canva.md): conectar, listar, exportar y enviar.
- [Sitios](sitios.md): webs de varias páginas en `/s/{slug}`.
