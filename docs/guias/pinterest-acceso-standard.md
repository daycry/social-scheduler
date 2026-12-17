# Pinterest: solicitud de acceso Standard

La app de Pinterest Developers «Social Scheduler Aipocalipsis» (ID `1649328`) tiene **acceso Trial**. Con Trial la app conecta la cuenta y lee tableros en producción, pero **no puede crear pines en producción**: solo en la API Sandbox. Para publicar pines reales hace falta el acceso **Standard**, que se pide en el portal: ficha de la app → **Actualizar acceso** (`/apps/1649328/upgrade/`).

> ⚠️ **Verifica en el portal.** Los campos de abajo son los que mostraba el formulario el 2026-12-14. Si cambian, manda el portal.

## 1. Qué responde Pinterest al crear un pin

Comprobado el 2026-12-14 con la cuenta `aipocalipsis_oficial` y `POST /v5/pins`. Son dos rechazos distintos, y el primero oculta el segundo:

| Respuesta | Mensaje | Causa | Solución |
|---|---|---|---|
| `401`, código `3` | «Missing: ['boards:write']» | La app no pedía `boards:write`, que Pinterest exige para crear un pin aunque solo se añada a un tablero existente. | La app pide ahora `boards:read`, `boards:write`, `pins:read`, `pins:write` y `user_accounts:read` (`config/social.php`). Las cuentas conectadas antes deben **reconectar** para conceder el permiso. |
| `403`, código `29` | «Apps with Trial access may not create Pins in production» | Restricción del acceso Trial. | Probar contra la API Sandbox y pedir el acceso Standard. |

## 2. API Sandbox

La API Sandbox (`https://api-sandbox.pinterest.com`) acepta los mismos tokens y endpoints que producción y sí deja crear pines con acceso Trial. La app la usa cuando `PINTEREST_API_HOST` apunta a ella (`config/social.php`, `pinterest.api_host`; por defecto `https://api.pinterest.com`).

- **Sus datos son aparte.** El sandbox empieza sin tableros, y los pines que se crean ahí no aparecen en el perfil real. Para la demo se creó por la API el tablero «Aipocalipsis (sandbox)».
- **Los tableros guardados en la app son los de producción.** Tras cambiar de host hay que reconectar la cuenta o pulsar **Actualizar tableros** en Conexiones, y elegir el tablero del sandbox al crear la publicación.
- **El sandbox no tiene analítica.** `user_account/analytics` y `pins/{id}/analytics` no están disponibles allí, así que el panel de Pinterest muestra las métricas como «no disponible» ([guía de LinkedIn y Pinterest](linkedin-pinterest.md)).

Pasar producción al sandbox (en el servidor, desde la raíz de la app):

1. Copia de seguridad del `.env` (p. ej. en `~/tmp/.env.antes-sandbox-pinterest`).
2. Añadir `PINTEREST_API_HOST=https://api-sandbox.pinterest.com` al `.env`.
3. `php8.5 artisan config:cache` y `php8.5 artisan queue:restart`.
4. Reconectar Pinterest desde Conexiones.

Volver a producción: quitar `PINTEREST_API_HOST` del `.env` (o restaurar la copia), repetir el paso 3 y reconectar.

## 3. Antes de enviar la solicitud

| # | Requisito | Estado |
|---|---|---|
| 1 | URI de redirección de producción | ✅ `https://social-scheduler.daycry.ovh/connections/pinterest/callback` (añadida el 2026-12-14) |
| 2 | Política de privacidad que cite Pinterest y no diga «uso personal» | ✅ Desplegada el 2026-12-14 |
| 3 | Cuenta conectada con `boards:write` y un tablero | ✅ `aipocalipsis_oficial`, reconectada; tablero «Aipocalipsis (sandbox)» en el sandbox |
| 4 | Vídeo de demostración (.mp4, < 2 GB) | Pendiente: se graba contra el sandbox (sección 5) |

## 4. Textos para el formulario

- **Nombre de la aplicación:** `Social Scheduler Aipocalipsis` (sin la palabra «Pinterest»).
- **Nombre de la empresa:** `Aipocalipsis`.
- **Sitio web:** `https://social-scheduler.daycry.ovh`
- **Política de privacidad:** `https://social-scheduler.daycry.ovh/privacy`
- **Casos de uso:** «Creación y programación de Pines» e «Informes».
- **Público:** «Creadores» y «Empresas».
- **Objetivo de la aplicación** (pegar):

> Social Scheduler is a web app for creators and small businesses to plan, schedule and publish their own content across social networks from one calendar. For Pinterest, a user connects their own Pinterest business account with OAuth (scopes boards:read, boards:write, pins:read, pins:write, user_accounts:read), chooses one of their boards, writes the pin title, description and destination link, attaches an image or video from their media library, and publishes the pin immediately or at a scheduled time. The app also shows the publishing status with a link to the created pin, and reads account and pin analytics (impressions, saves, outbound clicks) for the user's own dashboards and reports. Users only connect accounts they own or manage; we never access other people's accounts. Tokens are stored encrypted and users can disconnect at any time from the app or from their Pinterest settings.

## 5. Guion del vídeo (2–4 min, en inglés o con rótulos en inglés)

Pinterest pide ver **cómo se autentica el usuario** y **las funciones principales** que usará. Como Trial no crea pines en producción, se graba con la app apuntando al **sandbox** (sección 2) y con la cuenta reconectada:

1. Portada de Social Scheduler y su política de privacidad.
2. Marca → **Conexiones** → Pinterest → **Reconectar** → pantalla de autorización de Pinterest con los permisos → **Permitir** → vuelta a la app con la cuenta conectada.
3. **Actualizar tableros**, para que aparezca «Aipocalipsis (sandbox)».
4. **Crear publicación** → destino Pinterest → tablero del sandbox, título, descripción y enlace → imagen de Recursos → **Publicar ahora**.
5. Estado «Publicada» con el enlace al pin, y el pin abierto.
6. Panel de estadísticas de Pinterest de la marca.

Al terminar, se devuelve producción a la API real (sección 2) y se sube el vídeo al formulario.

## 6. Después

Pinterest responde por correo a la cuenta propietaria (`daycry9+aipocalipsis@gmail.com`). Con el acceso Standard la misma conexión publica en producción sin cambios en la app y con límites de uso mayores; si Pinterest pide reconectar, se hace desde Conexiones.
