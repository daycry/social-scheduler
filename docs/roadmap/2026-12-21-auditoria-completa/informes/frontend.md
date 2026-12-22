# Auditoría de frontend (solo lectura)

Zona: `resources/js` (salvo `resources/js/Studio/**` y `Pages/Resources/**`), `resources/views`, `resources/css`, `lang/`, configuración de Tailwind, Vite, ESLint y TypeScript.
Rutas relativas a `resources/js/` salvo que empiecen por `app/`, `resources/`, `public/` o un fichero de la raíz. «~» = línea aproximada.

**Cómo se ha comprobado.** Lectura del recorrido completo de cada fallo. Con script desechable: N-FE-01 (render SSR del panel), N-FE-02 (el `watch` con Vue real), N-FE-18 (Node con TZ=Europe/Madrid), código sin uso, manifiesto de Vite y contraste de colores. No se ha abierto la aplicación en un navegador ni se han lanzado pruebas del proyecto.

**No revisado a fondo:** `AudioTrackPanel`, `StudioChartsDialog`, `Inspector`, `TimelinePanel`, `LayerPanel`, `EditorToolbar`, `VariantsDialog`, `TemplateInstanceDialog`, `Welcome`, la plantilla de `Studio/Editor.vue`, y las vistas Blade legales, de correo y de informe PDF.

## 1. Vigencia de FE-01 a FE-20

Recuento: 13 VIGENTE, 6 PARCIAL, 1 RESUELTO, 0 NO ERA CIERTO.

| ID | Estado | Situación actual |
|---|---|---|
| FE-01 | PARCIAL | `workflowRequest` (`Composables/useWorkflow.js:20`) ya se apoya en `sessionFetch`, pero siguen los tres clientes: `requestJson` (`lib/http.js:102`), `studioRequest` (`Studio/api.js`) y `workflowRequest`. `fetch` crudo en `Components/Composer/GifPicker.vue:41`, `HashtagSuggestions.vue:35`, `InstagramAudioField.vue:28`, `Components/Studio/StudioImageJob.vue:34`, `Composables/placeSearch.js:10`, `Composables/tiktokCreator.js:15` (y `Pages/Resources/ResourceDetail.vue:68`). El bloque `busy/error/try` sigue copiado en `Pages/Studio/Index.vue` y `Pages/Canva/Index.vue:65-178`. |
| FE-02 | VIGENTE | `Pages/Goals/Index.vue:92-178`, `Pages/Webhooks/Index.vue:49-140`, `Pages/SavedTexts/Index.vue:34-58`, `Pages/Campaigns/Index.vue:21-51`. En Textos guardados y Campañas, «Editar» pisa lo escrito sin preguntar y no lleva el foco al formulario. |
| FE-03 | VIGENTE | `Pages/Calendar/Index.vue:83` (`itemsAt` filtra todo por celda); tarjeta copiada en ~323-389, ~428-490 y ~530-690. |
| FE-04 | PARCIAL | El Estudio ya usa `Pagination`, `EmptyState` y `FlashBanner`, y Canva usa `usePolling`. Quedan el menú `<details>` (`Pages/Studio/Index.vue:427`), los chips sin `aria-pressed` (`:334, 341, 348`; el estado solo se ve por color), los campos a mano, los avisos propios de Canva y el sondeo manual (`Pages/Studio/Index.vue:70-81`). |
| FE-05 | VIGENTE | `StudioDialog` solo existe en `Components/Studio/`. Carcasas distintas en `ConfirmDialog`, `PublishNowConfirm`, `UnsavedGuard`, `ActionBar`, `UtmModal`, `DuplicatePost`, `MediaLibraryPicker` y `GifPicker`. |
| FE-06 | VIGENTE | No cierran al hacer clic fuera `ViewsMenu`, `SavedTextsMenu`, `HashtagSuggestions`, `EmojiPicker` ni el `<details>` del Estudio. Sí cierran `ActionBar:68`, `ContentTypeSelect:64`, `DateTimePicker:160` y `Dropdown:77`, cada uno con su propio código. |
| FE-07 | VIGENTE | `tsconfig.frontend.json` sigue siendo una lista blanca (~37 entradas); `package.json:15-17` solo mira `.vue`; `.prettierrc` tiene `embeddedLanguageFormatting: off`; ESLint solo `flat/essential`; dos excepciones en `eslint-suppressions.json` (`CaptionsPanel`, `StudioAiPanel`). |
| FE-08 | RESUELTO | `StudioEditor::brandProps` (`app/Services/Studio/StudioEditor.php:27-32`) solo envía marca, carpetas y fuentes. `kit` y `assets` quedan en `identityProps` (`:42`), donde sí se usan. |
| FE-09 | VIGENTE | `Compose-*.js` pesa 180.726 B, con todo en estático (`Pages/Posts/Compose.vue:2-17`). `Pages/Studio/Index.vue:16-18` importa en estático plantillas, fuentes y tablas de datos (esta, 41.770 B). Los diálogos del editor ya son diferidos (`Studio/composables/useEditorDialogs.js`). |
| FE-10 | VIGENTE (peor) | `Pages/Sites/Edit.vue` tiene 817 líneas; la carcasa de bloque (~350-720) está duplicada en `Pages/SmartLinks/Index.vue` (~285-480). |
| FE-11 | PARCIAL | El compositor usa `MediaLibraryPicker` y `ResourceBrowser`. Siguen con `<select>` por nombre Sitios (`app/Http/Controllers/SiteController.php:82`, 100), SmartLinks (`SmartLinkController.php:41`, 50), Canva y el avatar de marca. Una imagen ya elegida que queda fuera del límite aparece en blanco. |
| FE-12 | VIGENTE | `resources/views/app.blade.php:30-32`, `app/Http/Middleware/SecurityHeaders.php:60-61`. |
| FE-13 | VIGENTE | `@routes` en `resources/views/app.blade.php:~41`; no existe `config/ziggy.php`. No he vuelto a contar las rutas. |
| FE-14 | PARCIAL | `lib/format.js` se usa ya en casi todo. Zona del navegador en `Pages/Webhooks/Index.vue:40`, `Components/Inbox/CommentNotes.vue:25` (en la misma pantalla los comentarios van en la zona de la marca) y `Components/Studio/StudioCollabPanel.vue:53`. Formateador propio en `Pages/Goals/Index.vue:46-52`. Seis textos para el nulo: «—», «No disponible», «n/d», «nunca», «No informada», «Aún no enviado». |
| FE-15 | PARCIAL | `Pagination` y `ClientPagination` conviven con las propias de `Pages/Inbox/Index.vue:492-511` y `Components/Sites/SiteContactInbox.vue:66-86`. «Cargar más» propio en `GifPicker:158`, `InstagramAudioField:338` y `Pages/Canva/Index.vue:447, 506, 665`. |
| FE-16 | VIGENTE | `Composables/useComposer.js`: 573 líneas, sin typecheck ni lint. |
| FE-17 | VIGENTE | `Pages/Posts/Plan.vue:~118-215` (591 líneas en total). |
| FE-18 | VIGENTE | Sin pausa con la pestaña oculta: `Composables/useCalendarPublishNow.js:37-49`, `Pages/Studio/Index.vue:70-81`, `Components/Composer/MediaSection.vue:125`, `Components/Studio/StudioImageJob.vue` y `StudioAiPanel.vue:95` (cada 1,5 s). |
| FE-19 | VIGENTE | ~47 `<h1>` a mano con tres estilos; al menos ocho estilos de cabecera de tabla; muchos `<th>` sin `scope`. |
| FE-20 | PARCIAL | Nueve ayudantes puros en `Composables/` (`backGuard`, `composerOptions`, `navigationProgress`, `placeSearch`, `textCount`, `textLength`, `tiktokCreator`, `userTags`, `utm`). `content` de Tailwind (`tailwind.config.js:76-81`) no incluye `.js`. `app.js:3` sigue importando el catálogo de fuentes en todas las páginas (42 URL). |

## 2. Hallazgos nuevos

Recuento: 33 (0 críticas, 4 altas, 13 medias, 16 bajas). Dos están marcados «sin confirmar».

### Altas

| ID | Dónde | Escenario | Arreglo | Esf. |
|---|---|---|---|---|
| N-FE-01 | `Components/Composer/ApprovalPanel.vue:16, 22` | `post` es un `computed` y en el script se usa sin `.value`. En un post guardado siempre se lee «Esta publicación no requiere aprobación.», aunque esté pendiente o rechazada, y no se ve el comentario del revisor. Al pulsar «Pedir aprobación», `post.id` es `undefined`, la ruta falla y el botón queda bloqueado. **Confirmado** el texto con render SSR de un post rechazado con comentario; el fallo del botón, por lectura. No he encontrado pruebas de este panel. | `post.value?.approval_status` y `post.value.id`, `try/finally` en `busy`, y prueba con los tres estados. | S |
| N-FE-02 | `Pages/SmartLinks/Index.vue:98-103` | Un `watch` sobre `props.link?.blocks` sustituye los bloques del formulario en cada respuesta completa. (a) Guardar con un error de validación borra todos los cambios de bloques sin guardar. (b) Lo mismo al crear, desactivar o borrar un enlace corto o al borrar un suscriptor en la misma página. **Confirmado** el mecanismo con Vue: con datos idénticos del servidor se pierden la edición y el bloque nuevo. | Sincronizar solo en `onSuccess` de `submit`, o por revisión como hace Sitios. | S |
| N-FE-03 | `Pages/Inbox/Index.vue:122-142, 450` | Hay un estado «abierto» por comentario pero un solo `form.text`. Abrir una segunda respuesta borra el borrador de la primera; con dos cajas abiertas ambas muestran el mismo texto y «Enviar» en la caja A publica en A lo escrito para B. Es una respuesta pública. | Una sola respuesta abierta a la vez, o un borrador por comentario. | S |
| N-FE-04 | `Pages/Sites/Edit.vue:138, 788`; `Pages/Inbox/Index.vue:85-144`; `Pages/Autolists/Index.vue:66-70, 89`; `Pages/Competitors/Index.vue:51` | Acciones con `router.*` sin `onError`: el servidor devuelve `withErrors`, que va a `page.props.errors`, y ni `FlashBanner` ni la página lo muestran. Publicar un sitio con acceso por contraseña sin haberla definido no hace nada visible: el motivo (`app/Services/Sites/SiteService.php:122`) se busca en `form.errors.access`, que es de otro formulario. Igual con ocultar, etiquetar, asignar y lote en la bandeja («La red no responde…», «Máximo 10 etiquetas…»), con añadir a una autolista (texto vacío, cola llena) y con actualizar publicaciones de un competidor. | Un único lugar que muestre los `page.props.errors` de acciones sin formulario, y usarlo en estas páginas. | M |

### Medias

| ID | Dónde | Escenario | Arreglo | Esf. |
|---|---|---|---|---|
| N-FE-05 | `Components/Composer/MediaSection.vue:82-150, 296`; `Components/Composer/UnsavedGuard.vue:16-18` | Las importaciones por URL, Drive o GIF en curso no cuentan como subida (`uploadingMedia` solo lo cambia el cargador de archivos). Se puede guardar, programar o salir sin aviso y el post queda sin esa imagen. | Sumar las importaciones activas a `uploadingMedia` y a la guarda de salida. | S |
| N-FE-06 | `Pages/Sites/Edit.vue:139, 743`; `Pages/SmartLinks/Index.vue` | No hay guarda de salida: con «Hay cambios sin guardar» en pantalla, un clic en el menú o cerrar la pestaña lo pierde todo. Además, despublicar un sitio no pide confirmación. | Reutilizar `UnsavedGuard` y `useConfirm`. | S-M |
| N-FE-07 | `Components/Composer/ActionBar.vue:34`; `Composables/useComposer.js:304` | «Publicar ahora» en el compositor publica al instante; en el calendario pide confirmación (`PublishNowConfirm`). Está en un menú junto a «Guardar borrador». | Usar la misma confirmación. | S |
| N-FE-08 | `Layouts/AuthenticatedLayout.vue:44-57` | `switchBrand` solo contempla algunas rutas con `{brand}`. En Importar CSV o Editar marca añade `?brand_id=` a la misma ruta y se sigue viendo la marca anterior; en el detalle de una campaña o de un sitio se queda en contenido de otra marca. | Tabla de destinos por ruta; si la página es de un recurso concreto, ir a su listado. | S |
| N-FE-09 | `bootstrap/app.php:70-125`; no existe `resources/views/errors/`; sin `router.on('invalid')` global | Un 419, 429, 500, 403 o 404 durante una visita de Inertia abre la página por defecto de Laravel, en inglés, dentro de un modal. El 429 solo está traducido para JSON. | Página de error propia en español y gestor global (419: «La sesión ha caducado, recarga»). | M |
| N-FE-10 | `Composables/useCalendarPublishNow.js:37-58` | Si «Publicar ahora» acaba en 500, 419 o corte de red no se ejecutan `onSuccess` ni `onError`, y la tarjeta queda en «Enviando…» hasta recargar. Además, si se publica otra con el sondeo en marcha, el contador no se reinicia y la segunda agota antes sus vueltas. | Liberar la tarjeta en `onFinish` si no hubo éxito; reiniciar `polls` en cada envío. | S |
| N-FE-11 | `Pages/Calendar/Index.vue:117, 551-552` | **Sin confirmar (depende del navegador).** En la lista, el campo de fecha reprograma en `@change`. Al escribir con el teclado, cada segmento válido puede disparar el cambio y mover la publicación a fechas intermedias. | Aplicar al salir del campo o con un botón. | S |
| N-FE-12 | `Pages/Calendar/Index.vue:385, 486, 541, 551, 655, 664, 679, 686`; `BatchBar`; `Pages/Approvals/Index.vue:148, 157`; `Pages/Series/Index.vue:488` | El nombre accesible incluye el UUID («Publicar ahora la publicación 9f3c…»). Un lector de pantalla lee 36 caracteres y no dice de qué publicación se trata. | Usar un extracto del texto y la fecha. | S |
| N-FE-13 | `Pages/Library/Index.vue:29-36` | «Usar» no tiene estado de envío: un doble clic crea dos borradores. Mismo patrón en `StudioAiPanel.vue:129, 464` («Crear diseño» crea dos diseños). | `busy` y botón deshabilitado. | S |
| N-FE-14 | `Pages/Inbox/Index.vue:43-52, 71-81` | `selected` no se vacía al filtrar o paginar (`preserveState`). «Cerrar» o «Marcar leídos» actúa también sobre comentarios que ya no se ven. | Limitar la selección a los comentarios visibles cuando cambie la lista. | S |
| N-FE-15 | `Pages/Dashboard/Network.vue:233, 237, 244`; `Composables/useComposer.js:240`; más de 50 textos en `app/Services` (p. ej. `AutolistService.php:174-660`, `ApprovalService.php:55, 249`, `BatchService.php:42-101`, `SeriesService.php:59, 136, 470`) y en `CalendarController:137`, `ConnectionController:121`, `OAuthController:78` | Textos sin tildes ni eñes en pantalla: «Visualizaciones por publicacion», «La fecha de publicacion debe ser futura.», «mas de un anio», «Anade al menos una franja semanal.». Incumple la norma del proyecto. | Corregir los textos y las pruebas que los fijan. | M |
| N-FE-16 | `Pages/Autolists/Index.vue:113, 305`; `Pages/Brands/Form.vue:70`; `Pages/Canva/Index.vue:18, 24, 118, 243, 274, 440, 557`; `Pages/Notifications/Index.vue:43, 49`; `Pages/Posts/Import.vue:150`; `Pages/SmartLinks/Index.vue:366`; `Pages/Library/Index.vue:66` | La sección se llama «Recursos» y las plantillas «Plantillas de publicación», pero estos textos dicen «biblioteca», que ya no existe en el menú. La importación pide además UUID de archivos. También se mezclan «video/vídeo» y «Borrar/Eliminar/Quitar». | Unificar el vocabulario con el del menú. | S |
| N-FE-17 | `public/build` | Descarga aparte del trozo común `app.js` (352 KB): revisión pública del Estudio 492 KB (motor de lienzo 335 KB y fuentes 75 KB) para una página de solo lectura; listado del Estudio 259 KB; compositor 257 KB. El `glob` de `app.js` crea además entradas para los parciales de `Pages/**`. `pdf-lib` (427 KB) ya es diferido. | Diferir los diálogos del listado, sacar el catálogo de fuentes de `app.js` y servir la revisión con imagen ya generada. | S-M |

### Bajas

| ID | Dónde | Escenario | Arreglo | Esf. |
|---|---|---|---|---|
| N-FE-18 | `Pages/Reports/Index.vue:104-106` | Mezcla fecha local y UTC: con «hasta» 2026-11-10 y 30 días sale 2026-10-11 en vez de 2026-10-12, porque se cruza el cambio de hora. **Confirmado** con Node. | Operar en UTC. | S |
| N-FE-19 | `Pages/Series/Index.vue:21, 24` | «Empieza» usa la fecha UTC (pasada la medianoche en España sale ayer). Arranca con la primera marca, no con la activa, y el formulario no se vacía tras crear. | Fecha en la zona de la marca, marca activa y limpiar al terminar. | S |
| N-FE-20 | `Pages/Posts/Manual.vue:21`; `Pages/Profile/Partials/TwoFactorForm.vue:97`; `copyAlt` de `StudioAiPanel` | Si el portapapeles falla no se avisa. En los códigos de recuperación se puede creer que se han copiado. | Mensaje de error, como en Claves de API. | S |
| N-FE-21 | `Pages/Canva/Index.vue:137-140` | Elegir la plantilla A y enseguida la B: si A responde después, los campos de A quedan bajo B. | Descartar la respuesta si la plantilla ya no es la elegida. | S |
| N-FE-22 | `Pages/Studio/Index.vue:476-479` | El estado vacío depende de lo que se está escribiendo, no del filtro aplicado, e ignora carpeta y plantillas: una carpeta vacía dice «Aquí empieza tu próxima idea». | Basarlo en `props.filters`. | S |
| N-FE-23 | `Pages/Studio/Index.vue:71-81` | **Sin confirmar.** Si se sale con una recarga en curso, `onFinish` puede rearmar el temporizador ya desmontada la página. | Usar `usePolling`. | S |
| N-FE-24 | `navigation.js:173-185` | «Cuenta» no incluye Objetivos, Webhooks, Textos guardados, Exportar ni Estado del sistema: esas páginas no marcan ninguna entrada activa y no salen en la búsqueda Ctrl+K. | Añadirlas. | S |
| N-FE-25 | `Pages/Goals/Index.vue`, `Pages/Webhooks/Index.vue` | Selector de marca propio, paneles sin la clase `card`, estado vacío con un `<p>` y «Eliminar» con otro estilo que en el resto. | Usar las piezas comunes (junto con FE-02). | S |
| N-FE-26 | `Components/Calendar/CalendarToolbar.vue`, `ViewsMenu.vue`; selector de red de `Pages/SmartLinks/Index.vue` | Estados y redes con el valor interno en minúsculas. La «×» de la búsqueda no aplica el cambio. | Etiquetas comunes y aplicar al limpiar. | S |
| N-FE-27 | `Pages/Calendar/Index.vue:94-104`; `Components/Composer/ErrorsPanel.vue:15-27` | No hay `dragend`: un arrastre cancelado deja la publicación en memoria, y soltar después otra cosa (texto, un archivo) sobre una celda la reprogramaría. «Ir» no hace nada si el campo de texto común no está montado (pestaña de una red). | Añadir `dragend`; abrir la pestaña antes de enfocar. | S |
| N-FE-28 | `Composables/textCount.js:14`; `resources/css/app.css:61, 134`; `tailwind.config.js:54` | Sin uso: `hashtagKey` y el color `overlay`. Unas 20 exportaciones solo se usan dentro de su módulo (`ALL_EMOJIS`, `countGraphemes`, `countThreads`, `countMastodon`, `USERNAME_PATTERN`, `readJson`, `MODULES`, constantes de `commandPalette` y `mcpClients`). No hay componentes ni clases CSS propias sin uso. | Borrar y quitar `export`. | S |
| N-FE-29 | `MediaSection`, `TargetMediaPanel`, `MediaUploader`, `PresetsPanel`; bloques de Sitios y SmartLinks; `Library`, `Inbox`, `Autolists` | Botones repetidos sin decir sobre qué actúan («Quitar», «Usar», «Responder»), flechas de mover activas en los extremos, error de subida sin `role="alert"`. | `aria-label` con el nombre, `disabled` en los extremos y `role="alert"`. | S |
| N-FE-30 | `Components/Studio/CaptionsPanel.vue:49, 52`; `StudioCollabPanel.vue:53, 64`; `StudioAiPanel.vue:95-96` | Textos pegados («supera512KiB»). Los comentarios muestran el identificador interno del elemento. La caducidad del enlace se calcula en la zona del navegador. El sondeo de IA sigue cada 1,5 s sin límite si hay errores. | Corregir textos, usar el nombre de la capa y espaciar o parar el sondeo. | S |
| N-FE-31 | `Components/Composer/` | Atrapado de foco `onTab` copiado en `EmojiPicker`, `SavedTextsMenu`, `HashtagSuggestions` y `DateTimePicker`; `insertAtCursor` en `TextEditor` y `FirstCommentField`; emojis como iconos junto a `Icon`; tres estilos de casilla. | Un componente desplegable común (junto con FE-06). | S-M |
| N-FE-32 | `Pages/Brands/Index.vue:13`; `app/Http/Controllers/BrandController.php:76-82` | Eliminar una marca pregunta solo «¿Eliminar la marca «X»?», sin decir qué se pierde, y al terminar no confirma nada. | Explicar las consecuencias y añadir aviso de éxito. | S |
| N-FE-33 | `Pages/Sites/Index.vue:57` | `text-brand-700` no existe en Tailwind ni en el CSS compilado: el enlace del sitio sale con el color del texto, no con el de los demás enlaces. | `text-accent-strong`. | S |

## 3. Comprobado sin defectos destacables

- Contraste: los pares principales de texto llegan a 4,5:1 en claro y oscuro. Solo bajan `foreground-subtle` (4,21) y `danger` (4,31) sobre `surface-pressed` en claro; no he comprobado si esa combinación se da en pantalla.
- Autoguardado del editor (`useStudioSave`), tablas de datos (`StudioDatasetsDialog`), exportaciones y fuentes: cancelan peticiones, descartan respuestas tardías y limpian temporizadores.

## 4. Orden recomendado

1. N-FE-01, 02 y 03: arreglos pequeños con pérdida de datos o publicación equivocada.
2. N-FE-04 junto con N-FE-09: un solo mecanismo para mostrar errores.
3. N-FE-05, 06, 07, 10, 13 y 14.
4. Textos: N-FE-15, 16 y 33.
5. Unificación con FE-02, 04, 05, 06, 11 y 19.
