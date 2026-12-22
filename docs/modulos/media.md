# Media y validación

Dos modos según `MEDIA_DISK`. Con **`local`** (producción actual) el navegador envía el fichero a la app (`PUT media/{asset}/upload`), se guarda en `storage/app/private` y las redes lo descargan por URL firmada y temporal de la app. Con **`r2`** el navegador sube el binario directo a Cloudflare R2 con URLs prefirmadas y PHP-FPM nunca recibe el vídeo. Detalle, límites y diferencias entre `local` y `public` en [Despliegue → Almacenamiento de media](despliegue.md#almacenamiento-de-media).

## Tipos de archivo

| Tipo (`kind`) | MIME | Cómo entra | ¿Publicable en redes? |
|---|---|---|---|
| `image` | JPEG, PNG, WebP | subida, URL, Drive, Canva, Studio | sí |
| `video` | MP4, MOV | subida, URL, Drive, Giphy, Canva, Studio | sí |
| `audio` | MP3, WAV, M4A, AAC, OGG | solo Studio | no (pista de audio) |
| `pdf` | `application/pdf` | **solo la exportación de Canva** ([Canva](canva.md#pdf-en-la-biblioteca)) | **no** |

Un PDF se valida por sus bytes (`%PDF-`) y por `MEDIA_MAX_PDF_BYTES`, se ve y se descarga (`GET media/{asset}/file` y `GET media/{asset}/download`, solo su dueño) y se muestra con un icono de documento. No aparece en el selector del compositor ni en `list_media`; subirlo desde el compositor o importarlo por URL o Drive da «Los PDF no se pueden publicar en redes…», y el validador de publicaciones rechaza un PDF adjunto con el mismo aviso.

## Flujo de subida

| Paso | Ruta HTTP | Código |
|---|---|---|
| Iniciar (valida MIME y tamaño) | `POST media` | `MediaUploadService::initiate()` |
| Subida (R2 prefirmado; en local `PUT media/{asset}/upload`) | — | `MediaController::upload` |
| Completar | `POST media/{asset}/complete` | `complete()` → `finalize()` |
| Borrar | `DELETE media/{asset}` | `delete()` — rechaza (409) un archivo en uso: publicación, media por destino, serie activa o autolista; ver [media por destino](media-por-destino.md#almacenamiento-y-borrado) |

A partir de `MEDIA_MULTIPART_THRESHOLD` (32 MiB) se usa multipart con partes de `MEDIA_PART_SIZE` (16 MiB). Las subidas de cliente exigen el tamaño exacto y respetan `max_bytes`. Un PUT local incompleto responde 422 y deja la reserva pendiente para reenviar el archivo. En R2/S3, cerrar una subida `single` sin objeto responde 409 y conserva la reserva. Si el objeto está disponible pero su tamaño no coincide, se invalida y se elimina. Los flujos internos pueden reservar un tamaño estimado o desconocido.

`MediaProbe` ejecuta `ffprobe` (duración, fps, códec). En R2 baja solo los primeros y últimos `MEDIA_PROBE_EDGE_BYTES` (16 MiB), donde vive el atom `moov`. Un MP4 fragmentado se baja entero hasta `MEDIA_PROBE_FRAGMENTED_MAX_BYTES` (256 MiB); por encima se rechaza pidiendo `faststart`.

Cada PUT local escribe un temporal propio junto al destino. Después de validar los bytes, solo el primer intento que encuentra la fila pendiente bajo el bloqueo puede guardar el resultado. El movimiento del temporal es el último paso y un fallo revierte el estado en la base de datos. El cierre local de un archivo pendiente responde 409. Si el audio ya recibió todos los bytes y falló el análisis, se puede reintentar el cierre. La limpieza de pendientes retira los temporales antiguos que deja un proceso interrumpido.

MCP y REST pueden pedir enlaces temporales para subir recursos y descargar archivos propios listos. Cada enlace permite una sola operación y caduca. [Pasos, permisos y caducidad](../guias/estudio-api-mcp.md#subir-o-descargar-un-archivo-con-mcp-o-rest).

## Recursos de la marca

`Pages/Resources/Index.vue` es el gestor (`/brands/{marca}/resources`) y `ResourceBrowser.vue` su versión reducida: la usan el diálogo **Elegir de Recursos** y el panel **Recursos** del Estudio. Los dos comparten árbol (`useResourceTree`), filtros (`useResourceFilters`), página (`useResourcePage`) y cola de subidas (`resourceQueue`).

- **Campos de formulario.** `ResourceField.vue` pone un archivo de Recursos en un formulario: lo usan SmartLinks (avatar y bloques), Sitios (imagen y galería), la imagen de la marca y el envío a Canva. El servidor solo manda los archivos ya elegidos (`MediaListing::chosen()`); los demás se buscan en el selector. Al crear una marca todavía no hay Recursos, así que su imagen se elige al editarla.
- **Búsqueda.** Sin carpeta elegida, buscar o filtrar abarca toda la marca y cada resultado dice en qué carpeta está. **Solo en X** lo limita a la carpeta abierta. La dirección guarda carpeta y filtros. La vista de cuadrícula o lista se recuerda en el navegador.
- **Subidas.** La página dice el tamaño máximo de cada tipo y la reserva lo repite al rechazar un archivo mayor. Se transfieren tres archivos a la vez. Si el servidor responde 429, la cola espera lo que indica `Retry-After` y sigue sola. Salir con transferencias en curso pide confirmación.
- **Lotes.** Hasta 50 archivos y 30 lotes por minuto entre la web, la API y MCP. Cada archivo que no cambia aparece con su motivo. En **Sin clasificar** se pueden añadir a la marca o borrar.
- **Varias marcas.** «Añadir a otra marca», en la selección y en el detalle, vincula los archivos a la raíz de otra marca propia. Es el mismo `attach` sobre la ruta de la marca de destino, que la API y el MCP también aceptan con `parent_id`. El archivo sigue siendo uno y cuenta una vez en la cuota; los usos y «Quitar de esta marca» son de cada marca, y «Borrar el archivo» se rechaza mientras otra lo tenga.
- **Borrado.** Bloquean los diseños vigentes, las plantillas, las publicaciones pendientes, las autolistas, los SmartLinks, los sitios y el avatar o la identidad de una marca. Una publicación ya publicada no bloquea: deja de mostrar el archivo en la aplicación y sigue igual en la red. `ResourceUsage` es la única fuente de estos usos.
- **Miniaturas.** `media:thumbnails --cooldown` vuelve a encolar cada 10 minutos las que faltan. Mientras tanto el archivo indica «Generando vista previa…» y la página consulta solo esos archivos (`ids[]`).

## Importar desde una URL (C-04a)

El compositor, el gestor de Recursos (botón «Importar»), la API y la herramienta MCP `import_media_from_url` importan una imagen o un vídeo de una URL pública. Solo con `MEDIA_DISK=local`: el parcial se anexa en disco y con `r2` responde con un error claro.

| Paso | Código |
|---|---|
| `POST media/import-url` (`throttle:10,1`; 422 si la URL no es segura o ya hay 3 importaciones vivas) | `MediaController::importUrl` → `MediaUploadService::importFromUrl()` |
| Estado sondeable (`bytes` y `total` para la barra de progreso) | `GET media/{asset}` → `MediaAsset::toPublicArray()` |
| Descarga por pasadas en la cola `media` | `ImportRemoteMedia` → `RemoteMediaImporter::run()` |
| Cierre: renombra el `.part`, valida tipo, tamaño y metadatos y vincula el archivo a su marca | `MediaUploadService::inspectUploadedObject()` y `ResourceLibrary::linkImported()` |

**Destino en Recursos.** URL, Google Drive y GIF admiten `brand_id` y `folder_id`; Recursos envía la marca y la carpeta abierta. `ResourceLibrary::importDestination()` los comprueba antes de llamar a nadie (marca o carpeta ajena, 404; carpeta sin marca, 422; en la API y el MCP, falta de `resources:write`, 403) y los guarda en `import_state.resource`. El vínculo se crea en la misma transacción que marca el archivo como listo. Si la carpeta se borra durante la descarga, queda en la raíz; si se borra la marca, sin clasificar. Recursos enseña las importaciones en curso y fallidas de la marca con su carpeta y su motivo, también al volver a entrar, y «Descartar» las borra. El compositor y Recursos comparten `useMediaImports`, `MediaImportSources` y `MediaImportStatus`.

El importador registra el inicio antes de acceder a la fuente. Cierra el archivo parcial antes de guardar el resultado de la pasada, reintentar o retirar el archivo. Los fallos internos al preparar la política del origen conservan el latido y dejan intactos los contadores de descarga.

- **Guardia SSRF** (`App\Services\Media\UrlGuard`): solo `http`/`https` en los puertos 80 y 443, sin credenciales; IDN a punycode; se resuelven A y AAAA y **todas** las IPs deben ser públicas (se bloquean privadas, loopback, link-local, metadatos, `100.64/10`, `198.18/15`, multicast y reservadas, y la IPv4 incrustada en `::ffff:0:0/96`, `64:ff9b::/96` y `2002::/16`); se rechazan `localhost` y los literales decimales, octales y hexadecimales. Se bloquea también `168.63.129.16` (IP virtual de Azure). «Privada» y «no resuelve» dan el mismo mensaje («La URL apunta a una direccion no permitida.»), para que no sirva de oráculo de la red interna (CWE-204). La conexión se fija a la IP validada (`CURLOPT_RESOLVE`, lo único que va en la clave `curl`) en cada pasada y en cada salto, con las **opciones nativas de Guzzle** (`proxy => ''`, `allow_redirects => false`, `protocols => [http, https]`, `decode_content => false`, `progress` para el tope de bytes y el plazo): Guzzle 8 lanza `InvalidArgumentException` si se le pasan por `curl` las opciones que tienen una propia. Las redirecciones se siguen a mano (máximo 5) revalidando cada `Location`. `tests/Feature/Media/UrlSourceRealHandlerTest.php` usa el `CurlFactory` real y un servidor PHP local en `127.0.0.1` para que un cambio de versión de Guzzle no pase desapercibido.
- **Pasadas**: cada ejecución del job descarga como mucho `MEDIA_IMPORT_BUDGET_SECONDS` (80 s) con `Range` (y `If-Range` con el ETag o `Last-Modified` de la primera) y se reencola **sin espera** (con `--stop-when-empty`, una espera de 1 s dejaba unos 40 s muertos entre pasadas); el presupuesto reserva `MEDIA_IMPORT_FINALIZE_RESERVE_SECONDS` (10 s) para la comprobación final. El reencolado sin espera se acota por **ritmo** y no por edad (un remoto que gotea 1 B por pasada provocaba un bucle caliente; un tope fijo de 2 h desde `created_at` mataba importaciones grandes legítimas porque contaba la espera en cola y el reparto del único worker): (1) tres pasadas seguidas que no completan y traen menos de `MEDIA_IMPORT_MIN_PASS_BYTES` (64 KB) dan la importación por fallida («La descarga no avanza»); (2) el **ritmo medio** se mide sobre el tiempo de descarga efectivo (`download_seconds`, la suma de lo que duró cada pasada, sin la espera en cola): pasada la gracia `MEDIA_IMPORT_RATE_GRACE_SECONDS` (300 s) por debajo de `MEDIA_IMPORT_MIN_RATE_BYTES` (16 KB/s) se da por fallida («La descarga es demasiado lenta»); un 4 GiB a 500 KB/s tarda unas 2,4 h y completa; (3) el tope de pasadas es el mayor entre `MEDIA_IMPORT_MAX_PASSES` (200), los tramos que pide el tamaño total (`MEDIA_IMPORT_EXPECTED_CHUNK_BYTES`, 8 MB) y las pasadas que hacen falta al ritmo mínimo prometido (`total / (MEDIA_IMPORT_MIN_RATE_BYTES × 70 s de pasada)`), los dos con ×1,25 + 10: un fichero de 4 GiB permite 4692 pasadas (650 por tramos de 8 MB) y 1 GiB permite 1182, de modo que una descarga sana por encima de 16 KB/s no se corta por pasadas; el límite real de lentitud es el ritmo (2). Una pasada que acaba en error transitorio (5xx, 408/425/429, timeout, cuota de Drive) suma su duración a `download_seconds` y una a `passes` (y `failed_passes`) antes de reintentarse, así que un remoto que intercala 503 lentos acaba cortado por ritmo o por pasadas; un 503 suelto en una descarga sana no la da por fallida. El mensaje es «La descarga es demasiado lenta» (ritmo) o «necesita demasiadas pasadas» (tope). Además, una pasada incompleta más corta que `MEDIA_IMPORT_MIN_PASS_SECONDS` (1 s) espera el resto **dentro del job** (ritmo máximo de reencolado, acota la carga de un remoto que da ≥ 64 KB por pasada sin matar nada). No se vuelve a poner `delay`: es el equilibrio frente a los ~40 s muertos de `--stop-when-empty`. Equilibrio asumido: un remoto que sostenga menos de 16 KB/s de media tras 5 min de descarga efectiva falla a propósito, y el goteo de 1 B por pasada sigue acabando `invalido` en 3 pasadas. Cada pasada deja un latido (`runs`) en cuanto empieza, antes del primer byte, para que la UI distinga una cola parada (0 pasadas empezadas) de una pasada larga; la UI considera «empezada» una importación con bytes o con latido. El punto de control es el tamaño del `media/{usuario}/{ulid}.part`; el `path` final solo se guarda cuando termina la comprobación final. Si el remoto responde 200 a una reanudación, o declara otro total entre pasadas, se reinicia una vez y, si vuelve a pasar, el asset queda `invalido` con el motivo que se sabe: «no permite descargas por partes» (mismo validador) o «cambia durante la descarga» (otro validador o total). Un 4xx del remoto (salvo 408, 425 y 429) es permanente («El servidor remoto respondió 404.»); 5xx y esos tres se reintentan.
- **Límites**: el `Content-Type` debe estar en `media.allowed_mimes`; se corta en `max_bytes` por los bytes reales aunque `Content-Length` falte o mienta; los primeros bytes se comprueban con `finfo` (un MIME falseado queda `invalido`) y el cierre repite la comprobación con el tipo real.
- **Operación**: cola `media` (`MEDIA_IMPORT_QUEUE`) con su worker en el cron `ss-media` ([despliegue](despliegue.md#cron-y-workers)). `QUEUE_NAMES` debe incluir `media` si se define en `.env`. `app:media-prune` borra los `.part` de más de 24 h que ningún asset `pendiente` use. `app:queue-probe` sondea también `media`. El límite de 3 importaciones vivas se comprueba dentro de una transacción con la fila del usuario bloqueada.
- **Interfaz**: el sondeo no se solapa (candado) y se espacia de 2 a 15 s mientras no avanza; tolera 2 errores seguidos de consulta; «Cancelar» borra el asset de una importación en curso. Si sigue `pendiente` sin un byte tras 3 minutos, avisa de que «la cola de importación no está procesando», sigue sondeando cada 15 s como mucho (no abandona: si el worker vuelve, la importación se completa y el aviso se retira en cuanto llega un latido o un byte) y «Descartar» borra el asset (libera el cupo).

## Buscador de GIFs de Giphy (C-04b)

El botón **GIF** de «Imágenes y vídeos» y de «Importar» en Recursos abre un buscador de Giphy. Solo aparece con `GIPHY_API_KEY` (sin clave no hay botón y `GET /gifs` y `POST /media/import-gif` responden 404). Ninguna red del proyecto acepta `image/gif`: el GIF elegido se importa como su **MP4** y se valida como cualquier vídeo.

| Paso | Código |
|---|---|
| `GET gifs?q=&offset=` (limitador `giphy`, `SOCIAL_GIPHY_PER_USER_PER_MINUTE` = 20 por usuario y minuto; sin `q` devuelve las tendencias) | `GifController::search` → `GiphyClient::search()/trending()` (el servidor hace de *proxy*: la clave no sale al navegador ni a las props de Inertia, que solo llevan `giphy.enabled`) |
| `POST media/import-gif` (`throttle:10,1`; el servidor NO descarga la URL del navegador: extrae el id, pide el GIF a Giphy y usa el MP4 que Giphy devuelve, rechazando lo que supere `SOCIAL_GIPHY_RATING`; 422 si la URL no es de Giphy o ya hay 3 importaciones vivas) | `GifController::import` → `GiphyClient::mp4ById()` → `MediaUploadService::importFromGiphy()` (`source = giphy`) |
| Descarga en la cola `media` | `ImportRemoteMedia` → `GiphySource` (extiende `UrlSource`) → `RemoteMediaImporter::run()` |

- **Proxy y cupo**: respuestas en caché `SOCIAL_GIPHY_CACHE_MINUTES` (10); las llamadas **reales** a Giphy se cuentan por hora: tope global `SOCIAL_GIPHY_HOURLY_LIMIT` (90 de las 100 de la clave *beta*) y tope por usuario `SOCIAL_GIPHY_PER_USER_HOURLY_LIMIT` (30), para que uno solo no agote el de todos; agotados, agotadas, el usuario ve «Has hecho muchas búsquedas de GIF; prueba en unos minutos.» (también si Giphy responde 429). Una respuesta en caché no gasta cupo (la consulta se normaliza: mayúsculas y espacios no cambian la clave) y una clave de Giphy inválida (401/403) muestra «La clave de Giphy no es válida…», se registra sin la clave y no gasta cupo. Clasificación `SOCIAL_GIPHY_RATING` (`pg-13`). Ningún mensaje de error lleva la clave ni la URL de Giphy.
- **Sin SSRF nuevo**: no se descarga la URL que mande el navegador sin más. `GiphyClient::allowedMediaUrl()` exige `https`, puerto 443, sin usuario ni contraseña, un host `media*.giphy.com` / `i.giphy.com` (`social.giphy.media_host_pattern`) y ruta `.mp4`; el resto se rechaza antes de pedir nada. `GiphySource` repite la de esquema, puerto y host en **cada redirección** (la ruta `.mp4` solo se exige a la URL inicial) y la descarga pasa por `UrlGuard` (IP pública validada y fijada). Los resultados del buscador ya vienen filtrados con la misma regla.
- **Atribución**: el modal muestra siempre «Powered by GIPHY» (obligatorio en las condiciones de Giphy).
- **Compatibilidad por red**: los GIF suelen durar menos de 3 s; `config/media_specs.php` ya exige 3 s como mínimo en Reels de Instagram y Facebook y en TikTok, y el validador los rechaza con el mínimo. Bluesky y Threads lo aceptan como vídeo normal (Bluesky con `BLUESKY_VIDEO_MAX_BYTES`). No hay ffmpeg que los alargue: solo se avisa.
- **Pruebas**: Pest con `Http::fake` (`GiphyProxyTest`, `GiphyImportTest`, `GifCompatibilityTest`, `GiphyFlowTest`, `GifPickerPropsTest`) y E2E `tests/e2e/gif-picker.spec.ts`; nada llega a Giphy.

## Reglas por red y tipo

`config/media_specs.php` (versión `2026-10-19`) define las 13 reglas: número de elementos, texto máximo, MIME, tamaño, resolución, proporción, duración, fps y códecs. `MediaValidator` las aplica; `recommended` solo avisa. Ejemplo (`instagram_image`): solo JPEG, 8 MB, proporción 0,8–1,91, texto de 2.200 caracteres.

La validación en vivo del compositor usa `POST brands/{brand}/posts/validate`. Límite ya medido: TikTok exige >= 23 fps (`frame_rate_check_failed`).

## Límites y limpieza

| Variable | Defecto |
|---|---|
| `MEDIA_MAX_IMAGE_BYTES` | 30 MiB |
| `MEDIA_MAX_VIDEO_BYTES` | 512 MiB con `MEDIA_DISK=local` (el límite de Nginx y PHP); 4 GiB con R2 |
| `MEDIA_MAX_PDF_BYTES` | 50 MiB |
| `MEDIA_PENDING_TTL_HOURS` | 24 |
| `MEDIA_IMPORT_BUDGET_SECONDS` | 80 |
| `MEDIA_IMPORT_MIN_PASS_BYTES` | 65536 |
| `MEDIA_IMPORT_MIN_RATE_BYTES` | 16 KiB/s |
| `MEDIA_IMPORT_RATE_GRACE_SECONDS` | 300 |
| `MEDIA_IMPORT_EXPECTED_CHUNK_BYTES` | 8 MiB |
| `MEDIA_IMPORT_MIN_PASS_SECONDS` | 1 |
| `MEDIA_IMPORT_MAX_PASSES` | 200 |
| `MEDIA_IMPORT_QUEUE` | `media` |

`app:media-prune` (cada hora) elimina subidas `pendiente`/`invalida` abandonadas y aborta sus multiparts. Complemento recomendado en R2: regla de ciclo de vida "Abort incomplete multipart uploads" a 1 día.

## URLs que reciben las redes

Instagram y Facebook descargan por URL firmada (`PUBLISH_MEDIA_URL_TTL`, 720 min). TikTok `PULL_FROM_URL` descarga sin firma desde `TIKTOK_VERIFIED_DOMAIN`: ver [despliegue](despliegue.md#tiktok-media-pública).

## Requisitos de despliegue

`ffprobe` en el PATH del usuario de PHP-FPM y de los workers, y CORS del bucket R2 (`PUT` desde el dominio, cabecera `Content-Type`, exponer `ETag`). Sin CORS la subida falla en el navegador aunque la URL prefirmada sea correcta.
