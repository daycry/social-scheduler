# Auditoría de «Recursos» (gestor por marca, selectores y cuota)

Copia auditada: `97a3802f`. Solo lectura.

**Cómo se ha comprobado**
- **[P]** probado con un test desechable de PHPUnit (SQLite en memoria), con ffmpeg o con Edge/Playwright, fuera del repositorio.
- **[L]** demostrado leyendo el camino completo.
- **[SC]** sin confirmar: depende de la configuración real del servidor.

No se ha abierto la aplicación completa en un navegador ni se ha consultado producción.

## Resumen

| ID | Gravedad | Título | Esfuerzo |
| --- | --- | --- | --- |
| N-RE-01 | alta | Borrar un recurso rompe SmartLinks, sitios, plantillas y avatares sin avisar | M |
| N-RE-02 | alta | «Sin clasificar» se llena con cada exportación y no se puede vaciar | M |
| N-RE-03 | alta | Buscar o filtrar en el gestor solo mira la carpeta abierta | S/M |
| N-RE-04 | alta | En los selectores, con un filtro activo las carpetas no hacen nada | S/M |
| N-RE-05 | alta | Miniaturas de PNG transparentes con fondo negro | S |
| N-RE-06 | alta | El panel Recursos del editor muestra columnas de 44 px | S |
| N-RE-07 | alta | Lo usado en una publicación ya publicada no se puede quitar ni borrar nunca | M |
| N-RE-08 | media | Tras subir aparece «Imagen no disponible» y no se corrige sola | S/M |
| N-RE-09 | media | Los .mov no se reproducen en el detalle aunque el navegador puede | S |
| N-RE-10 | media | Salir de Recursos cancela las subidas sin preguntar | S |
| N-RE-11 | media | Arrastrar una selección mueve un solo archivo | S/M |
| N-RE-12 | media | El selector del compositor obliga a abrirlo una vez por archivo | M |
| N-RE-13 | media | «Dónde se usa» no enlaza ni distingue publicaciones | M |
| N-RE-14 | media | El detalle no permite descargar, mover, renombrar ni borrar | S/M |
| N-RE-15 | media | SmartLinks, Sitios, avatar y Canva usan listas propias, no Recursos | L |
| N-RE-16 | media | Los errores salen en gris, lejos del botón, y se pierde lo escrito | S |
| N-RE-17 | media | La lista de subidas no se limpia ni tiene «Reintentar todo» | S |
| N-RE-18 | media | Recargar o volver atrás devuelve a la raíz sin filtros | S/M |
| N-RE-19 | media | Un archivo bloqueado por una publicación en la papelera da un motivo engañoso | S |
| N-RE-20 | media | La raíz dice «Esta carpeta está vacía» aunque tenga subcarpetas | S/M |
| N-RE-21 | media | En móvil no se puede desplazar la lista tocando el nombre del archivo | S |
| N-RE-22 | media | No se importa desde URL, Drive o GIF en Recursos, y MCP importa sin marca | M |
| N-RE-23 | media | No se puede compartir un archivo entre marcas desde la interfaz | M |
| N-RE-24 | media | Vídeos admitidos hasta 4 GB con un límite documentado de 512 MB [SC] | S |
| N-RE-25 | baja | La cuota no cuenta los ficheros de `studio-exports` | M |
| N-RE-26 | baja | Tipos no admitidos: selector sin filtro y mensaje incompleto | S |
| N-RE-27 | baja | Mensajes en inglés, sin tildes o sin concordancia | S |
| N-RE-28 | baja | Tamaños en bytes y duraciones en segundos con decimales | S |
| N-RE-29 | baja | «Recientes» ordena distinto en el gestor y en el compositor | S |
| N-RE-30 | baja | El selector dice que no hay imágenes cuando quedan páginas | S |
| N-RE-31 | baja | Dos lotes seguidos de 50 chocan con el límite por minuto | S |
| N-RE-32 | baja | Detalles de arrastre, y árbol obsoleto tras un 409 | S |
| N-RE-33 | baja | `resource_backfilled` sigue en el código de producción | S |

## Gravedad alta

### N-RE-01 · Borrar un recurso rompe SmartLinks, sitios, plantillas y avatares sin avisar [P]
- **Dónde:** `app/Services/Media/ResourceUsage.php:18-55` (fuentes de uso) y `app/Models/MediaAsset.php:159-199` (`usageReason`). Ninguna incluye `post_template_media`, `smart_links.avatar_media_id`, `smart_link_blocks.media_id`, `brands.avatar_media_id` ni los `media_id` de los documentos de Sitios.
- **Claves foráneas:** plantillas en cascada, avatares a null. El bloque de SmartLink no tiene FK, así que queda apuntando a un id inexistente.
- **Escenario:** pon una imagen como avatar de un SmartLink. En Recursos marca «Sin usar»: aparece. Su detalle dice «Sin usos registrados.». Selecciónala, pulsa «Borrar el archivo» y confirma. Se borra y la página pública pierde la imagen.
- **Prueba:** tres archivos (plantilla, avatar y bloque de SmartLink, avatar de marca) dieron 3 de 3 en «Sin usar», 0 usos y 3 borrados con 200. Después: plantilla con 0 archivos, avatares a null y bloque huérfano.
- **Sitios:** comprobado por lectura. `PublicSiteController.php:89` deja de encontrar la imagen y `SiteService.php:124-129` impide volver a publicar.
- **Arreglo:** añadir las cinco fuentes a `ResourceUsage::sources()` y a la protección del borrado, con etiqueta en el detalle. Para Sitios, un índice relacional del borrador y lo publicado, como el de diseños. Unificar ambas listas para que no vuelvan a divergir. **M**

### N-RE-02 · «Sin clasificar» se llena con cada exportación y no se puede vaciar [P]
- **Dónde:** `app/Services/Studio/StudioExportFiles.php:71-100` y `resources/js/Components/Studio/ExportDialog.vue:124-130` crean un medio por página sin vínculo. `resources/js/Pages/Resources/Index.vue:334,635,700-708` desactiva la selección en «Sin clasificar». `ResourceBatch.php:102` exige vínculo con la marca.
- **Escenario:** publica desde el Estudio un carrusel de 10 páginas y repítelo tres veces. En Recursos, «Sin clasificar», hay 30 imágenes que ocupan cuota. No hay casillas ni botón de borrar: solo «Ver detalle» y «Añadir a esta marca», una a una. Lo mismo pasa con lo que se quita con «Quitar de esta marca» y con lo importado por MCP.
- **Prueba:** la salida de una exportación aparece en «Sin clasificar», y el lote de borrado responde 404 «Recurso o carpeta no disponible.».
- **Agravante:** durante 30 días el borrado directo responde «…espera a que pase la ventana de proteccion o elimina la exportacion», pero no existe ninguna ruta para eliminar una exportación (`routes/studio.php:44-52`). La T-11 del Estudio sigue en borrador.
- **Arreglo:** permitir en «Sin clasificar» selección, borrado y añadir en lote eligiendo carpeta. Separar las salidas de exportación con una etiqueta o filtro propio. Cambiar el mensaje hasta que exista T-11. **M**

### N-RE-03 · Buscar o filtrar en el gestor solo mira la carpeta abierta [P]
- **Dónde:** `app/Services/MediaListing.php:53-55` (la búsqueda global solo se activa con `picker` o `studio`) y `:87`.
- **Escenario:** guarda `logo.png` en la carpeta «Logos». Desde la raíz busca «logo»: «No hay coincidencias». La misma búsqueda en «Elegir de Recursos» del compositor sí lo encuentra. «Sin usar», tipo, fecha y tamaño tienen el mismo límite.
- **Arreglo:** con búsqueda o filtros, el gestor debe buscar en toda la marca y mostrar la ruta de cada resultado, con la opción «Solo en esta carpeta». Mismo criterio en los dos sitios. **S/M**

### N-RE-04 · En los selectores, con un filtro activo las carpetas no hacen nada [P]
- **Dónde:** `app/Services/MediaListing.php:53-55`: cualquier filtro anula `folder_id`. `ResourceBrowser.vue:62-67` sigue marcando la carpeta y recargando.
- **Escenario:** en el compositor, «Elegir de Recursos», Tipo «Imagen» y luego la carpeta «Logos». La carpeta queda marcada, pero salen las imágenes de toda la marca. Igual en el editor del Estudio.
- **Prueba:** `kind=image` con `folder_id` de «Logos» devolvió también un archivo de la raíz.
- **Arreglo:** si se elige una carpeta, respetarla. La búsqueda global debe partir de la raíz o de una opción visible. Resolver junto con N-RE-03. **S/M**

### N-RE-05 · Miniaturas de PNG transparentes con fondo negro [P]
- **Dónde:** `app/Services/Media/MediaThumbnails.php:47-52`: convierte a JPEG sin componer sobre un fondo.
- **Escenario:** sube un logotipo oscuro con fondo transparente. En Recursos y en los selectores la miniatura es casi un rectángulo negro.
- **Prueba:** con el mismo comando de ffmpeg, un PNG transparente con un rectángulo gris oscuro da esquina `(0,0,0)` y centro `(20,20,20)`.
- **También:** `MediaThumbnail.vue:24` recorta a 16:9 (`object-cover`), así que en las piezas verticales solo se ve la franja central.
- **Arreglo:** componer sobre blanco o un gris neutro, o generar WebP con alfa. Usar `object-contain`. Regenerar las miniaturas existentes: el comando actual solo procesa las que no tienen `thumbnail_etag`. **S**

### N-RE-06 · El panel Recursos del editor muestra columnas de 44 px [P]
- **Dónde:** `resources/js/Pages/Resources/ResourceBrowser.vue:160` (`sm:grid-cols-3`, según el ancho de la ventana) dentro de la columna de 190 px de `resources/js/Pages/Studio/Editor.vue:718`.
- **Escenario:** abre un diseño en un portátil y entra en la pestaña de recursos. Salen tres columnas diminutas, con nombres partidos letra a letra y botones como «Reemplazar foto» o «Quitar fondo» en 44 px.
- **Prueba:** con el CSS compilado y una ventana de 1366 px, `grid-template-columns: 44px 44px 44px`, con desbordamiento horizontal y una lista de 288 px de alto.
- **Arreglo:** una o dos columnas en `scope="studio"`, o consultas de contenedor. Quitar `max-h-72` en el panel y compactar los filtros. **S**

### N-RE-07 · Lo usado en una publicación ya publicada no se puede quitar ni borrar nunca [P]
- **Dónde:** `app/Models/MediaAsset.php:192` (`posts()->exists()` sin mirar el estado) y `ResourceUsage.php:23-29,92-109`. `PostScheduling.php:92` impide borrar lo publicado.
- **Escenario:** publica un vídeo de 400 MB y después intenta borrarlo de Recursos. Respuesta: «El archivo se usa en una publicacion; quitalo de ella antes de borrarlo.», algo que la aplicación no permite. «Quitar de esta marca» también falla.
- **Consecuencia:** la cuota de 20 GB solo puede crecer con lo publicado.
- **Incoherencia:** si el archivo está en la lista propia de una red, el borrado sí lo libera al publicarse (`releasePublishedTargetMedia`, `MediaAsset.php:204-209`).
- **Arreglo:** aplicar el mismo criterio a `post_media`: tras publicar, permitir borrar el original con aviso y conservar la miniatura para el historial. Requiere decisión del propietario. **M**

## Gravedad media

### N-RE-08 · Tras subir aparece «Imagen no disponible» y no se corrige sola [L]
- **Dónde:** `app/Models/MediaAsset.php:78-82` encola la miniatura. Según `deploy/hestia/README.md:105,121`, un cron atiende la cola `media` cada minuto. `Index.vue:105-108` refresca al vaciarse la cola de subida y no vuelve a consultar. Texto en `MediaThumbnail.vue:12`.
- **Escenario:** sube cinco fotos. Aparecen cinco tarjetas con «Imagen no disponible» y sin hueco de imagen, hasta recargar. Una importación larga retrasa más la cola.
- **Si falla ffmpeg:** el trabajo captura el error (`GenerateMediaThumbnail.php:35-41`) y nada lo reintenta. `media:thumbnails` es manual.
- **Arreglo:** texto «Generando vista previa…», nueva consulta espaciada mientras falten miniaturas, un icono por tipo (audio y PDF solo dicen «Archivo») y programar el comando. **S/M**

### N-RE-09 · Los .mov no se reproducen en el detalle aunque el navegador puede [P]
- **Dónde:** `resources/js/Pages/Resources/ResourceDetail.vue:51-52`: decide con `canPlayType(asset.mime)`.
- **Escenario:** sube un `.mov` en H.264 y pulsa «Ver detalle»: «El navegador no puede reproducir este archivo…».
- **Prueba:** en Edge `canPlayType('video/quicktime')` devuelve cadena vacía, pero el mismo fichero carga y se reproduce. No probado con HEVC.
- **Arreglo:** asignar siempre `src` y avisar solo con el evento `error`, que ya está tratado. **S**

### N-RE-10 · Salir de Recursos cancela las subidas sin preguntar [L]
- **Dónde:** `Index.vue:488-497` cancela todas las filas al desmontar. No hay `beforeunload` ni `router.on('before')`, que sí existen en el compositor (`UnsavedGuard.vue:84-85`) y el editor (`Editor.vue:480-482`).
- **Escenario:** sube un vídeo grande y, a mitad, pulsa «Calendario» en el menú, o «Usar en publicación» con otro archivo. La subida se pierde sin aviso.
- **Arreglo:** reutilizar la misma protección. **S**

### N-RE-11 · Arrastrar una selección mueve un solo archivo [L]
- **Dónde:** `Index.vue:166-195` (`drag` y `drop` llevan un único id) y `:156-165` (táctil).
- **Escenario:** selecciona cinco fotos y arrastra una a una carpeta. Se mueve esa y las otras cuatro se quedan. El mensaje es «Cambio guardado.».
- **Arreglo:** si el elemento arrastrado está seleccionado, usar el lote `move` con toda la selección y mostrar el número. **S/M**

### N-RE-12 · El selector del compositor obliga a abrirlo una vez por archivo [L]
- **Dónde:** `MediaSection.vue:36-40` cierra al elegir (`libraryOpen.value = false`). `ResourceBrowser.vue` solo emite un archivo.
- **Escenario:** para un carrusel de ocho fotos hay que abrir «Elegir de Recursos», navegar a la carpeta y elegir ocho veces. El gestor sí permite selección múltiple con «Usar en publicación».
- **Arreglo:** selección múltiple con «Añadir N archivos», conservando el orden y la última carpeta. **M**

### N-RE-13 · «Dónde se usa» no enlaza ni distingue publicaciones [L]
- **Dónde:** `ResourceDetail.vue:140-145` pinta texto. La API ya entrega `type` e `id`.
- **Escenario:** un borrado falla porque el archivo se usa en una publicación. El detalle muestra «Publicación · Mi marca» y un trozo de texto (nada si no tiene texto), sin fecha, estado ni enlace.
- **Arreglo:** enlazar a la publicación, el diseño, la serie, la autolista o Identidad, y añadir estado y fecha. **M**

### N-RE-14 · El detalle no permite descargar, mover, renombrar ni borrar [L]
- **Dónde:** `ResourceDetail.vue:153-172`. `MediaAsset.php:287` y `MediaController::download` limitan la descarga a PDF.
- **Escenario:** abre una foto o un vídeo para guardarlo en tu equipo: no hay botón. Para borrar un archivo hay que cerrar, pulsar «Seleccionar» y buscar la barra. Tampoco constan la carpeta ni la fecha de subida, aunque se puede filtrar por fecha.
- **Arreglo:** añadir esas acciones y datos, y abrir la descarga a todos los tipos propios. Con doble clic en la tarjeta, abrir el detalle: hoy no hace nada. **S/M**

### N-RE-15 · SmartLinks, Sitios, avatar y Canva usan listas propias, no Recursos [L]
- **Dónde:** `SmartLinkController.php:41` (últimas 50), `SiteController.php:82` (últimas 100), `BrandController.php:106-110` (últimas 50), `resources/js/Pages/Canva/Index.vue:166` (últimos 100).
- **Escenario:** en «Editar marca», el avatar es un desplegable con nombres de fichero, sin miniaturas. Mezcla imágenes de todas las marcas, sin carpetas ni búsqueda. Si hay más de 50, las antiguas no se pueden elegir.
- **Regla afectada:** Constitución §2, «una sola aplicación».
- **Arreglo:** usar `MediaLibraryPicker` en los cuatro sitios. **L**

### N-RE-16 · Los errores salen en gris, lejos del botón, y se pierde lo escrito [L]
- **Dónde:** `Index.vue:246` cierra el diálogo antes de enviar. El fallo va a `message`, en una línea `text-sm text-foreground-secondary` (`:642`) bajo la zona de subida y los filtros.
- **Escenario:** crea la carpeta «Fotos» cuando ya existe. El diálogo se cierra como si hubiera ido bien. El motivo aparece en gris más abajo (en móvil, normalmente fuera de la pantalla) y hay que volver a escribir el nombre.
- **Arreglo:** mantener el diálogo abierto hasta la respuesta, con el error junto al campo. Usar estilo de error para los fallos generales. **S**

### N-RE-17 · La lista de subidas no se limpia ni tiene «Reintentar todo» [L]
- **Dónde:** `ResourceUploadRows.vue` y `resources/js/lib/resourceQueue.js` no eliminan filas.
- **Escenario:** sube 50 fotos. Las 50 filas con «listo» quedan encima de los filtros y la cuadrícula hasta recargar. Si fallan diez, hay que reintentar una a una. En los selectores, la lista reaparece al abrirlos otra vez.
- **Arreglo:** resumen plegable («48 de 50 subidos»), «Limpiar terminados» y «Reintentar fallidos». **S**

### N-RE-18 · Recargar o volver atrás devuelve a la raíz sin filtros [L]
- **Dónde:** `Index.vue:88-98` y `:320-332` cambian carpeta y filtros sin actualizar la URL, aunque el servidor sí acepta `folder_id` y filtros al cargar (`:18,31-32`). La vista Lista tampoco se recuerda.
- **Escenario:** entra en «Campañas / Verano», usa una foto en una publicación y pulsa Atrás: estás en la raíz.
- **Arreglo:** reflejar carpeta y filtros en la URL y guardar el modo de vista. **S/M**

### N-RE-19 · Un archivo bloqueado por una publicación en la papelera da un motivo engañoso [P]
- **Dónde:** `ResourceUsage.php:20-29` no mira `deleted_at`. En `MediaUploadService.php:521-530` la FK produce el mensaje genérico.
- **Escenario:** manda una publicación a la papelera e intenta borrar su foto: «…quitalo de ella antes de borrarlo». «Dónde se usa» la muestra como una publicación normal, sin decir que está en la papelera.
- **Arreglo:** distinguirla: «La usa una publicación de la papelera; elimínala definitivamente o espera a que caduque». **S**

### N-RE-20 · La raíz dice «Esta carpeta está vacía» aunque tenga subcarpetas [L]
- **Dónde:** `Index.vue:654-664`. El panel principal solo pinta archivos.
- **Escenario:** ordena todo en carpetas y entra en Recursos: «Esta carpeta está vacía» y «Subir el primer archivo». El árbol no muestra cuántos archivos hay en cada carpeta.
- **Arreglo:** mostrar las subcarpetas como tarjetas, añadir contadores y ajustar el texto vacío. **S/M**

### N-RE-21 · En móvil no se puede desplazar la lista tocando el nombre del archivo [L]
- **Dónde:** `Index.vue:690` pone `touch-none` en el nombre para el arrastre táctil. La lista tiene su propio desplazamiento (`:665`, `max-h-[65vh]`).
- **Escenario:** en un móvil, desliza empezando sobre un nombre: la lista no se mueve. El arrastre tampoco sirve de mucho, porque el árbol queda más arriba y la página no se desplaza sola.
- **Arreglo:** quitar el arrastre táctil (ya existe «Mover a…») o ponerlo en un asa. En móvil, evitar el doble desplazamiento. **S**

### N-RE-22 · No se importa desde URL, Drive o GIF en Recursos, y MCP importa sin marca [L]
- **Dónde:** las importaciones solo están en `MediaSection.vue:141-187`. `app/Mcp/Tools/ImportMediaFromUrl.php:27-42` no admite `brand_id` ni `folder_id`.
- **Escenario:** para guardar en Recursos una imagen de una URL hay que abrir una publicación nueva. Si la importa un asistente por MCP, cae en «Sin clasificar» (N-RE-02). Las pendientes o fallidas no se ven en Recursos.
- **Arreglo:** llevar esas opciones al gestor y añadir marca y carpeta a la API y al MCP. **M**

### N-RE-23 · No se puede compartir un archivo entre marcas desde la interfaz [L]
- **Dónde:** `ResourceLibrary.php:142` responde 404 si el archivo ya está en otra marca. `StudioAssets::attach` (web y API del Estudio) sí lo permite.
- **Escenario:** un logotipo común a dos marcas hay que subirlo dos veces, y cuenta dos veces en la cuota.
- **Arreglo:** acción «Añadir a otra marca» y un único criterio para `attach`. **M**

### N-RE-24 · Vídeos admitidos hasta 4 GB con un límite documentado de 512 MB [SC]
- **Dónde:** `config/media.php` (`MEDIA_MAX_VIDEO_BYTES`, 4 GB) frente a `deploy/hestia/nginx-overrides.conf:15` y `deploy/hestia/README.md:64` (512 MB) con disco local.
- **Escenario previsible:** un vídeo de 700 MB pasa la reserva y falla al transferirse con «La subida fue rechazada.», sin explicar el límite.
- **Falta confirmar:** disco y límites efectivos en el servidor.
- **Arreglo:** alinear `MEDIA_MAX_VIDEO_BYTES` con el servidor, mostrar el máximo antes de subir y traducir el 413. **S**

## Gravedad baja

- **N-RE-25 · La cuota no cuenta los ficheros de `studio-exports` [L].** `StudioExportFiles.php:29-65` conserva en `studio-exports` los ficheros renderizados en el servidor además de copiar las imágenes a `media/`. `MediaUploadService::quota` solo suma `media_assets`. No he encontrado ninguna purga periódica: el disco crece más de lo que indica «X de 20 GB usados». Arreglo: purgar esos ficheros por antigüedad y contarlos o avisar. **M**
- **N-RE-26 · Tipos no admitidos [P].** El `<input>` de `Index.vue:579-587` no tiene `accept`. Un GIF o un HEIC responde «Usa JPG, PNG, WebP, MP4 o MOV», aunque Recursos también admite audio y PDF (`MediaUploadService.php:718`). Sin MIME sale «El campo mime es obligatorio.». Arreglo: `accept`, texto con los tipos admitidos y mensaje completo. **S**
- **N-RE-27 · Mensajes [P].** Mover un archivo que ya no existe muestra «No query results for model [App\Models\MediaAsset].». Faltan tildes en `MediaAsset.php:192-195` («publicacion», «quitalo», «exportacion») y en `MediaUploadService.php:413,421` («tamano», «mas»). «1 seleccionados», «1 archivos seleccionados.» y «1 completados» no concuerdan. Los estados salen en minúscula («vinculando»). Conviven «Raíz» y «Raíz de la marca», y «biblioteca» y «Recursos». **S**
- **N-RE-28 · Unidades [L].** `ResourceFilters.vue:54` pide el tamaño en bytes: para 5 MB hay que escribir 5242880. Las duraciones salen como «754.213 s» (`MediaThumbnail.vue:10`, `ResourceDetail.vue:134`). Arreglo: MB y mm:ss. **S**
- **N-RE-29 · Orden «Recientes» [L].** `MediaListing.php:122-129` ordena por fecha de alta en el gestor y por fecha de vínculo en el compositor. Un archivo antiguo recién añadido desde «Sin clasificar» sale primero en uno y muy abajo en el otro. **S**
- **N-RE-30 · Vacío falso en el selector [L].** `ResourceBrowser.vue:57-61,148-150` filtra en el navegador después de paginar. En Identidad, si ninguna imagen de la primera página cumple los requisitos, dice «No hay imágenes disponibles…» junto a «Cargar más». Arreglo: filtrar en el servidor o seguir cargando. **S**
- **N-RE-31 · Límite por minuto [P].** `config/rate_limits.php:44` permite 60 altas por minuto y usuario. Dos lotes de 50 archivos pequeños en el mismo minuto dejan parte en error, y se reintentan uno a uno. Arreglo: esperar y reintentar según `Retry-After`. **S**
- **N-RE-32 · Arrastre y árbol [L].** Soltar un archivo fuera del árbol envía un movimiento a la misma carpeta y dice «Cambio guardado.» (`Index.vue:173-195,511`). Las carpetas plegadas no se abren al arrastrar encima. Cancelar el arrastre de una carpeta deja el destino resaltado (`FolderBranch.vue` no trata `dragend`). Si otra pestaña borra la carpeta abierta, «Reintentar» repite el 409 y el árbol no se actualiza. **S**
- **N-RE-33 · Resto de la migración [L].** `resource_backfilled` solo sirve para revertir `2026_12_11_000001_backfill_resource_links.php:16`, pero `ResourceLibrary.php:138-140,154` lo mantiene en cada operación. Arreglo: retirar columna y ramas con una migración nueva. **S**

## Revisado sin hallazgos

- **Consultas:** el listado hace 7 consultas con 1 archivo y con 21 [P]. No hay N+1.
- **Carpetas:** borrar una con contenido pide confirmación y sube archivos y subcarpetas al nivel superior. Ciclos, profundidad y nombres repetidos se validan bajo bloqueo de la marca.
- **Cuota:** la reserva suma los pendientes y bloquea por propietario.
- **Selección:** se limpia al cambiar de carpeta o de filtros, y tras recargar se descartan los archivos que ya no están.
- **Paginación:** el cursor está ligado a filtros y carpeta, y el cliente elimina duplicados.
- **Papelera:** `TrashService` solo gestiona publicaciones. Los archivos no tienen papelera: su borrado es irreversible y el diálogo lo avisa.
- **Orientación EXIF:** ffmpeg 9.0.2 en local la respeta. No comprobado con la versión del servidor.
- **Diseños y medios:** son dos sistemas de carpetas distintos (`studio_design_folders`, plano; `resource_folders`, en árbol). Es una decisión del plan, no un fallo.

## Orden recomendado

1. N-RE-01 (pérdida de contenido público).
2. N-RE-03 y N-RE-04 juntos, más N-RE-05, 06, 08 y 09: es lo que más se ve y cuesta poco.
3. N-RE-02 y N-RE-07 (la cuota no se puede liberar).
4. N-RE-10, 11, 12, 16 y 17 (flujo diario).
