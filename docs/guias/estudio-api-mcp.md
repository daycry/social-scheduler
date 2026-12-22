# Estudio nativo: API, MCP y render en servidor

Actualizado el 2026-12-04. El editor, la API y MCP comparten los servicios de diseños, recursos y exportaciones por marca. El editor mezcla las pistas de audio durante el preview. La exportación estática permite elegir un fotograma por página. La interfaz, la API y MCP también permiten exportar MP4 y GIF. Consulta la [QA integral local de T-07/T-11](../roadmap/2026-11-03-creative-social-suite/testing/t11/final-qa3/report.md).

Referencias: [OpenAPI](../api/openapi.yaml), [contrato completo del documento v1](../roadmap/2026-11-03-creative-social-suite/document-contract.md), [módulo MCP](../modulos/mcp.md), [despliegue general](../modulos/despliegue.md) y [desarrollo local](desarrollo-local.md).

## Identificadores públicos

La web, la API y MCP reciben y devuelven UUID v7 de los recursos del Estudio. Usa las cadenas devueltas por la aplicación para indicar la marca, el dise?o, la carpeta o el trabajo de exportaci?n. Dentro del documento, `asset_id`, `font_id` y `binding.dataset.id` tambi?n son cadenas UUID. Los `id` de páginas y capas se definen en el propio documento. Los n?meros de revisión siguen siendo enteros. Sustituye los UUID de muestra por los de tus recursos.

## Acceso y permisos

La API está en `/api/v1`; MCP en `/mcp`. Ambos aceptan una API key personal como `Authorization: Bearer <token>`. La API de Studio no usa la sesión web como alternativa. Crea una key desde la pantalla de API keys y selecciona las abilities necesarias; una key existente conserva sus permisos originales.

| Ability | Uso |
|---|---|
| `designs:read` | Consultar diseños, kits, recursos privados y exportaciones, y previsualizar diseños y exportaciones propias por MCP. |
| `designs:write` | Crear/editar/archivar/restaurar/duplicar diseños, editar kits, registrar recursos y solicitar render. |
| `stats:read` | Consultar métricas mediante la API o `get_stats`. |
| `brands:read` | Consultar marcas con `list_brands`. |
| `posts:write` | Crear una publicación con `create_post`. |
| `media:read` | Consultar archivos con `list_media` y descargar los que estén listos con `download_media`. |
| `media:write` | Subir, completar e importar archivos. |
| `resources:upload` | Pedir el ticket y completar subidas a Recursos junto con `media:write`. |
| `resources:write` | Organizar Recursos y añadir archivos listos a una marca. |
| `canva:read` | Estado de Canva de una marca, diseños de Canva y trabajos de importación (`manage_canva`, `GET /brands/{brand}/canva*`). Ver [Canva](../modulos/canva.md). |
| `canva:write` | Exportar un diseño de Canva a la biblioteca o enviar un recurso a Canva (`manage_canva`, `POST .../canva/exports` y `.../canva/uploads`). No compra ni publica nada. |
| `designs:ai` | Generar y editar imágenes con IA (`generate_studio_image`, `/brands/{brand}/ai*`). Consume la cuota del proveedor; `designs:write` no basta. Ver [IA del estudio](../modulos/estudio-ia.md). |

`designs:write` no concede automáticamente `designs:read`. Para un flujo completo de diseño y seguimiento selecciona ambas. El preset «Publicar» incluye las abilities de lectura, pero debes añadir `designs:write` si quieres crear diseños. Todos los recursos se comprueban contra el usuario de la key y la marca correspondiente.

Los ejemplos siguientes usan Bash, `curl` y, cuando se indica, `jq`. En PowerShell utiliza `curl.exe` y adapta las variables. Los IDs y el dominio son ilustrativos; emplea los que devuelva tu instalación.

```bash
BASE='https://tu-instalacion.example'
TOKEN='TU_API_KEY'
BRAND_ID=01938900-0000-7000-8000-000000000012
```

## Audio en el editor

En Recursos, pulsa «Subir recursos» y selecciona un MP3, WAV, M4A/AAC u Ogg compatible. El límite público es100MiB y una hora; FFprobe valida contenido, duración y códec en el servidor. Si el motor no está disponible, la interfaz conserva el ticket y ofrece «Reintentar validación del audio».

Pulsa «Añadir» en el recurso listo para crear una pista global. La línea de tiempo permite mover su inicio, cambiar duración, recortar origen, ajustar velocidad/volumen, repetir, silenciar y aplicar fundidos. El cabezal sirve para dividirla; deshacer/rehacer y guardar/reabrir conservan sus valores. Varias pistas se mezclan con el vídeo durante play/pausa/seek. Las pistas globales siguen el reloj completo del diseño, sin reiniciarse al cambiar de página.

El preview no modifica la revisión guardada. La interfaz, API y MCP pueden solicitar MP4/GIF con la mezcla guardada. El diálogo audiovisual permite seleccionar y ordenar páginas, consultar trabajos y cancelar o reintentar.

## Fotogramas en exportaciones estáticas

En un diseño con línea de tiempo, Exportar muestra «Fotograma de … (s)» para cada página elegida. Al abrirlo, las páginas donde está el cabezal parten de ese instante local; las demás parten de0. Puedes cambiar cada segundo antes de descargar, guardar en Recursos o crear el borrador asociado. PNG, JPG, WebP, SVG y PDF respetan las ventanas y la fase del vídeo en ese instante, conservando el documento editable.

API y MCP `export_design` aceptan `frame_times`, una lista opcional de objetos `{page_id,time}`. Cada ID debe estar seleccionado y aparecer una sola vez; el tiempo es un número finito desde0 y menor que la duración de su página. Una página omitida utiliza0. La selección queda en `options.frame_times` de la exportación. Los documentos antiguos v1 conservan el póster previo; activa Línea de tiempo para elegir instantes temporales desde la interfaz. Una lista no vacía con documento v1 produce422.

```json
{
  "revision": 3,
  "format": "png",
  "pages": ["page_1", "page_2"],
  "frame_times": [
    {"page_id": "page_1", "time": 1.5},
    {"page_id": "page_2", "time": 0.25}
  ]
}
```

Estos son fotogramas locales de páginas. Las transiciones entre páginas y la mezcla de sonido corresponden a MP4 del proyecto completo; GIF conserva solo imagen.

## API: rutas y respuestas

El editor sube el audio local desde Recursos. Los clientes de la API solicitan el ticket de la marca en `design-audio` y los clientes MCP con `manage_studio_audio`. El ticket devuelve el modo de transferencia y `complete_url`. Transfiere el archivo por PUT binario local o por URLs de almacenamiento prefirmadas. Las URLs externas no reciben la sesión, el token Bearer ni el CSRF de la aplicación. Tras completar la transferencia, un 503 de validación permite repetir `complete` conservando el ticket y las partes confirmadas. El recurso solo aparece listo tras comprobar tamaño, contenido y duración. El catálogo social excluye el audio como adjunto aislado.

### Importar audio y fuentes por URL en MCP

Usa `import_url` cuando tengas una URL pública directa al archivo. Es la vía recomendada frente a copiar base64. El servidor descarga y valida los bytes sin que pasen por el modelo. Ambas herramientas requieren `designs:write` y una marca propia, indicada por `brand_id` o por nombre en `brand`.

| Herramienta | Argumentos y resultado | Formatos y límites |
|---|---|---|
| `manage_studio_audio` | `action: "import_url"`, `url` y `name` opcional. Si omites `name`, se usa el nombre de la URL. Devuelve `asset.id`, `asset.duration` en segundos y `asset.audio_codec` del audio listo. | MP3, WAV (PCM), M4A (AAC), AAC u Ogg (Opus/Vorbis). Hasta 100 MiB y 3600 s, o el límite inferior configurado. Frecuencia de 8 a 192 kHz y de 1 a 8 canales. |
| `manage_studio_font` | `action: "import_url"`, `url`, `family` y `weight` opcionales. Si los omites, se usa el sondeo. Devuelve `font.id` para usarlo como `font_id`, junto con `font.family` y `font.weight`. | TTF, OTF, WOFF o WOFF2. Hasta 8 MiB de entrada y 32 MiB de datos descomprimidos. Se guarda como WOFF2. Los pesos explícitos son enteros de 100 a 900. |

```text
manage_studio_audio({"action":"import_url","brand_id":"01938900-0000-7000-8000-000000000012","url":"https://cdn.example.com/pista.mp3","name":"Pista de marca"})
manage_studio_font({"action":"import_url","brand_id":"01938900-0000-7000-8000-000000000012","url":"https://cdn.jsdelivr.net/npm/@fontsource/space-grotesk/files/space-grotesk-latin-400-normal.woff2"})
```

El sondeo toma la familia tipográfica del `nameID 16` y el peso de `OS/2.usWeightClass`. Si falta `nameID 16`, usa `nameID 1` y retira los sufijos de peso o estilo confirmados por los metadatos de la fuente. `family` y `weight` permiten indicar valores explícitos en `import_url`.

La URL admite hasta 2048 bytes y debe usar HTTP o HTTPS, en puerto 80 o 443, sin usuario ni contraseña. El servidor valida todos los destinos de la cadena y admite hasta cinco redirecciones. Si la URL se rechaza o el servidor responde con un error HTTP, comprueba que el enlace apunta al archivo y que se puede descargar desde Internet. Si la descarga se corta o agota su tiempo, usa una URL directa de un servidor que entregue el archivo completo. Si se rechazan el tamaño, la duración, el códec o la estructura de la fuente, convierte o sustituye el archivo antes de volver a importarlo. Si el motor de validación está temporalmente indisponible, vuelve a intentar la importación.

Las respuestas de crear/leer/actualizar un diseño son el objeto de diseño en el nivel superior: `.id`, `.document`, `.revision`. El listado devuelve `.designs` y el contrato de cursor común (`.has_more`, `.next_cursor`; ver la [guía de la API v1](api-v1.md)). Los listados de recursos y exportaciones usan `.assets` y `.exports` respectivamente.

| Método y ruta, después de `/api/v1` | Permiso | Resultado |
|---|---|---|
| `GET /brands/{brand}/designs` | `designs:read` | Resúmenes, sin cargar documentos completos; 24 por página. |
| `POST /brands/{brand}/designs` | `designs:write` | `201`, diseño con revisión 1. |
| `GET /designs/{design}` | `designs:read` | Documento, kit, recursos y exportaciones. |
| `PATCH /designs/{design}` | `designs:write` | Nueva revisión; `409` si la esperada quedó obsoleta. |
| `DELETE /designs/{design}` | `designs:write` | Archivado lógico; conserva revisiones y exportaciones. |
| `POST /designs/{design}/duplicate` | `designs:write` | `201`, copia con historial independiente. |
| `POST /designs/{design}/template` | `designs:write` | `201`, `{design}` de una copia como plantilla, con revisión de origen obligatoria. |
| `DELETE /designs/{design}/template` | `designs:write` | `200`, `{design}`. La plantilla vuelve a ser un diseño, sin crear revisión; repetirlo no hace nada. |
| `POST /designs/{design}/instantiate` | `designs:write` | `201`, `{design}` independiente, sustituyendo campos de una plantilla. |
| `POST /designs/{design}/resize` | `designs:write` | `200`, `{design}` con nueva revisión y tamaño adaptado. |
| `POST /designs/{design}/variants` | `designs:write` | `201`, `{designs}` independientes, hasta doce en una transacción. |
| `POST /designs/{design}/apply-kit` | `designs:write` | `200`, `{design}` con los estilos del kit actual. |
| `POST /designs/{design}/restore` | `designs:write` | Restaura un diseño archivado. |
| `DELETE /designs/{design}/permanent` | `designs:write` | `{deleted:true}`. Elimina para siempre un diseño de la papelera; `409` si no está en ella. |
| `GET /brands/{brand}/brand-kit` | `designs:read` | Kit de esa marca. |
| `PUT /brands/{brand}/brand-kit` | `designs:write` | Actualización parcial de los campos del kit. |
| `GET /brands/{brand}/design-folders` | `designs:read` | Carpetas de esa marca. |
| `POST /brands/{brand}/design-folders` | `designs:write` | `201`, crea carpeta con `name`. |
| `DELETE /design-folders/{folder}` | `designs:write` | Elimina la carpeta y conserva sus diseños. |
| `GET /brands/{brand}/design-assets` | `designs:read` | Página de imágenes, vídeos y audio de la marca. Acepta carpeta, búsqueda, tipo y cursor. |
| `POST /brands/{brand}/design-assets` | `designs:write` | Registra `media_id` propio listo de imagen, vídeo o audio validado. |
| `GET /brands/{brand}/design-assets/{media}/file` | `designs:read` | Bytes privados; admite un rango HTTP simple y `If-None-Match` (`304` si no ha cambiado). |
| `POST /brands/{brand}/design-audio` | `designs:write` | `201 {asset,upload,complete_url}`, ticket binario local o S3/R2 single/multipart. |
| `GET /brands/{brand}/design-audio` | `designs:read` | `{assets,pagination}`, audio listo de esa marca, búsqueda `query`, `page`, `per_page` (20, máximo100). |
| `GET /brands/{brand}/design-audio/{media}` | `designs:read` | `{asset}` con estado pendiente, listo o inválido. |
| `PUT /brands/{brand}/design-audio/{media}/upload` | `designs:write` | Bytes locales del archivo; valida tamaño y contenido. No sobrescribe un audio listo. |
| `POST /brands/{brand}/design-audio/{media}/complete` | `designs:write` | Finaliza single/multipart y sondeo; idempotente cuando está listo. |
| `GET /brands/{brand}/design-fonts` | `designs:read` | `{fonts,pagination}`, búsqueda `query`, `archived`, `page`, `per_page` (20, máximo 100). |
| `POST /brands/{brand}/design-fonts` | `designs:write` | `201 {font}`; multipart `file`, nombre opcional. |
| `GET /brands/{brand}/design-fonts/{font}` | `designs:read` | Metadata privada `{font}`. |
| `GET /brands/{brand}/design-fonts/{font}/file` | `designs:read` | WOFF2 privado, nunca URL pública; admite `If-None-Match`. |
| `POST /brands/{brand}/design-fonts/{font}/archive` o `/restore` | `designs:write` | Ocultar/restaurar en el selector, manteniendo bytes y referencias. |
| `DELETE /brands/{brand}/design-fonts/{font}` | `designs:write` | Borrado físico; `409` si un diseño, revisión o kit sigue usando la fuente. |
| `POST /brands/{brand}/image-jobs` | `designs:write` | `202 {job}` con `media_id` propio y `operation: remove_background`. |
| `GET /brands/{brand}/image-jobs/{job}` | `designs:read` | `{job}` con estado real y `output_asset` cuando termina. |
| `GET /designs/{design}/exports` | `designs:read` | Historial de exportaciones, `page` y `per_page` (50 por defecto, máximo 100). |
| `POST /designs/{design}/exports` | `designs:write` | `202`, trabajo de render con su estado real. |
| `GET /brands/{brand}/studio/bulk` | `designs:read` | `{runs,has_more,next_cursor,total}`, lotes de la marca, 20 por página. |
| `POST /studio/designs/{design}/bulk/preview` | `designs:read` (+ `brands:read` con `publication`) | Huecos del diseño, mapeo propuesto y problemas y avisos por fila. No crea nada. |
| `POST /studio/designs/{design}/bulk` | `designs:write` (+ `posts:write` con borradores) | `201 {run}`; `200` con el mismo lote si se repite `request_key`. |
| `GET /studio/bulk/{run}` | `designs:read` | `{run}` con el estado de cada fila. |
| `POST /studio/bulk/{run}/cancel` | `designs:write` | `{run}`; detiene lo que falta y conserva lo creado. |
| `POST /studio/bulk/{run}/retry` | `designs:write` (+ `posts:write` con borradores) | `{run}`; reintenta las filas indicadas o todas las que no terminaron. |
| `GET /design-exports/{export}` | `designs:read` | Estado, progreso y descarga temporal si está lista. |
| `POST /design-exports/{export}/cancel` | `designs:write` | Cancelación audiovisual idempotente; 409 ready/failed, 422 estático, 503 si queda pendiente la señal nativa. |
| `POST /design-exports/{export}/retry` | `designs:write` | 202 desde failed/cancelled; conserva ID, revisión y opciones, generación nueva. |
| `POST /design-exports/{export}/post` | `designs:write` + `posts:write` | 201, borrador de la marca con medios ready; solo text/targets, nunca programa. |
| `GET /brands/{brand}/analytics` | `stats:read` | Métricas del mismo servicio que el dashboard. |

El listado de diseños acepta `query` —búsqueda literal, también para `%` y `_`—, `folder_id`, `templates`, `archived`, `limit` (1-100, 24 por defecto) y `cursor`. `archived=true` lista únicamente archivados. Los booleanos de query admiten `true`/`false` y `1`/`0`.

```bash
curl --fail --get "$BASE/api/v1/brands/$BRAND_ID/designs" \
  -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  --data-urlencode 'query=Campaña' --data-urlencode 'templates=false' \
  --data-urlencode 'archived=false' --data-urlencode 'limit=24'
```

## Documento tipado y creación

El documento nativo admite `schema_version: 1` para composición y `schema_version: 2` para composición con línea de tiempo. En v2 incluye `timeline` con `fps` y `audio_tracks`, que puede ser una lista vacía. Al guardar conserva la versión, las transiciones y los datos temporales de cada capa. Consulta el [contrato temporal](../roadmap/2026-11-03-creative-social-suite/t11-contract.md).

Los elementos tienen `id`, `type`, `x`, `y`, `width` y `height`. Los tipos disponibles son `text`, `rect`, `ellipse`, `triangle`, `line`, `path`, `image`, `video`, `group`, `chart`, `table` y `connector`. Un grupo contiene `elements`. Las imágenes y vídeos referencian un `asset_id` registrado en la misma marca.

```bash
cat > design-request.json <<'JSON'
{
  "name": "Campaña de primavera",
  "is_template": false,
  "folder_id": null,
  "document": {
    "schema_version": 1,
    "width": 1080,
    "height": 1080,
    "pages": [{
      "id": "page_1",
      "name": "Portada",
      "background": "#ffffff",
      "duration": 5,
      "elements": [{
        "id": "title",
        "type": "text",
        "x": 80,
        "y": 100,
        "width": 920,
        "height": 140,
        "text": "Hola, marca",
        "fontFamily": "Arial",
        "fontSize": 64,
        "fontWeight": 700,
        "fill": "#111827",
        "stroke": ""
      }]
    }]
  }
}
JSON

curl --fail "$BASE/api/v1/brands/$BRAND_ID/designs" \
  -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  -H 'Content-Type: application/json' --data-binary @design-request.json \
  --output design.json
DESIGN_ID=$(jq -r '.id' design.json)
```

Reglas principales del documento:

- JSON hasta 2 MiB, entre 1 y 100 páginas; dimensiones enteras de diseño entre 40 y 8000 px.
- Hasta 500 elementos por página contando descendientes; profundidad máxima 8. IDs únicos en todo el documento, 1–64 caracteres ASCII alfanuméricos, `-` o `_`.
- Coordenadas finitas entre −32000 y 32000 en la página y entre −32000 y 48500 dentro de grupos. Dimensiones de elemento entre 0 y 32000, escalas positivas entre 0.01 y 100, rotación entre −360 y 360, `skewX`/`skewY` entre −89 y 89 y opacidad entre 0 y 1.
- Texto plano hasta 10000 caracteres por elemento. La cadena vacía y los espacios iniciales/finales del texto se conservan. `stroke: ""` expresa ausencia de trazo; no lo sustituyas por `null`.
- Relleno/fondo hexadecimal, gradiente lineal (`{type: "linear", angle, stops}`) o radial (`{type: "radial", cx, cy, r, stops}`: centro de 0 a 1 respecto a la caja del elemento o de la página y radio de 0.01 a 2 respecto a su lado mayor), con 2–12 paradas ordenadas. Ejemplo de fondo oscuro con resplandor central: `{"type": "radial", "cx": 0.5, "cy": 0.5, "r": 0.6, "stops": [{"offset": 0, "color": "#00c9a755"}, {"offset": 1, "color": "#04060f"}]}`.
- `shadow` es una sombra `{color, blur, offsetX, offsetY}` o una lista de 1 a 4 sombras apiladas; la primera queda encima. El color admite `#rrggbbaa` para la transparencia. Un resplandor neón son dos sombras sin desplazamiento: `[{"color": "#00ff88cc", "blur": 24}, {"color": "#00ff8866", "blur": 80}]`. Las esquinas redondeadas de `rect` van en `radius` (no `rx`, `cornerRadius` ni `borderRadius`).
- Las rutas vectoriales contienen comandos numéricos `M`, `L`, `C`, `Q`, `Z`, sin XML/SVG libre.
- No se admiten `src`, URLs arbitrarias, callbacks o propiedades de clases del motor. Las opciones y límites completos están en el [contrato v1](../roadmap/2026-11-03-creative-social-suite/document-contract.md).

En un degradado lineal, `angle` se mide en grados matemáticos sobre el lienzo. De la primera parada a la última, 0° va de izquierda a derecha, 90° de arriba abajo, 180° de derecha a izquierda y 270° de abajo arriba. En CSS, `180deg` va de arriba abajo.

### Grupos, máscaras y perspectiva

En un `group`, el `x` y el `y` de cada hijo se miden desde la esquina superior izquierda de la caja de su grupo inmediato. Desde el centro local de Fabric, esa esquina está a `-(width + strokeWidth) / 2` en X y a `-(height + strokeWidth) / 2` en Y. El grosor añade medio `strokeWidth` por lado al calcular el origen y el grupo no pinta borde. Se recomienda `strokeWidth: 0` en grupos.

En este ejemplo de 200 × 120, con `strokeWidth: 4`, la esquina local queda en `(-102, -62)` respecto al centro. El hijo en `(0, 0)` empieza en `(80, 40)` en el lienzo porque el grupo no tiene rotación, escala ni sesgo. Cada grupo anidado aplica la misma regla en su propio plano y la transformación del grupo se aplica al conjunto.

```json
{
  "id": "grupo",
  "type": "group",
  "x": 80,
  "y": 40,
  "width": 200,
  "height": 120,
  "strokeWidth": 4,
  "elements": [
    { "id": "capa", "type": "rect", "x": 0, "y": 0, "width": 100, "height": 60, "fill": "#7c3aed" }
  ]
}
```

La migración conserva la posición visual de los grupos de diseños y plantillas guardadas. Reescribe las revisiones históricas y registra una revisión nueva para cada documento actual modificado. Un guardado con la revisión anterior devuelve `409`. Vuelve a leer el documento con `get_design` antes de editar sus coordenadas.

`mask` es opcional en `image`, `video`, `rect`, `ellipse`, `triangle` y `path`. Elige una de estas formas.

| Tipo | Ejemplo | Parámetros |
|---|---|---|
| Elipse | `{"type":"ellipse"}` | Usa el ancho y alto del elemento |
| Rectángulo redondeado | `{"type":"rounded_rect","radius":24}` | Radio de 0 a 16000, ajustado a la mitad del largo del lado menor |
| Trazado | `{"type":"path","d":"M0 0 H200 L0 120 Z"}` | Datos de un trazado SVG en píxeles locales de la caja |
| Estrella | `{"type":"star","points":5,"innerRadius":0.5}` | Puntas enteras de 3 a 12 y radio interior relativo de 0.2 a 0.9 |
| Polígono | `{"type":"polygon","sides":6}` | Lados enteros de 3 a 12 |
| Corazón | `{"type":"heart"}` | Se adapta a la caja del elemento |

El origen de `mask.d` es la esquina superior izquierda del elemento. La caja va de `0` a `width` en X y de `0` a `height` en Y, antes de escalar o rotar la capa. Envía hasta 20 000 caracteres de datos `d`, con comandos `M L H V C S Q T A Z` en mayúsculas o minúsculas. Empieza por `M` o `m`. Cada operando debe estar entre −32000 y 32000, los radios de arco entre 0 y 32000 y los indicadores de arco deben ser `0` o `1`. Usa `mask: null` para quitar el recorte.

En una imagen, texto o rectángulo, `"perspective": {"rotateX": 18, "rotateY": -30}` inclina la capa alrededor de su centro. Envía ambos ángulos en grados de −60 a 60. La proyección aplica X y luego Y, con una distancia focal de dos veces la diagonal. El cuadrilátero se ajusta dentro de la caja original antes de aplicar la escala, rotación y sesgo habituales. Con `perspective: null` o ambos ángulos a cero, la capa se ve plana. Los SVG exportados incorporan los píxeles de las capas en perspectiva y conservan la representación habitual del resto.

Los motores de exportación estática y AV limitan cada caché de Fabric a 9 437 184 píxeles y 4096 píxeles por lado. Una capa a sangre de 1080 × 1920 se proyecta a resolución completa a escala 1 y a escala 2 (2160 × 3840), incluido el margen de suavizado de Fabric. Fabric reduce la caché cuando se superan esos límites.

### Tipografías

`fontFamily` y las fuentes del kit contienen nombres de familias. Para registrar una familia privada con varios pesos, importa cada archivo con `manage_studio_font` y consulta `list` para obtener su `id`, `family` y `weight` numérico. `fontWeight` es un entero de 100 a 900 en pasos de 100 y por defecto vale 400. Para usar dos pesos de Atlas, envía `fontFamily: "Atlas", fontWeight: 300` en un texto y `fontFamily: "Atlas", fontWeight: 800` en el otro.

Estas familias están disponibles en todas las marcas sin subir archivos. La tabla muestra los pesos nativos que se pueden solicitar en el documento.

| Categoría | Familias y pesos |
|---|---|
| Sans | Inter 100–900, DM Sans 100–900 |
| Display | Space Grotesk 300–700, Montserrat 100–900, Unbounded 200–900 |
| Condensadas | Anton 400, Bebas Neue 400 |
| Serif | Fraunces 100–900, DM Serif Display 400, Playfair Display 400–900, Lora 400–700 |
| Manuscrita | Caveat 400–700 |
| Mono | JetBrains Mono 100–800 |
| Reserva del sistema | Arial |

El archivo de DM Sans llega a 1000 y el documento admite hasta 900. Anton, Bebas Neue, Space Grotesk, Unbounded y Caveat tienen una sola variante de estilo. Chromium puede sintetizar su cursiva. Para pesos fuera del rango variable se utiliza el extremo más cercano. Las caras estáticas permiten negrita sintética cuando se solicita un peso superior al nativo.

Un `font_id` explícito fija el archivo privado, incluso si está archivado. Sin `font_id`, se resuelve `fontFamily` y `fontWeight` en este orden.

1. Cara privada activa de la marca con el peso exacto.
2. Cara de la biblioteca cuyo peso estático coincide o cuyo rango variable incluye el peso solicitado.
3. Cara privada activa de peso más cercano. A igual distancia se elige el peso más alto.

Entre archivos privados del mismo peso se prefiere el estilo solicitado y luego el primer UUID en orden lexicográfico. Chromium puede sintetizar negrita al dibujar un peso mayor que el del archivo privado. Si no hay cara privada, se usa la biblioteca cuando contiene esa familia y, en último término, las fuentes del sistema. El editor, las exportaciones estáticas y AV, las miniaturas y `preview_design` comparten la regla con el registro de usos. Por ejemplo, con una cara privada Inter 700, Inter 400 usa el WOFF2 variable de la biblioteca.

Los diseños y las revisiones anteriores migran de Georgia y Times New Roman a Lora y de Verdana y Trebuchet MS a Inter. Al revertir la migración, Lora e Inter pasan a Georgia y Verdana respectivamente. El origen anterior de cada familia se pierde.

## Actualización y conflictos de revisión

Un `PATCH` requiere `name`, el documento completo y la `revision` que leyó el cliente. Cada guardado correcto incrementa esa revisión y guarda un snapshot. Conserva las propiedades que no estés editando.

```bash
curl --fail "$BASE/api/v1/designs/$DESIGN_ID" \
  -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  --output design.json

jq '{name,document,revision,is_template}
    | .document.pages[0].elements[0].text = "Nueva campaña"' \
  design.json > design-update.json

curl --fail -X PATCH "$BASE/api/v1/designs/$DESIGN_ID" \
  -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  -H 'Content-Type: application/json' --data-binary @design-update.json \
  --output design.json
```

Si otra sesión ya guardó, devuelve HTTP `409` y conserva la versión del servidor. Vuelve a leer el diseño, compara y resuelve los cambios antes de reenviar; cambiar solamente el número de revisión podría sobrescribir trabajo ajeno. En MCP el resultado tiene `isError: true` y un mensaje que identifica el conflicto `409`.

Duplicar crea una revisión 1 independiente. La copia y el archivado se pueden invocar así:

```bash
curl --fail -X POST "$BASE/api/v1/designs/$DESIGN_ID/duplicate" \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  --data '{"name":"Variante de campaña"}'
curl --fail -X DELETE "$BASE/api/v1/designs/$DESIGN_ID" \
  -H "Authorization: Bearer $TOKEN"
curl --fail -X POST "$BASE/api/v1/designs/$DESIGN_ID/restore" \
  -H "Authorization: Bearer $TOKEN"
```

`DELETE /api/v1/designs/{id}/permanent` elimina para siempre un diseño propio que ya está en la papelera, con sus revisiones, comentarios, enlaces, accesos (también los de las copias que hicieron sus invitados), miniatura y descargas. Las exportaciones en curso se cancelan. Los archivos de Recursos, las publicaciones y los lotes se conservan. No se puede deshacer. En MCP es `manage_design` con `action: "delete_forever"` y `confirm: true`, que se envía solo tras la confirmación de una persona; sin él no se borra nada.

Las carpetas están aisladas por marca y usuario. Crear una devuelve `{"folder":{...}}`; el listado devuelve `{"folders":[...]}`. Asigna su ID mediante `folder_id` al crear un diseño; actualizar un diseño ignora `folder_id` (guardar nunca cambia la carpeta) y para cambiarla se usa `PATCH /api/v1/designs/{id}/folder` con `folder_id` (o `null` para «Sin carpeta»). `PATCH /api/v1/design-folders/{id}` renombra. Eliminar una carpeta pasa sus diseños, activos y archivados, a «Sin carpeta» (la respuesta trae `designs_moved`), sin borrar documentos, revisiones o exportaciones; los números de revisión se conservan.

## Plantillas y automatización por marca

El detalle añade `template_fields`, una lista de los campos `{{nombre}}` presentes en textos y celdas de tabla, incluidos los de grupos. Un nombre de campo empieza por letra o guion bajo, admite tildes, eñes y cifras, no lleva espacios interiores y tiene hasta 64 caracteres; `{{ nombre }}` equivale a `{{nombre}}`. Los nombres se devuelven y se comparan en Unicode NFC. `unrecognized_fields` enumera las llaves dobles que no forman un campo válido y que se quedarían tal cual. Guardar una plantilla requiere `revision` y admite `name`; la fuente se conserva. La instancia requiere la revisión de la plantilla y todos y solo sus campos, con valores de texto literales. `apply_brand_kit: true` solicita aplicar los estilos actuales de la marca; no instala fuentes. El nuevo diseño tiene IDs y revisiones independientes.

```json
{"revision":3,"name":"Saludo de noviembre","fields":{"nombre":"Aipocalipsis"},"apply_brand_kit":true}
```

Envía ese cuerpo a `POST /api/v1/designs/{template}/instantiate`. Los envoltorios `{design}`/`{designs}` de estas nuevas operaciones son distintos de las respuestas sin envolver de los endpoints CRUD existentes. Una plantilla se edita o archiva con los endpoints CRUD habituales. Filtra `templates=true` para obtener la biblioteca paginada.

Para redimensionar, envía `revision`, `width`, `height` y `mode` (`canvas`, `contain` o `cover`). Para variantes, envía `revision` y `variants: [{name,width,height,mode}]`; añade `fields` si la fuente contiene campos y `apply_brand_kit` si corresponde. Se permiten hasta doce variantes, con un máximo acumulado de 8 MiB de documentos y 20000 elementos. Si falla una variante no se crea ninguna.

MCP reutiliza `manage_design` con acciones `template`, `untemplate`, `instantiate`, `resize`, `variants` y `apply-kit`, además de las anteriores. El resto de argumentos son los del servicio compartido, junto a `design_id`; se requiere `designs:write`. El catálogo del servidor incluye fuentes, imagen, audio, subtítulos y datasets. Sigue el cursor nextCursor de tools/list hasta la última página. El [contrato de automatización](../roadmap/2026-11-03-creative-social-suite/t09-automation.md) detalla estilos, copias, modos y conflictos.

Al restaurar desde el historial un documento anterior a un cambio de kit, `PATCH /designs/{design}` y MCP `update_design` admiten `kit_revision`: número de una revisión guardada del mismo diseño. El servidor recupera de ella la referencia del kit; no acepta referencias de otro diseño o usuario. El editor conserva ese dato en undo/redo, guardado y recuperación para que las aplicaciones posteriores del kit reconozcan los estilos restaurados. Sin ese argumento, una actualización conserva la referencia actual.

La migración adicional `2026_11_04_080000_add_kit_reference_to_studio_designs.php` conserva la referencia del kit en diseños y revisiones. Debe aplicarse junto con el despliegue antes de servir este código. En esta sesión no se pudo aplicar al MySQL local porque no estaba escuchando en loopback; las pruebas utilizan bases desechables con la migración real. El VPS sigue sin modificarse.

```bash
curl --fail "$BASE/api/v1/brands/$BRAND_ID/design-folders" \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  --data '{"name":"Lanzamientos"}' --output folder.json
FOLDER_ID=$(jq -r '.folder.id' folder.json)
curl --fail "$BASE/api/v1/brands/$BRAND_ID/design-folders" \
  -H "Authorization: Bearer $TOKEN"
curl --fail -X DELETE "$BASE/api/v1/design-folders/$FOLDER_ID" \
  -H "Authorization: Bearer $TOKEN"
```

## Registrar recursos y consultar el kit

Los archivos de las exportaciones nuevas quedan en **Recursos › Sin clasificar** hasta que el propietario los vincula a la marca con **Guardar en Recursos**. Los vínculos de exportaciones anteriores se conservan.

El editor, la API de diseños y `get_design` entregan los archivos utilizados en las páginas y pistas del documento. Si uno perdió el vínculo o dejó de estar listo, la entrada conserva su UUID y devuelve `unavailable: true`. El resto del documento sigue disponible.

Para explorar la marca, usa `manage_resources(action=list_folders)` y `list_media` con `brand_id`, `scope=studio` y el `folder_id` elegido. En los selectores, una búsqueda por nombre o un filtro de tipo, fecha, tamaño, origen o uso abarca toda la marca. El propietario recibe la carpeta de cada resultado. La primera consulta omite `cursor`. Envía `next_cursor` en la siguiente llamada conservando los filtros. Un editor compartido puede pedir `get_design(design_id, view=resources, limit=50)` o `GET /designs/{design}/shared/resources` con su clave `designs:read`. Ambas entradas devuelven `media` con `file_url` por diseño y `next_cursor`. Solo el propietario recibe `folders` en la primera página. El editor invitado consulta los archivos de toda la marca y la consulta ignora `folder_id`, `unused` y `origin`. Lectores y comentaristas reciben los archivos utilizados al abrir el documento. En REST, `GET /brands/{brand}/design-assets` devuelve `assets`, `has_more` y `next_cursor`.

Una exportación lista conserva sus `media_ids`. Para guardarlos en Recursos, llama a `attach_design_asset` por UUID o a `POST /brands/{brand}/design-assets` con `media_id`. Repetir la acción conserva un solo vínculo. Para quitar hasta 50 vínculos, usa `manage_resources(action=batch, operation=unlink, media_ids=[…])` o `POST /brands/{brand}/resources/batch`. Un diseño vigente que use el recurso bloquea la retirada. Revisa el motivo de cada resultado. Reconecta el cliente MCP para actualizar el contrato.

### Subir o descargar un archivo con MCP o REST

1. Llama a `manage_resources` con `action=upload`, `brand_id`, `name`, `mime`, `size` en bytes y, si procede, `folder_id`. En REST, usa `POST /api/v1/brands/{brand}/resources/uploads`. Ambos requieren `resources:upload` y `media:write`.
2. En modo `local` o `single`, envía el binario con `upload.method`, `upload.url` y `upload.headers`. En modo `multipart`, envía un PUT por URL de `upload.parts`, corta el archivo según `upload.part_size` y guarda el ETag de cada parte. Envía los bytes sin sesión ni Bearer. Usa los enlaces antes de `upload.expires_at` (`MEDIA_UPLOAD_URL_TTL`, 120 minutos por defecto).
3. Envía exactamente el tamaño declarado. Si el PUT local recibe menos bytes, responde 422 y puedes reenviar el archivo completo al mismo enlace. Hay un límite de seis intentos por minuto y archivo, además del límite por IP. En R2/S3, llama a `manage_resources` con `action=complete` y `media_id`, o envía un POST autenticado a `complete_url`. En modo `multipart`, incluye `parts` con `number` y `etag`. En modo `single`, si el archivo aún no llegó, el cierre responde 409 y admite reintento. Un objeto recibido con menos bytes de los declarados queda inválido. El cierre MCP exige los mismos permisos que el ticket.
4. Usa el objeto `attach` del ticket en `manage_resources` con la marca, o en `POST /api/v1/brands/{brand}/resources/actions`. Necesitas `resources:write`.

Para descargar, llama a `download_media` con `media_id` o a `GET /api/v1/media/{asset}/download-link`. Necesitas `media:read` y un archivo propio listo. Ambos devuelven `id`, `name`, `mime`, `size`, `url` y `expires_at`. Haz un GET a `url` sin sesión ni Bearer. Si no puedes hacer peticiones HTTP, dale el enlace de descarga a la persona. Puedes pedir otro enlace al caducar (`MEDIA_DOWNLOAD_LINK_MINUTES`, 10 minutos por defecto).

Cualquiera que tenga uno de estos enlaces puede usarlo mientras esté vigente. Trátalo como una credencial. Si el enlace local caduca o se altera, la aplicación responde 403 y pide solicitar otro. La aplicación comprueba de nuevo que la cuenta existe y tiene el correo verificado al usar un enlace local. Las URLs directas ya emitidas de R2/S3 tienen la vigencia que comprueba el proveedor.

Para usar un archivo en el Estudio, puedes subirlo desde Recursos o importarlo mediante MCP. Espera a que su estado sea `listo`. Registrar un recurso en una marca no transfiere su propiedad; un ID ajeno o pendiente no es utilizable. Para este ejemplo, `MEDIA_ID` debe ser el ID real de una imagen propia lista.

```bash
MEDIA_ID=01938900-0000-7000-8000-000000000701
curl --fail "$BASE/api/v1/brands/$BRAND_ID/design-assets" \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  --data "{\"media_id\":\"$MEDIA_ID\"}" --output attached-asset.json

FILE_URL=$(jq -r '.asset.file_url' attached-asset.json)
curl --fail "$BASE$FILE_URL" -H "Authorization: Bearer $TOKEN" \
  --output recurso-privado.bin
```

`file_url` es una ruta relativa de API que necesita Bearer con `designs:read`. `preview_url` corresponde a la sesión web del editor. El proxy transmite bytes desde el almacenamiento, incluidos recursos R2, sin depender de CORS; admite `Range: bytes=inicio-fin`, rangos abiertos y sufijos. No pegues estas rutas en el documento: usa un elemento como `{"id":"photo","type":"image","asset_id":"01938900-0000-7000-8000-000000000701","x":0,"y":0,"width":1080,"height":1080}` con el ID devuelto.

El kit admite `palette`, `fonts`, `font_ids`, `logos`, `watermark`, `guidelines` y `voice`. Los campos omitidos se conservan. `guidelines` y `voice` pueden ser `null` para vaciarlos.

Para elegir imágenes existentes, consulta `GET /brands/{brand}/design-assets` y envía sus UUID en `logos` en el orden deseado (hasta 30 imágenes). Incluye el UUID de la marca de agua en esa lista y en `watermark.logo_id`. Para la marca de agua, elige un PNG, JPEG o WebP de hasta 8 MiB y, con la configuración predeterminada, 16 megapíxeles. Identidad muestra el límite de píxeles configurado. La web, el PUT y `manage_brand_kit` guardan la misma identidad. En MCP puedes enviar `{"brand_id":"<UUID de marca>","kit":{"logos":["<UUID de imagen>"],"watermark":{"enabled":true,"logo_id":"<UUID de imagen>"}}}`.

Para borrar una imagen desde Recursos, usa `DELETE /media/{asset}?brand_id={brand}` o la herramienta `delete_media` con `media_id` y `brand_id`. Por API y MCP se necesitan `media:write` y `designs:write`. El conflicto 409 indica si la imagen es logotipo o marca de agua. Retírala de `logos` y, si era la marca de agua, guarda también `watermark.enabled=false` y `watermark.logo_id=null`. Podrás borrarla cuando esté libre en los demás usos. Omitir `brand_id` conserva la protección de los vínculos a Recursos en la biblioteca general.

```bash
curl --fail -X PUT "$BASE/api/v1/brands/$BRAND_ID/brand-kit" \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  --data '{"palette":["#7c3aed","#ffffff"],"fonts":["Arial"],"guidelines":"Mantener margen de seguridad","voice":"Clara y cercana"}'
```

## Render, seguimiento y descarga

La exportación en servidor admite exactamente `png`, `jpeg`, `webp`, `svg` y `pdf`. Solicita una revisión existente y los IDs de páginas en el orden deseado. Se renderiza ese snapshot aunque se guarden revisiones nuevas después.

```bash
jq '{revision,format:"png",pages:[.document.pages[0].id],scale:1,quality:0.94,transparent:false}' \
  design.json > export-request.json
curl --fail "$BASE/api/v1/designs/$DESIGN_ID/exports" \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  --data-binary @export-request.json --output export-status.json
EXPORT_ID=$(jq -r '.id' export-status.json)

# Repetir hasta status=ready o status=failed; no reenvía el POST de render.
curl --fail "$BASE/api/v1/design-exports/$EXPORT_ID" \
  -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  --output export-status.json
jq '{id,revision,status,media_ids,error,download_url}' export-status.json
```

El `POST` responde `202` con el estado real, normalmente `pending` con la cola asíncrona. El worker pasa a `processing` y finalmente `ready` o `failed`. La aceptación del trabajo no significa que haya terminado. `media_ids` puede ser `null` mientras no haya resultados; `error` y `download_url` también admiten `null`. `error` explica los fallos previstos; no hay IDs de archivos inventados mientras se procesa.

El historial está paginado para limitar cada consulta. `GET /designs/{design}/exports?page=2&per_page=50` devuelve `exports` y `pagination:{current_page,last_page,per_page,total,has_more}`. La consulta del diseño completo devuelve 50 exportaciones por página y el mismo metadato bajo `exports_pagination`; usa `?exports_page=2` para otra página. El orden es por ID descendente, por lo que los trabajos nuevos aparecen al principio. Para seguir un trabajo concreto sin recorrer el historial, usa `GET /design-exports/{export}`. MCP permite `get_design` con `exports_page`.

Cuando `status` sea `ready`, `download_url` contiene una URL firmada válida durante 10 minutos desde la consulta que la generó. Si caduca, vuelve a consultar el estado con Bearer para obtener otra. Esa URL concede acceso temporal al archivo por sí misma: la descarga no necesita reenviar la API key. La descarga caduca en la fecha de `download_expires_at`, a los 30 días de estar lista (`STUDIO_EXPORT_FILES_DAYS`): `download_url` pasa a `null` y `download_notice` dice si el archivo sigue en Recursos o hay que volver a exportar. `download_expires_at` es `null` si no caduca: el archivo no está en Recursos y tampoco se puede volver a exportar porque el diseño está archivado o su revisión ya no existe.

```bash
# Ejecutar solo después de comprobar status=ready.
DOWNLOAD_URL=$(jq -r '.download_url' export-status.json)
curl --fail "$DOWNLOAD_URL" --output exportacion.bin
```

El archivo descargado depende del formato y número de páginas:

| Selección | Archivo y uso |
|---|---|
| Una página PNG/JPEG/WebP | Imagen; `media_ids` contiene media validada y registrada en la marca. |
| Varias páginas PNG/JPEG/WebP o SVG | ZIP con `page-001.*`, `page-002.*`, etc., en el orden pedido. |
| Una página SVG | SVG con los píxeles de las imágenes incorporados, sin URLs temporales de esos recursos. |
| Una o varias páginas PDF | Un PDF multipágina. Cada página se rasteriza a PNG y se incorpora al PDF; el texto no se conserva como texto seleccionable ni como vector editable. |

SVG/PDF no generan media publicable para el compositor; sus resultados se descargan como artefactos. Un resultado PNG/JPEG/WebP puede usarse después en `create_post` mediante `media_ids`, con los permisos y reglas de publicación habituales. Crear o exportar un diseño no publica nada.

Límites actuales del render en servidor:

- `scale`: 0.1–4; `quality`: 0.1–1; `transparent`: booleano. JPEG compone el fondo transparente sobre blanco.
- Hasta 16000 px por lado de salida y 64 megapíxeles acumulados entre todas las páginas del trabajo: `ancho_salida × alto_salida × páginas ≤ 64000000`.
- Recursos de entrada seleccionados: hasta 64000000 bytes en conjunto. Cada archivo de salida también se limita a 64000000 bytes; el proceso Node limita la entrada JSON a 90 MB.
- El proceso tiene límite PHP de 100 s; el render del navegador, 80 s; el job, 120 s y un intento. Reduce páginas, escala o recursos si falla por capacidad o tiempo.

MP4 y GIF se solicitan por API/MCP y se procesan en la cola database/studio, desde la revisión guardada y con las páginas en el orden indicado. MP4 incluye audio; GIF es silencioso. No aceptan frame_times no vacío ni transparencia. El diálogo del editor ofrece PNG, JPEG, WebP, SVG, PDF, PPTX, MP4 y GIF. Selecciona páginas, ordena la secuencia con las flechas y pulsa Preparar MP4/GIF. Se guarda primero la revisión y el trabajo continúa en el servidor al cerrar el diálogo. El historial paginado muestra estado/progreso y permite cancelar/reintentar; Actualizar exportaciones reanuda la consulta sin crear otro trabajo. Tras cinco minutos o un error se pausa la consulta automática. Al recargar y volver a abrir MP4/GIF se recupera el historial. Descargar y Crear borrador son acciones explícitas cuando existe resultado ready; consultar o completar el render no crea publicaciones. La [revisión y regresión del bloque público](../roadmap/2026-11-03-creative-social-suite/testing/t11/av-public/review.md) documenta su evidencia y límites, sin acreditar despliegue; la revisión/QA de interfaz y T-11 siguen abiertas en el [roadmap](../roadmap/2026-11-03-creative-social-suite/tasks.md).

## MCP: herramientas de diseño y flujo de trabajo

El servidor registra 68 herramientas, incluidas las sociales. `tools/list` devuelve 30 por página por defecto. Si el cliente indica `params.per_page`, el servidor limita la página a 50. Envía cada `nextCursor` como `params.cursor` y acumula las herramientas hasta la respuesta que ya no incluya cursor.

```bash
curl --fail "$BASE/mcp" \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Accept: application/json, text/event-stream' -H 'Content-Type: application/json' \
  --data '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}'
```

La siguiente llamada tiene la forma `{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{"cursor":"VALOR_EXACTO_DE_nextCursor"}}`. El cursor es opaco: no lo construyas a mano. Los clientes MCP compatibles realizan también la negociación `initialize` descrita en la [guía del módulo MCP](../modulos/mcp.md).

| Herramienta | Argumentos y resultado |
|---|---|
| `list_designs` | `brand` o `brand_id`; opcionales `query`, `folder_id`, `templates`, `archived`, `limit`, `cursor`. Resúmenes paginados por cursor (24 por defecto; `has_more` y `next_cursor`). `designs:read`. |
| `get_design` | `design_id`, `exports_page` opcional. Documento completo, revisión, kit, archivos referenciados por el documento con `file_url` e historial `exports` de 50 por página con `exports_pagination`. `designs:read`. |
| `create_design` | Marca y `name`. Envía `template` o un `document` con dimensiones explícitas o `preset`. Admite `folder_id` e `is_template`. Devuelve el diseño con revisión 1. `designs:write`. |
| `update_design` | `design_id`, `name`, `document`, `revision`, opcional `is_template` (la carpeta no se cambia al actualizar). Nueva revisión o conflicto 409. `designs:write`. |
| `preview_design` | Exactamente uno de `design_id` o `export_id`. Devuelve una imagen dentro de la respuesta MCP. `designs:read`. |
| `export_design` | `design_id`, `revision`, `format`, `pages`. Admite `scale`, `quality`, `transparent`, `watermark` y `frame_times` según el formato. MP4/GIF requieren transparencia desactivada y `frame_times` vacío u omitido. `designs:write`. |
| `manage_design_export` | `export_id`, `action`: get (designs:read), cancel/retry (designs:write), post (designs:write y posts:write). Devuelve progreso/descarga o borrador; no publica. |
| `manage_brand_kit` | Marca; `kit` omitido consulta y, si está presente, actualiza sus campos. Requiere `designs:write` en ambos casos; `get_design` permite leer el kit con `designs:read`. |
| `attach_design_asset` | Marca y `media_id` propio listo. Registra el recurso y devuelve sus metadatos. `designs:write`. |
| `manage_design` | `design_id` y una acción. `duplicate` crea una copia independiente. `archive` y `restore` conservan revisiones y exportaciones. `delete_forever` elimina para siempre un diseño de la papelera y exige `confirm: true`. `untemplate` hace que una plantilla vuelva a ser un diseño. `template`, `instantiate`, `resize`, `variants` y `apply-kit` requieren la revisión actual. `designs:write`. |
| `batch_designs` | `action: slots\|preview\|create\|list\|get\|cancel\|retry`. Un diseño por fila de una tabla y, si se pide, un borrador por diseño. Las lecturas requieren `designs:read`; los cambios, `designs:write`, y también `posts:write` si hay borradores. Las cuentas y `preview` con `publication` requieren `brands:read`. Ver [Crear diseños en lote](#crear-diseños-en-lote). |
| `manage_design_folder` | Marca y `action: list\|create\|rename\|move\|delete`; `name` obligatorio al crear y renombrar, `folder_id` al renombrar y eliminar, `design_id` (y `folder_id`, vacío = «Sin carpeta») al mover. `list` requiere `designs:read`; el resto, `designs:write`. Eliminar pasa los diseños a «Sin carpeta». |
| `manage_studio_font` | Marca y acción. Para fuentes remotas, prefiere `import_url`. `list` y `get` requieren `designs:read`. Los cambios requieren `designs:write`. |
| `manage_studio_audio` | Marca y acción. `import_url` devuelve audio listo. Para archivos locales, usa el ticket de `start` y valida con `complete`. `list` y `get` requieren `designs:read`. Los cambios requieren `designs:write`. |

Una llamada a una herramienta usa el mismo transporte JSON-RPC:

```bash
curl --fail "$BASE/mcp" \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Accept: application/json, text/event-stream' -H 'Content-Type: application/json' \
  --data '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"list_designs","arguments":{"brand_id":"01938900-0000-7000-8000-000000000012"}}}'
```

Las respuestas de texto llegan como JSON serializado en `result.content[].text`. La vista previa llega como contenido de imagen. Revisa `result.isError` aunque el servidor devuelva HTTP `200`.

Flujo reproducible de las herramientas de diseño, adaptando los IDs a cada respuesta:

1. `list_designs({"brand_id":"01938900-0000-7000-8000-000000000012"})` para consultar los diseños existentes. Usa el `next_cursor` devuelto como `cursor` para continuar.
2. `manage_brand_kit({"brand_id":"01938900-0000-7000-8000-000000000012","kit":{"palette":["#7c3aed","#ffffff"],"fonts":["Arial"],"voice":"Clara"}})` para preparar la marca. Repetir sin `kit` consulta el resultado.
3. Si tienes un archivo local, sube sus bytes con `manage_resources(action=upload)`. Para importar un recurso de Internet, usa `import_media_from_url({"url":"https://tu-dominio.example/foto.png"})` con una URL pública válida; con `brand_id` y `folder_id` queda además en los Recursos de esa marca (requiere `resources:write`). Consulta `list_media({"status":"pendiente"})` hasta que el archivo pase a `listo`; `list_media({"status":"invalido"})` da el motivo de fallo. La importación requiere `media:write` y la consulta con `list_media` requiere `media:read`.
4. `attach_design_asset({"brand_id":"01938900-0000-7000-8000-000000000012","media_id":"01938900-0000-7000-8000-000000000701"})`. Utiliza el ID real devuelto en un elemento `image`/`video` del documento, no la URL de importación.
5. `create_design({"brand_id":"01938900-0000-7000-8000-000000000012","name":"Campaña","document":DOCUMENTO_V1})` con el objeto completo del ejemplo anterior. Para un logo, registra primero la imagen y actualiza después `kit.logos` con su ID.
6. `preview_design({"design_id":"01938900-0000-7000-8000-000000000042","page_id":"page_1"})` para ver la composición guardada. Consulta `get_design({"design_id":"01938900-0000-7000-8000-000000000042"})` para recuperar el documento y la revisión que vas a ajustar.
7. `update_design({"design_id":"01938900-0000-7000-8000-000000000042","name":"Campaña revisada","revision":1,"document":DOCUMENTO_EDITADO})`. Si devuelve 409, recarga con `get_design` y resuelve el conflicto. Vuelve a previsualizar con la revisión que devuelva el guardado.
8. `export_design({"design_id":"01938900-0000-7000-8000-000000000042","revision":2,"format":"png","pages":["page_1"],"scale":1})` para obtener el archivo final. Consulta `manage_design_export` con `action: "get"` y el ID devuelto hasta `ready` o `failed`. Cuando esté listo, usa `preview_design({"export_id":"01938900-0000-7000-8000-000000000117"})` para inspeccionarlo en el cliente MCP o `download_url` para descargar el archivo completo.
9. `manage_design_folder({"brand_id":"01938900-0000-7000-8000-000000000012","action":"create","name":"Lanzamientos"})` devuelve el objeto de carpeta con su `id`. Consulta con `{"brand_id":"01938900-0000-7000-8000-000000000012","action":"list"}` y utiliza ese ID en `folder_id` de `create_design` o con la acción `move`; `list_designs` también puede filtrar por carpeta. `manage_design_folder({"brand_id":"01938900-0000-7000-8000-000000000012","action":"delete","folder_id":"01938900-0000-7000-8000-000000000010"})` solo acepta una carpeta de esa misma marca y pasa sus diseños a «Sin carpeta».
10. `manage_design({"design_id":"01938900-0000-7000-8000-000000000042","action":"duplicate","name":"Variante"})` devuelve una copia con ID nuevo y revisión 1. `manage_design({"design_id":"01938900-0000-7000-8000-000000000042","action":"archive"})` archiva el original; `manage_design({"design_id":"01938900-0000-7000-8000-000000000042","action":"restore"})` lo restaura conservando sus revisiones y exportaciones. La restauración solo admite recursos del usuario, aunque estén archivados. Para volver a verlos antes de restaurar, usa `list_designs({"brand_id":"01938900-0000-7000-8000-000000000012","archived":true})`.

Para continuar hacia publicación, PNG/JPEG/WebP aportan `exports[].media_ids`. La herramienta existente `create_post` consume esos IDs y valida los destinos; `schedule:false` crea un borrador. Los servicios de diseño/exportación no programan ni publican por sí solos.

### Plantillas de sistema

Llama a `create_design` con `brand_id`, `name` y la clave `template`. La plantilla fija el tamaño, las páginas y los elementos editables. En `tools/list`, el campo `template` de `inputSchema.properties` enumera las claves y describe sus nombres.

```json
{
  "brand_id": "01938900-0000-7000-8000-000000000012",
  "name": "Guía de luz para fotos",
  "template": "educativo-carrusel"
}
```

Por REST, `GET /api/v1/design-templates` lista las mismas claves con su familia, categoría, descripción, formato y tamaño (requiere `designs:read`). Para usar una, envía `{"name":"Guía de luz","template":"educativo-carrusel"}` a `POST /api/v1/brands/{brand}/designs`, sin `document`.

Busca capas por su `name` en la respuesta, por ejemplo `Titular`, `Apoyo` o `Llamada a la acción`. Cambia el valor `text`, conserva los IDs de las capas y envía el documento completo a `update_design` con la revisión devuelta. Usa `preview_design` con el ID de la página para revisar el resultado. La variante de historia también sirve para Reel y conserva el movimiento al exportar en vídeo.

El Estudio parte de la paleta y las fuentes de cada familia. El fondo (`paper`) y la tinta (`ink`) se eligen entre los neutros y los colores oscuros del kit, y la plantilla es oscura solo si el fondo elegido lo es. Los colores vivos se reservan para los acentos (`accent` y `pop`), ordenados por contraste con el fondo con un mínimo de 3:1. Si faltan colores aptos, se usan los valores de la plantilla según el rol. Neón conserva su degradado oscuro.

`kit.fonts[0]` se destina a titulares, cifras y otros textos de display. `kit.fonts[1] ?? kit.fonts[0]` se destina al resto. El editor y MCP conservan el peso de la capa y aplican la familia si está en la biblioteca o tiene una cara privada activa en la marca. Si la familia de marca es más ancha, el cuerpo se reduce hasta un mínimo; si aun así no cabe, ese texto conserva la familia de la plantilla. Una familia de peso regular puede dibujar titulares en negrita sintética. Las plantillas guardan la familia y el peso, de modo que el archivo se resuelve al dibujar.

| Familia | Cuadrado · 1080 × 1080 | Feed · 1080 × 1350 | Historia · 1080 × 1920 |
|---|---|---|---|
| Portada editorial | `editorial-cuadrado` | `editorial-feed` | `editorial-historia` |
| Neón | `neon-cuadrado` | `neon-feed` | `neon-historia` |
| Cita | `cita-cuadrado` | `cita-feed` | `cita-historia` |
| El dato | `dato-cuadrado` | `dato-feed` | `dato-historia` |
| Lista con ritmo | `lista-cuadrado` | `lista-feed` | `lista-historia` |
| ¿Cuál gana? | `versus-cuadrado` | `versus-feed` | `versus-historia` |
| Antes y después | `antes-despues-cuadrado` | `antes-despues-feed` | `antes-despues-historia` |
| Cartel de evento | `evento-cuadrado` | `evento-feed` | `evento-historia` |
| Oferta | `oferta-cuadrado` | `oferta-feed` | `oferta-historia` |
| Reseña | `resena-cuadrado` | `resena-feed` | `resena-historia` |
| Guía educativa | `educativo-cuadrado` | `educativo-feed` | `educativo-historia` (3 páginas) |
| Suizo | `suizo-cuadrado` | `suizo-feed` | `suizo-historia` |

Las variantes de la tabla tienen una página salvo la historia educativa.

| Clave | Familia | Formato | Páginas |
|---|---|---|---:|
| `educativo-carrusel` | Guía educativa | `instagram_carousel` · 1080 × 1350 | 3 |
| `suizo-portada` | Suizo | `landscape` · 1920 × 1080 | 1 |
| `suizo-agenda` | Suizo | `landscape` · 1920 × 1080 | 3 |
| `neon-titulo` | Neón | `landscape` · 1920 × 1080 | 1 |
| `resultados-del-mes` | Resultados del mes | `instagram_carousel` · 1080 × 1350 | 4 |
| `coleccion-producto` | Colección de producto | `instagram_carousel` · 1080 × 1350 | 3 |

### Presets de formato por red

En `create_design`, incluye la clave `preset` junto a `name` y `document`. Con un preset puedes omitir `document.width` y `document.height`. Si incluyes alguna dimensión, debe coincidir con el preset. Sin preset, indica ambas dimensiones. En `tools/list`, el campo `preset` de `inputSchema.properties` enumera las claves y detalla sus tamaños.

Ejemplo de una portada de Reel de 1080 × 1920 px. Usa el ID de la marca devuelto por `list_brands`.

```json
{
  "brand_id": "01938900-0000-7000-8000-000000000012",
  "name": "Portada de Reel",
  "preset": "instagram_reel",
  "document": {
    "schema_version": 1,
    "pages": [{ "id": "page_1", "background": "#182128", "elements": [] }]
  }
}
```

Los mismos formatos aparecen al crear y redimensionar en el editor. Los márgenes orientativos se miden desde cada borde hacia dentro. Coloca el texto, los logotipos y las llamadas a la acción dentro de ese rectángulo. Las superposiciones de cada red pueden variar según el dispositivo y la vista de publicación.

| Clave | Formato | Ancho × alto (px) | Superior | Inferior | Izquierdo | Derecho |
|---|---|---:|---:|---:|---:|---:|
| `instagram_square` | Instagram cuadrado | 1080 × 1080 | 60 | 60 | 60 | 60 |
| `instagram_feed` | Publicación de Instagram (4:5) | 1080 × 1350 | 60 | 60 | 60 | 60 |
| `portrait-three-four` | Instagram 3:4 | 1080 × 1440 | 60 | 60 | 60 | 60 |
| `instagram_story` | Historia de Instagram | 1080 × 1920 | 250 | 340 | 60 | 60 |
| `instagram_reel` | Reel de Instagram | 1080 × 1920 | 250 | 340 | 60 | 60 |
| `instagram_carousel` | Carrusel de Instagram | 1080 × 1350 | 60 | 60 | 60 | 90 |
| `tiktok` | Vídeo de TikTok | 1080 × 1920 | 250 | 380 | 60 | 160 |
| `youtube_short` | Corto de YouTube | 1080 × 1920 | 250 | 340 | 60 | 160 |
| `youtube_thumbnail` | Miniatura de YouTube | 1280 × 720 | 40 | 90 | 48 | 80 |
| `facebook_post` | Publicación de Facebook | 1080 × 1350 | 60 | 60 | 60 | 60 |
| `linkedin_post` | Publicación de LinkedIn | 1200 × 1200 | 60 | 60 | 60 | 60 |
| `pinterest_pin` | Pin de Pinterest | 1000 × 1500 | 60 | 100 | 60 | 60 |
| `x_post` | Publicación de X | 1600 × 900 | 48 | 48 | 64 | 64 |
| `landscape` | Presentación / vídeo | 1920 × 1080 | 54 | 54 | 96 | 96 |
| `whiteboard` | Pizarra | 3200 × 1800 | 90 | 90 | 160 | 160 |
| `a4` | Documento A4 | 2480 × 3508 | 118 | 118 | 118 | 118 |

La zona segura de `instagram_reel`, por ejemplo, va de x = 60 a 1020 y de y = 250 a 1580.

### Dirección de las animaciones de objeto

En un documento v2, `slide_*` indica hacia dónde se mueve el objeto. En `animation.in` parte del lado opuesto y llega a su posición de diseño. En `animation.out` parte de esa posición y se aleja en la dirección indicada. La vista del editor, la previsualización por fotograma y las exportaciones usan la misma trayectoria.

| Tipo | Entrada (`in`) | Salida (`out`) |
|---|---|---|
| `slide_up` | Desde abajo hacia arriba | Hacia arriba |
| `slide_down` | Desde arriba hacia abajo | Hacia abajo |
| `slide_left` | Desde la derecha hacia la izquierda | Hacia la izquierda |
| `slide_right` | Desde la izquierda hacia la derecha | Hacia la derecha |

Este fragmento del elemento hace que el texto suba al entrar y siga subiendo al salir. En un lienzo de 1920 px de alto, la entrada arranca 480 px por debajo de su posición de diseño. El deslizamiento se combina con un fundido.

```json
{
  "animation": {
    "in": { "type": "slide_up", "duration": 0.8, "easing": "ease_out" },
    "out": { "type": "slide_up", "duration": 0.5, "easing": "ease_in" }
  }
}
```

Para revisar el movimiento, exporta a MP4 y consulta `preview_design` con el `export_id` listo. Si el clip empieza en t = 0 y no tiene retardo, compara `at_ms: 200` y `at_ms: 800` para ver cómo el texto sube hasta su posición.

### Crear diseños en lote

API y MCP comparten el cuerpo y las reglas de la web. Parte de un diseño o plantilla propios sin línea de tiempo.

1. **Huecos.** `batch_designs({"action":"slots","design_id":"…"})`, o `bulk/preview` con el cuerpo vacío, devuelve `slots[].key` y, con `brands:read`, las cuentas de la marca con sus tipos de contenido.
2. **Revisión.** `preview` recibe la tabla en `source`: `dataset_id` de una tabla guardada, o `columns` y `rows` con texto. Sin `mapping` propone uno por nombre, sin distinguir mayúsculas ni acentos. Devuelve `issues` (del lote) y, por fila, `rows[].problems`, que impiden crearla, y `rows[].warnings`, que no: `text_overflow` indica un texto que no cabe ni con la letra al 60 %. `watermark.applied` dice si las imágenes llevarán la marca de agua; envía `watermark: false` para quitarla en ese lote. Con `publication` hace falta `brands:read`.
3. **Creación.** `create` exige `request_key`, `source` y `mapping`. Repite la misma clave si no recibes respuesta: obtendrás el mismo lote. Con otro contenido, la clave responde `409`.
4. **Seguimiento.** `get` hasta que `status` sea `completed` o `cancelled`. Cada fila trae `status`, `error`, `design_id`, `export_id` y `post_id`.
5. **Corrección.** `retry` con `items:[{"id":"…","values":[{"column":"Foto","value":"pan.jpg"}]}]` corrige y reintenta esa fila sin repetir las demás.

```bash
curl --fail -X POST "$BASE/api/v1/studio/designs/$DESIGN_ID/bulk" \
  -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' -H 'Content-Type: application/json' \
  --data '{
    "request_key": "ofertas-2027-03",
    "name": "Ofertas de marzo",
    "source": {"columns": ["Título", "Foto", "Texto"], "rows": [["Pan de pueblo", "pan.jpg", "Recién hecho"], ["Leche fresca", "leche.jpg", "De granja"]]},
    "mapping": {"slots": [{"slot": "CLAVE_DEL_TITULO", "column": "Título"}, {"slot": "CLAVE_DE_LA_FOTO", "column": "Foto"}], "name_column": "Título"},
    "publication": {"targets": [{"account_id": "01938900-0000-7000-8000-000000000031"}], "text_column": "Texto",
      "schedule": {"mode": "cadence", "start_date": "2027-03-01", "time": "10:30", "every_days": 7}}
  }'
```

`schedule.mode` admite `column` (fecha en una columna: `AAAA-MM-DD HH:MM` o `DD/MM/AAAA HH:MM`), `cadence` y `weekdays` (1 lunes, 7 domingo). Las horas son las de la marca, también al cambiar la hora oficial. La fecha es una propuesta: los borradores no se programan ni se publican solos. Una imagen se cita por el nombre o el UUID de un archivo de los recursos de la marca.

### Vista previa de un diseño o una exportación

- Con `design_id`, puedes previsualizar un diseño propio o compartido que puedas abrir con `get_design`. Indica el `page_id` del documento o deja que se use la primera página. `revision` apunta a una revisión guardada y, si se omite, se usa la actual. La página se renderiza como JPEG en el instante 0.
- Con `export_id`, la exportación debe ser tuya, estar en estado `ready` y conservar sus archivos. PNG, JPEG y WebP devuelven la primera imagen exportada como WebP. MP4 y GIF devuelven como JPEG el fotograma visible en `at_ms`, un entero en milisegundos desde el inicio del archivo. Por defecto es 0 y debe quedar dentro de la duración. Por ejemplo, `preview_design({"export_id":"01938900-0000-7000-8000-000000000118","at_ms":1500,"max_side":768})` muestra el fotograma a los 1,5 segundos.
- `max_side` acepta enteros de 1 a 2048 y vale 1024 por defecto. Ambos lados de la imagen quedan dentro de ese límite, con la proporción original ajustada a píxeles enteros.

La vista previa se genera en la cola `studio` y suele tardar uno o dos segundos. La llamada espera hasta diez y conserva el resultado diez minutos. Si recibes «La vista previa sigue en cola; vuelve a llamar en unos segundos», espera unos segundos y repite la llamada con los mismos parámetros para recuperar el trabajo en curso o el resultado reciente. Solo puede haber una vista previa pendiente por usuario. Si ya hay otra en curso, espera a que termine antes de solicitar una distinta.

El cliente recibe `type: "image"`, `mimeType` y los bytes en base64 en `result.content[0].data`. Usa `design_id` para revisar la composición mientras editas y `export_id` para comprobar el resultado generado con las opciones de exportación. Usa `export_design` para generar archivos en el formato y la resolución de entrega. El worker borra los temporales al terminar y el resultado puede reutilizarse durante diez minutos.

## Métricas por API

`from` y `to` son fechas inclusivas `YYYY-MM-DD` obligatorias. El periodo admite hasta 366 días. `network` filtra una red; `compare` admite `none`, `previous` o `year`. Sin `network` se devuelve el resumen de marca. Se mantienen los valores `null` para métricas no disponibles y la información de cobertura del mismo servicio que utiliza el dashboard; no conviertas `null` a cero.

```bash
curl --fail --get "$BASE/api/v1/brands/$BRAND_ID/analytics" \
  -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  --data-urlencode 'from=2026-10-01' --data-urlencode 'to=2026-10-31' \
  --data-urlencode 'network=instagram' --data-urlencode 'compare=previous'
```

En MCP utiliza `get_stats`, sin una segunda herramienta de métricas de Studio.

## Despliegue del renderer

### Fuentes privadas e imágenes

Instala Python 3.12 o posterior en el host que ejecuta PHP y los workers. Desde la raíz del proyecto:

```bash
python3 scripts/studio/setup-runtime.py --download-model
python3 scripts/studio/setup-runtime.py --check
```

El primer comando crea `storage/framework/studio-python`, instala las ocho versiones fijadas de `requirements-studio.txt` y descarga explícitamente el modelo IS-Net `isnet-general-use` (proyecto DIS de Xuebin Qin et al., publicado en las releases de rembg) y su licencia Apache-2.0 (`IS-Net-LICENSE.txt`, texto completo del repositorio xuebinqin/DIS, junto al modelo). Licencias de terceros: el modelo se redistribuye bajo Apache-2.0, sin modificar; el preproceso/postproceso de `process-image.py` está escrito para este proyecto a partir de la descripción pública del modelo, sin copiar código de rembg (MIT). El manifiesto `scripts/studio/background-model.json` fija origen, tamaño y SHA-256; un archivo parcial o incorrecto no sustituye al modelo previo. Los pesos ocupan 178.648.008 bytes y quedan fuera de Git. Sin `--download-model` solo se instala Python privado; la eliminación de fondo requiere también los pesos. `--check` es de solo lectura y devuelve error si faltan dependencias exactas, modelo o licencia. En Windows usa `python` en lugar de `python3`.

El modelo se instala en `storage/app/private/studio-models/isnet-general-use.onnx`. `STUDIO_PYTHON_BINARY`, `STUDIO_BACKGROUND_MODEL_PATH` y `STUDIO_BACKGROUND_MODEL_SHA256` permiten configurar explícitamente otra ubicación; la comprobación del instalador corresponde a las rutas predeterminadas. Los procesos web y worker deben acceder al mismo entorno y los mismos archivos privados. No se descarga código ni pesos durante una petición. Fuentes: máximo 8 MiB por archivo y 32 MiB decodificados; normalización TTF/OTF/WOFF/WOFF2 mediante fontTools. Imágenes: PNG/JPEG/WebP estáticos, máximo 30 MiB y 16 millones de píxeles; inferencia CPU con cuatro hilos y timeout del proceso de 85 segundos. El proceso tiene un techo de memoria de 1,25 GiB, aplicado mediante Job Object en Windows o RLIMIT_DATA en Linux, y CPU de 80 s en Linux; no se reserva al iniciar. La [prueba focal real del entrypoint con ese límite](../roadmap/2026-11-03-creative-social-suite/testing/t10/native-budget-resume/report.md) pasó en Windows (4/4 comprobaciones); la QA integrada posterior, Linux y el VPS siguen pendientes en T-10. Las pruebas anteriores sin límite no acreditan ese requisito. El servidor necesita capacidad suficiente por worker activo. El job usa `media`, timeout 110 s, inferior al worker 120 s y `retry_after` 180 s.

En el editor, **Tipografías de marca** permite subir, buscar, previsualizar, archivar, restaurar y eliminar fuentes sin referencias. El inspector ofrece los pesos disponibles de la familia privada y los nueve valores de 100 a 900 para familias del sistema. Un peso de archivo intermedio se muestra en el múltiplo de 100 más próximo y se conserva al fijar ese archivo. `font_ids` en el kit es una lista alineada con `fonts`. Usa el UUID del archivo privado devuelto por la herramienta o `null` para una familia sin archivo privado fijado. `get_design` devuelve los metadatos de los archivos usados y el renderer recibe los bytes verificados. Un diseño con `font_id` puede seguir usando su archivo archivado. Un archivo fijado ausente o corrupto produce un error explícito.

`manage_studio_font` ofrece `list`, `get`, `import_url`, `upload`, `archive`, `restore` y `delete`. Cuando el cliente ya dispone del binario local puede usar `upload` con `file_base64` y `name` opcional. Para descargar desde Internet, usa [`import_url`](#importar-audio-y-fuentes-por-url-en-mcp).

Para quitar fondo con `process_studio_image`, registra primero el `media_id` como recurso de la marca. `start` devuelve `{job}` y `get` devuelve `queued`, `processing`, `ready` o `failed`. `ready` incluye una nueva `output_asset`, que se puede añadir con su ID al diseño. El recurso original se conserva. Errores de instalación o procesamiento incluyen `error_code` y mensaje, sin rutas privadas. La interfaz consulta periódicamente hasta cinco minutos y permite volver a consultar después. Ocultar el panel no cancela el worker.

Los filtros y el recorte del recurso pueden combinarse con las [máscaras del elemento](#grupos-máscaras-y-perspectiva). La máscara y el archivo de fuente se conservan al guardar y volver a abrir el diseño.

### Node y Chromium

Además del despliegue Laravel habitual y sus migraciones, el servidor de workers necesita Node, las dependencias JavaScript de ejecución, Chromium y las bibliotecas del sistema que este requiere. `playwright`, `fabric` y `pdf-lib` son dependencias de ejecución. No elimines `playwright` ni sus navegadores al limpiar dependencias de desarrollo.

Desde la raíz del proyecto, durante el despliegue:

```bash
composer install --no-dev --prefer-dist --optimize-autoloader
npm ci --include=dev
npm run build
# Linux: ejecutar con los permisos de administración que requiera la instalación de paquetes del sistema.
npx playwright install --with-deps chromium
php artisan migrate --force
php artisan queue:restart
```

`npm run build` ejecuta Vite y `scripts/studio/build.mjs`; debe generar `public/build/studio-renderer.js`, además de los assets de la aplicación. Conserva los paquetes de ejecución de `node_modules` en el host del worker: el proceso Node los importa en tiempo de render. Si haces `npm prune --omit=dev` después del build, comprueba que se mantienen las dependencias de producción y que el comando de Chromium usa el Playwright de ejecución del proyecto. Instala Chromium para el mismo usuario/cache que ejecutará el worker, o configura una ruta de navegador disponible para ese usuario.

El job `App\Jobs\Studio\RenderStudioDesign` utiliza la cola `media`; un worker que solo escucha `publish,poll,metrics,reports` no lo procesará. Ejemplo con la conexión `database` del proyecto:

```bash
php artisan queue:work database --queue=media --timeout=120 --tries=1
# O añadir media al worker que atiende el resto de colas:
php artisan queue:work database --queue=publish,poll,metrics,reports,media --timeout=120
```

Configura ese proceso en el gestor de servicios del servidor y mantenlo activo. El `retry_after` o tiempo de visibilidad del backend de cola debe superar el timeout de 120 s; la configuración `database` usa 180 s por defecto. No ejecutes ambos ejemplos sobre el mismo worker como si fueran pasos consecutivos: son alternativas de distribución de colas.

| Variable/requisito | Uso |
|---|---|
| `STUDIO_NODE_BINARY` | Ejecutable Node, por defecto `node`; se puede indicar una ruta absoluta. |
| `STUDIO_CHROMIUM_PATH` | Ruta opcional del ejecutable Chromium; si falta, Playwright usa su navegador instalado. |
| `STUDIO_FFMPEG_BINARY` | Ejecutable FFmpeg, por defecto `ffmpeg`. Lo usan el worker audiovisual y el proceso web para la vista previa de MP4/GIF. La extracción de un fotograma tiene un límite de 30 s. |
| `PLAYWRIGHT_BROWSERS_PATH` | Variable de Playwright si compartes una ubicación de navegadores entre instalación y worker. Debe ser coherente en ambos procesos. |
| Disco Laravel `local` | Guarda los artefactos privados de descarga en `studio-exports/...`; debe ser escribible y accesible por worker y proceso web. |
| `MEDIA_DISK` | Almacenamiento de la media generada, `local` o R2 según la configuración existente. |
| PHP `ZipArchive` o Python estándar | `ZipArchive` se utiliza cuando está disponible. En su ausencia, el renderer usa `scripts/studio/archive.py` con el Python ya configurado por `STUDIO_PYTHON_BINARY`: biblioteca estándar `zipfile`, streaming y ZIP64, sin instalar paquetes, modelos ni dependencias de imagen. El fallo del empaquetador conserva el trabajo como fallido y no expone un archivo parcial. |
| Fuentes del sistema | Determinan la tipografía disponible en el Chromium del worker. |

El renderer abre un navegador aislado con tráfico de red bloqueado. PHP lee los recursos propios desde Storage y entrega sus bytes al proceso; el navegador no visita URLs de usuarios. No necesita un servidor E2E ni un puerto de aplicación auxiliar para renderizar.

## Diagnóstico de errores

| Estado/respuesta | Comprobación |
|---|---|
| HTTP `401` | Bearer ausente, inválido, revocado o caducado; una sesión web no sustituye la API key. |
| HTTP `403` | Ability ausente; en descarga firmada, firma incorrecta o vencida. |
| HTTP `404` | Recurso inexistente o ajeno; comprobar también marca y registro del asset. |
| HTTP `409` | Recargar y resolver el conflicto de revisión. |
| HTTP `422` | Revisar `errors`: documento tipado, recurso no listo, formato, páginas, dimensiones o periodo de métricas. |
| HTTP `429` | Respetar `Retry-After`; las rutas API usan el throttle configurado de 120 solicitudes/minuto. MCP tiene sus límites propios. |
| Exportación `pending` persistente | Comprobar `media` para estáticos y `database/studio` para MP4/GIF; revisar también el scheduler studio:recover. |
| Lote `pending` o `processing` que no avanza | Comprobar los workers de las colas `studio` y `studio-render` y el scheduler, que ejecuta `studio:recover-bulk` cada minuto. |
| Exportación `failed` | Leer `error`; comprobar `studio-renderer.js`, Node, Playwright/Chromium, permisos de Storage, fuentes y límites. Corregir la causa; en MP4/GIF puede usarse retry desde failed/cancelled, conservando la revisión. |
| Tipografía distinta | Comparar las fuentes realmente instaladas en cliente y worker. |
| Enlace caducado | Obtener otra `download_url` consultando el estado autenticado. |
| `download_url` nula y `download_notice` con texto | La descarga caducó (`STUDIO_EXPORT_FILES_DAYS`, 30 días). Usa los `media_ids` si el aviso dice que el archivo sigue en Recursos; si no, vuelve a exportar el diseño. |

La guía no ejecuta instalaciones, migraciones ni pruebas contra el servidor. Para los requisitos generales de PHP, colas, almacenamiento y proxy, sigue el [despliegue del proyecto](../modulos/despliegue.md).

## Subtítulos manuales del proyecto

En «Línea de tiempo», el panel «Subtítulos» importa SRT/WebVTT UTF-8, añade o edita texto/inicio/fin, elimina cues y desplaza la pista completa. «Añadir a la pista» es el modo de importación inicial; «Reemplazar la pista» es una elección explícita. Las modificaciones utilizan el historial, deshacer/rehacer y guardado automático del editor. La pista pertenece al proyecto completo; sus intervalos son `[start,end)` y se dibuja una vez después de mezclar las páginas. Los fotogramas estáticos emplean el tiempo global equivalente de la página. SVG incluye texto vectorial y tipografías privadas embebidas.

La pista opcional vive en `timeline.captions: {style,cues}` de documentos v2. Cada cue contiene `{id,start,end,text}`; se admiten hasta5000cues,8simultáneos,500puntos Unicode porcue y512KiB porarchivo importado, dentro del límite2MiB del documento. Un estilo vacío de una pista nueva se normaliza a `{fontFamily:"Arial"}` para conservar el tipo objeto al guardar/reabrir; documentos anteriores sin pista continúan sin esa propiedad. Añadir subtítulos a v1 requiere activar expresamente el modo temporal. Texto fuera de rango, etiquetas/entidades, CSS/REGION y ajustes WebVTT no soportados generan un error; los bloques NOTE omitidos se avisan. La exportación SRT/VTT conserva texto Unicode, saltos y tiempos redondeados a milisegundos; informa si el formato no puede conservar marcado o líneas vacías internas. No descarga URLs ni lee rutas proporcionadas por el consumidor.

El estilo común admite familia del sistema o `font_id` de la misma marca, tamaño en unidades del lienzo, peso/estilo, color/contorno/fondo, alineación, posición arriba/centro/abajo y margen seguro. Si las líneas no caben en esa zona, el renderer pide reducir tamaño o líneas; no elimina texto. La fuente privada participa en autorizaciones, historial y snapshots de exportación.

| API, prefijo `/api/v1` | Ability | Resultado |
|---|---|---|
| `GET /designs/{design}/captions` | `designs:read` | `{design_id,revision,has_captions,style,cues,pagination}`. Página50por defecto, máximo100; sigue `next_page` manteniendo la `revision` recibida. Admite `query`. |
| `PATCH /designs/{design}/captions` | `designs:write` | `revision` esperada y `action: import|replace|upsert|delete|offset|style|clear`; nueva revisión y estado paginado con `warnings`. Conflicto409 no modifica el diseño. |
| `GET /designs/{design}/captions/export?format=srt|vtt&revision=N` | `designs:read` | Archivo privado de la revisión indicada. No crea un trabajo de exportación multimedia. |

`import` recibe `format`, `text` UTF-8 y `mode: replace|append`: omitir `mode` equivale a `append` y conserva los cues existentes; reemplazar requiere `mode:replace` explícito. Los IDs generados de la importación evitan colisiones con páginas, capas, grupos, audio y, al añadir, los cues existentes. Las operaciones tipadas `replace`/`upsert` mantienen la validación estricta de sus IDs explícitos. `replace` recibe un objeto `captions`; `upsert`, un `cue`; `delete`, los `ids` seleccionados; `offset`, `seconds` y `ids` opcionales; `style`, el estilo completo; `clear` elimina la propiedad. Una mutación sobre v1 exige `activate_temporal:true`. El resto del documento, kit y páginas se conserva por el servicio compartido de revisiones.

Los separadores de cues SRT/WebVTT admiten dos o más saltos de línea consecutivos, incluidos archivos CRLF. En el documento se conservan los saltos y el texto original. Si un cue contiene líneas vacías iniciales, finales o internas, la descarga SRT/VTT pide editarlas: el formato no puede conservarlas sin ambigüedad, y el exportador no las recorta ni modifica la pista o su render. Los espacios, tabuladores, Unicode y los saltos entre líneas no vacías sí se conservan.

La herramienta MCP dedicada `manage_design_captions` utiliza estas mismas operaciones con `design_id`. `action:get` y `action:export` requieren `designs:read`; las mutaciones requieren `designs:write`. `export` devuelve `{revision,format,filename,mime,text}` sin rutas privadas. `export_design` gestiona las salidas visuales y audiovisuales.

Al exportar páginas, los runs contiguos conservan un único reloj fuente. Una página A de2s exportada sola conserva un cue1,8–1,95s entero aunque tuviera una transición original. En transiciones del resultado entre runs disjuntos, la fuente visual de subtítulos cambia en el punto medio del solapamiento para evitar duplicación o atenuación; el documento original permanece intacto.

Este bloque manual no implementa reconocimiento de voz: sigue pendiente de elegir proveedor. La traducción de subtítulos (T-35) usa el asistente de IA: acción `translate_captions` de `POST /brands/{brand}/ai-text` (`designs:ai`), que devuelve una propuesta sin guardar nada. La [QA integral local de T-11](../roadmap/2026-11-03-creative-social-suite/testing/t11/final-qa3/report.md) está aceptada, incluidos los subtítulos manuales. Las pruebas locales no acreditan despliegue, workers del VPS ni publicación real en redes.


## Datasets por marca: API y MCP

Las rutas están implementadas y aprobadas en la segunda revisión independiente. [QA26 intento2](../roadmap/2026-11-03-creative-social-suite/testing/t12/dataset-api-qa2/report.md) acepta el transporte HTTP/TCP local y MCP real con 13/13 casos, sin reintentos. El editor de tablas está aceptado por [QA27 intento3](../roadmap/2026-11-03-creative-social-suite/testing/t12/dataset-editor-qa3/report.md), con 15/15 casos en tres tamaños de pantalla y tres auditorías de accesibilidad sin violaciones ni comprobaciones incompletas. Los gráficos siguen pendientes. El [contrato OpenAPI](../api/openapi.yaml) describe las once operaciones bajo `/api/v1/brands/{brand}/datasets`. Las rutas web usan `/brands/{brand}/studio/datasets` con sesión verificada y CSRF. Todas comprueban usuario y marca: acceder desde otra marca devuelve 404 aunque ambas pertenezcan al mismo usuario.

| Ruta relativa a la colección | Operación | Permiso API |
|---|---|---|
| colección | GET listar / POST crear | designs:read / designs:write |
| /{dataset} | GET metadatos / PUT reemplazar / DELETE archivar | designs:read / designs:write / designs:write |
| /{dataset}/restore | POST restaurar | designs:write |
| /{dataset}/revisions | GET historial | designs:read |
| /{dataset}/table | GET filas | designs:read |
| /import o /{dataset}/import | POST importar o reemplazar | designs:write |
| /{dataset}/export | GET descargar | designs:read |

Crear acepta `{name,table}`; reemplazar añade una `revision` positiva. La tabla tiene formato `{columns:[{id,label}],rows:[{id,values}]}`, con1–100 columnas y0–1000 filas. Las celdas admiten texto, números finitos o null. Se conservan espacios, Unicode, tipos e identidades; no se infieren números ni se ejecutan fórmulas. Cada reemplazo crea una revisión. Si otra sesión cambió la revisión esperada, devuelve409 y conserva los datos anteriores. Archivar y restaurar mantienen los snapshots históricos.

La importación multipart requiere `name`, `format` y `file`, además de `revision` cuando reemplaza un dataset. CSV y TSV admiten25.000.000 bytes y `header:true|false`; JSON tipado admite52.000.000 bytes y no acepta `header`. Un objeto donde se exige una lista se rechaza. XLSX y las fuentes conectadas siguen pendientes. Importar una tabla no crea una publicación social.

Listados e historial devuelven `pagination` con `current_page`, `per_page`, `total`, `last_page` y `next_page`. El tamaño de página va de1 a100 y es25 por defecto. Las filas usan `offset` de0 a1000 y `limit` de1 a100, con50 por defecto. La respuesta fija `revision` y `sha256` y devuelve `next_offset`. Sigue ese cursor conservando la misma revisión. El presupuesto de6MiB puede reducir las filas por respuesta; no salta filas ni trunca celdas.

Para descargar, selecciona `format=csv|tsv|json`. CSV y TSV usan `mode=spreadsheet` por defecto: anteponen un apóstrofo a todos los campos de texto, incluidas las etiquetas. Los números y null conservan su representación. `mode=text` mantiene el intercambio literal; una hoja de cálculo externa puede interpretar sus fórmulas. JSON conserva tipos e IDs y no acepta `mode` ni `header`. Las descargas son privadas, con `no-store`, `nosniff` y nombre generado desde ID y revisión. Si falta el snapshot o falla su integridad, devuelve503 sin sustituirlo por otra revisión.

La herramienta MCP `manage_studio_dataset` admite `list`, `get`, `create`, `replace`, `rows`, `history`, `import`, `export`, `archive` y `restore`. Requiere `brand_id` y, según la acción, `dataset_id`. Los IDs de estos ejemplos son ilustrativos: usa los que devuelvan tus llamadas.

```json
{"action":"create","brand_id":"01938900-0000-7000-8000-000000000012","name":"Ventas","table":{"columns":[{"id":"mes","label":"Mes"},{"id":"valor","label":"Ventas"}],"rows":[{"id":"enero","values":["Enero",120]}]}}
```

```json
{"action":"rows","brand_id":"01938900-0000-7000-8000-000000000012","dataset_id":"01938900-0000-7000-8000-000000000023","revision":1,"offset":0,"limit":50}
```

La acción MCP `import` recibe `text` en lugar de un archivo. `export` devuelve `download_url`, revisión, SHA y formato; el enlace requiere un bearer con `designs:read`. Los clientes con mensajes pequeños pueden usar la API multipart autenticada. Todavía no existe un protocolo de chunks para datasets. El catálogo actual contiene 69 herramientas y se obtiene acumulando páginas de 30 con `nextCursor`.

Los cuerpos JSON de datasets se limitan a53MiB antes de decodificar; el transporte MCP permite160MiB para envoltorios Unicode habituales. El dataset conserva su límite de52MB. Multipart requiere configurar el servidor para aceptar al menos64MiB. El ensayo TCP local aceptó una tabla JSON de52.000.000bytes mediante un envoltorio MCP de155.970.107bytes; PHP512MiB tuvo un pico de asignador465.567.744bytes. CSVmultipart25.000.000bytes también se comprobó porTCP. La aplicación no aumenta automáticamente la memoria de producción; estas pruebas no certifican FPM, proxy o VPS del usuario.

Si usas importaciones MCP grandes, configura también el límite POST y el proxy para al menos192MiB. El límite de64MiB de archivos cubre multipart; no cubre por sí solo el envoltorio Unicode de MCP. La guardia sigue aplicando su máximo160MiB antes de decodificar, aunque cambie Content-Type. La aplicación no modifica PHP ni el proxy automáticamente.


### Trabajar con tablas desde el estudio

La interfaz está validada localmente en navegador a 375, 768 y 1440 píxeles. Se abre con **Tablas de datos**, tanto en la biblioteca del estudio como dentro de un diseño. Cada marca conserva su propia biblioteca. La validación incluye edición, importación, historial, conflictos de revisión, archivo, descargas y protección ante respuestas tardías al cerrar o cambiar de marca.

1. Elige **Nueva tabla** o abre la importación de CSV, TSV o JSON tipado. CSV y TSV permiten indicar si la primera fila contiene encabezados. Los límites son1000filas,100columnas,25MB paraCSV/TSV y52MB paraJSON; XLSX y fuentes conectadas siguen pendientes.
2. Abre una celda, elige Texto, Número o Vacío y pulsa **Aplicar celda**. Los textos no se convierten automáticamente en números ni se ejecutan como fórmulas. El editor distingue un texto vacío de un valor null.
3. **Herramientas de tabla** reúne filas, columnas, reemplazo literal, relleno de vacíos, conversión con previsualización y transposición. La conversión indica las filas que no puede convertir y no aplica cambios parciales. Transponer conserva los encabezados como primera columna y admite hasta99filas de origen.
4. Usa **Guardar tabla** para crear una revisión. Si alguien ha guardado otra versión, se conserva tu borrador y puedes descargarlo antes de recargar la guardada. **Deshacer tabla** y **Rehacer tabla** conservan hasta30pasos de la sesión.
5. **Historial de revisiones** abre una versión fija en modo lectura. También puedes archivar/restaurar o usar **Duplicar tabla** para obtener una copia independiente. Las ventanas de filas/columnas permiten recorrer la tabla completa.
6. **Descargar tabla** obtiene la revisión guardada; **Descargar borrador JSON** conserva los cambios locales aplicados. CSV/TSV usan el modo seguro para hojas de cálculo por defecto; el modo fiel conserva los textos originales. JSON tipado conserva los tipos e identidades.

El diálogo avisa antes de descartar cambios. Una importación o edición de datos no crea una publicación ni añade todavía un gráfico al diseño.
