# Contrato del documento nativo v1

La versión 1 conserva este contrato. T-11 añade [v2 con datos temporales](t11-contract.md), con controles de timeline, audio y exportación MP4/GIF aceptados localmente en QA3; Linux/VPS siguen fuera de esa evidencia. Una actualización de v2 debe conservar `timeline`, transiciones y propiedades temporales de las capas. No se transforma a v1 para poder guardarla. La pista opcional `timeline.captions` sigue el [contrato de subtítulos](t11-captions-contract.md): servicio común web/API/MCP, intervalos globales, selección por ventanas de origen y render global después de transiciones. Su ausencia se conserva; solo un estilo vacío de una pista explícita se normaliza a `{fontFamily:"Arial"}`.

Contrato compartido de UI, API y MCP. JSON, máximo 2 MiB; 1–100 páginas; dimensiones de diseño enteras de 40–8000 px. Identificadores únicos de página/elemento de 1–64 caracteres ASCII alfanuméricos, guion o guion bajo. Geometría finita y acotada. Texto plano, nunca HTML ejecutable. El servidor rechaza documentos desconocidos o recursos ajenos.

El límite de bytes se mide sobre JSON UTF-8 canónico, sin escapar Unicode ni barras; los límites de caracteres cuentan puntos de código Unicode. Los grupos deben contener al menos un elemento. Estas reglas evitan aceptar documentos que después no pueden reabrirse en el editor.

```json
{"schema_version":1,"width":1080,"height":1080,"pages":[{"id":"page_1","name":"Página 1","background":"#ffffff","duration":5,"elements":[{"id":"title","type":"text","name":"Título","x":80,"y":100,"width":920,"height":120,"scaleX":1,"scaleY":1,"rotation":0,"opacity":1,"locked":false,"visible":true,"fill":"#111827","text":"Hola","fontFamily":"Arial","fontSize":64,"fontWeight":700,"fontStyle":"normal","textAlign":"left","underline":false,"lineHeight":1.2,"charSpacing":0}]}]}
```

Elementos iniciales: `text`, `rect`, `ellipse`, `triangle`, `line`, `path`, `image`, `video`, `group`. Propiedades comunes: `id`, `type`, `name`, `x`, `y`, `width`, `height`, `scaleX`, `scaleY`, `rotation`, `opacity`, `locked`, `visible`, `fill`, `stroke`, `strokeWidth`, `flipX`, `flipY`, `shadow`. Grupo contiene `elements` recursivos; profundidad máxima 8. Cada página tiene hasta 500 elementos, contando descendientes. Dimensiones no negativas; coordenadas de −32000 a 32000 en la página y de −32000 a 48500 en grupos. Escala 0.01–100, rotación −360–360, opacidad 0–1. IDs únicos en todo el documento.

Las posiciones de los hijos se miden desde la esquina superior izquierda de la caja de su grupo inmediato. En el plano centrado de Fabric, el origen de los hijos es `(-(width + strokeWidth) / 2, -(height + strokeWidth) / 2)`. Se incluye la mitad de `strokeWidth` en cada lado al calcular ese origen y el grupo no pinta borde. Por ejemplo, un grupo de 100 × 60 con `strokeWidth: 4` sitúa su origen en `(-52, -32)` en el plano centrado. Si el grupo está en `(80, 30)` sin otras transformaciones, el hijo con `x: 0, y: 0` empieza en `(80, 30)` en el lienzo. Se recomienda `strokeWidth: 0` en grupos.

Al reconstruir un fotograma parcial, el origen se conserva aunque solo se dibuje un hijo. La transformación del grupo se aplica al conjunto. La migración convierte las coordenadas centradas de las revisiones históricas en su sitio y crea una revisión nueva cuando cambia el documento actual. Los guardados con la revisión anterior reciben `409`.

`skewX` y `skewY` opcionales, -89–89 grados, preservan la transformación de una selección múltiple rotada y escalada no uniformemente. No se descartan al guardar o reabrir.

`fill`/`background`: color hexadecimal, gradiente lineal `{type:"linear",angle:0,stops:[{offset:0,color:"#ffffff"},{offset:1,color:"#7c3aed"}]}` o radial `{type:"radial",cx:0.5,cy:0.5,r:0.5,stops:[...]}` (`cx`/`cy` de 0 a 1 respecto a la caja del elemento o de la página, `r` de 0.01 a 2 respecto a su lado mayor; 2–12 paradas ordenadas). `shadow`: `{color:"#000000",blur:10,offsetX:0,offsetY:4}` o una lista de 1 a 4 sombras apiladas (la primera queda encima; útil para resplandores). `radius` opcional en rectángulos. `stroke` hexadecimal, o cadena vacía para ausencia.

El `angle` del degradado lineal se expresa en grados matemáticos sobre el lienzo, con Y positiva hacia abajo. De la primera parada a la última, 0° va de izquierda a derecha, 90° de arriba abajo, 180° de derecha a izquierda y 270° de abajo arriba. En CSS, `180deg` va de arriba abajo.

El texto admite hasta 10000 caracteres, una familia de hasta 100 caracteres sin CSS ni URL, tamaño 1–1000, estilo `normal|italic`, alineación `left|center|right|justify`, subrayado, interlineado 0.5–5 y espaciado -200–2000. `fontWeight` es un entero de 100 a 900 en múltiplos de 100. Si se omite, se usa 400. La regla se aplica en v1 y v2, también al estilo de gráficos y subtítulos.

`font_id` fija el archivo privado, incluso si está archivado. Sin ID, se busca primero una cara privada activa de la familia y peso exactos. Después se usa la biblioteca si la familia ofrece ese peso estático o lo incluye en su rango variable. Si no lo cubre y hay caras privadas activas de la familia, se elige el peso más cercano por distancia absoluta. A igual distancia gana el peso más alto. Entre archivos privados del mismo peso se prioriza el estilo solicitado y después el ID más bajo. Si solo existe la familia en la biblioteca, se usa su cara disponible. La última reserva son las fuentes del sistema.

Chromium puede sintetizar negrita al solicitar un peso superior al de la cara privada o estática. La resolución automática conserva la familia y el peso del documento. El editor, el render estático y AV, las miniaturas, las vistas previas y el registro de usos privados aplican la misma resolución.

La migración convierte los pesos históricos `normal` a 400 y `bold` a 700 en diseños, plantillas guardadas y revisiones. Los documentos nuevos o actualizados envían pesos numéricos.

Imágenes/vídeos: `asset_id` entero positivo, registrado en la misma marca; no aceptan URLs arbitrarias. `cropX`/`cropY` opcionales >=0. Filtros: `brightness`, `contrast`, `saturation` -1..1; `blur` 0..1; `grayscale`, `sepia`, `invert` booleanos. Vídeo añade `trimStart`, `trimEnd`, `volume` y `muted`. Rutas para preview se entregan en metadatos de recursos, fuera del documento.

`path` contiene comandos vectoriales `M,L,C,Q,Z` y sus coordenadas numéricas; no contiene SVG/XML libre. Líneas usan `x1,y1,x2,y2` opcionales. Los futuros tipos (tablas/gráficos/docs/timeline) incrementarán el contrato explícitamente; no se ejecutan clases de una librería a partir de JSON ajeno.

`mask` acepta formas y datos de trazado `d` en coordenadas locales en `image`, `video`, `rect`, `ellipse`, `triangle` y `path`. Los operandos de un trazado están entre −32000 y 32000 y los radios de arco entre 0 y 32000. La migración elimina las máscaras guardadas en `line`. `perspective` acepta `rotateX` y `rotateY` en imágenes, textos y rectángulos. Los [ejemplos de la guía API/MCP](../../guias/estudio-api-mcp.md#grupos-máscaras-y-perspectiva) enumeran sus tipos y límites.

Actualización: `{name,document,revision,is_template?,folder_id?}`. `revision` esperado obligatorio para modificar. El servicio guarda snapshot y aumenta revisión; versión incompatible responde 409. Exportación registra revisión existente, páginas elegidas en orden y archivos validados. Nunca se sobrescriben bytes de una exportación anterior.

El kit de marca admite `{palette:["#..."],fonts:["Arial"],logos:[media_id],guidelines:"...",voice:"..."}`. Los logos deben estar registrados en esa marca. Una plantilla de marca es un diseño marcado `is_template`. Instanciar o duplicar crea un documento y revisiones independientes.

Al instanciar una plantilla de sistema, el editor y MCP aplican `kit.fonts[0]` al rol de display y `kit.fonts[1] ?? kit.fonts[0]` al rol de texto. La familia debe estar disponible en la biblioteca o como fuente privada activa de la marca. Se conserva la fuente de origen si aplicar el kit compromete el espacio o el rol de la capa. Se mantienen los pesos de la composición y el documento deja que el render resuelva el archivo por familia y peso.

## Ampliación tipada de gráficos T12

La ampliación `type:chart` se especifica antes de implementación en [contrato de capa y recursos](t12-chart-element-contract.md). El campo chart conserva binding dataset/revisión/SHA y opciones/estilo tipados; no incrusta tablas ni geometría. Se mantiene2MiB y validación compartida UI/API/MCP. La implementación/aceptación integrada siguen pendientes; no se anuncia equivalencia ni exportaciónAV de gráficos por incorporar el schema.
