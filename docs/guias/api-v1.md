# API v1: núcleo social y estudio

Una sola API REST bajo `/api/v1`, un solo contrato ([OpenAPI](../api/openapi.yaml)) y los mismos servicios que usan la web y el [MCP](../modulos/mcp.md). La autenticación es un `Bearer` con una API key (pantalla **API keys**); cada endpoint exige una *ability* y solo ve los datos del usuario de la key.

## Convenciones comunes

Los identificadores públicos de recursos son cadenas UUID v7. Recupera `id` en la respuesta y reutilízalo en rutas y campos como `brand_id`, `account_id`, `campaign_id` o las entradas de `media_ids`. Una ruta con un identificador entero responde 404. Un entero en un campo que exige UUID provoca un 422. Actualiza los clientes, los enlaces guardados y cualquier correspondencia de identificadores tras el corte.

- **La marca va siempre en la ruta**: `/brands/{brand}/…`. Nunca en la query ni en el cuerpo (`POST /brands/{brand}/posts`, `POST /brands/{brand}/series`). Una marca ajena responde 404, igual que una inexistente.
- **Paginación por cursor única** en los listados de posts, media, comentarios y diseños: `limit` (1-100) y `cursor` de entrada; `has_more` y `next_cursor` de salida. Pasa el `next_cursor` recibido como `cursor` hasta que `has_more` sea `false`. No existen `page`, `before_id` ni `total` en estos listados. El cursor es opaco y lleva la identidad del listado (recurso, marca y usuario): uno de otro listado da 422. Los diseños se ordenan por id, los más recientes primero.
- **YouTube solo se gestiona en la web**: la API no devuelve ni cambia nada suyo y los totales no lo cuentan. Una petición que lo incluye responde 403. `web_only_networks` avisa de que falta en las cuentas, las publicaciones, las series, los usos de un archivo, los informes y el resumen de estadísticas de la marca (sin `network`). [Detalle por caso](../modulos/mcp.md#redes-que-solo-se-gestionan-desde-la-web).
- **Errores JSON**: `{"message": "…"}` y, en validación (422), `errors` por campo. 401 sin key, 403 sin la ability (`Falta el permiso …`) o si la cuenta no tiene el correo verificado (`Verifica tu correo electrónico…`), 404 recurso ajeno o inexistente, 409 estado que no admite la operación (borrar o publicar un post ya publicado, cancelar uno que ya es borrador, borrar media en uso), 422 solo para errores de entrada, 429 con el mensaje en castellano y `Retry-After`. El MCP marca el conflicto con el prefijo `409:`.
- **Throttle**: tope conjunto de 120 peticiones por minuto y usuario; las acciones sensibles (borrar, cancelar, publicar, responder, informes, importar) tienen además un límite propio con su propio contador. Los valores están en `config/rate_limits.php`. «Publicar ahora» (también al crear o editar con `publish_now`), compartir diseños, crear enlaces y responder comentarios comparten su cupo por usuario entre la web, la API y MCP.

## Webhooks salientes

Los cuerpos de los webhooks incluyen UUID v7 en los campos de los recursos, como `brand_id`, `post_id` y `target_id`. El receptor debe leerlos como cadenas. El `id` del evento identifica la entrega lógica y sirve para deduplicar reintentos. Consulta los ejemplos y la verificación de firma en [Webhooks salientes](../api/webhooks.md).

## Endpoints

| Endpoint | Ability | Notas |
|---|---|---|
| `GET /brands`, `GET /brands/{brand}`, `GET /brands/{brand}/accounts` | `brands:read` | Marcas y cuentas conectadas con sus tipos de contenido; nunca tokens. |
| `GET /brands/{brand}/posts` | `posts:read` | Cursor; filtro `status`. |
| `POST /brands/{brand}/posts` | `posts:write` | Mismo contrato que el compositor y `create_post`. |
| `GET/PUT/PATCH/DELETE /posts/{post}` | `posts:read` / `posts:write` | Borrar solo si no está publicada ni en vuelo. |
| `POST /posts/{post}/cancel`, `POST /posts/{post}/publish` | `posts:write` | Cancelar la programación (vuelve a borrador) y publicar ya (202). |
| `GET /media`, `GET /media/{asset}` | `media:read` | Cursor; `status` (`listo` por defecto) y `kind` (`image`, `video`, `pdf`; sin él, solo lo publicable). |
| `GET /media/{asset}/download-link` | `media:read` | Emite un enlace de descarga temporal para un archivo propio listo. |
| `POST /brands/{brand}/resources/uploads` | `resources:upload` y `media:write` | Emite un ticket con enlaces temporales de subida. El archivo debe pesar exactamente lo declarado. Si faltan bytes en un PUT local, responde 422 y permite reenviar al mismo enlace. En R2/S3, completa la subida tras transferir el objeto. Termina con `attach` usando `resources:write`. |
| `POST /media`, `PUT /media/{asset}/upload`, `POST /media/{asset}/complete`, `POST /media/import-url`, `DELETE /media/{asset}` | `media:write` | Subida en dos pasos (con disco local el binario va a `upload.url`) o importación por URL pública, que con `brand_id` y `folder_id` guarda el archivo en los Recursos de la marca (requiere además `resources:write`). No devuelve URLs de sesión web; borrar responde `{id, deleted}`. |
| `DELETE /media/{asset}?brand_id={brand}` | `media:write` y `designs:write` | Borra desde Recursos de esa marca. Si el kit usa la imagen como logotipo o marca de agua, responde 409 con el motivo y conserva el fichero. |
| `GET /brands/{brand}/comments` | `inbox:read` | Cursor; filtros `network`, `status`, `label`, `assigned`, `unread`. El texto y el autor son de terceros (`untrusted`). |
| `POST /comments/{comment}/reply` | `inbox:write` | Publica en la red; irreversible. |
| `POST /brands/{brand}/reports`, `GET /reports/{report}` | `reports:write` / `reports:read` | Se encola (202) y se consulta; la descarga es una URL firmada que caduca. |
| `GET /brands/{brand}/best-times` | `stats:read` | `network` obligatorio, `days` 7-365. |
| `GET /brands/{brand}/competitors` | `stats:read` | `from`, `to`, `sort`, `network`, `top_posts`. |
| `GET/PUT /brands/{brand}/smart-link`, `GET …/smart-link/stats` | `smartlinks:read` / `smartlinks:write` | Un SmartLink por marca; el `PUT` crea (201) o reemplaza (200). Sin `published` nunca publica: uno nuevo queda sin publicar y uno existente conserva su estado. |
| `GET /brands/{brand}/sites`, `GET /sites/{site}`, `POST /sites/{site}/publish`, `POST /sites/{site}/unpublish` | `sites:read` / `sites:write` | Nunca devuelve URLs con token de acceso. |
| `GET /brands/{brand}/designs` y el resto del estudio | `designs:read` / `designs:write` | Ver la [guía del estudio](estudio-api-mcp.md). Cursor con 24 por defecto. |

## Ejemplo: recorrer los posts de una marca

```bash
cursor=""
while :; do
  page=$(curl --fail --get "$BASE/api/v1/brands/$BRAND_ID/posts" \
    -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
    --data-urlencode 'limit=50' --data-urlencode "cursor=$cursor")
  echo "$page" | jq -r '.posts[].id'
  [ "$(echo "$page" | jq -r '.has_more')" = true ] || break
  cursor=$(echo "$page" | jq -r '.next_cursor')
done
```

Las pruebas por endpoint (éxito, otro usuario, otra marca, ability ausente y validación) están en `tests/Feature/Api/`.
