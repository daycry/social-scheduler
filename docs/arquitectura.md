# Arquitectura

Monolito Laravel 13 servido por el PHP-FPM de HestiaCP. Una base MariaDB/MySQL guarda datos y cola. Workers `queue:work` bajo systemd y un cron `schedule:run` cada minuto hacen el trabajo asíncrono. La decisión está en [ADR-001](knowledge/adr/ADR-001-stack-laravel-nativo-hestia.md) (opción O1 de [design.md](roadmap/2026-10-19-social-scheduler/design.md)).

## Vista general

```
Navegador (Inertia/Vue) ──► Nginx/PHP-FPM ──► Controladores ──► Servicios ──► Modelos (UserScope)
Cliente MCP (Bearer msk_) ─► /mcp ───────────► Herramientas MCP ─┘                │
                                                                                   ▼
cron (cada minuto) ─► schedule:run ─► DispatchDuePosts ─► cola `publish` ─► PublishPostTarget ─► Conector de la red
                                   └► RefreshTokens / CollectSnapshots / reports:prune        └► PollPublishStatus (cola `poll`)
Navegador ──PUT prefirmado──► Cloudflare R2 (media)       Workers systemd: publish, poll, metrics, reports
```

## Capas

| Capa | Ruta | Responsabilidad |
|---|---|---|
| Controladores / Inertia | `app/Http/Controllers/`, `resources/js/Pages/` | Web: marcas, conexiones, compositor, calendario, dashboards, informes, API keys |
| Servicios | `app/Services/` | Lógica única compartida por web y MCP (`PostService` como fachada sobre `Services/Posts`, `CalendarService`, `AnalyticsService`, `ReportService`…) |
| Conectores | `app/Connectors/{Meta,Google,TikTok}/` | OAuth, publicación, sondeo e insights por red, tras los contratos de `app/Connectors/Contracts/` |
| Jobs | `app/Jobs/` | Publicar, sondear, refrescar tokens, snapshots, informes |
| MCP | `app/Mcp/`, `routes/ai.php` | 25 herramientas sobre los mismos servicios |
| Modelos | `app/Models/` | `Brand`, `SocialAccount`, `Post`, `PostTarget`, `MediaAsset`, `PublishAttempt`, `AccountSnapshot`, `PostMetricSnapshot`, `Report`, `AuditLog` |

## Aislamiento por usuario

Los modelos con `BelongsToUser` usan `UserScope` para filtrar por el usuario autenticado. Para consultar los recursos de un usuario explícito, usa `ownedBy($user)`. Los procesos globales, como `DispatchDuePosts`, usan `withoutUserScope()` cuando necesitan recorrer recursos de varios usuarios.

Para comprobar un modelo ya cargado, `Ownership::assert()` lanza `OwnershipException`. Web y API la traducen a 404 y MCP devuelve su error de recurso inexistente. `Ownership::matches()` permite conservar el contrato de cada operación, incluidos los errores de validación y las denegaciones de las Policies. Las Policies y los servicios aplican los permisos por rol, como los de un aprobador invitado.

`CrossUserAccessLogger` registra los accesos cruzados que detecta el enlace de modelos a rutas. Las pruebas de aislamiento y de consultas por propietario están en `tests/Feature/Isolation/` y `tests/Feature/Security/OwnershipScopeTest.php`.

## Errores en la interfaz

`installServerErrors()` (`resources/js/Composables/serverErrors.js`) es el único sitio que trata los fallos de las visitas de Inertia:

- los errores de validación de una acción sin formulario (sin `onError`) se anuncian en la cabecera de la página; los formularios pintan los suyos junto a cada campo;
- una respuesta que no es de Inertia (403, 404, 419, 429, 5xx) o un corte de red se explican en `ServerFailureDialog.vue`, sin salir de la página ni perder lo escrito;
- si no se puede descargar el código de una página o de un diálogo, el mismo aviso ofrece recargar;
- los sondeos (`reloadProps()`) y las visitas que explican sus propios fallos (también si no se descarga su página) se marcan con `silent()` y no avisan. Una recarga que pide la persona (`router.reload`) sí avisa.

Al abrir una dirección directamente se muestran las páginas de `resources/views/errors/`, en español y sin detalles internos. `api/v1` y el MCP siguen respondiendo en JSON.

Inertia aborta la visita en curso al empezar otra, aunque el servidor ya la haya aplicado. Una página con varias acciones a la vista las deshabilita mientras hay una en marcha con `useActionLock()`.

## Redes y tipos de contenido

`App\Connectors\Network` define Instagram, Facebook, YouTube y TikTok. `App\Enums\ContentType` define los tipos de contenido (`instagram_image`, `instagram_carousel`, `instagram_reel`, `instagram_story`, `facebook_text`, `facebook_photo`, `facebook_video`, `facebook_reel`, `facebook_photos`, `facebook_story`, `youtube_video`, `youtube_short`, `tiktok_video`, `tiktok_photo`). `tiktok_photo` solo se ofrece con `TIKTOK_VERIFIED_DOMAIN` definido (`ContentType::isOffered()`).

## Estados de una publicación

El estado vive por destino (`PostTarget`): una publicación puede ir a varias redes.

```
borrador ─► programada ─► publicando ─► procesando ─► publicada
                │  ▲           │   │          └──────► fallida
                │  └───────────┘   └────────────────► fallida   (fallida ─► programada | borrador)
```

Las transiciones válidas están en `App\Enums\PostStatus::allowedNext()`. `publicada` es final. `publicando → programada` es el reintento diferido (error transitorio o cuota).

## Tareas programadas (`routes/console.php`)

`schedule:run` las ejecuta en el orden del fichero y espera a cada una: publicar va justo después del latido y el mantenimiento por comandos corre en segundo plano (`runInBackground()`).

| Tarea | Frecuencia | Qué hace |
|---|---|---|
| `health-heartbeat` | cada minuto | Latido que lee `app:health` |
| `dispatch-due-posts` | cada minuto | Recupera colgadas y encola las vencidas |
| `refresh-social-tokens` | cada 30 min | Renueva tokens antes de caducar |
| `media-prune` | cada hora | Borra subidas abandonadas |
| `collect-snapshots` | diaria, 12:00 UTC (`SOCIAL_ANALYTICS_DAILY_AT`) | Snapshot por cuenta |
| `refresh-post-metrics` | `15 */6 * * *` (`SOCIAL_ANALYTICS_REFRESH_HOURS`) | Métricas de publicaciones recientes |
| `reports:prune` | diaria 04:10 | Purga informes pasada la retención |
| `studio:prune-exports` | diaria 04:20 | Borra las descargas caducadas del Estudio y las carpetas de trabajo sin dueño |
| `studio:prune-previews` | cada hora | Borra las vistas previas caducadas del Estudio, las miniaturas que ya no usa ningún diseño y las carpetas que dejó un corte del worker |
| `queue:prune-failed` | diaria | Elimina jobs fallidos de más de 720 h |

## Colas

Un único mapa de colas, `queue.map` en `config/queue.php`: `publish` (publicar y primer comentario), `uploads` (subidas por partes), `poll` (sondeos), `notifications` (correos y push), `background` (tokens, webhooks, bandeja y autolistas), `metrics`, `reports`, `exports`, `studio-render`, `media` (importación de media desde URL o Drive, exportaciones estáticas, IA del estudio y Canva, con su propio worker `ss-media`) y `studio` (exportaciones MP4/GIF, con su propia unidad systemd `scheduler-studio`). Plazos encadenados: `$timeout` de cada job (hasta 110 s; 100 s en Canva y en las fases audiovisuales) < `--timeout` del worker (120 s) < `retry_after` (180 s, `DB_QUEUE_RETRY_AFTER`). Los trabajos de IA creativa del estudio (T-14, `RunStudioAiJob`) van en la cola `media` y cumplen la misma regla: `$timeout` del job 110 s, con un presupuesto de llamadas al proveedor de 100 s (`studio.ai.budget`, una llamada máx. 90 s) y reintentos solo si caben en él; un timeout de lectura tras enviar el POST no se reintenta (el proveedor pudo cobrarlo) y no devuelve cuota. Ver [publicación](modulos/publicacion.md).
