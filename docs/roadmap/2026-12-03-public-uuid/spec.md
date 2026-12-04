---
spec: public-uuid
descripcion: Que los identificadores visibles en URL web, API, MCP y webhooks sean UUID v7; el id entero queda como PK y FK internas.
estado: implementada
creado: 2026-12-03
plan: improvement-plan.md
---

# UUID v7 como identificador público

> **Plan:** [`improvement-plan.md`](improvement-plan.md) · **Ledger:** [`tasks.md`](tasks.md)

## Contexto y objetivo

Hoy el id autoincremental de la base de datos aparece en las URL de la web (`/posts/123/edit`, `/studio/designs/9/edit`), en la API `/api/v1`, en los parámetros y respuestas de las 65 herramientas MCP, en los webhooks salientes, en URL firmadas y públicas y en los documentos del Estudio (`asset_id`, `font_id`). Eso expone el volumen de datos y permite enumerar recursos.

Objetivo pedido por el usuario (2026-12-03): cada tabla cuyas filas se ven desde fuera tiene una columna `uuid` (UUID v7, ordenable por tiempo); ese valor es el único identificador visible en URL web, API, MCP, webhooks y documentos. El `id` entero sigue siendo la clave primaria y la clave foránea internas.

## Decisiones del usuario (2026-12-03)

1. **Corte limpio.** Desde el despliegue solo se acepta el UUID. No hay periodo de transición ni se aceptan enteros heredados (enlaces viejos, marcadores, enlaces de baja de correos enviados y clientes MCP/API con enteros dejan de funcionar). Coherente con la regla del repo: sin alias, shims ni compatibilidad.
2. **Documentos del Estudio a UUID.** `asset_id`, `font_id` y las referencias a datasets dentro de `studio_designs.document` y `studio_design_revisions.document` pasan a ser UUID, con migración del JSON guardado.
3. **Webhooks a UUID.** Los cuerpos salientes llevan los UUID (`brand_id`, `post_id`, `target_id`, `comment_id`…).

## Alcance

**Modelos con UUID público** (salen en URL, API, MCP o webhooks; inventario del 2026-12-03): Brand, User (solo en URL firmadas y referencias como `assigned_user_id`), Post, PostTarget, SocialAccount, MediaAsset, Studio\Design, DesignExport, DesignFolder, DesignComment, DesignShare, DesignLink, DesignRevision, StudioFont, StudioDataset, StudioAiJob, StudioImageJob, CanvaJob, DataExport, Report, ReportSchedule, ReportTemplate, InboxComment, InboxCommentNote, InboxSavedReply, PostSeries, BrandCollaborator, Site, SiteToken, SmartLink, SmartLinkBlock, SmartLinkSubscriber, ShortLink, Campaign, SavedText, Autolist, AutolistItem, PostTemplate, CalendarView, Goal, Webhook, PushSubscription, Competitor, PersonalAccessToken, Passkey y los mensajes de sitio.

**Fuera de alcance (siguen con id interno):** tablas que no salen fuera (snapshots, métricas, intentos de publicación, auditoría, leases y pasos AV, entregas de webhook…), rutas de storage, claves de caché y locks, payloads de colas, logs, el UID del feed ICS (identificador interno de sincronización, no direcciona recursos) y las claves públicas que ya son opacas (slugs, `code` de enlaces cortos, tokens hasheados, UUID ya existentes de OAuth y notificaciones).

## Requisitos

1. Columna `uuid` `char(36)` única, no nula, con UUID v7 generado al crear (`HasUuids` de Laravel 13 genera v7) y relleno de las filas existentes respetando el orden temporal (`created_at`).
2. Route model binding por `uuid` en web y API; se sustituyen las restricciones `whereNumber` por `whereUuid` y las búsquedas manuales `int $id` por resolución por UUID.
3. Toda serialización hacia fuera (presenters de servicios, props de Inertia, API, MCP, webhooks, notificaciones) expone `id` = UUID y `*_id` = UUID del relacionado; nunca el entero.
4. MCP: parámetros `*_id` de tipo cadena con formato UUID; `SchedulerTool::owned()` resuelve por UUID; instrucciones y descripciones actualizadas.
5. API: OpenAPI con `format: uuid` en parámetros y campos; cuerpos de entrada con UUID (`media_ids`, `account_id`, `campaign_id`…).
6. Documentos del Estudio, kit de marca (`font_ids`, logos), exports (`media_ids`), sitios (`draft`/`published`) y plantillas guardadas usan UUID en sus referencias, con migración de datos y validadores PHP/JS iguales.
7. URL públicas y firmadas (`l/{slug}/go/{block}`, `s/{slug}/_m/{media}`, descargas, bajas, miniaturas, `verify-email`) usan UUID.
8. Cursores de paginación opacos: no exponen ids internos.
9. Frontend: tipos TypeScript `id: string`, sin coerciones `Number(id)`; Ziggy y E2E con UUID.

## Criterios de aceptación

- Ninguna respuesta de web, API, MCP o webhook contiene un id entero de un modelo del alcance (test que recorre las respuestas de las herramientas MCP y de la API y falla si encuentra `id`/`*_id` enteros).
- Una URL con el id entero de un recurso responde 404.
- Diseños existentes se abren, se previsualizan y se exportan igual tras la migración (producción).
- La otra sesión de Claude que usa el MCP recibe aviso del cambio y su flujo funciona con UUID.
