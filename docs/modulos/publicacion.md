# Publicación y cola

Un `Post` tiene uno o varios `PostTarget` (uno por cuenta/red). Cada destino se publica de forma independiente y con idempotencia.

YouTube [solo se gestiona desde la web](mcp.md#redes-que-solo-se-gestionan-desde-la-web). El MCP, la API y los webhooks no lo ven ni lo cambian. La cola publica igual lo que se programó en la web.

## Piezas

| Pieza | Ruta |
|---|---|
| Alta, edición, programación | `app/Services/PostService.php` (fachada), `app/Services/Posts/` (`PostPlanner`, `PostApproval`, `PostScheduling`, `PostTransitions`, `PostSignature`), `app/Http/Controllers/PostController.php` |
| Despachador (cada minuto) | `app/Jobs/DispatchDuePosts.php` |
| Publicador de un destino | `app/Jobs/PublishPostTarget.php` |
| Sondeo de procesos asíncronos | `app/Jobs/PollPublishStatus.php` |
| Recuperación | `app/Services/PublishRecovery.php` |
| Resultados y avisos | `app/Services/PublishOutcomes.php`, `app/Notifications/PublishFailed.php` |
| Política de cuota | `app/Services/QuotaPolicy.php` |
| Historial | `app/Models/PublishAttempt.php` (tabla `publish_attempts`) |
| Publicadores | `Meta/Instagram/`, `Meta/Facebook/`, `Google/YouTubePublisher.php` (fachada), `TikTok/TikTokPublisher.php`, `Bluesky/BlueskyPublisher.php`, `Threads/ThreadsPublisher.php` |

## Garantías (CA-06 / CA-07)

`PublishPostTarget` implementa `ShouldBeUnique` por destino y reclama la fila con `lockForUpdate`. Persiste el estado `publicando` **antes** de llamar a la red. Antes de reintentar, o si ya hay referencia externa, llama a `Publisher::findPublished()` y solo publica si la red no tiene constancia. Así un timeout no produce duplicados.

- **Duda sobre un envío** (`post_targets.delivery_uncertain`): se marca cuando un error no descarta que la red recibiera el contenido (`PublishException::mayHaveBeenSent()`: red, 5xx o cualquier código que no conste como previo al envío) o cuando el worker muere publicando. Ningún error posterior la borra (vencida, reconexión…): solo publicar o comprobarlo. Con la marca, «Reintentar», reprogramar o editar guardan en `progress.reconcile` lo que se envió (referencia, progreso, texto, opciones, duración y ventana) y el siguiente intento lo busca en la red, con esos datos y no con los editados, antes de publicar. `PostTarget::deliveryInDoubt()` dice si queda alguna duda; un `reconcile` de un envío que la red rechazó lleva `doubt: false` y no cuenta.
- **Un destino con duda no se quita ni cambia de tipo** (`PostPlanner`): se perdería lo necesario para comprobarlo y al volver a añadirlo saldría dos veces. Es un error de validación en `targets`, el mismo en la web, la API (422) y el MCP, que remite a «Ya está publicado» o «Publicar igualmente». Borrar la publicación entera sí se permite, y un destino cuya cuenta ya se eliminó se puede quitar.
- **Comprobación fallida ≠ no publicada**: si Facebook o YouTube no responden a la búsqueda, o quedan páginas por mirar, el intento es transitorio (`facebook_busqueda_incompleta`, `youtube_busqueda_incompleta`) y no se publica nada. Sin cupo de YouTube se aplaza.
- **Comprobación imposible** (`UnverifiablePublishException`, código `no_verificable`): si la red rechaza la consulta (permiso retirado) o falta un dato que no va a llegar (vídeo sin texto cuyo archivo no tiene duración, fotos de TikTok sin `publish_id`), esperar no sirve. El destino falla con la causa y `may_be_published`, y el usuario elige en el compositor, la API (`…/manual-published`, `…/retry` con `force` y `target_id`) o el MCP (`mark_post_published`, `retry_post`): «Reintentar» vuelve a comprobar, «Ya está publicado» lo cierra sin llamar a la red y «Publicar igualmente» publica solo ese destino sin comprobar. Si ningún intento anterior llegó a enviar nada, se publica con normalidad.
- **Un sondeo a la vez.** Varias redes suben o crean la publicación durante el sondeo, así que `PollPublishStatus` toma un cerrojo por destino (caduca 10 s después de su `$timeout`); si está ocupado, termina sin tocar nada. Si se pierde la caché, decide la base de datos: `PublishRequest::claim()` guarda el avance con un UPDATE condicionado que solo gana una pasada, y la otra se retira (`publish.superseded`).
- **Creaciones que la red no deduplica** (`PublishRequest::createOnce()`, LinkedIn, Pinterest y fotos de TikTok): antes de enviar se anota en `progress` el número de envío (`create_attempts`), que pudo llegar (`posting`) y hasta cuándo se considera en vuelo (`creating_until`). El sondeo solo busca la publicación en la red si hubo un envío anterior; si no, otra con el mismo texto pasaría por esta. Un fallo pasajero al crear espera y se agota como el de `PublishPostTarget` (mismo backoff, mismo máximo), sin salir de `procesando`; un 429 o un 401 no cuentan. Si el worker muere en cada pasada, al llegar al máximo de envíos el sondeo ya solo busca y, si no aparece, falla con `reintentos_agotados`.
- **Búsqueda de lo publicado en LinkedIn y Pinterest**: se recorren las publicaciones, de 100 en 100, hasta la fecha del envío; si tras 5 páginas no se alcanza, `no_verificable`. No se acepta una que ya sea de otro destino de la aplicación (`PublishRequest::isTaken()`). En LinkedIn manda el archivo subido (`content.media.id` o `multiImage` frente a `progress.assets`) y, si la red no lo devuelve, el texto. En Pinterest, el tablero, el título y la descripción. Si coincide otra sin texto y sin archivo que comparar, `no_verificable`: nunca se da por encontrada.
- **Fotos de TikTok**: `content/init` ya crea la publicación. Si se pierde su respuesta no hay `publish_id` y TikTok no lista lo publicado: `no_verificable`. Un vídeo no tiene este problema, porque no sale hasta que se sube el archivo.
- **Pines enviados con una versión anterior a `posting`**: la migración `2026_12_21_100000` marca los que quedaron a medias. Los workers tienen que estar parados mientras se ejecuta; si uno antiguo envía un pin después, ese pin queda sin marca.
- **Reels e historias de vídeo de Facebook**: el `video_id` se guarda antes del cierre (`finish`); un reintento consulta y cierra ese mismo vídeo. Un vídeo sin texto se reconoce por no tener descripción y durar lo mismo que el archivo.

Clasificación de errores (`app/Connectors/Exceptions/`):

| Excepción | Efecto |
|---|---|
| `TransientPublishException` | vuelve a `programada` con backoff `[60, 300, 900]` s; hasta `PUBLISH_MAX_ATTEMPTS` (4) |
| `PermanentPublishException` | `fallida` con motivo y aviso `PublishFailed` (una sola vez) |
| `QuotaExceededException` | según `PUBLISH_QUOTA_POLICY` |
| `ReconnectRequiredException` | se renuevan las credenciales una vez (`CredentialRenewal`); si la red insiste, el destino espera la reconexión; se conserva. Las dos vueltas y la propia renovación comparten el presupuesto de tiempo del job: si no cabe otra llamada, la segunda queda para el siguiente intento |

Un fallo inesperado deja el destino `publicando`; `PublishRecovery` lo retoma tras `PUBLISH_STUCK_AFTER_MINUTES` (10).

## Publicar ahora

`PostService::publishNow()` (y `create`/`update` con `publish_now: true`) publica sin esperar a la hora programada, con la misma validación de contenido y cuentas que al programar pero sin exigir fecha futura: la fecha la pone el servidor (`now()`) y no se acepta junto con `scheduled_at`. Los destinos quedan `programada` y, **después del commit** (`DB::afterCommit`, porque la cola `database` tiene `after_commit=false`), se encolan los vencidos de ese post con `DispatchDuePosts::dueTargets($post)`, la misma consulta que usa el despachador del minuto.

No hay defensa nueva ni cambios en `PublishPostTarget` (ADR-005, opción O1): un segundo despacho del mismo destino lo descarta `ShouldBeUnique` si el job sigue en cola, y el `claim()` con `lockForUpdate` sale sin publicar si el destino ya está `publicando` o en un estado final. Un post en vuelo o publicado se rechaza con el mismo error que `update`. Durante unos segundos el destino se ve `programada`, hasta que el worker lo reclama.

Se usa desde el compositor (menú de la barra de acciones), desde el calendario y la lista (`POST posts/{post}/publish-now`), siempre con confirmación (`PublishNowConfirm.vue`), y desde el MCP (`publish_post_now`).

## Compositor y texto por red

El compositor (`resources/js/Pages/Posts/Compose.vue`, pantalla completa) escribe un **texto común** y permite «Editar por red»: cada destino puede tener un texto propio (`post_targets.text`; `null` = vinculado al común). Lo que se publica es el **texto efectivo** (`PostTarget::effectiveText()`), resuelto al leer, de modo que cambiar el texto común actualiza todos los destinos vinculados y deja intactos los propios. Los límites de caracteres y hashtags de cada red se validan sobre el texto efectivo.

El **tipo de publicación** de cada red se elige en un desplegable (listbox accesible, `Composer/ContentTypeSelect.vue`) junto a la pastilla de la cuenta activa, con icono, nombre y subtítulo por tipo. El servidor expone en `contentTypes` el `label`, la `description` (`ContentType::description()`) y las `limitations` de cada tipo ofrecido; si una red solo ofrece un tipo se muestra como etiqueta fija.

Las **opciones por red** (YouTube y TikTok) viajan en `options` de cada destino y las normaliza `PostPlanner::plan`. Los interruptores se recuerdan por marca y red en `composer_presets` (`ComposerPresetService`) y se usan como valores iniciales al activar la red: solo los escribe el compositor web, nunca el MCP. Las **notas internas** (`posts.notes`) nunca se publican. El generador de enlaces con UTM es un diálogo del cliente sin modelo ni endpoint.

**Hashtags sugeridos** (C-04a, D5: **sin IA**): `HashtagStats::suggest(User, Brand, ?Network)` extrae los `#tags` del texto publicado de cada destino de la marca (el texto propio del destino manda sobre el del post; misma extracción `App\Support\Hashtags` que los *facets* de Bluesky, Unicode y sin distinguir mayúsculas), los cruza con la **última lectura de métricas** de cada destino (`post_metric_snapshots`, interacciones como en `BestTimesService::engagement()`) y los ordena por rendimiento: interacciones medias de los posts que lo usan, que equivale a la mejora sobre la media de la marca (`lift_pct`). Solo salen los usados **al menos 2 veces** (`social.hashtags.min_uses`), hasta 15 (`limit`), dentro de `social.hashtags.days` (365) y con caché de 60 minutos por usuario, marca y red. Sin `network` no cuenta YouTube ([cifras aparte](analitica.md#cifras-que-van-aparte)); el menú pide su lista por separado. Una marca sin histórico devuelve `available: false` y «Aún no hay datos suficientes…». `HashtagController` (`GET brands/{brand}/hashtags`, `throttle:60,1`, `network` opcional; marca ajena = 404 por el `UserScope`) lo sirve al compositor y el MCP lo expone como `suggest_hashtags`; nunca hay llamada a Anthropic ni a otro servicio. En el cliente, `Composer/HashtagSuggestions.vue` (botón **Hashtags** de la barra) muestra los chips; al pulsar uno se inserta `#tag` en el cursor del campo activo con `insertIntoActive(text, {pad: true})` (`padForInsert`: un espacio a cada lado solo si pega con una palabra) y se avisa si algún destino supera su máximo (`limits[tipo].max_hashtags`, Instagram 30; el de Threads se añadirá con la red).

**Estado del compositor**: `useComposer` mantiene el contexto que consumen los componentes. `useComposerMedia` gestiona los archivos compartidos, los específicos de cada destino y su selección desde la biblioteca. `useComposerCampaigns` gestiona la creación de campañas y el cambio de campaña de una publicación que ya no se puede editar.

**Textos guardados** (`saved_texts`, `App\Models\SavedText`): fragmentos y grupos de hashtags por usuario (`user_id` con `UserScope`) con `brand_id` opcional (nulo = «Todas las marcas»; al borrar la marca se borran los suyos). `SavedTextService` hace el CRUD y `forBrand()` devuelve al compositor (prop `savedTexts` de `PostController::compose`) los de la marca más los globales. `SavedTextController` sirve `settings/saved-texts*` (la página `SavedTexts/Index` y el CRUD); la `SavedTextPolicy` responde 403 al editar o borrar un texto ajeno (el controlador carga sin `UserScope` para poder auditarlo, `access.denied`) y `SavedTextRequest` exige que la marca sea del usuario. En el cliente, `useComposer` registra el «campo activo» (`registerField`/`insertIntoActive`; cada `TextEditor` se registra al recibir el foco) y `Composer/SavedTextsMenu.vue` inserta en el cursor de ese campo. No hay herramienta MCP: no son un campo del post.

**Facebook: varias fotos e historias (T-31).** `facebook_photos` (de 2 a 10 fotos) sube cada foto con `published=false` y las publica juntas con `attached_media` en `/feed`; `facebook_story` publica una historia de foto (`photo_stories`) o de vídeo (`video_stories`, asíncrona como el reel). Aparecen en `list_accounts` y en el selector de tipo del compositor como el resto de redes (`contentTypes`, con sus límites en `config/media_specs.php`), y la recuperación usa `progress.photos` y `findPublished` como los demás publicadores. Contrato, estado de verificación y límites en [decisiones por red](../referencia/decisiones-por-red.md#facebook-varias-fotos-e-historias-t-31); la publicación real la valida el usuario en el smoke M-04.

**Opciones de publicación (T-34).** El compositor ofrece, con el patrón de opciones por red de cada destino: lugar (`location_id` en imágenes, Reels y carruseles de Instagram; `place` en texto y fotos de Facebook) con búsqueda de lugares de Meta o el id pegado a mano, el editor de etiquetas de usuario (`user_tags`, solo imagen de Instagram) y la portada del vídeo de LinkedIn (`uploadThumbnail`, en «Media de LinkedIn»). La búsqueda de Meta puede estar restringida para la app (exige la función «Page Public Metadata Access»): entonces la UI lo explica y se pega el id. Contratos y estado de verificación en [decisiones por red](../referencia/decisiones-por-red.md#opciones-de-publicación-t-34); la API REST y el MCP aceptan las opciones pero no buscan lugares (no hay cambios en OpenAPI: `options` ya es un objeto libre).

**Primer comentario** (C-01b, Instagram, Facebook, YouTube, LinkedIn, Threads y Bluesky; TikTok, Pinterest y las Stories no lo admiten). Vive en columnas de `post_targets` (`first_comment`, `first_comment_status`, `first_comment_attempts`, `first_comment_external_id`, `first_comment_error`, `first_comment_at`) y su estado, el enum `FirstCommentStatus` (`pendiente` · `comentando` · `publicado` · `fallido` · `no_admitido`), es **independiente de `PostStatus`**: un fallo del comentario nunca degrada un destino publicado.

- **Alta y máximo.** `PostRequest` (`targets.*.first_comment`) y `PostPlanner::plan()` validan contra `media_specs.types.*.first_comment.max` (Instagram 2.200, Facebook 8.000, YouTube 10.000, LinkedIn 1.250, Threads 500, Bluesky 300); un tipo sin entrada (TikTok, Stories) lo rechaza. Cambiar solo el comentario **no** llama a `freshAttempt()`. No se guarda en la biblioteca ni en las autolistas.
- **Encolado.** `PublishOutcomes::published()` es el único punto de entrada: deja el comentario `pendiente` en la misma transacción y despacha `PostFirstComment` con `DB::afterCommit`. `PublishPostTarget` no cambia.
- **Job `PostFirstComment`** (cola `publish`): `ShouldBeUnique` (`fc:{id}`) y reclamo con `lockForUpdate` (pasa a `comentando` y persiste antes de llamar a la red). Idempotencia en tres capas: si ya hay `first_comment_external_id` no hace nada; **siempre** busca el comentario propio (`FirstCommenter::findOwnComment`, por autor y texto normalizado) antes de crear; crea y guarda el id en la misma pasada. La única ventana de duplicado es «la red aceptó y el worker murió antes de guardar el id»: el siguiente intento la cierra con la búsqueda. Transitorio: vuelve a `pendiente` y se libera con backoff `[60, 300]` s (tope `PUBLISH_COMMENT_MAX_ATTEMPTS`, 3); permanente o reconexión: `fallido` con el motivo y aviso in-app (`FirstCommentFailed`, canal `database`); comentarios cerrados, vídeo privado o «para niños»: `no_admitido`, sin aviso.
- **Conectores.** Contrato `Connectors\Contracts\FirstCommenter` (`comment()`, `findOwnComment()`), aparte de `Publisher`; `ConnectorRegistry::commenterFor()` lo devuelve si el publicador de la red lo implementa (Instagram y Facebook sobre `Meta/Comments`; YouTube con `commentThreads`, 50 unidades de cuota por comentario y 1 por búsqueda). TikTok no lo implementa.
- **Threads y Bluesky (T-24).** Reutilizan la lógica de respuesta del inbox. *Threads* (`ThreadsComments::create`/`findOwn`): contenedor `TEXT` con `reply_to_id` = id de la publicación + `threads_publish`; exige `threads_manage_replies` (ya pedido; sin él, «reconecta»). `findOwnComment` lee `GET /{id}/replies` (cronológico, `threads_read_replies`) y compara autor y texto normalizado; sin permiso de lectura devuelve `null`. *Bluesky* (`BlueskyComments::create`/`findOwn`): registro `app.bsky.feed.post` con `reply{root,parent}` = la propia publicación (uri y cid), con enlaces, etiquetas y menciones (`Facets`); el cid se lee del PDS de la cuenta (`getRecord`), no del AppView, que puede ir por detrás. `findOwnComment` lee el repositorio propio (`com.atproto.repo.listRecords`, sin índice de por medio) y filtra por `reply.parent`. En ambas, si la búsqueda acotada se agota con más resultados, **o Threads no tiene `threads_read_replies`**, es inconclusa (`CommentSearchInconclusiveException`: el job no crea otro a ciegas, protegido por `first_comment_sent_at`). Un permiso **opcional** de respuestas rechazado por Threads (`threads_read_replies`, `threads_manage_replies`) lanza `ScopeMissingException`: falla solo ese comentario o lectura, se retira el scope y la cuenta **no** se marca para reconectar (sigue publicando); solo un token rechazado marca la cuenta. El límite del comentario cuenta como el texto de su red (`first_comment.count` en `media_specs`: grafemas y 3.000 bytes en Bluesky, regla de bytes de emojis en Threads), en servidor y en el contador del compositor. El compositor muestra el campo porque `media_specs` define `first_comment` para esos tipos; no hay UI propia. Contrato y fuentes en [decisiones por red](../referencia/decisiones-por-red.md).
- **YouTube y reconexión.** Comentar exige el scope `youtube.force-ssl` (`config/social.php`). Las cuentas conectadas antes no lo tienen: `YouTubeComments::canComment()` es falso, el compositor deshabilita el campo y pide reconectar el canal (en Conexiones, «+ Conectar» en la tarjeta de YouTube actualiza la cuenta por su identificador), y el job deja `fallido` («Reconecta el canal…») sin llamar a la API. Publicar no se ve afectado.
- **Recuperación.** El paso 6 de `PublishRecovery::run()` (`comments`) relanza los `comentando` colgados y los `pendiente` sin job vivo desde hace más de `PUBLISH_STUCK_AFTER_MINUTES`.
- **Editar y reintentar (solo web).** `FirstCommentService::update()` cambia el texto de un comentario `fallido` (`PATCH posts/{post}/targets/{target}/first-comment`, valida el máximo, no toca `text` ni los intentos) y `retry()` (`POST …/first-comment/retry`) lo pasa a `pendiente`, reinicia los intentos y despacha el job con el texto vigente; ambas con `throttle` y la política del post. Es la única edición admitida en un destino publicado. El MCP no lo expone: `create_post`/`update_post` aceptan `targets[].first_comment` (mismas reglas, vía `PostRequest::rules()`) y `get_post` devuelve `first_comment`, `first_comment_status` y `first_comment_error`.
- **Marca de envío y búsqueda inconclusa.** `first_comment_sent_at` se escribe **antes** del POST de creación y `retry()` no la borra: es la constancia de que un envío pudo llegar a la red aunque diera timeout. Si `findOwnComment()` lanza `CommentSearchInconclusiveException` (la búsqueda acotada no llegó al final de la lista), el job solo crea si la marca es nula; con marca no crea a ciegas: backoff y, agotado, `fallido` con las dos salidas. Si la búsqueda concluye (llega al final), manda la red: adopta el comentario si está y lo crea si no.
- **Salidas del usuario (solo en `fallido`, con `throttle` y la política del post; 404 para destinos ajenos).** `POST …/first-comment/published` (`FirstCommentService::markPublished()`) cierra como `publicado` y limpia el error **sin llamar a la red ni encolar**; no guarda `first_comment_external_id`, así que un «publicado» marcado a mano no tiene id y no se distingue en datos de uno verificado salvo por ese campo nulo. `retry(force: true)` (`force` en `…/first-comment/retry`) despacha `PostFirstComment($id, true)`: `force` salta la guarda de búsqueda inconclusa solo para el envío anterior al clic (`first_comment_sent_at` < `requestedAt` del job). Si la pasada forzada escribe una marca nueva y da timeout o se libera con `release()`, las pasadas siguientes del mismo job aplican la regla normal (marca + inconclusa), de modo que un clic produce como máximo un POST a ciegas.
- **UI.** `Composer/FirstCommentField.vue` (contador por red, campo activo para textos guardados) dentro de `TargetOptions.vue`; `TargetStatusPanel.vue` muestra el estado con Editar y Reintentar cuando está `fallido`.

Limitación conocida (anterior a esta iniciativa, fuera de alcance), salvo en LinkedIn y Pinterest: dos destinos de la **misma cuenta** con el **mismo texto efectivo** pueden confundirse en `Publisher::findPublished()`, que identifica lo ya publicado por el contenido. Si hace falta publicar dos veces en una cuenta, usa textos distintos.

## Recuperación (`PublishRecovery::run()`)

Se ejecuta al inicio de cada pasada del despachador:

- `failOrphans`: cuenta eliminada → `fallida`.
- `failInactiveProcessing`: destino `procesando` con cuenta sin reconectar más de `PUBLISH_RECONNECT_GRACE_HOURS` (72 h) → `fallida` (`cuenta_no_disponible`).
- `failExpired`: destinos automáticos vencidos con más de `PUBLISH_MAX_LATENESS_HOURS` (24 h) de retraso → `fallida` (vencida). Un destino manual no vence: se puede marcar como publicado cuando se haga.
- `resumeStuck` y `repoll`: retoma colgadas y procesos asíncronos.
- `resumeComments` (clave `comments`): relanza los primeros comentarios colgados o pendientes sin job vivo (ver «Primer comentario»).

## Política de cuota

`reschedule` (por defecto): aplaza hasta que la red libere cupo; falla con motivo `cuota` si el aplazamiento superaría `max_lateness_hours`. `fail`: falla al instante. En YouTube la cuota se cuenta localmente (`YouTubeQuota`): 10.000 ud/día, 1.600 por subida.

## Sondeo y subidas largas

- Instagram: contenedor → espera `status_code` → `media_publish`. Imagen y story publican en el acto si el contenedor ya está `FINISHED`; si no pasan a `procesando`.
- YouTube: subida reanudable en trozos de 8 MiB leídos en streaming (`MediaChunkReader`), nunca el vídeo entero en memoria. `YouTubePublisher` es la fachada y reparte el trabajo: `YouTubeClient` (peticiones y cupo `YouTubeQuota`, en la tabla `daily_quotas`), `YouTubeErrors` (traducción de errores, según se publique, se lean competidores o estadísticas), `YouTubeResumableUpload` (sesión, guardada en `progress`, y trozos), `YouTubeVideoStatus` (sondeo por ID y recuperación por tag con el mismo cliente), `YouTubeVideoMetadata` (título, descripción, tags y el tag opaco por destino) y `YouTubeComments` (primer comentario e inbox, sin depender del publicador).
- TikTok: subida por pasadas con presupuesto (`TIKTOK_UPLOAD_BUDGET` 80 s, marca dura `TIKTOK_PASS_SECONDS` 100 s). El estado vive en `progress`.
- LinkedIn: el vídeo se sube por las partes que indica LinkedIn, en pasadas con presupuesto (`LINKEDIN_UPLOAD_BUDGET` 80 s, marca dura `LINKEDIN_PASS_SECONDS` 100 s). Cada parte aceptada se guarda en `progress.linkedin_upload` y no se repite. Un vídeo que cabe en una pasada se publica en ella; si no, cuando termina la subida la publicación la crea el siguiente sondeo. Si caducan las direcciones de subida se empieza de nuevo una sola vez. Si se pierde la respuesta al cerrar la subida y LinkedIn rechaza el segundo cierre, se consulta el estado del vídeo antes de darlo por fallido.
- **Presupuesto de las pasadas de subida.** TikTok, YouTube y LinkedIn comparten `Support/UploadPassBudget`, construido sobre `StepBudget`: presupuesto blando (`upload_budget_seconds`). Tras el primer intento de trozo, la siguiente parte necesita tiempo restante y al menos `upload_min_slice_seconds` de margen. La marca dura (`pass_seconds`) acota el timeout HTTP de cada llamada. Pinterest no lo usa: no tiene pasadas de subida por trozos y le basta el `StepBudget` por llamadas del job.
- Plazos: `PUBLISH_POLL_MAX_MINUTES` (30) para el procesado; `PUBLISH_UPLOAD_MAX_MINUTES` (240) para la subida.

## Bluesky

`BlueskyPublisher` (`Publisher` + `StatusPoller`) escribe un `app.bsky.feed.post` en el repositorio de la cuenta. No cambia `PublishPostTarget` ni `PollPublishStatus`.

| Tipo | Contenido | Límites (reglas en `config/media_specs.php`, topes en `config/social.php`) |
|---|---|---|
| `bluesky_post` | texto y de 0 a 4 imágenes | **300 grafemas** (un emoji compuesto cuenta 1) y 3000 bytes UTF-8; imagen: tope `BLUESKY_IMAGE_MAX_BYTES` (**2 MB** por defecto) |
| `bluesky_video` | 1 MP4 con texto opcional | tope `BLUESKY_VIDEO_MAX_BYTES` (**50 MB** por defecto), hasta 3 min |

- **Texto y facets.** `Facets::build()` genera enlaces (con esquema), hashtags (sin números puros, 64 grafemas como máximo) y menciones (`@handle`, solo si `resolveHandle` lo resuelve; si no quedan como texto plano). Los índices son **bytes UTF-8** (`byteStart`/`byteEnd`), no caracteres. `langs` sale de `BLUESKY_DEFAULT_LANGS` (`es`). El conteo por grafemas es `App\Support\TextLength` (PHP) y `resources/js/Composables/textLength.js` (`Intl.Segmenter`): `MediaValidator` lo aplica a compositor y MCP, así que el mensaje de 301 grafemas es el mismo en los dos.
- **Imágenes.** `uploadBlob` por imagen con su `aspectRatio`. Una imagen por encima del tope se recomprime en una **copia derivada** JPEG (`ImageDownscaler`: calidad 85→55 y, si hace falta, reducción de tamaño; cacheada en el disco de media por media, tope y versión de reglas; la original no se toca). Si no baja del tope, **falla el guardado** con un mensaje claro; si se puede, se avisa de la recompresión.
- **Vídeo.** `getUploadLimits` (cupo diario y email verificado; `canUpload` falso → fallo permanente con mensaje claro; cupo agotado → `QuotaExceededException` y la política de cuota), token de servicio (`getServiceAuth`), subida del MP4 en **una sola petición en streaming** (`MediaChunkReader`) a `video.bsky.app` con timeout `BLUESKY_UPLOAD_TIMEOUT` (80 s, dentro de los 85 s del paso) y el destino pasa a `procesando(jobId)`. `poll` consulta `getJobStatus`: `JOB_STATE_COMPLETED` con el *blob* → `createRecord` con `embed.video` y `publicada` con el enlace `bsky.app`; `JOB_STATE_FAILED` → fallo con su código. Un vídeo mayor que el tope se **rechaza al guardar**: «Bluesky solo admite vídeos de hasta 50 MB en esta instalación; este pesa X MB.»
- **Idempotencia.** La `rkey` es una TID (`Tid::generate()`, 13 caracteres base32-sortable, monótona) generada y guardada con `checkpoint()` en `progress.rkey` **antes** de `createRecord`. Un reintento la reutiliza y `findPublished()` hace `getRecord` (`RecordNotFound` → no existe). Además, ante cualquier error de `createRecord` (timeout con la respuesta perdida, 5xx o `rkey` repetida: el error exacto del PDS no está verificado) se comprueba con `getRecord` antes de fallar. Un fallo de red al comprobar es transitorio: nunca se publica a ciegas.
- **Errores** (`BlueskyErrors`): sesión inválida tras renovar → reconexión; 429/5xx/red → transitorio; cuenta suspendida o rechazo del contenido → permanente con mensaje.
- ⚠️ Sin verificar hasta el smoke real (T-30): el `aud` de `getServiceAuth` para subir vídeo (se usa `did:web:` + host del PDS), el error del PDS ante una `rkey` repetida y el host de lectura pública de métricas.

## Contenedores de Instagram y Threads

Los dos publicadores validan la petición y delegan la creación, el sondeo y la publicación en `Support/ContainerPublishFlow`. `InstagramContainers` y `ThreadsContainers` implementan `ContainerNetwork` con los endpoints, parámetros, lectura del estado y búsqueda de la publicación de cada red. Instagram y Threads descargan la media desde una URL pública firmada que `PublishRequestFactory` obtiene con `MediaAsset::publicUrl()`.

Cuando un contenedor está en `ERROR` o `EXPIRED`, incluso si es hijo de un carrusel, el flujo lanza `PermanentPublishException` con `contenedor_error` o `contenedor_caducado` y el motivo de la red. `PublishPostTarget` y `PollPublishStatus` guardan el código en el destino fallido.

## Threads

| Tipo | Contenido | Límites verificados el 2026-10-27 (`config/media_specs.php`, valores de T-54) |
|---|---|---|
| `threads_text` | solo texto (obligatorio) | **500 caracteres**; cada emoji cuenta sus **bytes UTF-8** (`count = threads`) |
| `threads_image` | 1 imagen, texto opcional | JPEG o PNG de **8 MB**, relación hasta 10:1 |
| `threads_video` | 1 vídeo, texto opcional | MP4 o MOV, H.264 o HEVC, 23–60 fps, ancho ≤ 1920, de más de 0 s a **300 s**, **1 GB** |
| `threads_carousel` | de **2 a 20** imágenes o vídeos mezclados, texto opcional | las reglas de imagen y vídeo; cuenta como **1** publicación en la cuota |

- **Contenedor y estado.** `POST /{user}/threads` crea el contenedor (`TEXT`, `IMAGE` o `VIDEO`; `image_url`/`video_url`); `GET /{container}?fields=status,error_message` devuelve `IN_PROGRESS`, `FINISHED`, `ERROR`, `EXPIRED` (24 h) o `PUBLISHED`; con `FINISHED` se publica con `POST /{user}/threads_publish` (`creation_id`) y se pide el *permalink* (`GET /{id}?fields=permalink`, accesorio). `ERROR` y `EXPIRED` lanzan `PermanentPublishException` con el `error_message` traducido (`FAILED_DOWNLOADING_VIDEO`, `INVALID_FRAME_RATE`, `INVALID_DURATION`…). Un contenedor `PUBLISHED` se da por publicado. Las llamadas se reservan con `StepBudget` (85 s de un job de 110 s). El plazo de procesado es el global (`PUBLISH_POLL_MAX_MINUTES`); la documentación recomienda sondear 1 vez por minuto durante 5 minutos como máximo.
- **Carrusel.** Pasos reanudables con `checkpoint()` y `progress` (`children`, `ready`, `parent`), como el de Instagram: crea los hijos (`is_carousel_item=true`), espera a que todos estén `FINISHED`, crea el padre (`media_type=CAROUSEL`, `children` separados por comas) y lo publica. Un hijo en `ERROR` falla el destino. Un carrusel de 3 imágenes hace 3 + 1 contenedores y 1 publicación.
- **Cuota** (`assertQuota`, CA-09). Antes de gastar un contenedor consulta `GET /{user}/threads_publishing_limit?fields=quota_usage,config` (250 publicaciones por 24 h móviles; `THREADS_PUBLISH_QUOTA` si no llega el total). Agotada → `QuotaExceededException` y `QuotaPolicy` (aplazar o fallar con `cuota`) **sin crear contenedor**. Si la consulta falla por un error pasajero se publica igual; una credencial inválida pide reconectar. Un carrusel retomado no vuelve a consultarla.
- **Idempotencia.** El contenedor creado se guarda con `checkpoint()` y es la referencia del reintento. Si el timeout ocurrió al crearlo, `findPublished()` lista `GET /{user}/threads?fields=id,text,permalink,timestamp&limit=25` y reconoce la publicación por **texto idéntico y hora posterior a `since`** (filtra en servidor: no usa `since` en la consulta). Una publicación **sin texto** no se puede reconocer (limitación igual que en Instagram). Sin presupuesto para otra consulta no se publica a ciegas: es un fallo transitorio.
- **Errores** (`ThreadsClient`): credencial inválida (códigos de `GraphErrors`, 401) → reconexión; límite de uso (códigos de `GraphErrors`, 429), 5xx y red → transitorio; permisos o contenido rechazado → permanente con mensaje. El token viaja en el **cuerpo** de los POST y en la query de los GET (como documenta Meta) y nunca se registra. Con `THREADS_TOKEN_HEADER=true` va en `Authorization: Bearer` (fuera de la URL), opción no documentada por Meta que se prueba en el smoke.
- **Enlaces.** Un texto admite hasta 5 enlaces distintos (el primero sale como vista previa); más fallan con `THREADS_API__LINK_LIMIT_EXCEEDED`. Los *hashtags*: Threads solo admite **una** etiqueta de tema por publicación, así que no hay `max_hashtags`.
- **Interruptor.** `THREADS_ENABLED=false` o sin `THREADS_APP_ID`: los tipos no se ofrecen ni se aceptan (compositor, MCP, `create_post`, reprogramación), como Bluesky con `BLUESKY_ENABLED`.
- ⚠️ Sin verificar hasta el smoke real (T-64, M-02): la interpretación de los emojis compuestos en el límite de 500, los códigos de error propios de Threads (cuota, permisos, enlaces), el ID que queda en un contenedor `PUBLISHED` sin localizar y que el modo desarrollo baste con *testers*.

## Estado final del borrador de TikTok

Por defecto el vídeo va a la bandeja de TikTok. El destino queda `publicada` con la nota "enviado a la bandeja de TikTok" (o "revisa tus borradores" si pasa `TIKTOK_INBOX_GRACE_MINUTES` sin confirmación). ⚠️ Decisión de producto por confirmar: ver [configuración](../referencia/configuracion.md).

## Avisos

`PublishFailed` y `ReconnectRequired` admiten correo, app y push. `FirstCommentFailed` admite app y push. La bandeja de la app está en `/notifications`.

### Preferencias por tipo y canal (T-96)

En **Notificaciones del navegador**, puedes elegir app, correo y push para cada tipo que ofrece esos canales. El resumen semanal y el recordatorio previo también tienen un interruptor general. El aviso de la hora de publicación manual se configura por separado. La casilla de correo del perfil establece el valor inicial de los tipos que ya dependían de ella. Los fallos de publicación, la reconexión de cuentas y los informes programados conservan el correo activado por defecto.

`NotificationPreferences` define los tipos y resuelve sus canales. `ApplyNotificationPreferences` comprueba cada entrega de Laravel, incluidas las notificaciones en cola. El resumen semanal y el informe programado consultan la misma política antes de enviar sus correos. La preferencia de informes programados corresponde al propietario de la programación. Cada destinatario conserva su baja mediante el enlace del correo.

Push requiere una suscripción por dispositivo y correo verificado. La cola vuelve a leer la preferencia al entregar. Si el canal app está desactivado, el dispositivo recibe el aviso genérico sin generar una fila en la bandeja. Si está activado, el push sigue asociado al aviso sin leer.

Los correos de restablecimiento de contraseña, verificación de dirección y seguridad de la cuenta siempre se envían. Los avisos operativos del servidor se configuran en el despliegue.

### Avisos de caducidad y de trabajos asíncronos (T-23)

Todos comparten la misma pantalla (`Notifications/Index`) y el mismo contrato: el aviso guarda `type`, `message` y, si lleva a algún sitio, un `url` relativo que la pantalla muestra como enlace genérico (sin lógica por tipo en el enlace). El título sale del tipo (o del `title` del propio aviso).

| Tipo | Clase | Cuándo |
|---|---|---|
| `connection_expiring` | `ConnectionExpiring` | `connections:notify-expiry` (diario, `SOCIAL_EXPIRY_NOTICE_AT`) avisa a los `SOCIAL_EXPIRY_NOTICE_DAYS` (7 y 1) días de la caducidad, una vez por umbral y fecha (`meta.expiry_notice` de la cuenta) |
| `job_failed_report` / `_studio_export` / `_studio_ai` / `_canva` / `_import` | `AsyncJobFailed` | Un informe programado, una exportación MP4/GIF, un trabajo de IA, de Canva o una importación remota fallan (`JobFailureNotifier`) |
| `job_failed_summary` | `AsyncJobFailureSummary` | «Y N fallos más de … en la última hora»: lo que supera el tope de avisos individuales; se actualiza en su sitio |
| `job_done_studio_export` / `_studio_ai` / `_canva` / `_import` | `AsyncJobDone` | Terminó BIEN un trabajo largo que el usuario no ve terminar (MP4/GIF, Canva, IA de imagen, importación por URL). Solo en la app; el informe programado no avisa (su correo ya es el aviso) |
| `studio_design_shared` / `_role` / `_revoked` / `_copied` / `_comment` | `StudioDesignActivity` | Colaboración en un diseño; el enlace abre el diseño (sin enlace si se retiró el acceso). `_copied` avisa al propietario de que un invitado ha creado una copia y abre esa copia |

- **Frecuencia**: `JobFailureNotifier` avisa una sola vez por ejecución (el informe, por fecha; el resto, por trabajo, aunque fallen la cola y el servicio) y como mucho 5 avisos por tipo, usuario y hora; el resto queda en el log (`jobs.failure_notification_capped`) y en el aviso resumen, y su clave no se consume. La caducidad, una vez por umbral y fecha, y el umbral de N días se emite cuando queda N días + el intervalo de la pasada (24 h) para llegar con N días de margen.
- **Enlaces**: un aviso con `post_id` muestra «Ver publicación»; el resto, la etiqueta de su tipo sobre `url`.
- **Correo opcional**. Caducidad y fallos de trabajos heredan el ajuste de correo del perfil hasta que elijas su canal en las preferencias.
- Los avisos de fallo de trabajos van por cola (`notifications`) como `ReconnectRequired`; sin SMTP real, los tests usan `Notification::fake`.

## Pruebas de contrato de los publicadores

`tests/Fixtures/providers/` contiene una respuesta de éxito y otra de error por red, con un enlace a la referencia oficial. Los ejemplos se redactan a partir de la documentación. Los identificadores son ficticios y las URLs de subida se guardan sin parámetros ni credenciales.

`php artisan test --compact --group=provider-contracts` comprueba los ejemplos y los compara con los intercambios de los fakes de los publicadores. Cada caso busca una sola petición por método, host, ruta exacta y parámetros obligatorios de consulta. Compara el estado HTTP y los campos JSON documentados y comprueba las cabeceras indicadas con patrones de valor. Los campos de `fixed` conservan exactamente su código o valor de protocolo. Las pruebas de cada publicador siguen comprobando el resultado de la operación y la clasificación de excepciones.

Al actualizar un ejemplo, cotejar la fuente y mantener solo los campos de los que depende la aplicación. Los tests bloquean las peticiones HTTP sin fake y comprueban que los ejemplos no contienen marcadores de credenciales ni direcciones de correo.
