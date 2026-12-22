# Servidor MCP y API keys

Servidor MCP por HTTP para que un agente (p. ej. Claude) programe y consulte publicaciones. Usa `laravel/mcp` ~1.0.2 y Sanctum.

El aviso de la página confirma la creación y la revocación de una API key. Al crearla, su secreto aparece una sola vez en su sección y se mantiene fuera del aviso compartido.

## Piezas

| Pieza | Ruta |
|---|---|
| Registro de la ruta | `routes/ai.php` |
| Servidor | `app/Mcp/Servers/SchedulerServer.php` |
| Herramientas | `app/Mcp/Tools/*.php` (base: `SchedulerTool.php`) |
| Permisos | `app/Mcp/Abilities.php` |
| API keys (web) | `ApiKeyController`, `resources/js/Pages/ApiKeys/Index.vue` |
| Servidor OAuth | `app/Http/Controllers/Mcp/OAuth/`, `app/Services/Mcp/OAuth/`, `resources/js/Pages/OAuth/Authorize.vue` |
| Auditoría | `app/Services/AuditLog.php`, tabla `audit_logs` |

```php
Mcp::web('/mcp', SchedulerServer::class)->middleware(['auth:sanctum', 'verified.api', 'throttle:mcp']);
```

## Autenticación

El Bearer es una API key personal con prefijo `msk_`, creada a mano en **API keys** o emitida por el flujo OAuth de la sección siguiente. Sanctum corre con `guard=[]`: una sesión web **no** autentica `/mcp`. La key se muestra una sola vez al crearla; en la base solo queda el hash. Caduca a los 365 días por defecto (`MCP_KEY_DEFAULT_DAYS`) con tope de 730 (`MCP_KEY_MAX_DAYS`). Crear y revocar quedan en `audit_logs` sin el secreto. Restablecer la contraseña por correo revoca todas las keys, los tokens OAuth y los códigos sin canjear; cambiarla desde el perfil solo lo hace si se marca la casilla (`App\Services\Auth\PasswordChange`).

**Identidad confirmada.** Crear una key y autorizar un cliente OAuth exigen haber confirmado la identidad en las últimas 3 h (`password.confirm`, `AUTH_PASSWORD_TIMEOUT`): una sesión abierta en un equipo ajeno no se convierte en un acceso de un año. **API keys** lo pide antes de enseñar el formulario. En `/oauth/authorize`, tras confirmar se vuelve a la misma petición con todos sus parámetros. Revocar no lo pide. Se confirma con la contraseña, con una passkey de la cuenta o volviendo a pasar por un Google o Facebook ya vinculado; otra cuenta del proveedor no vale.

El flash temporal de la key creada se cifra explícitamente antes de persistirlo en la sesión, también con `SESSION_ENCRYPT=false`. Solo se descifra para mostrar `newKey`; un flash antiguo o manipulado se descarta. Las regresiones usan el handler de sesiones de BD y comprueban que el bearer no aparece en el payload decodificado, se muestra una vez y conserva la revocación.

La cuenta de la key debe tener el correo verificado: si no lo tiene (o cambia de dirección y aún no la ha verificado), `/mcp` y `api/v1` responden 403 en JSON con el motivo (`RequireVerifiedEmail`, alias `verified.api`).

Límites: `throttle:mcp-ip` (120/min, antes de auth, frena la adivinación de keys) y `throttle:mcp` (60/min por key). Algunas acciones tienen además su propio cupo por usuario, el mismo que en la web y la API (`ServiceThrottle`): publicar ahora y responder comentarios (30/min), compartir un diseño y crear un enlace (10/min), y subir tipografías (20/min).

El cuerpo de `/mcp` y de los datasets no se lee al capturar la petición (`App\Http\IncomingRequest`, usado en `public/index.php`): `LimitStudioDatasetPayload` lo lee después del límite por IP, acotado, y solo si llega un Bearer (en las rutas web de datasets, la cookie de sesión); sin él se rechaza sin leerlo, y un `Content-Length` mayor que el máximo da 413.

## Autorización OAuth 2.1 (sin API key)

Además de las API keys, la app es un servidor de autorización OAuth 2.1 propio ([ADR-004](../knowledge/adr/ADR-004-oauth-mcp-propio-sobre-sanctum-y-login-social-socialite.md)): un cliente MCP se autoriza con el navegador, sin que el usuario pegue ninguna clave. Sanctum sigue verificando: el token emitido es un `msk_` más, con las mismas abilities.

| Qué | Dónde |
|---|---|
| Metadatos del recurso protegido (RFC 9728) | `GET /.well-known/oauth-protected-resource` y `/.well-known/oauth-protected-resource/mcp` |
| Metadatos del servidor de autorización (RFC 8414) | `GET /.well-known/oauth-authorization-server` (y `/mcp`) |
| Registro dinámico de clientes (RFC 7591) | `POST /oauth/register` (10/h por IP y tope global de 200/h, `MCP_OAUTH_REGISTER_GLOBAL_PER_HOUR`) |
| Consentimiento | `GET/POST /oauth/authorize` (tras iniciar sesión, 2FA incluido, y con la identidad confirmada) |
| Canje del código | `POST /oauth/token` (30/min por IP) |

- Solo `authorization_code` con PKCE `S256`, clientes públicos (`token_endpoint_auth_method=none`) y sin refresh token. La redirección debe ser loopback (`localhost`, `127.0.0.1`, `[::1]`), un callback de Claude o un prefijo `https://` de `MCP_OAUTH_REDIRECT_ALLOWED`.
- El consentimiento propone solo lectura por defecto y ofrece tres conjuntos (*Solo lectura*, *Publicar*, *Todo*); las casillas se pueden editar. El nombre del cliente lo declara la propia aplicación y no está verificado.
- La duración del acceso la elige el usuario en el consentimiento («Duración del acceso»): 30 días, 90 días (por defecto), 6 meses o 1 año. Solo cuenta lo elegido en esa pantalla (el cliente no puede fijarlo por la URL) y un valor fuera de la lista se rechaza. La lista se recorta a `MCP_KEY_MAX_DAYS` y `MCP_OAUTH_TOKEN_DAYS` (90) marca la opción preseleccionada (la más cercana por debajo si no está en la lista). El token aparece en **API keys** con origen «OAuth · <cliente>»; se revoca desde ahí. Reautorizar el mismo cliente sustituye al token anterior; reutilizar un código ya canjeado revoca el token que emitió.
- **401 con `resource_metadata`:** toda respuesta 401 de `/mcp` (sin token, caducado o revocado) lleva `WWW-Authenticate: Bearer realm="mcp", resource_metadata="<APP_URL>/.well-known/oauth-protected-resource/mcp"`. Un cliente compatible lo usa para descubrir el servidor de autorización y repetir la autorización por sí solo. Una API key manual caducada recibe el mismo 401: el usuario debe crear otra key o conectar el cliente por OAuth.
- `McpGuard` no cambia: un `Origin` no permitido sigue dando 403 en `/mcp`; `/oauth/*` y `/.well-known/*` responden sin `Origin`.

## Conectar un cliente

Sustituye `<APP_URL>` por la URL pública de la app **con esquema**, p. ej. `https://midominio.com` (así, `<APP_URL>/mcp` es `https://midominio.com/mcp`).

Los clientes guardan en caché los esquemas de las herramientas: si una versión nueva cambia sus parámetros, reconecta el conector y reinicia la sesión.

> **Estado de verificación:** Codex CLI 0.162.1, Claude Code 2.1.314 y OpenCode 2.0.18 completaron OAuth y una llamada real a `list_brands` cada uno el 2026-10-31 (M-03, M-05 y M-06). OpenCode utiliza su servicio local y el acceso ChatGPT autorizado por el usuario. Desktop sigue pendiente (T-11; M-04). El [registro del smoke](../roadmap/2026-10-22-social-login-mcp-oauth/testing/smoke-ca29.md) conserva callbacks, incidencias y evidencia saneada. Los tres flujos iniciales usan DCR sin CIMD ni refresh; no se ha probado la renovación posterior. Pest y Playwright prueban además el flujo del servidor.

### Con OAuth (recomendado: sin API key)

El cliente se configura **sin** cabecera `Authorization`. La primera vez abre el navegador: inicia sesión (y el reto 2FA si lo tienes), revisa los permisos y pulsa *Autorizar*.

**Claude Code** (CLI), verificado en 2.1.314 con OAuth y una llamada real (M-03):

```bash
claude mcp add --scope local --transport http social-scheduler <APP_URL>/mcp
claude mcp login social-scheduler
```

**Claude Desktop**, pendiente de verificar (M-04): *Ajustes → Connectors → Add custom connector*, nombre `social-scheduler`, URL `<APP_URL>/mcp`, *Connect*. El callback es de Claude (`https://claude.ai/api/mcp/auth_callback`, o `claude.com`). El servidor debe ser accesible desde Internet y el plan de Claude debe admitir conectores remotos; `claude_desktop_config.json` solo sirve para servidores locales (stdio).

**Codex**, verificado con OAuth y una llamada real en 0.162.1 el 2026-10-31 (M-05):

```bash
codex mcp add social-scheduler --url <APP_URL>/mcp
codex mcp login social-scheduler
```

La prueba usó un override temporal en lugar de `mcp add` para preservar la configuración global; no necesitó `rmcp_client`. Se verificaron DCR, consentimiento en navegador y `list_brands` sin API key. El [registro del smoke](../roadmap/2026-10-22-social-login-mcp-oauth/testing/smoke-ca29.md) conserva callback y evidencia saneada. La expiración posterior de la credencial y Desktop siguen pendientes.

**OpenCode**, verificado en 2.0.18 con OAuth y una llamada real mediante el servicio local (M-06):

```bash
opencode mcp add social-scheduler --url <APP_URL>/mcp --global
opencode mcp auth social-scheduler
```

En OpenCode 2 la entrada se prepara bajo `mcp.servers.<nombre>` y usa `type: "remote"`; OAuth está habilitado por defecto. La [guía oficial de V2](https://opencode.ai/v2/docs/mcp-servers) distingue esta estructura de V1. La prueba usó configuración de proyecto, sin `--global`, y `codemode: false`. Tras autorizar ChatGPT en OpenCode, `opencode run --model openai/gpt-6.1-sol --agent ca29_readonly --format json …` completó `list_brands` mediante el servicio conectado; el agente temporal solo permitía esa herramienta. Los intentos en modo `--standalone` no completaron la llamada y se conservan como fallidos; no se declara compatibilidad de ese modo.

Si un cliente es rechazado en el registro (`invalid_redirect_uri`), añade el prefijo `https://` de su callback a `MCP_OAUTH_REDIRECT_ALLOWED`.

### Con API key (alternativa)

Las API keys `msk_` siguen funcionando igual (se crean en **API keys**):

```bash
claude mcp add --transport http scheduler <APP_URL>/mcp --header "Authorization: Bearer msk_..."
```

Nginx/Hestia debe pasar la cabecera `Authorization` a PHP-FPM y dejar llegar `/.well-known/oauth-*` a PHP: ver [despliegue](despliegue.md#oauth-del-mcp-nginxhestia-y-redirect-uris). `MCP_ALLOWED_ORIGINS` añade orígenes de navegador permitidos; sin cabecera `Origin` siempre se permite.

## Abilities

| Ability | Permite |
|---|---|
| `brands:read` | marcas y cuentas conectadas |
| `posts:read` | publicaciones, estado y calendario; aprobaciones pendientes, series y colaboradores (lectura); autolistas, textos guardados, presets y papelera (lectura) |
| `posts:write` | crear, programar, editar, cancelar y borrar; pedir aprobación, reintentar, publicación manual, lotes, series y colaboradores de marca; autolistas, textos guardados y papelera (restaurar y eliminar para siempre, que pide `confirm: true`) |
| `posts:approve` | aprobar y rechazar publicaciones pendientes (`approve_post`, `reject_post` y las acciones `approve`/`reject` de `batch_posts`) e invitar o retirar aprobadores de marca (`manage_brand_collaborators` invite/revoke y `POST/DELETE /brands/{brand}/collaborators`). `posts:write` no basta |
| `stats:read` | estadísticas de marcas, redes y publicaciones; `compare_competitors`; `get_ads` (Meta Ads, solo lectura) |
| `media:read` / `media:write` | consultar y descargar archivos / subir, completar, importar y borrar archivos de la biblioteca |
| `resources:upload` | pedir un ticket y completar una subida a Recursos junto con `media:write` |
| `reports:read` / `reports:write` | consultar y descargar informes / generarlos |
| `inbox:read` / `inbox:write` | leer comentarios (Instagram, Facebook, Threads y Bluesky) / responder, anotar y ordenar el buzón (`triage_comments`, incluido ocultar y mostrar comentarios en Instagram y Facebook) |
| `designs:read` / `designs:write` | consultar diseños, kits, carpetas y trabajos / crear, modificar, registrar recursos, tipografías, audio, colaboración y exportar |
| `competitors:write` | dar de alta y de baja competidores (`manage_competitor`); la baja borra su histórico y pide `confirm: true`. `posts:write` no basta y no entra en el conjunto «Publicar» |
| `sites:read` / `sites:write` | leer los sitios publicados de las marcas y su URL / publicarlos y despublicarlos (`manage_site`) |
| `smartlinks:read` / `smartlinks:write` | leer el SmartLink de las marcas y sus estadísticas / crearlo, editarlo y publicarlo (`manage_smartlink` en el MCP y los endpoints de la API v1) |
| `canva:read` / `canva:write` | estado de Canva, diseños de Canva y trabajos / exportar a la biblioteca y enviar recursos a Canva (`manage_canva`) |
| `designs:ai` | generar y editar imágenes con IA (`generate_studio_image`); consume la cuota del proveedor. `designs:write` no basta |

`*` también vale. La fuente es `app/Mcp/Abilities.php`. Si falta el permiso, la herramienta devuelve error y registra el intento `DENIED` en la auditoría.

### Actualizar permisos de claves y OAuth (T-108)

En el despliegue, ejecuta las migraciones en mantenimiento para actualizar las claves guardadas y los códigos OAuth todavía canjeables antes de habilitar el código nuevo. Las claves existentes con `brands:read` reciben `media:read`, las que tienen `posts:write` reciben `media:write` y el permiso anterior de IA del estudio se convierte en `designs:ai`. Las claves siguen siendo válidas y mantienen el mismo secreto. Al crear claves nuevas, selecciona los permisos de medios que necesites.

Si se revierte el código a la versión anterior, activa el mantenimiento y revierte primero esta migración mientras esté disponible su fichero (`2026_11_17_185100_separate_media_and_design_ai_abilities.php`). Así el permiso de IA vuelve al nombre anterior. Una clave creada solo con `media:*` no puede usar los endpoints anteriores, que exigían los permisos de marcas y publicaciones. El rollback de Hestia conserva la base de datos. Los límites guardados del primer despliegue impiden conceder permisos nuevos al volver a actualizar.

Consultar un informe exige `reports:read` (antes, `reports:write`): la migración `2026_12_21_100500_grant_reports_read_ability.php` lo añade a las claves y códigos que ya tenían `reports:write`, y al revertirla lo quita de esas mismas claves.

### Conjuntos predefinidos de permisos

La pantalla **API keys** y el consentimiento OAuth ofrecen tres conjuntos (`Abilities::presets()`); las casillas siguen editables. Son anidados: `read` ⊂ `publish` ⊂ `all`.

| Conjunto | Abilities |
|---|---|
| Solo lectura (`read`) | todas las que acaban en `:read`: `brands:read`, `posts:read`, `stats:read`, `designs:read`, `inbox:read`, `sites:read`, `smartlinks:read`, `canva:read`, `media:read`, `reports:read` |
| Publicar (`publish`) | las de lectura más `posts:write`, `media:write` y `reports:write` |
| Todo (`all`) | todas las abilities, incluidas `posts:approve`, `competitors:write`, `designs:write`, `inbox:write`, `sites:write`, `smartlinks:write`, `canva:write` y `designs:ai` |

«Publicar» no incluye `posts:approve`, `designs:write`, `smartlinks:write` ni `designs:ai`: una key que apruebe, diseñe o consuma cuota de IA debe pedirlos de forma explícita.

## Paginación común por cursor (U-23)

`list_media`, `list_comments` y `list_designs` (y los listados de `api/v1` equivalentes) comparten **un único contrato**: entrada `limit` (1-100; 50 por defecto, 24 en diseños) y `cursor`; salida `has_more` y `next_cursor` (opaco, `null` en la última página) junto a la colección (`media`, `comments`, `designs`). Para continuar, pasa el `next_cursor` recibido como `cursor`. Un cursor inventado o de otro listado (el cursor lleva la identidad del listado: recurso, marca y usuario) da un error de validación. Los diseños se ordenan por id. Un estado que no admite la operación (p. ej. `delete_post` sobre una publicación ya publicada) devuelve un error con prefijo `409:`, distinguible de un error de datos (`Datos no validos: …`). Ya no existen `before_id`, `page`, `current_page`, `last_page` ni `total`. `list_media` acepta además `kind` (`image`, `video` o `pdf`): sin él solo lista lo publicable (imagen y vídeo); `pdf` lista los PDF de la biblioteca, que no se publican en redes.

## Identificadores de recursos

Las herramientas reciben y devuelven UUID v7 como cadenas en `id`, `*_id` y las listas `*_ids` de recursos. Obtén los UUID de la marca y de sus recursos con herramientas como `list_brands`, `list_accounts` o `list_designs`. Un entero en un campo que exige UUID devuelve un error de formato. Los identificadores de catálogos externos, como el `audio_id` de Meta, conservan el formato del proveedor.

## Redes que solo se gestionan desde la web

YouTube solo está disponible en la web. La regla vive en el catálogo de redes (`Network::isWebOnly()`), y quién recibe los datos se pasa siempre como parámetro (`App\Enums\Audience`: `Web` o `External`). El MCP, la API v1, los webhooks y los proveedores de IA son `External`.

| Caso | Qué hace el MCP y la API v1 |
|---|---|
| Listados y consultas | No incluyen cuentas, destinos, comentarios ni competidores de YouTube. `web_only_networks` avisa en las cuentas, publicaciones, series, autolistas y usos de un archivo que tienen algo más en la web |
| Totales, series, comparativas, hashtags y recuentos | Se calculan sin YouTube. `web_only_networks` avisa en `get_stats` (sin `network`, también en «todas las marcas»), `suggest_hashtags`, `list_campaigns` y `GET /brands/{brand}/analytics` si la marca tiene YouTube conectado |
| Publicación con YouTube y otras redes | Se lee sin el destino de YouTube y con el estado de los demás. Cualquier cambio (también el de la campaña o las notas) responde 403 y no toca nada |
| Publicación, serie o autolista solo de YouTube | No sale en los listados. Por su identificador responde 403 |
| Pedir YouTube de forma explícita (red, cuenta, comentario o competidor) | 403 «YouTube solo está disponible en la web de Social Scheduler.» El recurso de otro usuario sigue respondiendo 404 |
| Usos de un archivo | Sin las publicaciones ni los destinos de YouTube, con el estado de los demás |
| Lotes (`batch_posts`, `triage_comments`) | Cada elemento de YouTube se devuelve como rechazado con ese motivo; los demás se procesan |
| Informes | Los que se piden aquí se generan sin YouTube (`reports.audience = external`), lo indican en `web_only_networks` y la lista de la web los marca con «Sin YouTube». Un informe de la web que lo incluye responde 403 |

Los rechazos quedan auditados. `ExternalAccess` los contiene y se llama después de comprobar la propiedad; al editar, publicar o programar se repite con los destinos bloqueados. Las direcciones sin sesión también se clasifican: el [calendario .ics](calendario.md) no lleva nada de lo que responda YouTube, y los SmartLinks e informes compartidos los configura la persona. Una herramienta o ruta nueva debe clasificarse en `tests/Support/WebOnlySurfaces.php`; si falta, falla `tests/Feature/WebOnly/CoverageTest.php`.

## Herramientas (66)

`app/Mcp/Servers/SchedulerServer.php` registra **66** herramientas. `defaultPaginationLength=30`, así que `tools/list` devuelve 30 en la primera página y un `nextCursor`: acumula todas las páginas hasta que no llegue. Los desgloses por familia que siguen se añadieron por entregas; el recuento válido es el de esta cabecera (tres páginas: 30, 30 y 6).

**Flujo de trabajo de publicaciones (T-19).** `request_post_approval`, `list_pending_approvals`, `approve_post`, `reject_post` (ability `posts:approve`; piden la `signature` = `content_signature` revisada y responden 409 si el contenido cambió), `batch_posts` (hasta 100 publicaciones con `idempotency_key`; approve/reject exigen `posts:approve`), `manage_post_series` (list/get/create/update/cancel; devuelve `last_error` y `last_error_at` si la generación falló), `mark_post_published` (destinos manuales), `retry_post` y `manage_brand_collaborators` (list con `posts:read`; invite/revoke exigen `posts:approve`; solo el propietario). El campo `role` de la invitación usa `approver` en MCP y HTTP. La migración actualiza los valores guardados y el valor anterior se rechaza en las peticiones nuevas. Las acciones MCP de aprobación operan sobre publicaciones. Las decisiones de diseño usan la bandeja web. Ver [flujo de trabajo](workflow-publicaciones.md).

**Integraciones y estudio (T-14, T-15, T-16, T-21).** `manage_canva` (`canva:read` para status/designs/jobs; `canva:write` para export/send; la conexión OAuth se hace en la app), `generate_studio_image` (`designs:ai`), `manage_site` (`sites:read` list/get_url; `sites:write` publish/unpublish), `manage_design_collaboration` (compartir, enlaces, comentarios y versiones; lectura con `designs:read`, escritura con `designs:write`), `process_studio_image` (quitar fondo), `manage_studio_font` (tipografías privadas) y `manage_studio_audio` (audio privado por marca).

**Buzón y competidores.** `triage_comments` (`inbox:write`: read/unread/close/reopen en lote, label/unlabel/assign y, desde T-30, hide/unhide, que llaman a Instagram o Facebook y exigen el permiso de moderación de la cuenta) y `compare_competitors` (`stats:read`).

**Herramientas de T-30 (siete).** Son finas: validan la ability y la propiedad, y delegan en los mismos servicios y reglas de validación que la web y la API v1, sin lógica propia. Los listados usan el contrato común `limit`/`cursor`/`has_more`/`next_cursor` (`App\Support\CursorPage`). Una marca, autolista, competidor, texto o publicación ajenos responden igual que uno inexistente.

| Herramienta | Acciones | Ability | Servicio |
|---|---|---|---|
| `manage_smartlink` | `get`, `save` (crea o reemplaza el microsite; los bloques con `id` conservan sus clics), `stats` (`days` 1-365) | `smartlinks:read`; `save`, `smartlinks:write` | `SmartLinkService` (`rules`, `present`, `save`, `stats`) |
| `get_ads` | solo lectura: cuentas publicitarias, campañas y métricas (`ad_account`, `days` 7/30/90); `available:false` con `reason` si falta Meta o `ads_read` | `stats:read` | `AdsService::overview` |
| `manage_autolist` | `list`, `create`, `update` (`active`, `recycle`), `delete`, `add_item`, `remove_item`, `generate` | `posts:read` (`list`); el resto, `posts:write` | `AutolistService` |
| `manage_competitor` | `add` (`username`, `network` instagram/bluesky), `remove` (`competitor_id` y `confirm: true`: borra el histórico, sin `confirm` no borra nada) | `competitors:write` | `CompetitorService` |
| `triage_comments` | añade `hide` y `unhide` (sobre `comment_id`, solo en las redes con capacidad `HidesComments`: hoy Instagram y Facebook; la descripción de la herramienta lo genera del registro) | `inbox:write` | `InboxService::setHidden` |
| `manage_saved_texts` | `list` (con `brand` filtra: todas las marcas más esa), `create`, `update`, `delete` | `posts:read` (`list`); el resto, `posts:write` | `SavedTextService` |
| `get_composer_presets` | solo lectura: `{red: {interruptor: bool}}` de la marca | `posts:read` | `ComposerPresetService::forBrand` |
| `manage_trash` | `list`, `restore`, `delete_forever` (irreversible: exige `confirm: true` y confirmación humana, igual que `reply_comment`) | `posts:read` (`list`); el resto, `posts:write` | `TrashService` |

Competidores tiene su ability (`competitors:write`); autolistas, textos y papelera usan las existentes (`posts:write` para cambiar). `get_ads` rechaza con un error una `ad_account` que Meta no devolvió para la conexión, en vez de usar la primera. Los presets no se pueden escribir por MCP (decisión C-04: solo los recuerda el compositor). Pruebas: `tests/Feature/Mcp/McpNewToolsTest.php` (éxito, otro usuario, otra marca, ability ausente y validación de cada herramienta).

**Estudio por marca.** Se añaden `list_designs`, `get_design`, `create_design`, `update_design`, `manage_design`, `manage_design_folder`, `attach_design_asset`, `manage_brand_kit` y `export_design`. Comparten servicios y revisiones con web y API v1. `tools/list` pagina de 30 en 30 con `nextCursor`; continúa hasta agotarlo. `get_design` resuelve solo los archivos de las páginas y pistas. Explora los demás con `list_media` por marca, carpeta y `scope=studio`. Guarda explícitamente los UUID de una exportación con `attach_design_asset`. El historial de exportaciones también está paginado, 50 por defecto. [Guía completa de API/MCP, permisos y render](../guias/estudio-api-mcp.md). El propietario o un editor compartido también puede consultar el catálogo con `get_design(view=resources, design_id, cursor)` y su clave `designs:read`.

**Audio de Instagram Reels.** `search_instagram_audio` y `get_instagram_audio` consultan el catálogo autorizado de Meta para una cuenta propia (`account_id`, ability `brands:read`). La primera admite `q` y `type=all|music|original_sound`; la segunda recibe un `audio_id` y renueva la preescucha temporal. `list_accounts` anuncia `instagram_audio.available` y el motivo si falta acceso. `create_post`/`update_post` aceptan `options.instagram_audio={audio_id, audio_volume, video_volume}` por destino; solo Reels elegibles, volúmenes opcionales 1–100 (por defecto 100), `null` para quitar. La preescucha no es la mezcla final y las URLs no se guardan en opciones. [Guía y ejemplo completo](../guias/audio-instagram.md).

**Paginación de audio.** `search_instagram_audio` devuelve `results`, `next_cursor` y `has_more`. Para continuar pasa `next_cursor` como `cursor` conservando `account_id`, `q` y `type`; termina cuando sea `null`. Caduca a los 30 minutos y no sirve para otra búsqueda o cuenta. Los tipos música/audio original mantienen posiciones independientes; los agotados no se reinician. El servidor usa `paging.cursors.after` aunque Meta no incluya `paging.next`, siempre contra `ig_audio`; no entrega ni sigue URLs externas. Reúne resultados por `audio_id` para evitar duplicados.

**Audio por red.** `list_accounts` añade `audio.embedded_video_types`, `catalog_types`, `recommended_music_types` y una explicación de esa conexión. TikTok admite `options.auto_add_music` (booleano) para fotos/carruseles Direct Post: solicita música recomendada elegida por TikTok, no una canción concreta. Vídeos, otras redes y modo bandeja rechazan una petición activa incompatible. Instagram, Facebook, TikTok, Bluesky y Threads conservan el sonido del archivo de vídeo en los formatos admitidos. La [tabla por red](../roadmap/2026-10-31-metricool-composer-parity/testing/audio-by-network.md) registra contratos y diferencias de catálogo no implementadas.

`list_brands`, `list_accounts`, `list_media`, `download_media`, `delete_media`, `import_media_from_url`, `list_campaigns`, `get_calendar`, `get_post`, `create_post`, `update_post`, `update_post_notes`, `update_post_campaign`, `reschedule_post`, `publish_post_now`, `cancel_post`, `delete_post`, `get_stats`, `get_post_stats`, `get_best_times`, `generate_report`, `get_report`, `list_comments`, `reply_comment`, `add_comment_note`, `list_calendar_views`, `suggest_hashtags`, `search_instagram_audio`, `get_instagram_audio`.

**Creación en lote.** `batch_designs` crea un diseño por fila de una tabla y, si se pide, un borrador por diseño. `slots`, `preview`, `list` y `get` requieren `designs:read`; `create`, `cancel` y `retry`, `designs:write`; crear o reintentar borradores exige también `posts:write`. Las cuentas solo se devuelven con `brands:read`, que `preview` exige si recibe `publication`. Recorrido completo en la [guía del estudio](../guias/estudio-api-mcp.md#crear-diseños-en-lote).

**Subtítulos del estudio (aceptados localmente en QA3; despliegue pendiente).** `manage_design_captions` comparte el servicio con web/API. `get` y `export` requieren `designs:read`; `import`, `replace`, `upsert`, `delete`, `offset`, `style` y `clear` requieren `designs:write` y revisión esperada. Importar añade por defecto; sustituir exige `mode:"replace"` explícito. v1 exige `activate_temporal:true`. La consulta devuelve revisión, estilo, cues y paginación (50 por defecto, máximo100; página máxima5001); seguir las páginas fijando la revisión recibida evita mezclar snapshots. Las mutaciones devuelven también advertencias cuando corresponda. `export` devuelve `{revision,format,filename,mime,text}` SRT/WebVTT; no crea un medio ni un trabajo de exportación audiovisual. Máximo512KiB de importación,5000 cues,500 puntos Unicode por cue y ocho simultáneos. Fuentes privadas limitadas a su marca. No genera voz ni traducciones desde el MCP: la traducción con IA (T-35) está en la API `translate_captions` y en el editor; el ASR sigue pendiente. `export_design` admite `pptx` (una diapositiva por página, texto no editable). [Contrato y puertas de aceptación](../roadmap/2026-11-03-creative-social-suite/t11-captions-contract.md).

**Bluesky y Threads (paridad web–MCP, T-72).** `list_accounts` ofrece las cuentas de Instagram, Facebook, TikTok, Bluesky, Threads y las demás redes que no son solo de la web con sus tipos de contenido (`bluesky_post`, `bluesky_video`, `threads_text`, `threads_image`, `threads_video`, `threads_carousel`) y marca `available: false` la red apagada (`BLUESKY_ENABLED`, `THREADS_ENABLED`, `THREADS_APP_ID` vacío). `create_post` valida con el mismo `MediaValidator` que el compositor (300 grafemas en Bluesky; 500 en Threads con el conteo conservador de emojis) y devuelve el mismo mensaje. Los esquemas de `get_best_times` y `suggest_hashtags` solo enumeran las redes disponibles. La incorporación de estas redes no añadió herramientas. Entre las del estudio están `manage_design_export` (consultar/cancelar/reintentar y crear borradores desde exportaciones), `manage_design_captions` (subtítulos) y `manage_studio_dataset` (tablas versionadas). Total del servidor: **69**, con `defaultPaginationLength=30`; acumula todas las páginas con `nextCursor`. La [guía del estudio](../guias/estudio-api-mcp.md) describe sus permisos y estados. No hay herramienta MCP para el CSV (`generate_report` ya da CSV) ni para el lenguaje natural ni para el buscador de GIFs.

`get_stats` **sin marca** (ni `brand` ni `brand_id`) devuelve los totales de todas las marcas del usuario (`scope: all_brands`, tarjetas con desglose por red y una fila por marca), los mismos que la página «Todas las marcas» de la web. Con una red concreta sigue exigiendo la marca. Esta función reutiliza las herramientas existentes.

`suggest_hashtags` (`brand` o `brand_id`, `network` opcional; ability `stats:read`, solo lectura) devuelve los hashtags del **histórico propio** de la marca: los usados al menos 2 veces en lo publicado, con `uses`, `avg_interactions` y `lift_pct` (mejora sobre la media de la marca), ordenados por rendimiento; `available: false` y un `reason` si aún no hay datos suficientes. **No usa IA** (D5) y una marca ajena responde como inexistente.

Marca por nombre: las herramientas que piden una marca (`create_post`, `list_accounts`, `get_calendar`, `get_stats`, `get_best_times`, `suggest_hashtags`, `generate_report` y `list_comments`) aceptan `brand` con su nombre, tal como sale en `list_brands`, sin distinguir mayúsculas. `brand_id` sigue valiendo y manda si llegan los dos. Si dos marcas tienen el mismo nombre, se pide el `brand_id` y el error lista los ids; un nombre de otro usuario responde como inexistente. Las respuestas que llevan `brand_id` llevan también `brand_name`.

`publish_post_now` (`post_id`, ability `posts:write`) publica ya un borrador o una publicación programada: valida como al programar (sin exigir fecha futura), pone la fecha del servidor y encola tras el commit con las mismas defensas contra el doble despacho que la web (ver [publicación](publicacion.md)). Una publicación en vuelo o publicada se rechaza con el mismo error que `update_post`; una de otro usuario responde como inexistente. También `create_post` y `update_post` aceptan `publish_now: true` (sin `scheduled_at`).

`download_media` pide un enlace temporal a un archivo propio listo con `media:read`. `manage_resources` admite `upload`, `complete` y `attach` para subir y organizar un archivo. [Pasos y permisos de las transferencias](../guias/estudio-api-mcp.md#subir-o-descargar-un-archivo-con-mcp-o-rest).

`import_media_from_url` (`url`, `brand_id?`, `folder_id?`, ability `media:write`) importa una imagen (JPG, PNG o WebP) o un vídeo (MP4 o MOV) desde una URL pública y devuelve el asset en estado `pendiente` con su progreso (`bytes` y `total`). Usa la misma guardia SSRF que la web (`UrlGuard`): solo `http`/`https` en los puertos 80 y 443, sin credenciales, y se rechazan las direcciones internas, de bucle, de metadatos y las redirecciones hacia ellas. La descarga ocurre en segundo plano (cola `media`); `list_media` (`media:read`) acepta `status` (`listo` por defecto, `pendiente`, `invalido` o `todos`): con `status=pendiente` el agente ve el progreso (`bytes` y `total`) de la importación y con `status=invalido` el motivo del fallo (`error`, p. ej. «El servidor remoto respondió 404.»); solo la media `listo` se puede usar en `create_post`/`update_post`. Esto cubre la consulta de progreso sin añadir una herramienta, así que el recuento no sube por esto. Máximo 3 importaciones en curso por usuario. Con `brand_id` (exige además `resources:write`) el archivo queda en los Recursos de esa marca al terminar: en la carpeta `folder_id` o, sin ella, en la raíz. Una marca o carpeta ajena o inexistente responde 404 y una carpeta sin marca no pasa la validación.

`get_calendar` devuelve además `marketing_dates` (fechas señaladas del rango, `{date, name}`) y `marketing_dates_hidden`; si el usuario las ha ocultado en el calendario, llegan vacías (T-90). Vistas del calendario (C-03a): `list_calendar_views` (ability `posts:read`, sin parámetros) devuelve las vistas guardadas del usuario (`id`, `name`, `filters`, `is_default`, `brand_name`). `get_calendar` acepta en `view` o bien `week|month|list` o bien el id de una vista guardada: con el id se aplican sus filtros (marca, red, estado y vista; mandan sobre los demás filtros) y la fecha se conserva, igual que en la web. Una vista de otro usuario responde como inexistente; cualquier otro valor da error.

Notas internas de comentarios del inbox: `list_comments` incluye `notes` (id, texto y fecha) por comentario y `add_comment_note` (`comment_id`, `body` de hasta 2.000 caracteres, ability `inbox:write`) añade una nota que nunca se publica ni se envía a la red. Un comentario de otro usuario responde como inexistente y la auditoría registra la herramienta y el comentario, nunca el texto de la nota.

Notas internas: `get_post`, `create_post` y `update_post` devuelven `notes` (texto plano, o `null`). `create_post` y `update_post` aceptan `notes` (hasta 5.000 caracteres; omitido = no se toca, vacío = se borra). `update_post_notes` (`post_id`, `notes`, ability `posts:write`) edita solo las notas y funciona aunque la publicación ya esté publicada o en vuelo, porque las notas nunca se publican: no toca los destinos ni reinicia ningún intento. Una publicación de otro usuario responde como inexistente y la auditoría registra la herramienta y la publicación, nunca el contenido de las notas.

Campañas (C-03): `create_post` y `update_post` aceptan `campaign_id` (omitido = no se toca, `null` = se quita) y `get_post` devuelve `campaign_id` y `campaign` (nombre). La campaña debe ser de la misma marca y del usuario; si no, el error es `campaign_id` como en la web. `list_campaigns` (`brand_id`, ability `brands:read`) lista las campañas de la marca, las activas primero. `update_post_campaign` (`post_id`, `campaign_id` o `null`, ability `posts:write`) asigna o quita la campaña aunque la publicación ya esté publicada o en vuelo (es metadato, como las notas; `update_post` solo edita posts editables). Las campañas archivadas no se pueden asignar (la que el post ya tiene sí se conserva o se quita); el esquema admite `campaign_id: null`.

Texto por destino: cada elemento de `targets` de `create_post` y `update_post` acepta `text`. Omitido o `null` = el destino está vinculado a la plantilla (el `text` de la publicación); una cadena con contenido es su texto propio, que solo se publica en esa red. Un texto vacío o solo con espacios cuenta como omitido (vinculado), igual que en la web. `get_post`, `create_post` y `update_post` devuelven, por destino, `text` (`null` = vinculado) y `effective_text` (lo que se publica). Se validan con las mismas reglas que la web (`PostRequest` y los límites de caracteres y hashtags de cada red sobre el texto efectivo). `update_post` sustituye los destinos: un destino sin `text` vuelve a estar vinculado.

Opciones por destino: cada elemento de `targets` acepta `options` con las mismas reglas que la web. TikTok: `privacy_level`, `disable_comment` y, solo si la cuenta publica en directo, `disable_duet` y `disable_stitch` (solo vídeo), `brand_organic_toggle`, `brand_content_toggle` (no admite visibilidad privada) e `is_aigc`. Una opción que la red o la cuenta no admite da un error de validación del destino, igual que en la web. `get_post`, `create_post` y `update_post` devuelven las `options` de cada destino. El MCP **no** escribe los interruptores recordados por marca y red (los presets): solo los guarda el compositor web.

Paridad web y MCP (compositor nuevo):

| Función | Web (compositor) | MCP |
|---|---|---|
| Texto común y texto propio por red («Editar por red») | `text` de la publicación y de cada destino | `text` en `create_post`/`update_post` y en cada elemento de `targets`; se leen `text` y `effective_text` |
| Opciones por red | panel de opciones de cada red | `options` por destino, con las mismas reglas |
| Opciones recordadas por marca y red (presets) | se guardan al programar o guardar el borrador | `get_composer_presets` los lee (solo lectura); solo los guarda el compositor web |
| Notas internas | campo de notas del compositor | `notes` en `create_post`/`update_post` y `update_post_notes` |
| Publicar ahora | menú de la barra de acciones, calendario y lista | `publish_post_now` y `publish_now: true` |
| Generador de enlaces con UTM | diálogo del compositor (solo en el navegador, no guarda nada en el servidor) | sin herramienta: el agente escribe la URL ya con sus parámetros en el texto |
| Biblioteca (guardar como plantilla y «Usar») | calendario, lista y `/library` | sin herramienta |

Regresión: `tests/Feature/Mcp/Tools/` cubre cada herramienta de posts frente a las fases 1-5 (`McpToolsTest`, `McpTargetTextTest`, `McpOptionsTest`, `McpNotesTest`, `PublishPostNowToolTest`, `McpImportMediaTest`), incluido un ciclo completo `create_post` → `update_post_notes` → `publish_post_now` → `get_post` y que `tools/list` ofrece el catálogo completo acumulando las páginas de 30.

Flujo recomendado (de las instrucciones del servidor): `list_brands` → `list_accounts` (cuentas y tipos válidos) → `list_media` → `list_campaigns` (opcional) → `create_post`. `get_report` devuelve una URL firmada de 5 min.

Aislamiento: cada herramienta ejecuta sobre los servicios con el usuario del token (key u OAuth); un recurso ajeno responde "no encontrado" (`NotOwned`). Pruebas en `tests/Feature/Mcp/` (incluido `tests/Feature/Mcp/OAuth/`), `tests/Feature/Isolation/` y la batería E2E `tests/e2e/oauth.spec.ts`.

## Ajustes de publicación de Instagram y Facebook (T-12)

`list_accounts` añade `instagram_presets` para Instagram: formatos compatibles, máximo de colaboradores e indicación de IA. `create_post`, `update_post` y `get_post` comparten `targets[].options.collaborators` (lista normalizada, máximo 3) e `is_ai_generated` (booleano por publicación). No se persisten como preferencias de nuevas publicaciones. Se admiten en imagen/Reel/carrusel; el publicador los envía al padre de carrusel, nunca a sus hijos. Facebook vídeo/Reel admite `facebook_title` (máximo 255). [Ejemplos e inventario](../guias/ajustes-compositor.md). No se añaden herramientas nuevas.


**Datasets privados por marca.** `manage_studio_dataset` comparte servicios con API y web. Requiere `brand_id`; las lecturas `list/get/rows/history/export` usan `designs:read`, y los cambios `create/replace/import/archive/restore` usan `designs:write`. Las tablas conservan IDs, tipos y revisiones inmutables. Reemplazar exige `revision`; un conflicto 409 conserva el estado. `rows` devuelve offset, revisión, SHA y siguiente cursor sin truncar celdas. Importa CSV/TSV de hasta 25 MB o JSON tipado de hasta 52 MB si el cliente admite el mensaje. XLSX y chunks siguen pendientes. Exportar devuelve un enlace privado con bearer, CSV/TSV seguro por defecto o texto fiel explícito, y JSON tipado. Está implementado, aprobado en la segunda revisión independiente y aceptado por HTTP/TCP local y MCP real en [QA26 intento2](../roadmap/2026-11-03-creative-social-suite/testing/t12/dataset-api-qa2/report.md), 13/13 casos. El editor de tablas tiene una aceptación local separada en [QA27 intento3](../roadmap/2026-11-03-creative-social-suite/testing/t12/dataset-editor-qa3/report.md), 15/15 casos y tres axe limpios. Los gráficos y el despliegue del VPS siguen pendientes. [Guía](../guias/estudio-api-mcp.md).
