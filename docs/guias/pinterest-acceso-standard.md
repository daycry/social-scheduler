# Pinterest: solicitud de acceso Standard

La app de Pinterest Developers «Social Scheduler Aipocalipsis» (ID `1649328`) tiene **acceso Trial**. Con Trial se leen el perfil y los tableros en producción, pero **no se pueden crear pines en producción**: `POST /v5/pins` contra `https://api.pinterest.com` responde `401` con `code: 3` y la publicación falla con el motivo «permisos». Con Trial, la escritura solo funciona en el sandbox (`https://api-sandbox.pinterest.com`), cuyos pines no aparecen en el perfil real. Para publicar de verdad hace falta el **acceso Standard**, que se pide en el portal: ficha de la app → **Actualizar acceso** (`/apps/1649328/upgrade/`).

> ⚠️ **Verifica en el portal.** Los campos de abajo son los que mostraba el formulario el 2026-12-14. Si cambian, manda el portal.

## 1. Antes de enviar

| # | Requisito | Estado |
|---|---|---|
| 1 | URI de redirección de producción | ✅ `https://social-scheduler.daycry.ovh/connections/pinterest/callback` (añadida el 2026-12-14) |
| 2 | Política de privacidad que cite Pinterest y no diga «uso personal» | ✅ Tras desplegar la rama `docs/pinterest-acceso-standard` |
| 3 | Cuenta conectada y un tablero | ✅ `aipocalipsis_oficial`, tablero «Aipocalipsis» |
| 4 | Vídeo de demostración (.mp4, < 2 GB) | Pendiente: guion en la sección 3 |

## 2. Textos para el formulario

- **Nombre de la aplicación:** `Social Scheduler Aipocalipsis` (sin la palabra «Pinterest»).
- **Nombre de la empresa:** `Aipocalipsis`.
- **Sitio web:** `https://social-scheduler.daycry.ovh`
- **Política de privacidad:** `https://social-scheduler.daycry.ovh/privacy`
- **Casos de uso:** «Creación y programación de Pines» e «Informes».
- **Público:** «Creadores» y «Empresas».
- **Objetivo de la aplicación** (pegar):

> Social Scheduler is a web app for creators and small businesses to plan, schedule and publish their own content across social networks from one calendar. For Pinterest, a user connects their own Pinterest business account with OAuth (scopes boards:read, pins:read, pins:write, user_accounts:read), chooses one of their boards, writes the pin title, description and destination link, attaches an image or video from their media library, and publishes the pin immediately or at a scheduled time. The app also shows the publishing status with a link to the created pin, and reads account and pin analytics (impressions, saves, outbound clicks) for the user's own dashboards and reports. Users only connect accounts they own or manage; we never access other people's accounts. Tokens are stored encrypted and users can disconnect at any time from the app or from their Pinterest settings.

## 3. Guion del vídeo (2–4 min, en inglés o con rótulos en inglés)

Pinterest pide ver **cómo se autentica el usuario** y **las funciones principales** que usará. Con Trial, la creación del pin solo puede grabarse contra el **sandbox**:

1. **Preparar el sandbox (lo hace el orquestador con tu visto bueno):** poner `PINTEREST_API_HOST=https://api-sandbox.pinterest.com` en el `.env` de producción, `config:cache`, reconectar Pinterest y crear un tablero de sandbox (el sandbox tiene sus propios tableros). Comprobar antes con una llamada de prueba que el sandbox acepta el token de la conexión.
2. **Grabar:**
   1. Portada de Social Scheduler y su política de privacidad.
   2. Marca → **Conexiones** → Pinterest → **+ Conectar** → pantalla de autorización de Pinterest con los cuatro permisos → **Permitir** → vuelta a la app con la cuenta conectada y el tablero listado.
   3. **Crear publicación** → destino Pinterest → elegir tablero, título, descripción y enlace → imagen de Recursos → **Publicar ahora**.
   4. Estado «Publicada» con el enlace al pin, y el pin abierto en Pinterest (sandbox).
   5. Panel de estadísticas de Pinterest (en sandbox la analítica sale «no disponible»: menciónalo en el rótulo).
3. **Volver a producción:** quitar `PINTEREST_API_HOST` del `.env`, `config:cache` y reconectar Pinterest.

## 4. Después

Pinterest responde por correo a la cuenta propietaria (`daycry9+aipocalipsis@gmail.com`). Con el acceso Standard, la misma conexión publica en el perfil real sin cambios en la app; si Pinterest pide reconectar, se hace desde Conexiones. La analítica de producción también queda disponible.
