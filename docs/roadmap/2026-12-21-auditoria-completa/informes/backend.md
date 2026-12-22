# Auditoría backend: vigencia de BE-01..BE-23 y hallazgos nuevos

Versión auditada: `97a3802f` (2026-12-17). Solo lectura. No se ha lanzado ninguna suite.

**Cómo se ha comprobado.** Lectura del camino completo y grep. Lo marcado **[sonda]** se reprodujo además con un script desechable
(Laravel con SQLite en memoria, red simulada, sin cargar ningún `.env`). El resto es análisis estático.

## 1. Vigencia de BE-01..BE-23

Recuento: **21 VIGENTE, 2 PARCIAL, 0 RESUELTO, 0 NO ERA CIERTO**.

| ID | Estado | Dónde está hoy | Nota |
|---|---|---|---|
| BE-01 | VIGENTE | `app/Services/PublishRecovery.php:104-122`, `ManualPublishService.php:179-181` | `failExpired` no excluye `manual`; después `mark` solo acepta `programada`. Se sale con «Reintentar». |
| BE-02 | PARCIAL | `PublishPostTarget.php:140`, `PollPublishStatus.php:107`, `PostFirstComment.php:139`, `Concerns/GuardsInsightsErrors.php:37`, `YouTubeClient.php:89-91` | `RefreshSocialAccount` ya tolera fallos transitorios y `RefreshTokens.php:40-49` reexamina YouTube. Un 401 al publicar, sondear o leer métricas sigue marcando la cuenta sin intentar renovar. |
| BE-03 | VIGENTE | `LinkedInPublisher.php:243-245, 272-314`; `PublishPostTarget.php:48` | El URN del vídeo solo se guarda al final. |
| BE-04 | VIGENTE | `Posts/PostTransitions.php:37, 43, 188-193` | Ampliado en N-BE-03. |
| BE-05 | VIGENTE | `PublishPostTarget.php:148-152`, `PostFirstComment.php:151`, `RefreshSocialAccount.php:101-105`, `GuardsInsightsErrors.php:51-52`, `GenerateAutolistPosts.php:56-58`, `AutolistService.php:458-462`, `SeriesService.php:194-195, 270-271` | Se registra solo la clase de la excepción, sin mensaje ni `report()`. |
| BE-06 | VIGENTE | `PollPublishStatus.php:43`, `PostFirstComment.php:64`, `RefreshTokens.php:33`, `DeliverWebhook.php:28`, `SendPushNotification.php:37`, `SyncInboxComments.php:29`, `GenerateAutolistPosts.php:30` y 7 notificaciones | Todo comparte `poll`. `PasskeyAdded.php:32` manda su correo por la cola `publish`. |
| BE-07 | VIGENTE | `routes/console.php:42, 45` (antes de `:58`), `SeriesService.php:363-371` | `media-prune` y `studio:recover` van en primer plano, sin `runInBackground`. `generateAll` no aísla cada serie. |
| BE-08 | VIGENTE | `GuardsInsightsErrors.php:40-48`, `SyncAccountComments.php:52-57`, `AppServiceProvider.php:202-216` | Una sola clave de alerta para todos los tipos de trabajo. |
| BE-09 | VIGENTE | `app/Support/Retention.php`, `config/retention.php` | Sin poda: `webhook_events`, `webhook_deliveries` e instantáneas. `inbox_comments` y `competitor_posts` solo se podan para YouTube. |
| BE-10 | VIGENTE | `LinkedInClient.php:32-149`, `PinterestClient.php:28-146` | Clientes gemelos. |
| BE-11 | VIGENTE | `GoogleConnector.php:72-190`, `TikTokConnector.php:79-196`, `LinkedInConnector.php:74-141`, `PinterestConnector.php:59-109`, `ThreadsConnector.php:50-117` | |
| BE-12 | VIGENTE | `TikTokPublisher.php` (612 líneas; HTTP propio en 339-343 y 555-589) | |
| BE-13 | VIGENTE | `MetaConnector.php:223-226, 373`, `GoogleConnector.php:162-190` | |
| BE-14 | VIGENTE | `PostPlanner.php:134-181`, `AccountPresenter.php:19-48` y `PostController.php` (~255-265) | |
| BE-15 | PARCIAL | `YouTubeResumableUpload.php:54, 84, 101-105`, `AiDailyQuota.php:16-29`, `YouTubeQuota.php:39-49`, `deploy/hestia/deploy.sh:93` | El cupo de imágenes de IA ya está en BD. Sesión de YouTube, cupo de texto y cuota de YouTube siguen en caché, y el rollback ejecuta `optimize:clear`, que incluye `cache:clear`. |
| BE-16 | VIGENTE | 59 `catch (PostValidationException` en 30 ficheros | |
| BE-17 | VIGENTE | `InboxController.php:53, 183`, `Api/InboxApiController.php:33`, `TriageComments.php:51` | Máximos de 40, 50 y 60 para la misma etiqueta. |
| BE-18 | VIGENTE | `app/Mcp/Tools` (72 ficheros), `GetReport.php:21-23` | Leer un informe exige `REPORTS_WRITE`. |
| BE-19 | VIGENTE | `InboxService.php` (609 líneas; un SELECT por comentario en 233-243) | |
| BE-20 | VIGENTE | `AiAssistant.php` (732 líneas) | Parte de la cuota salió a `AiDailyQuota`. |
| BE-21 | VIGENTE | `AutolistService.php` (666), `MediaUploadService.php` (737) | |
| BE-22 | VIGENTE | `TelegramPublisher.php:71-78`, `MastodonPublisher.php:176-183`, `BlueskyPublisher.php:348-356`, `LinkedInPublisher.php:262-267, 288`, `YouTubePublisher.php:301-304` | |
| BE-23 | VIGENTE | 12 de 13 políticas con `owns()`; `assertOwns` en `AnalyticsService:461`, `InboxService:603`, `PostService:368`, `SeriesService:438`, `SocialAccountService:280`; `app/Support/RouteLimits.php` | `RouteLimits` solo lo usan los tests. |

## 2. Hallazgos nuevos

Recuento: **0 críticas, 2 altas, 9 medias, 8 bajas** (19).

### Altas

#### N-BE-01 · alta · Facebook publica dos veces si falla la comprobación del reintento [sonda]
- **Dónde:** `app/Connectors/Meta/Facebook/FacebookPublisher.php:184-190` (y `findAlbum`, rama con texto y sin fotos guardadas); lo usa `PublishPostTarget.php` (`findPublished` y después `$result ??= publish`).
- **Escenario:** el primer `POST /feed` acaba en timeout pero Facebook sí creó la publicación. En el reintento, el `GET /posts` también falla (red, 5xx o límite de ritmo). El `catch` devuelve `null`, que significa «no hay constancia», y se publica otra vez. En la sonda: 2 `POST /feed`.
- **Tests:** `FacebookMultiPhotoStoryTest.php:138` ya exige «inconcluso» para el álbum sin texto; el caso general no está cubierto.
- **Arreglo:** lanzar `TransientPublishException` también aquí, como hace la rama del álbum. **Esfuerzo S.**

#### N-BE-02 · alta · Una autolista deja de publicar, sin aviso, al quitar los elementos ya usados [sonda]
- **Dónde:** `app/Services/AutolistService.php:158-161` (`removeItem`), `:228` y `:319` (`max(position)+1`), `:510-540` (`nextItem` exige ir detrás de `last_position`).
- **Escenario:** lista sin reciclado con A, B y C ya usados (`last_position=3`). Se quitan los tres y se añaden D y E, que reciben las posiciones 1 y 2. `nextItem` no los ve nunca. En la sonda: `created: 0`, sin error.
- **Agravantes:** el tope `MAX_ITEMS` obliga a quitar usados en listas largas y RSS. La interfaz marca «siguiente» con `cursor % items.length` (`resources/js/Pages/Autolists/Index.vue:284`), así que señala un elemento que no saldrá.
- **Arreglo:** asignar `max(max(position), last_position) + 1` en los dos sitios, con test; calcular «siguiente» en el servidor con el mismo criterio. Las listas ya afectadas necesitan renumerarse. **Esfuerzo S.**

### Medias

#### N-BE-03 · media · Un error posterior borra la duda sobre un envío anterior y «Reintentar» duplica [sonda]
- **Dónde:** `app/Services/Posts/PostTransitions.php:37, 120-144, 188-193`; `PublishRecovery.php:104-122`. Amplía BE-04.
- **Escenario:** timeout en Facebook (`error_code=red`, quizá publicado). La cuenta queda por reconectar más de 24 h y el destino pasa a `fallida/vencida`. Al pulsar «Reintentar», `vencida` no está en `AMBIGUOUS_ERRORS`: no se crea `reconcile`, `attempts` vuelve a cero y se publica sin comprobar. En la sonda: 2 `POST /feed`. El control con `reintentos_agotados` reconoce la publicación y hace 1.
- **Arreglo:** guardar la ambigüedad como dato propio del destino (o deducirla de `publish_attempts`), no del último `error_code`. **Esfuerzo M.**

#### N-BE-04 · media · YouTube puede subir el vídeo dos veces si la búsqueda previa falla o no termina
- **Dónde:** `app/Connectors/Google/YouTubeVideoStatus.php` (`findByTarget`, `catch` final y salida por `lookup_max_pages`); `PostScheduling.php:142` (`forgetSession`).
- **Escenario:** la subida terminó pero se perdió la respuesta. La sesión en caché lo evita en el reintento automático; «Reintentar» la olvida y, si falla el GET o quedan páginas, se devuelve `null` y se abre otra subida (~1.600 unidades de cuota).
- **Nota:** `YouTubePublishTest.php:300` fija hoy ese `null` como intencionado. Hay que cambiar la decisión y el test.
- **Arreglo:** tratar siempre la búsqueda incompleta como transitoria (`youtube_busqueda_incompleta`). **Esfuerzo S.**

#### N-BE-05 · media · Vídeo o reel de Facebook sin texto: el reintento lo publica otra vez
- **Dónde:** `FacebookPublisher.php:173-177` (sin texto devuelve `null`), `:337-358` (`startUpload` no guarda `video_id`).
- **Escenario:** reel sin descripción; la fase `finish` acaba en timeout tras aceptarse. El reintento no tiene referencia ni texto con que buscar y sube otro.
- **Arreglo:** guardar `video_id` en `progress` tras `start` y consultarlo antes de abrir otra subida. **Esfuerzo M.**

#### N-BE-06 · media · Mastodon: «Reintentar» cambia la clave de idempotencia y duplica
- **Dónde:** `app/Connectors/Mastodon/MastodonPublisher.php:67-90`, `PostScheduling.php:146-148`, `PublishRequestFactory.php:108-115`.
- **Escenario:** el estado se creó pero la respuesta se perdió, y el destino acaba en `fallida`. «Reintentar» pone `scheduled_at = now()`, cambia `since` y con él la `Idempotency-Key`. `findPublished` devuelve siempre `null`: sale un segundo estado.
- **Arreglo:** conservar la clave del envío ambiguo cuando el contenido no cambia, o buscar en los estados recientes de la cuenta. Telegram comparte el límite, pero lo documenta (`TelegramPublisher.php:22`). **Esfuerzo M.**

#### N-BE-07 · media · Desplazar un lote por días cambia la hora local al cruzar el cambio de hora [sonda]
- **Dónde:** `app/Services/BatchService.php:104`.
- **Escenario:** marca en Europe/Madrid, publicación el 24-oct a las 10:00, «+1 día». Resultado: 25-oct a las **09:00**. `BatchRetryTest` no cubre el cambio de hora.
- **Arreglo:** sumar los días en la zona de la marca y las horas en UTC. **Esfuerzo S.**

#### N-BE-08 · media · Una autolista gasta contenido en franjas omitidas y no avisa al usuario
- **Dónde:** `AutolistService.php:441-455`, `GenerateAutolistPosts.php:54-58`.
- **Escenario:** una cuenta desconectada o un archivo borrado hacen fallar la validación. Cada franja consume un elemento y sin reciclado no vuelve a salir. El motivo queda en `skipped_reason`, que ninguna pantalla muestra; el trabajo diario ignora el recuento.
- **Arreglo:** no avanzar el cursor cuando la causa es de la lista (cuentas), y avisar una vez como hacen las series. **Esfuerzo M.**

#### N-BE-09 · media · Cancelar o editar una serie silencia cualquier fallo
- **Dónde:** `app/Services/SeriesService.php:152-157` y `:545-557`: `catch (Throwable)` vacíos.
- **Escenario:** falla el borrado de una ocurrencia por un error de BD. La serie se muestra cancelada, pero esa ocurrencia sigue `programada` y se publica. No queda registro. Incumple la constitución.
- **Arreglo:** capturar solo las excepciones esperadas (`InvalidPostTransition`, `PostValidationException`); el resto, `report()` y recuento visible. **Esfuerzo S.**

#### N-BE-10 · media · El informe con bloque de anuncios llama a Meta dentro de una transacción con bloqueos
- **Dónde:** `app/Services/ReportService.php:185-205` y `adsBlock` (~359), `ArtifactAccountSources.php:11-16` (`sharedLock`), `AdsService.php:73-81`.
- **Escenario:** con la caché de anuncios fría son hasta 4 llamadas de 15 s con las cuentas de la marca bloqueadas. Renovar el token o marcar la reconexión espera y puede agotar el tiempo de bloqueo de InnoDB.
- **Arreglo:** pedir los datos de anuncios antes de abrir la transacción. **Esfuerzo S-M.**

#### N-BE-11 · media (solo con `MEDIA_DISK=r2`; producción usa `local`) · Un fichero ausente hace fallar la exportación completa
- **Dónde:** `app/Services/Export/FullExport.php:513-526`, `config/filesystems.php:71` (`'throw' => true`).
- **Escenario:** falta un objeto en R2. `readStream` lanza una excepción en vez de devolver `null`, así que no se anota en el manifiesto y falla toda la exportación, en cada intento. Contradice el comentario del método.
- **Arreglo:** capturar `UnableToReadFile` y anotarlo en `skipped`, con test. **Esfuerzo S.**

### Bajas

| ID | Dónde | Escenario → resultado | Arreglo | Esf. |
|---|---|---|---|---|
| N-BE-12 | `SmartLinkService.php:346`; `SmartLinks/Index.vue:42, 101` | Un bloque con `visible_from` de hace más de un año se reenvía tal cual → no se puede guardar ningún cambio del micrositio hasta borrar esa fecha | Aceptar el valor guardado si no cambia | S |
| N-BE-13 | `SmartLinkService.php:415`, `AutolistService.php:459` | `catch (QueryException)` trata cualquier error de BD como duplicado → suscriptor perdido sin registro, o franja dada por existente | Capturar `UniqueConstraintViolationException` | S |
| N-BE-14 | `InboxService.php:454-455` | La respuesta se publicó pero hubo timeout → «Inténtalo de nuevo» lleva a una respuesta pública duplicada | Avisar de que puede haberse enviado y resincronizar antes de reenviar | S |
| N-BE-15 | `InboxService.php:211-214` | `ConnectorException` al leer una publicación → se salta sin registro; un permiso perdido parece una bandeja vacía | Registrar cuenta, publicación y código | S |
| N-BE-16 | `CompetitorService.php:309`; `:285-286` | `topPosts` expone el `id` numérico en web, API y MCP (la constitución exige UUID). Además, el refresco manual no marca la reconexión, a diferencia de `add` | UUID o quitar el campo; llamar a `flagReconnection` | S |
| N-BE-17 | `database/migrations/2026_12_22_090000`, `2026_12_23_090000`, `2026_12_23_090100`, `2026_12_24_090000` | Fechas posteriores a hoy (2026-12-21) → incumple la constitución; una migración nueva con fecha real se ordena antes que ellas | No renombrar las ya ejecutadas sin plan; añadir comprobación en CI | S |
| N-BE-18 | Ver lista de código muerto | Código y claves sin uso en producción | Borrar y adaptar los tests | S |
| N-BE-19 | `config/social.php:341`, `routes/console.php:64` | `SOCIAL_ANALYTICS_REFRESH_HOURS` no hace nada: el cron está fijo en `15 */6` → cambiarla no surte efecto | Usarla en el cron o borrarla | S |

**Código muerto (N-BE-18), comprobado con grep en app, routes, config, resources, database y tests:**
- Sin ningún uso: `FirstCommentStatus::isSettled`, `PostStatus::isPending`, `Autolist::slotLog`, `OAuthClient::authCodes`.
- Solo en tests: `SnapshotCollector::collectPosts`, `InboxService::sync`, `MediaAsset::usedByPosts`, `PostTarget::attemptLog`, `MediaValidator::assertValid`, `TotpService::remainingRecoveryCodes`, `ReportService::cell` (envoltorio de `CsvWriter::cell`).
- Configuración: `social.linkedin.image_max_bytes`, `social.linkedin.video_max_bytes`, `social.pinterest.alt_max`.
- Comando `inspire` en `routes/console.php:24`.

## 3. Sin confirmar

- `ConnectionExpiryNotifier.php:74` reescribe todo `meta` desde un modelo leído antes; podría pisar una edición simultánea. Ventana muy corta.
- `CalendarService.php:50-55`: los borradores sin fecha ignoran los filtros de red y estado. Puede ser deliberado.

## 4. Descartado

- Una ocurrencia de serie purgada de la papelera **no** se regenera: su fila sobrevive [sonda].
- `ApprovalService::findForDecision` y `ConnectionExpiry::knownDeadline` sí se usan.
- Revisados sin hallazgos: informes programados y su poda, resumen semanal, bandeja de salida de webhooks, `ReencryptSecrets`, `QueueProbe`, `McpOAuthPrune`, `BackupVerify`, `UserTwoFactorReset`, `ShortLink`, `CampaignAnalytics`, `AggregateAnalytics`, `BestTimes`, `YouTubeRetentionService`, `RecycleService`.

## 5. No revisado a fondo

`PostDuplicator`, `CanvaJobs`, el final de `PostCsvImport`, `GoalEvaluator`, `AiAssistant` y `MediaUploadService` (solo tamaño y duplicación), `Sites`, los lectores de métricas de cada red y parte de `Listeners` y `Notifications`.
