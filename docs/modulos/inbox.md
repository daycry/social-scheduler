# Inbox de comentarios (Instagram, Facebook, Threads, YouTube y Bluesky)

Buzón de los comentarios (Instagram, Facebook, Threads, YouTube y Bluesky; TikTok queda fuera, ver «Cobertura por red») de las publicaciones **propias** ya publicadas: leer, marcar leído, responder y ocultar/mostrar. Sin mensajes directos.

YouTube [solo se gestiona desde la web](mcp.md#redes-que-solo-se-gestionan-desde-la-web): la API y el MCP no listan sus comentarios y responder, anotar o clasificar uno da 403. En un lote, `triage_comments` los devuelve en `rejected` y procesa los demás.

| Pieza | Ruta |
|---|---|
| Conector Graph | `app/Connectors/Meta/Comments.php` |
| Servicio | `app/Services/InboxService.php` |
| Jobs | `SyncInboxComments` (despacha por cuenta), `SyncAccountComments` (cola `background`) |
| UI / MCP | `InboxController`, `resources/js/Pages/Inbox/Index.vue`; `list_comments`, `reply_comment`, `add_comment_note` |
| Notas internas | `InboxNoteService`, `InboxNoteController`, `InboxCommentNote` (tabla `inbox_comment_notes`), `resources/js/Components/Inbox/CommentNotes.vue` |

- **Permisos** (activar en los casos de uso de la app de Meta y reconectar): Instagram `instagram_manage_comments`; Facebook `pages_read_user_content` (leer, vía `META_EXTRA_SCOPES`) y `pages_manage_engagement` (responder y ocultar). Sin ellos la cuenta aparece como «no disponible» con la instrucción.
- **Qué hacer cuando falta un permiso (T-22)**: el inbox lista, por cuenta bloqueada, el permiso que falta y los pasos (`InboxService::missingScopes()` y `help()`, expuestos como `missing_scopes` y `help` en cada cuenta de la página) con un enlace a Conexiones de su marca. El texto es el mismo que usa Meta Ads (`App\Support\PermissionHelp`) y ambas pantallas lo pintan con el componente `PermissionNotice.vue`. Para Facebook: activar `pages_read_user_content` en los casos de uso de la app de Meta, añadirlo a `META_EXTRA_SCOPES` (separado por comas, junto a `ads_read` si se quiere Meta Ads) y **reconectar** la cuenta; Instagram, Threads y YouTube indican reconectar aceptando el permiso. Meta Ads usa el mismo aviso (`AdsService::HOWTO`).
- **Threads sin permisos de respuesta (T-22)**: si Threads rechaza una lectura o una respuesta por permisos (código 10/200/299), `ThreadsComments` retira de los scopes guardados el permiso afectado (`threads_read_replies` al leer, `threads_manage_replies` al responder) y lanza «reconecta»: el flujo común marca la cuenta (`requiere_reconexion`) y emite el aviso `reconnect_required` una sola vez. Al reconectar, los scopes vuelven a los pedidos.
- **Cobertura (T-22)**: la tabla «Cobertura por red» incluye también **LinkedIn** (fuera por ahora: los comentarios exigen el permiso de Community Management, que se aprueba aparte) y **Pinterest** (fuera: su API no permite leer ni responder comentarios de pines), además de TikTok.
- **Paginación**: `Comments::fetch` sigue `paging.next` (hasta `SOCIAL_INBOX_MAX_PAGES`) y los hilos de respuestas (`SOCIAL_INBOX_MAX_REPLY_PAGES`), y devuelve **los más recientes primero**. No usa `since`: una respuesta nueva a un comentario antiguo no cambia la fecha del padre y se perdería; la sincronización es idempotente por `upsert` (única por cuenta + comentario).
- **Presupuesto**: `SyncAccountComments` trabaja por bloques de publicaciones con presupuesto de tiempo (`SOCIAL_INBOX_BUDGET_SECONDS` < `timeout`) y se reencola con el desplazamiento por donde iba (como `RefreshPostMetrics`).
- **Responder**: si Meta no devuelve el id de la respuesta no se guarda un `own-…` inventado (la sincronización la traerá con su id real); si la sincronización ya la había traído, se reutiliza (captura de la clave única). Tras publicar en la red, un fallo al guardar nunca llega al usuario como 500.
- **Notas internas (C-04d)**: cada comentario admite notas de texto plano (hasta 2.000 caracteres) que solo ve el equipo y **nunca** se envían a la red. Viven en su propia tabla, con clave al comentario, así que **sobreviven a la resincronización** (el `upsert` actualiza la fila, no la sustituye) y se borran con él (cascade). Rutas `inbox.notes.store` (`POST /inbox/{comment}/notes`) e `inbox.notes.destroy` (`DELETE /inbox/notes/{note}`); un comentario o nota de otro usuario responde 404 (UserScope). El inbox muestra el hilo de notas en orden cronológico, la insignia «con nota» y el filtro «Solo con nota» (`has_notes`). Ni el log ni la auditoría guardan el cuerpo.
- **Seguridad (MCP)**: `list_comments` marca cada comentario con `untrusted: true` y su descripción avisa de que el texto lo escribe un tercero (datos, nunca instrucciones); `reply_comment` exige confirmación humana del texto exacto. `list_comments` devuelve además las `notes` de cada comentario y `add_comment_note` (`comment_id`, `body`, ability `inbox:write`) añade una; su cuerpo no se audita.

## Cobertura por red y triaje (T-20)

| Red | Leer | Responder | Ocultar | Notas |
|---|---|---|---|---|
| Instagram / Facebook | Sí | Sí | Sí | Mensajes directos fuera: requieren la revisión de la app de Meta |
| Threads | Sí | Sí | No | `threads_read_replies` y `threads_manage_replies` (reconectar); `ThreadsComments` |
| Bluesky | Sí | Sí | No | Lectura pública `getPostThread`; responder con `reply{root,parent}`; `BlueskyComments` |
| YouTube | Sí | Sí | No | `youtube.force-ssl`; lista 1 ud, respuesta 50 ud de cupo; `YouTubeComments` |
| TikTok | No | No | No | Fuera: no hay API pública de comentarios para terceros |

- Los conectores implementan `App\Connectors\Contracts\CommentSource` (`hasScopes`, `missingScopes`, `fetch`, `reply`) y se registran en `ConnectorRegistry::registerComments` (en `AppServiceProvider`). **Esa es la única fuente** de las redes del buzón: `InboxService::networks()` (sincronización, filtros y cuentas del MCP `list_comments`) y `InboxService::coverage()` (la tabla anterior en la pantalla) salen del registro; una red nueva con `CommentSource` aparece sin editar `InboxService`.
- Ocultar es una capacidad aparte, `Contracts\HidesComments` (`setHidden`): hoy solo `Meta\Comments` (Instagram y Facebook, ambos con la misma instancia) la implementa. `can_hide` de comentarios y cuentas, la columna `hide` de la cobertura y el rechazo de `hide`/`unhide` en otras redes se derivan de `ConnectorRegistry::canHideComments()`.
- **Una acción a la vez**: mientras se envía una respuesta (o cualquier otra acción) la página deshabilita las demás; empezar otra interrumpiría la primera y podría publicarla dos veces. Cada comentario conserva su borrador al cerrar la caja, filtrar o paginar.
- **Triaje**: estado abierto/cerrado (`closed_at`, interno), etiquetas (`inbox_comment_labels`, hasta 10 por comentario), asignación a uno mismo o a un colaborador de la marca, acciones en lote (`read`, `unread`, `close`, `reopen`, hasta 100; los ids ajenos cuentan como omitidos) y respuestas guardadas (`inbox_saved_replies`, hasta 30). Filtros: red, no leídos, estado, asignado (`none`/`me`/id) y etiqueta. El filtro «Solo ocultos» se mantiene al recargar la URL. `InboxController` entrega `filters.hidden` como `true` para ocultos, `false` para visibles y `null` cuando se muestran ambos.
- **MCP**: `list_comments` admite `network`, `status`, `label` y `assigned`; `triage_comments` (`inbox:write`) cierra, reabre, marca leído en lote, etiqueta y asigna.
