# Dirección de arte — plantillas de sistema del Estudio

> Ampliación pedida por el usuario el 2026-12-03: «buenas plantillas y de calidad». Sustituye el catálogo actual (64 plantillas generadas con cajas, círculos y Arial) por un catálogo más corto, con oficio editorial, que aguante comparación con Canva. Todo es diseño original: no se copian plantillas, fotos ni elementos de Canva ni de otros catálogos.

## Diagnóstico del catálogo actual

- Una sola tipografía (Arial, y en el servidor otra distinta) con tamaños de texto secundario demasiado pequeños (29-40 px en un lienzo de 1080).
- Composiciones planas: rectángulos de color, círculos translúcidos y mucho espacio vacío sin intención.
- Variación aparente: los 10 conceptos repiten la misma rejilla en cinco formatos; se ven iguales en miniatura.
- No usa lo que el Estudio ya sabe hacer: degradados lineales y radiales, sombras apiladas, rotación, trazados, máscaras, pesos 100-900 y animación de entrada.
- Georgia, Verdana, Trebuchet y Times no existen en el servidor: el editor y la exportación muestran tipografías distintas.

## Principios

1. **Tipografía primero.** Cada plantilla tiene un titular que domina (≥ 96 px en 1080 de ancho; display 140-260 px), un texto de apoyo legible (≥ 40 px en feed, ≥ 44 px en story) y una escala con contraste de peso (p. ej. 800 / 400).
2. **Rejilla y márgenes.** Margen exterior ≥ 72 px en feed/cuadrado; en story/reel se respeta la zona segura del preset (`format-presets.json`): nada legible en los 250 px superiores ni en los 340 px inferiores.
3. **Un gesto por plantilla.** Cada familia tiene un recurso visual reconocible (un número gigante, una diagonal, un sello girado, un brillo neón, un recorte de entrada…). Nada de decoración sin función.
4. **Profundidad controlada.** Degradados suaves, sombras apiladas en elementos protagonistas y como mucho tres colores más neutros por plantilla.
5. **Contraste accesible.** Texto normal ≥ 4,5:1 y titulares ≥ 3:1 sobre su fondo real, también al aplicar el kit de cualquier marca (la función de tinta legible ya existe y se reutiliza).
6. **Kit de marca.** La luminancia del primer color fija el tema oscuro por debajo de 0,1. El fondo `paper` y la tinta `ink` se eligen entre los neutros (saturación HSL < 0,25 o luminancia < 0,04 o > 0,9). Los roles `accent` y `pop` toman los colores vivos con mayor contraste sobre el fondo, a partir de 3:1. Neón conserva su fondo oscuro. Las tipografías `display` y `text` adoptan las fuentes de marca cuando caben en la composición.
7. **Movimiento en stories y reels.** Entrada escalonada (titular, apoyo, llamada) con `fade`, `slide_up` o `zoom`, 0,4-0,7 s, retardos de 0,15 s. Feed estático por defecto.
8. **Campos editables.** Titular, apoyo, llamada a la acción, cifras, fechas y nombres se declaran como campos de plantilla con nombre en español, para rellenarlos por MCP o en el editor.

## Biblioteca tipográfica del Estudio

Fuentes OFL empaquetadas (paquetes `@fontsource` / `@fontsource-variable`) que el editor y el render cargan desde los mismos ficheros, disponibles en todas las marcas sin subirlas:

| Rol | Familias |
|---|---|
| Sans de texto | Inter (variable 100-900), DM Sans |
| Sans display | Space Grotesk, Montserrat (variable), Unbounded |
| Condensada de impacto | Anton, Bebas Neue |
| Serif display | Fraunces (variable, con itálica), DM Serif Display, Playfair Display |
| Serif de texto | Lora |
| Manuscrita | Caveat |
| Mono | JetBrains Mono |

Las familias que no existen en el servidor (Georgia, Verdana, Trebuchet MS, Times New Roman) salen del selector y una migración las sustituye en los documentos por su equivalente de la biblioteca (serif → Lora, sans → Inter). Arial se mantiene como reserva neutra (en el servidor la cubre Liberation Sans, con métricas compatibles).

## Familias de plantillas

Cada familia se entrega en cuadrado 1080×1080, feed 1080×1350 y story/reel 1080×1920 (carruseles: feed, 3 páginas). Nombres y textos de ejemplo en español, verosímiles y neutros.

| # | Familia | Uso | Gesto visual | Tipografías |
|---|---|---|---|---|
| 1 | **Portada editorial** | Anuncio, novedad | Titular serif enorme a sangre con filete fino, antetítulo en versalitas espaciadas y número de «edición» | Fraunces 800 + Inter |
| 2 | **Neón** | Lanzamiento, tecnología | Fondo radial oscuro, titular con brillo neón (sombras apiladas sin desplazamiento), rejilla de líneas finas al 8 % | Unbounded 700 + Inter |
| 3 | **Cita** | Frase, reflexión | Comillas gigantes en acento al 100 %, cita en serif itálica, firma con filete | Playfair Display italic + Inter |
| 4 | **El dato** | Estadística, resultado | Cifra condensada de 260-420 px, unidad, barra de progreso y fuente del dato | Anton + DM Sans |
| 5 | **Lista con ritmo** | Consejos, pasos | Tarjetas numeradas con números grandes en acento y sombra suave | Montserrat 800 + Inter |
| 6 | **¿Cuál gana?** | Encuesta, versus | Diagonal partida en dos colores, insignia «VS» circular con sombra y dos opciones; en story deja libre la zona del sticker de encuesta | Bebas Neue + Inter |
| 7 | **Antes y después** | Transformación | Dos paneles enfrentados con etiquetas giradas y flecha de trazado | Space Grotesk 700 + Inter |
| 8 | **Cartel de evento** | Evento, directo | Bloque de fecha con día gigante, forma de entrada (rectángulo con muescas) y datos en mono | DM Serif Display + JetBrains Mono |
| 9 | **Oferta** | Promoción | Sello de estrella (trazado) girado −12°, precio tachado y precio nuevo en condensada | Anton + Inter |
| 10 | **Reseña** | Testimonio | Cinco estrellas de trazado, tarjeta con sombra apilada, avatar con iniciales | DM Sans 700 + Lora italic |
| 11 | **Carrusel educativo** | Guía en 3 páginas | Portada con gancho y flecha «desliza», interior numerado con progreso «2/3», cierre con «guarda y comparte» | Space Grotesk + Inter |
| 12 | **Suizo** | Mensaje rotundo | Rejilla de 12 columnas, bloque de color, titular sans muy pesado con interletraje negativo | Inter 900 + Inter 400 |

Además, para presentación y vídeo (1920×1080): portada, agenda y cierre en el estilo **Suizo**, y una tarjeta de título en el estilo **Neón**.

## Plantillas de marca (aipocalipsis)

Se recrean como plantillas de la marca 1 (no de sistema) dos diseños propios del usuario en Canva, «Tu historia - WHICH COLOR WINS?» (story) y «LIBRE Instagram post», copiando composición y textos con las fuentes y la paleta del kit de la marca, sin imágenes ni elementos de Canva.

## Control de calidad

- Hoja de contactos generada por script con el render real (todas las plantillas, todas las páginas) revisada a ojo antes de cada entrega.
- Test automático: cada plantilla se crea, valida y renderiza; ningún texto se sale de su caja ni de la zona segura del preset; contraste mínimo de cada texto sobre su fondo.
- Prueba en producción con `preview_design` de una plantilla por familia aplicada con el kit de aipocalipsis.

Compila los renderers con `node scripts/studio/build.mjs` y ejecuta `node scripts/studio/template-sheet.mjs <directorio>`. Puedes añadir `--key educativo-historia` o `--kit <archivo.json>` para filtrar el catálogo o aplicar un kit con la misma estructura que acepta `createFromTemplate`. Cada celda del PNG está rotulada con la clave y la posición de su página. `npm run studio:templates` recompila el catálogo que lee MCP. Este paso también forma parte de `npm run build`.

El test abre cada página en reposo con el render de exportación. Compara el ancho y la altura que calcula el Textbox de Fabric con la caja declarada. Usa una máscara de glifos del mismo motor para contrastar sus píxeles con los márgenes de `format-presets.json`, con un píxel de tolerancia geométrica. Para medir el contraste, compara el PNG con una segunda composición de la escena donde se oculta solo el texto evaluado. Toma la relación de luminancias más baja en los píxeles plenamente cubiertos por el glifo para admitir degradados, transparencias y capas superpuestas sin contar bordes antialias. Evalúa el umbral por tamaño efectivo y ejecuta las mismas comprobaciones con las paletas originales y con tres kits de marca, incluida la paleta completa de aipocalipsis.
