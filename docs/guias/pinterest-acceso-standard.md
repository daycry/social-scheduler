# Pinterest: solicitud de acceso Standard

La app de Pinterest Developers «Social Scheduler Aipocalipsis» (ID `1649328`) tiene **acceso Trial**: conecta la cuenta y lee tableros en producción. Si Trial permite además crear pines en producción se comprobará al reintentar el pin de prueba tras reconectar con `boards:write`. El acceso **Standard** es el que Pinterest concede para el uso general de la API, con límites mayores; se pide en el portal: ficha de la app → **Actualizar acceso** (`/apps/1649328/upgrade/`).

**Corrección (2026-12-14).** El primer pin de prueba falló con `401` «Missing: ['boards:write']». No era una limitación de Trial: la app no pedía `boards:write`, que Pinterest exige para crear pines. Ya lo pide; las cuentas conectadas antes deben **reconectar** para conceder el permiso.

> ⚠️ **Verifica en el portal.** Los campos de abajo son los que mostraba el formulario el 2026-12-14. Si cambian, manda el portal.

## 1. Antes de enviar

| # | Requisito | Estado |
|---|---|---|
| 1 | URI de redirección de producción | ✅ `https://social-scheduler.daycry.ovh/connections/pinterest/callback` (añadida el 2026-12-14) |
| 2 | Política de privacidad que cite Pinterest y no diga «uso personal» | ✅ Tras desplegar la rama `docs/pinterest-acceso-standard` |
| 3 | Cuenta conectada con `boards:write` y un tablero | Reconectar `aipocalipsis_oficial` tras desplegar; tablero «Aipocalipsis» ✅ |
| 4 | Vídeo de demostración (.mp4, < 2 GB) | Pendiente: guion en la sección 3 |

## 2. Textos para el formulario

- **Nombre de la aplicación:** `Social Scheduler Aipocalipsis` (sin la palabra «Pinterest»).
- **Nombre de la empresa:** `Aipocalipsis`.
- **Sitio web:** `https://social-scheduler.daycry.ovh`
- **Política de privacidad:** `https://social-scheduler.daycry.ovh/privacy`
- **Casos de uso:** «Creación y programación de Pines» e «Informes».
- **Público:** «Creadores» y «Empresas».
- **Objetivo de la aplicación** (pegar):

> Social Scheduler is a web app for creators and small businesses to plan, schedule and publish their own content across social networks from one calendar. For Pinterest, a user connects their own Pinterest business account with OAuth (scopes boards:read, boards:write, pins:read, pins:write, user_accounts:read), chooses one of their boards, writes the pin title, description and destination link, attaches an image or video from their media library, and publishes the pin immediately or at a scheduled time. The app also shows the publishing status with a link to the created pin, and reads account and pin analytics (impressions, saves, outbound clicks) for the user's own dashboards and reports. Users only connect accounts they own or manage; we never access other people's accounts. Tokens are stored encrypted and users can disconnect at any time from the app or from their Pinterest settings.

## 3. Guion del vídeo (2–4 min, en inglés o con rótulos en inglés)

Pinterest pide ver **cómo se autentica el usuario** y **las funciones principales** que usará. Se graba en producción, con la cuenta reconectada:

1. Portada de Social Scheduler y su política de privacidad.
2. Marca → **Conexiones** → Pinterest → **+ Conectar** (o **Reconectar**) → pantalla de autorización de Pinterest con los permisos → **Permitir** → vuelta a la app con la cuenta conectada y el tablero listado.
3. **Crear publicación** → destino Pinterest → elegir tablero, título, descripción y enlace → imagen de Recursos → **Publicar ahora**.
4. Estado «Publicada» con el enlace al pin, y el pin abierto en Pinterest.
5. Panel de estadísticas de Pinterest de la marca.

## 4. Después

Pinterest responde por correo a la cuenta propietaria (`daycry9+aipocalipsis@gmail.com`). Con el acceso Standard la misma conexión sigue funcionando sin cambios en la app, con límites de uso mayores; si Pinterest pide reconectar, se hace desde Conexiones.
