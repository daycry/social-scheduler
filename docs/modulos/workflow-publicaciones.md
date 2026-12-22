# Flujo de trabajo de publicaciones: aprobaciones, series, lotes, colaboradores, publicación manual y reintento

Una única capa (`app/Services/PostWorkflowActions.php`) sirve a la web (`/workflow/*`, con sesión), a la API (`/api/v1/*`, con Sanctum) y al MCP. La autorización vive en los servicios: una publicación ajena responde 404 igual que una inexistente. Probado con simulaciones; no se han usado redes reales.

## Aprobaciones

La aprobación es opcional y por publicación (`requires_approval`; `approval_status` nulo = no requiere). Decide el propietario o un **aprobador invitado** de la marca.

| Acción | API | MCP | Ability |
|---|---|---|---|
| Pedir aprobación | `POST /posts/{post}/approval/request` | `request_post_approval` | `posts:write` |
| Bandeja de pendientes | `GET /approvals` | `list_pending_approvals` | `posts:read` |
| Aprobar | `POST /posts/{post}/approval/approve` | `approve_post` | `posts:approve` |
| Rechazar (comentario obligatorio) | `POST /posts/{post}/approval/reject` | `reject_post` | `posts:approve` |

Reglas: pedir aprobación devuelve a borrador una publicación programada; una pendiente o rechazada no se programa ni publica por ninguna vía; aprobar y rechazar son idempotentes; aprobar exige la `signature` (la `content_signature` revisada) y responde 409 si el contenido cambió; editar el contenido de una aprobada la devuelve a pendiente (cambiar solo la fecha no). Las ocurrencias de una serie heredan su aprobación (ver «Series»).

## Colaboradores de marca

Solo el propietario invita aprobadores por email (`POST /brands/{brand}/collaborators`, `manage_brand_collaborators`). Invitar y retirar exigen la ability **`posts:approve`** (quien decide los pendientes de la marca; `posts:write` no basta); listar sigue pidiendo `posts:read`. La respuesta es siempre la misma (202), exista o no la cuenta y tenga o no el correo verificado; solo se concede el permiso a cuentas con el correo verificado, y queda en suspenso si esa persona cambia de dirección y aún no la ha verificado; hay un máximo de 20 por marca y 10 invitaciones por minuto. El identificador del rol es `approver`. Los clientes HTTP y MCP deben enviar esta clave en las invitaciones nuevas.
Para desplegar el cambio, pausa el tráfico y los workers mientras cambias el código y aplicas la migración. Reactívalos
cuando ambas versiones usen la clave nueva. Se revoca con `DELETE /brands/{brand}/collaborators/{collaborator}`.

## Publicación manual

Un destino con `manual: true` nunca va a la red: la publicación sigue `programada` («Manual: toca publicar»), el aviso en la aplicación sale una sola vez al vencer y se rearma si cambia la hora, el contenido o el modo. `GET /posts/{post}/manual` devuelve el texto y la media listos para copiar y `POST /posts/{post}/targets/{target}/manual-published` (`mark_post_published`) lo marca como publicado, con `url` opcional que debe empezar por `https://`. **Recordatorio (T-32):** `social.series.manual_reminder_minutes` (60 por defecto, `SOCIAL_MANUAL_REMINDER_MINUTES`) antes de la hora sale un aviso en la aplicación `manual_reminder` y, si el usuario activó `notify_by_mail`, también un correo; una sola vez por hora programada (`manual_reminded_at`, se rearma al reprogramar) y no para publicaciones pendientes de aprobación. Lo emite la misma pasada de `DispatchDuePosts` que el aviso de la hora, pero la notificación (`ManualPublishReminder`) va a la cola `notifications`, como `ConnectionExpiring`: ni el aviso ni el correo se envían de forma síncrona dentro del despachador. El claim comprueba otra vez en el propio `UPDATE` la ventana, la aprobación y que no se haya avisado ya a la hora. `post_targets` tiene el índice `(manual, status)` para estas pasadas. Con push activado (T-81), ambos avisos llegan también por push, porque van por el canal `database`. El usuario puede apagar el recordatorio previo con la preferencia `notify_manual_reminder` (T-86, encendida por defecto; sin ella no hay aviso por ningún canal), pero el aviso «es la hora» se envía siempre.

## Series

Series diaria, semanal o mensual (`/series`, `manage_post_series`): días de la semana ISO, hora `HH:MM` en la zona de la marca, `ends_on` o `max_occurrences`, o abierta. Las ocurrencias son publicaciones normales generadas a 45 días vista (una por serie y fecha local, sin duplicados); editar la serie cambia las futuras no editadas (si adelantas la hora y la de hoy ya ha pasado, la de hoy conserva la suya con el contenido nuevo) y cancelarla borra las futuras pendientes. Si la generación de una serie falla, la API (`GET /series`) y `manage_post_series` devuelven `last_error` y `last_error_at`, el usuario recibe la notificación en la aplicación `SeriesGenerationFailed` y el error se limpia cuando una generación posterior tiene éxito. La media usada por una serie activa cuenta como en uso y no se puede borrar.

**Aprobación (T-32).** La serie lleva `requires_approval` (casilla en `/series`, campo de `POST /brands/{brand}/series` y de `manage_post_series`); cada ocurrencia hereda ese valor: con `true` nace como borrador pendiente de aprobación y avisa a los aprobadores de la marca, y solo se programa al aprobarla. Editar la serie actualiza las pendientes sin programar las que aún no están aprobadas. No existe una configuración de aprobación a nivel de marca: la de la serie es la única fuente. **Aprobar** una ocurrencia la programa en su fecha sin sacarla de la serie (no pasa por `update`, que la marcaría como editada); una rechazada no se publica nunca. **Cambiar `requires_approval`** alcanza a las ocurrencias ya generadas: al activarla, las futuras aún no publicadas pasan a pendientes y dejan de programarse; al desactivarla, las pendientes (no las rechazadas) se programan. Como equivale a aprobarlas, por la API y MCP desactivarla exige también `posts:approve` (403 sin él). Con aprobación, cada tanda (generación horaria, edición de la serie o recuperación) avisa a los aprobadores con UN aviso por serie («N publicaciones de la serie de «Marca» pendientes de aprobación»), no uno por ocurrencia.

**Fechas perdidas (T-32).** Si la serie falla (cuenta desconectada…), las fechas que pasan NO se recuperan solas: la serie sigue desde la próxima fecha futura. Recuperarlas es **opcional y explícito**: cuando hay fechas recientes sin generar, `/series` muestra «Recuperar fechas perdidas» (`POST /series/{series}/recover`, acción `recover` del MCP; `recoverable` en la serie indica cuántas). Solo cuentan las fechas posteriores a la creación de la serie y al último cambio de su regla (`rule_changed_at`: una fecha que la regla vigente no tenía cuando debió generarse no se «perdió») y dentro de `social.series.recovery_days` (2 por defecto, 1 a 7, `SOCIAL_SERIES_RECOVERY_DAYS`); las más antiguas nunca se reconstruyen. Cada una se crea como ocurrencia normal programada unos minutos después (escalonadas cada 10 min), respeta la aprobación de la serie y es idempotente (una pasada repetida no duplica; un lock por serie evita que dos recuperaciones simultáneas se pisen y la segunda responde 422). El listado de series calcula `recoverable` en bloque, sin consultas por serie.

## Lotes con `Idempotency-Key`

`POST /posts/batch` (`batch_posts`) actúa sobre hasta 100 publicaciones: `schedule`, `reschedule` (`shift_days` y `shift_hours`, admiten negativos), `cancel`, `delete`, `approve` y `reject`. Cada elemento se autoriza y se ejecuta aparte y devuelve `ok` o `error` sin detener el lote; un id ajeno e inexistente dan la misma respuesta. Con la cabecera `Idempotency-Key` (o `idempotency_key` en el cuerpo), repetir la petición devuelve la misma respuesta sin volver a ejecutar y la respuesta lleva `Idempotency-Replayed: true`. `approve` y `reject` exigen `posts:approve` y `signatures` (id => `content_signature`).

```bash
curl -X POST "$BASE/api/v1/posts/batch" \
  -H "Authorization: Bearer $TOKEN" -H "Idempotency-Key: lote-2026-11-10-a" \
  -H "Content-Type: application/json" \
  -d '{"action":"reschedule","post_ids":[41,42],"shift_days":1}'
```

## Reintento

`POST /posts/{post}/retry` (`retry_post`) reintenta los destinos con error de una publicación propia. Es idempotente: lo que está en curso, programado o publicado no se toca. Si un envío anterior pudo salir, se comprueba en la red antes de repetirlo; cuando la red no deja comprobarlo, `force` con `target_id` publica ese destino igualmente (ver «Comprobación imposible» en [publicacion.md](publicacion.md)).

## Pantallas

`/approvals` (bandeja y aprobadores por marca), `/posts/{id}/manual`, `/series` y, en la lista del calendario, selección múltiple con barra de lotes, insignias de aprobación, manual y serie, y el botón «Reintentar».

Contrato HTTP en el [OpenAPI](../api/openapi.yaml); abilities en [MCP](mcp.md#abilities); estados de publicación en [publicación](publicacion.md).
