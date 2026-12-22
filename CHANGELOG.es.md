# Registro de cambios

Los cambios relevantes del proyecto se documentan en este fichero.
El formato sigue [Keep a Changelog](https://keepachangelog.com/es-ES/1.1.0/).

## [Sin publicar]

### Changed — librerías al día

- Laravel 13.49, Vue 3.5.48, Vite 8.4.5, Playwright 1.66, el runtime de Python del Estudio y las acciones de CI pasan a su última versión compatible. `composer audit` ya no necesita excepciones.
- `laravel/passkeys` 0.3: las passkeys nuevas funcionan en iOS sin el error de identificador, las ya registradas siguen valiendo y la auditoría conserva la causa de cada rechazo.
- Inertia 3 en el servidor y en el navegador: axios deja de formar parte de la aplicación y los fallos de servidor y de red se atienden en un único sitio.
- Tailwind 4, configurado en la propia hoja de estilos. Las casillas de toda la aplicación comparten un único estilo con el color de acento. Los navegadores mínimos pasan a ser Safari 16.4, Chrome 111 y Firefox 128.
- El mínimo pasa a PHP 8.4, que exigen Pest 5 y Symfony 8. TypeScript sigue en la 6 hasta que `vue-tsc` admita la 7.
- Al desplegar hay que ejecutar `setup-runtime.py --download-model` para actualizar el Python del Estudio.

### Changed — Cifras de YouTube aparte

- El resumen, «Todas las marcas», los informes, los CSV, el correo semanal, las campañas, el reciclado, las etiquetas sugeridas y los objetivos de toda la marca dejan de sumar YouTube con otras redes. Cada canal tiene su apartado, así que los totales de la web coinciden con los del MCP y la API. No se borra ningún dato.
- La página de YouTube es de un canal, con un selector si la marca tiene varios. En los informes, su apartado y sus publicaciones destacadas también van por canal.
- Las cifras que la aplicación calcula con datos de YouTube llevan un aviso en la web, los informes, los CSV y el correo. Los competidores de YouTube se pueden ordenar, pero no llevan puestos.
- Los CSV de estadísticas y de publicaciones añaden una última columna `nota`. El de competidores de YouTube cambia `Posición` por `Nota`.
- La migración `2026_12_22_190000` vacía la última lectura de los objetivos de toda la marca para calcularla de nuevo sin YouTube.

### Changed — YouTube, solo desde la web

- El MCP, la API y los webhooks dejan de leer y cambiar cuentas, publicaciones, comentarios, competidores y estadísticas de YouTube. Lo que lo incluye responde 403 y `web_only_networks` avisa de lo que falta. La web no cambia y lo programado se publica igual.
- Los totales, las comparaciones y los informes que se piden por el MCP o la API se calculan sin YouTube. La lista de informes de la web marca esos informes con «Sin YouTube».
- El calendario por suscripción (.ics) conserva la programación de YouTube, pero ya no muestra el estado que devuelve.
- El párrafo de IA del resumen semanal no recibe cifras de YouTube. El correo las conserva y lo aclara.
- Los webhooks pendientes con eventos de YouTube se cancelan sin enviarse.
- Migración `2026_12_22_180000`: `reports.audience`.

### Added — crear diseños en lote en el Estudio

- De una tabla pegada, un CSV o una tabla guardada en la marca salen tantos diseños como filas y, si se quiere, un borrador por diseño con cuenta, texto y fecha. El asistente enseña vistas previas antes de crear nada y nunca publica. También en la API y en MCP (`batch_designs`).
- Variables opcionales: `STUDIO_BULK_MAX_ROWS`, `STUDIO_BULK_MAX_ACTIVE_RUNS` y `RETENTION_STUDIO_BULK_RUNS_DAYS`.

### Added — galería de plantillas del Estudio

- `/studio/templates` reúne las plantillas con búsqueda, categorías, formatos y vista previa con los colores de la marca. La API añade `GET /api/v1/design-templates` y el parámetro `template` al crear un diseño.
- Una plantilla propia puede dejar de serlo desde la web, la API y MCP.

### Changed — Recursos

- Un único selector para el compositor, SmartLinks, Sitios, la imagen de la marca, el Estudio y Canva. Buscar sin carpeta elegida abarca toda la marca.
- El gestor permite selección múltiple, arrastrar, descargar, mover, renombrar, importar desde una dirección, Google Drive o GIF a la carpeta abierta y añadir un archivo a otra marca.
- Lo que está en uso no se borra y se dice dónde se usa. Lo ya publicado no impide borrar un archivo.
- Las descargas del Estudio caducan a los 30 días (`STUDIO_EXPORT_FILES_DAYS`; 0 = no caducan). Se pueden volver a generar.

### Changed — publicación, colas y conectores

- Un mapa único de colas en `config/queue.php`. Dejan de leerse `SOCIAL_REFRESH_QUEUE`, `SOCIAL_AUTOLISTS_QUEUE`, `GOALS_QUEUE`, `GOALS_MAIL_QUEUE`, `WEBHOOK_QUEUE`, `PUSH_QUEUE` y `PUBLISH_COMMENT_QUEUE`.
- Los conectores comparten cliente HTTP, OAuth y lectura de archivos. Los vídeos de LinkedIn se suben por partes y siguen donde se quedaron.
- Permiso nuevo `reports:read`, que reciben las claves que ya tenían `reports:write`.
- La entrega de webhooks y las instantáneas de métricas tienen un plazo de conservación configurable.

### Changed — despliegue, copias y CI

- Un despliegue o una vuelta atrás a medias no abre la web con código y dependencias que no encajan. El script espera a los trabajos en curso e impide dos despliegues a la vez.
- `backup.sh` y `restore.sh` necesitan PHP CLI (`PHP_BIN`, por defecto `php8.5`). La restauración admite contraseñas con cualquier carácter.
- La CI usa PHP 8.5, prueba las migraciones también en MySQL y falla si se omiten más pruebas de las previstas. El nocturno avisa si falla.

### Changed — un Estudio más ligero

- Un diseño de la papelera se puede eliminar para siempre en la web, la API y MCP. Sus archivos de Recursos y las publicaciones no se tocan.
- Guardar, abrir y exportar un diseño consultan menos la base de datos y usan menos memoria. Los archivos del Estudio se guardan en la caché del navegador y el permiso se comprueba en cada uso.

### Changed — interfaz común

- Los diálogos, los formularios en línea, las tarjetas del calendario y las peticiones usan las mismas piezas en toda la aplicación.
- La letra de la interfaz se sirve desde la propia aplicación, sin llamar a Google. La página publica solo las rutas que usa la interfaz.

### Fixed — publicaciones duplicadas o detenidas

- Reintentar no publica dos veces: se busca antes lo ya publicado y, si la red no deja comprobarlo, decide la persona.
- Las autolistas y las series avisan cuando dejan de publicar, y conservan la hora local al cruzar un cambio de hora.
- La misma respuesta al mismo comentario no se envía dos veces.

### Fixed — identidad de marca y plantillas del Estudio

- Aplicar la identidad de marca mantiene legibles los textos y conserva lo elegido a mano. Los textos de las plantillas caben también con otras fuentes.
- Los campos admiten tildes, eñes, espacios y tablas, y los mal escritos se avisan.
- Las miniaturas de imágenes transparentes dejan de verse con fondo negro y se rehacen solas si faltan.

### Fixed — interfaz

- Sitios, SmartLinks, el compositor y la bandeja conservan lo que se escribe mientras responde el servidor, y salir con cambios pregunta antes.
- Los errores del servidor, los cortes de red y las versiones nuevas se explican en un aviso propio en castellano.
- Una búsqueda pendiente en la galería no impide abrir el diseño recién creado.

### Security — cuentas, invitados y límites

- Cambiar la contraseña cierra las demás sesiones. Cambiar el correo, crear una clave de API o autorizar un cliente MCP pide confirmar la identidad.
- Los diseños solo se comparten con cuentas de correo verificado, y retirar un acceso alcanza a las copias que hizo esa persona.
- La web, la API y MCP aplican los mismos límites de uso, y el tamaño máximo de las peticiones es pequeño por defecto.
- Se actualizan `phpseclib` a 4.0.5, `league/commonmark` a 2.11.1 y `parse5` a 8.1.1 por vulnerabilidades conocidas.

### Fixed — IA de imágenes con Google

- La generación de imágenes con Google pide JPEG, el único formato de salida que admite la API Interactions. Antes cada petición fallaba con «El proveedor rechazó la petición».

### Changed — Identificadores públicos de recursos

- **Cambio incompatible.** Las rutas web, la API, MCP, los cuerpos de webhooks y las referencias de los documentos del Estudio usan cadenas UUID v7 como identificadores públicos. Los identificadores enteros dejan de aceptarse. Los enlaces antiguos de correo y los marcadores que contienen un identificador entero dejan de funcionar.
- Las rutas web y API restantes que esperan un UUID devuelven 404 ante identificadores mal formados antes de comprobar la autenticación. La restricción incluye la ruta para marcar una notificación como leída.

### Added — máscaras y perspectiva en el Estudio

- Las imágenes, vídeos y formas admiten máscaras de trazado SVG, estrella, polígono y corazón. Las imágenes, textos y rectángulos admiten perspectiva en los ejes X e Y desde **Propiedades** y MCP.

### Fixed — posición de capas en grupos del Estudio

- Las coordenadas de cada hijo se miden desde la esquina superior izquierda de su grupo. Una migración conserva la posición visual de los diseños y revisiones guardados.

### Changed — plantillas de sistema del Estudio

- El Estudio reúne 40 plantillas en 12 familias editoriales con composiciones por formato, campos editables y entradas escalonadas en historias. `create_design` admite una clave del catálogo y aplica el kit de marca.

### Added — formatos por red en el Estudio

- El editor y `create_design` comparten 16 formatos con tamaños y márgenes de zona segura. `tools/list` muestra las claves y las medidas admitidas por `preset`.

### Fixed — dirección de las animaciones de entrada

- La clave `slide_*` indica la dirección del movimiento en el editor, la vista previa y la exportación. Con `slide_up`, el objeto entra desde abajo y sale hacia arriba. El selector indica el origen de cada entrada.

### Added — pesos tipográficos en el Estudio

- El inspector admite pesos de 100 a 900. Editor, vistas previas y exportaciones eligen el archivo de marca por familia y peso, y `font_id` permite fijar un archivo concreto.
- Los documentos usan `fontWeight` numérico. Una migración convierte los valores guardados `normal` y `bold` a 400 y 700, respectivamente.

### Added — audio y tipografías desde URL en el Estudio

- `manage_studio_audio` y `manage_studio_font` admiten `import_url` para descargar y validar archivos desde URLs públicas sin pasar el binario por MCP. La descarga comparte las protecciones de la importación de media.

### Added — vista previa del Estudio por MCP

- `preview_design` devuelve una imagen de una página guardada, de una exportación lista o de un fotograma de MP4/GIF, con lado máximo configurable.

### Fixed — MP4, GIF y vistas previas de plantillas del Estudio

- Las exportaciones MP4 y GIF funcionan en Linux: el worker rechazaba la prueba de memoria del cgroup v2 que emite el supervisor (`cgroup-v2`) y toda fase audiovisual terminaba en «El entorno audiovisual no está disponible».
- Las vistas previas de las plantillas del sistema vuelven a cargar cuando el kit usa tipografías propias de la marca.

### Added — degradado radial y sombras apiladas en el Estudio

- Los rellenos y fondos aceptan degradado radial (`{type: "radial", cx, cy, r, stops}`) y cada elemento admite hasta 4 sombras apiladas para resplandores neón, en el editor, el MCP y todas las exportaciones. El inspector permite elegir el tipo de degradado y añadir o quitar sombras.

### Fixed — exportaciones del Estudio en producción

- El despliegue sustituye también `node_modules`: antes el render del Estudio seguía con el Playwright anterior y todas las exportaciones de imagen y miniaturas fallaban. El log del servidor registra ahora el detalle del fallo del renderizador (`studio.render_failed`).

### Changed — integración del Estudio y Planificación (`2026-11-11-audit-hardening`)

- Estudio aparece después de Planificación en la navegación, incluye Canva e indica la vista activa. Al abrir un diseño propio, el selector cambia a su marca (T-103).
- Edita colores, tipografías, logotipos, marca de agua, voz y guía de estilo en la pestaña Identidad de la marca. El compositor y el Estudio usan esa guía y comparten el cupo diario de IA para texto e imágenes (T-104).
- Estudio y Planificación comparten el acento, los controles y los estados vacíos. Al cerrar un desplegable con Escape, el foco vuelve al botón que lo abrió (T-102, T-107).

### Changed — modo oscuro en las páginas y el Estudio (audit-hardening, T-98)

- El tema elegido se aplica a las páginas sociales, los gráficos de analítica y los controles del Estudio. Los diseños conservan sus colores en el lienzo, las vistas previas y las exportaciones.

### Added — tema claro, oscuro o del sistema (audit-hardening, T-97)

- Elige el tema en Perfil → Apariencia. La cuenta conserva tu elección y la navegación, los diálogos, los avisos y los controles comunes adoptan la paleta.

### Added — atajos, preferencias de avisos y primeros pasos (audit-hardening, T-96)

- Navega con el teclado, elige dónde recibes cada tipo de aviso y empieza, salta o repite la guía de primeros pasos.

### Added — catálogo de plantillas del Estudio (audit-hardening, T-95)

- El Estudio añade 50 plantillas editables en cinco formatos, con carruseles y 25 diseños con animaciones de entrada y salida. Busca por nombre o categoría, filtra por formato y crea un diseño con los colores y la tipografía de tu marca.

### Added — animaciones por objeto en el Estudio (audit-hardening, T-94)

- En la línea de tiempo del Estudio, selecciona un clip y dale una animación de entrada y/o de salida: fundido, deslizamiento desde o hacia cualquier lado, o zoom, con duración (0,1–10 s), retardo y curva de suavizado (lineal, acelera, frena, suave). La animación se ve en el clip de la línea de tiempo, en la previsualización al mover el cabezal, en el vídeo MP4/GIF y en la imagen exportada en el instante elegido, así que el fotograma exportado coincide con la previsualización. La entrada y la salida deben caber en el tiempo visible del objeto; al acortar un clip se descartan las fases que ya no caben. Los diseños sin animaciones se renderizan exactamente igual que antes.

### Added — plan de contenido en lenguaje natural (audit-hardening, T-93)

- La nueva página Plan de contenido (Planificación → Plan de contenido) convierte un briefing en lenguaje natural, como «la semana que viene, 3 posts sobre el lanzamiento de X, por la mañana», en un lote de publicaciones de texto con fecha redactadas por el asistente IA. Mientras revisas no se crea nada: cada publicación propuesta muestra su fecha, cuentas y texto, y puedes editarla, desmarcarla o cambiar sus cuentas antes de confirmar. Un texto que no cabe en el límite de una red se marca para que lo edites, nunca se recorta. Al confirmar, el servidor lo comprueba todo de nuevo y crea solo lo que elegiste, como borradores con su fecha o programadas, todo o nada; un doble clic en «Confirmar» nunca crea el lote dos veces. Solo se usan las cuentas de la marca actual que publican texto sin imágenes (Bluesky, Mastodon, Threads, LinkedIn, Facebook, Telegram); el resto se lista con su motivo. Comparte el cupo diario de IA con el resto del asistente y muestra un mensaje claro si la IA no está configurada.

### Added — reciclado inteligente de mejores posts (audit-hardening, T-92)

- La nueva página Planificación → Reciclado de posts propone, por marca, tus publicaciones ya publicadas que mejor funcionaron para volver a publicarlas. Se ordenan por engagement (interacciones entre visualizaciones, la misma medida del panel, así que se pueden comparar entre redes) y solo aparecen si su cuenta sigue conectada, se publicaron hace al menos 14 días y tienen al menos 100 visualizaciones. El mismo contenido no se vuelve a proponer antes de 60 días desde su última publicación o reciclado, incluidas las copias recicladas que sigan en borrador o programadas. «Reciclar» crea un borrador con el mismo texto, archivos y cuentas para que lo revises (nada se publica solo); «Descartar» oculta la propuesta hasta que pase ese intervalo. La página muestra las cifras de cada propuesta y por qué el resto se ha quedado fuera.

### Added — marca de agua automática y exportación en lote (audit-hardening, T-91)

- Configura una marca de agua por marca en Identidad de marca: elige uno de los logotipos de la marca, su posición (esquinas o centro), opacidad, tamaño y margen, y actívala o desactívala. Las exportaciones de imagen que genera el servidor (PNG, JPG y WebP, por la API o con la nueva exportación en lote) llevan el logotipo superpuesto automáticamente, y cualquier exportación puede prescindir de ella. La nueva acción «Exportar en lote» del editor convierte un diseño en una imagen por cada formato que elijas (cuadrado, 4:5, historia, horizontal…) de una sola vez; cada archivo se guarda en la biblioteca de la marca con su tamaño y con la marca de agua si está activa, y repetir el lote nunca duplica archivos. El diálogo Exportar indica si la imagen lleva marca de agua y permite desactivarla en esa exportación.

### Added — fechas señaladas y feed .ics del calendario (audit-hardening, T-90)

- El calendario muestra ahora un conjunto inicial de fechas señaladas de marketing (Año Nuevo, San Valentín, Día de la Mujer, Día del Padre y de la Madre en España, Día del Libro, Halloween, Black Friday, Cyber Monday, Navidad…), diferenciadas de tus publicaciones en las vistas semana, mes y lista; puedes ocultarlas desde el panel del calendario y se recuerda en tu cuenta. El mismo panel crea un enlace de suscripción secreto (.ics) para ver tus publicaciones programadas y publicadas, y las fechas señaladas si están visibles, en Google Calendar, Outlook o Apple Calendar. El enlace se muestra una sola vez, solo contiene tus propias publicaciones (un resumen corto: marca, redes, estado y el inicio del texto), se puede regenerar (el anterior deja de funcionar) o revocar cuando quieras, se revoca solo al cambiar o restablecer la contraseña, y nunca se indexa ni se cachea. El listado definitivo de fechas está pendiente de confirmar.

### Added — acortador propio con clics (audit-hardening, T-89)

- Acorta cualquier dirección web en un enlace tuyo (`/s/CÓDIGO`) desde SmartLinks → Enlaces cortos, o marca «Acortar el enlace y contar sus clics» en el generador de UTM del compositor. Cada enlace muestra sus clics de hoy, de los últimos 7 días, el total y el desglose por día (días UTC). Puedes desactivarlo (quien lo abra verá una página clara de «enlace desactivado» y no se cuenta nada) y reactivarlo, o borrarlo. Solo se guarda el número de clics por día: sin IP, navegador ni datos personales; las peticiones HEAD y la precarga del navegador (que se anuncian como tal) no cuentan. Solo se aceptan destinos http y https; hasta 500 enlaces por cuenta.

### Added — autolistas desde RSS (audit-hardening, T-88)

- Una autolista puede tomar un feed RSS o Atom como fuente (indícalo al crearla o con «Guardar feed» en la lista). Cada vez que se genera la lista, las entradas más recientes del feed entran en la cola como publicaciones con el título y el enlace, sin duplicados, aunque las quites de la cola o se edite el feed; la primera vez solo se encolan las 3 más recientes. El texto se acorta por palabras para caber en el límite de cada red (el enlace nunca se corta). Un feed privado, enorme o lento se rechaza, y la última comprobación y el error, si lo hay, se ven en la lista.

### Added — Mastodon y Telegram (audit-hardening, T-87)

- Conecta una cuenta de Mastodon (la dirección de tu instancia y un token de acceso personal) y un canal de Telegram (el token de un bot de BotFather y el canal, con el bot como administrador con permiso para publicar) desde Conexiones, con el mismo formulario de credenciales que Bluesky. Publica texto e imágenes en Mastodon (texto alternativo, visibilidad por publicación y los límites propios de tu instancia de caracteres, imágenes y peso, que se refrescan a diario) y texto o una sola foto con pie en Telegram, con el límite correcto de cada uno; aparecen en el compositor con sus contadores. Los tokens se guardan cifrados y nunca se registran. La comprobación con cuentas reales sigue pendiente.

### Added — resumen semanal y preferencias de avisos (audit-hardening, T-86)

- Recibe cada lunes por la mañana (en la zona horaria de tu marca principal) un resumen con los seguidores, visualizaciones, alcance, interacciones, publicaciones publicadas y la mejor publicación de la semana anterior de cada marca, comparados con la previa, como aviso en la aplicación (y por push si lo tienes activado) y por correo si activaste los avisos por correo, con un enlace de baja de un clic. Las marcas sin datos salen como «sin datos». Viene apagado por defecto; un párrafo opcional escrito con IA (solo si el asistente está configurado) envía únicamente el nombre de tus marcas y las cifras agregadas. Las nuevas preferencias de avisos, en Notificaciones del navegador, permiten activar o desactivar el resumen y el recordatorio de publicación manual (encendido por defecto); el aviso de «es la hora» se envía siempre.

### Added — búsqueda global y paleta de comandos (audit-hardening, T-85)

- Pulsa Ctrl+K (Cmd+K en macOS) o el botón Buscar de la cabecera para abrir una paleta que se maneja con el teclado y encuentra al momento las páginas y acciones de la aplicación y, desde dos letras, tus publicaciones, marcas, archivos de la biblioteca, diseños del Estudio, campañas, plantillas, sitios y smart links, con la marca, la fecha en la zona horaria de la marca y el estado. Solo devuelve lo que ya ves en el resto de la aplicación (como aprobador de una marca ajena, las publicaciones pendientes de tu aprobación y los diseños de esa marca), con un máximo de 5 resultados por tipo y 20 en total.

### Added — exportación completa de datos (audit-hardening, T-84)

- Descarga un ZIP con todos tus datos desde Perfil → Exportar mis datos: marcas, publicaciones con destinos y textos, campañas, informes y sus PDF, los ficheros de la biblioteca, diseños del Estudio y sus exportaciones, sitios, smart links, plantillas y objetivos, en JSON legible y un manifiesto con el SHA-256 de cada fichero. Elige si incluir los archivos de media (un ZIP solo de datos es mucho más pequeño; hasta 20 GB, con ZIP64). Se prepara en segundo plano, te avisa en la aplicación (y por correo si falla y tienes activados los avisos por correo) y el enlace de descarga está firmado, caduca a los 10 minutos y solo sirve con tu sesión. Nunca incluye credenciales, datos de otras personas ni los comentarios de terceros del buzón; el ZIP se borra a las 72 horas.

### Added — importación masiva de publicaciones por CSV (audit-hardening, T-83)

- Importa muchas publicaciones a una marca desde un CSV: revisa cada fila con sus errores antes (no se crea nada) y confirma para crear solo las válidas, con la misma validación que el compositor. Descarga un CSV de ejemplo desde la página; los límites son 200 filas y 1 MB. Una confirmación solo se puede usar una vez, así que un doble clic nunca duplica publicaciones.

### Added — adaptar el texto a cada red con IA (audit-hardening, T-82)

- Adapta el texto común a cada red elegida con una sola petición a la IA y revisa una versión por red antes de aplicarla; las versiones que superan el texto o los hashtags de su red se rechazan, no se recortan. Genera desde el compositor el texto alternativo de una imagen y edítalo antes de guardar. Con el asistente sin configurar, ambos botones quedan inactivos y explican por qué.

### Added — avisos del navegador (audit-hardening, T-81)

- Instala la aplicación desde navegadores compatibles y activa avisos push genéricos por dispositivo. Las suscripciones se cifran y se pueden revocar; el envío usa VAPID, reintentos acotados y elimina las suscripciones caducadas. La aceptación real en HTTPS y dispositivos sigue pendiente.
- Corregido: los envíos reales de push y de webhooks nunca salían del servidor (el cliente HTTP cambiaba a un manejador que rechaza la IP fijada). Ahora la respuesta se descarta sin leerla.

### Added — webhooks salientes firmados (audit-hardening, T-80)

- Configura receptores HTTPS de tus marcas para eventos de publicación e inbox. Envía firmas HMAC con marca de tiempo, reintentos acotados, protección de URLs, recuperación de cola y estado visible; el secreto permanece cifrado y privado.

### Added — objetivos y alertas (audit-hardening, T-79)

- Crea, edita y pausa objetivos por marca o cuenta propia. La evaluación diaria local avisa de hitos, caídas y caducidades conocidas una vez por regla o periodo; las métricas ausentes siguen desconocidas y el correo opcional respeta las preferencias del usuario.

### Added — estado del sistema para operadores (audit-hardening, T-78)

- Los operadores verificados autorizados por el servidor pueden consultar salud, sondas de trabajadores, caducidades agregadas y cuotas con su fecha. Los datos desconocidos o fallidos se explican sin exponer credenciales ni consultar las APIs sociales.

### Added — duplicar publicaciones (audit-hardening, T-77)

- Duplica publicaciones guardadas o publicadas como borradores independientes en la misma marca u otra propia. Conserva contenido y media compatibles, explica los destinos omitidos y reinicia el historial y las elecciones ligadas a la cuenta o a cada publicación.

### Added — propuesta de mejor hora (audit-hardening, T-76)

- Usa las métricas de la marca para rellenar una fecha futura en el compositor o abrir uno nuevo desde el calendario. Si faltan datos, se explica el motivo y se conserva la fecha actual.

### Added — historial de actividad (audit-hardening, T-75)

- El menú de cuenta permite consultar el historial de actividad, paginado y filtrable por marca, usuario, acción y fechas. Muestra la actividad personal y la atribuida a marcas propias, junto con el plazo de conservación configurado.

### Fixed — filtros de la bandeja (`audit-hardening`, T-68)

- La casilla «Solo ocultos» refleja el filtro activo al abrir o recargar una URL de la bandeja. Al desmarcarla vuelven a aparecer todos los comentarios.

### Changed — permisos de archivos e IA del Estudio (`audit-hardening`, T-108)

- REST y MCP usan `media:read` y `media:write` para la biblioteca y `designs:ai` para la IA del Estudio. La migración actualiza los permisos de claves existentes y autorizaciones OAuth pendientes.

### Fixed — vistas previas de informes y búsqueda del calendario (`audit-hardening`, T-65)

- Al cambiar de marca se cancela la vista previa pendiente para que el informe anterior no reaparezca. El campo de búsqueda del calendario tiene un nombre accesible.

### Changed — aprobadores de marca y diseños de Estudio (audit-hardening, T-105)

- Los aprobadores invitados pueden revisar diseños de su marca y decidir en la bandeja de Aprobaciones. HTTP y MCP usan `approver` en las invitaciones. Actualiza los clientes que envían la clave anterior.

### Fixed — cargas y contexto del editor de Estudio (`audit-hardening`, T-63)

- Estudio pone en cola los archivos elegidos mientras se ocupa el lienzo y conserva cada carga de audio recuperable para reintentar. Si cambia el diseño o la marca, el editor anterior deja de aceptar cambios y de enviar guardados. Los diálogos de presentación y gráficos usan los controles compartidos.

### Added — rotación de la clave de aplicación (`audit-hardening`, T-70)

- `app:reencrypt` permite simular y recifrar las credenciales de redes, Canva y doble factor tras cambiar la clave de aplicación.

### Fixed — ancho y autoguardado del editor de Estudio (`audit-hardening`, T-62)

- El editor de Estudio usa todo el ancho disponible. Al salir, se cancelan los autoguardados pendientes.

### Fixed — cronología y rutas de tablas de Estudio (`audit-hardening`, T-61)

- Estudio reutiliza el plan compilado de la cronología. Las acciones de las tablas funcionan cuando la aplicación se instala en un subdirectorio.

### Added — archivos compartidos en el compositor y Estudio (`audit-hardening`, T-106)

- Sube un archivo una sola vez y úsalo en el compositor y en Recursos de la marca. Abre una imagen en Estudio en otra pestaña para conservar el borrador abierto.

### Added — vínculo entre Estudio y publicaciones (`audit-hardening`, T-101)

- Reexportar un diseño vinculado actualiza la publicación editable y conserva sus adjuntos independientes. Las imágenes y los vídeos importados de Canva aparecen en Recursos de la marca y reutilizan el recurso si coincide el contenido.

### Fixed — accesibilidad de formularios y pestañas (`audit-hardening`, T-60)

- Los errores de validación se anuncian junto a su campo o grupo. Las pestañas de Calendario, MCP, Studio y el compositor admiten flechas, Inicio y Fin.

### Fixed — listas paginadas (`audit-hardening`, T-59)

- La papelera, las plantillas de publicación, los avisos, los informes y los diseños muestran el total y permiten recorrer todo el listado.

### Fixed — avisos de la aplicación (`audit-hardening`, T-58)

- La aplicación usa un aviso común para confirmar acciones y mostrar errores, incluidas la creación de diseños y la gestión de API keys.

### Changed — confirmaciones accesibles (`audit-hardening`, T-57)

- Las acciones destructivas y el aviso de primer comentario duplicado usan un diálogo común. Los botones nombran la acción, el foco entra en «Cancelar» y Escape cancela la acción.

### Changed — actualización de estados e IA del compositor (`audit-hardening`, T-55)

- Informes y Canva pausan la actualización cuando se oculta la pestaña y permiten reanudarla manualmente al llegar al límite. El compositor comparte el estado y la cuota del asistente.

### Fixed — foco de los diálogos (`audit-hardening`, T-56)

- Los diálogos de Studio, el perfil, el compositor y el calendario comparten el manejo del foco y del cierre con Escape. Al cerrar, el foco vuelve al control que abrió el diálogo si sigue disponible.

### Changed — horas de marca y textos (`audit-hardening`, T-54)

- La interfaz muestra las fechas y horas en la zona de la marca. Los contenidos guardados se agrupan en «Plantillas de publicación» y los archivos siguen en «Biblioteca».

### Changed — carga del editor de Estudio (`audit-hardening`, T-52)

- El editor carga cada diálogo al abrirlo por primera vez y carga la biblioteca de PDF al generar un PDF. Los fallos de carga muestran un mensaje legible y permiten seguir usando el editor.

### Changed — workers de cola (`audit-hardening`, T-49)

- Activa el worker `studio-render` antes de actualizar para procesar IA, imágenes y exportaciones estáticas. Redis espera al menos 180 segundos antes de volver a entregar un trabajo.

### Changed — analítica (`audit-hardening`, T-47)

- El panel, la exportación, los informes y MCP identifican el campo de fecha incorrecto o el rango inválido con mensajes coherentes. El panel por marca reutiliza los snapshots diarios y los vuelve a consultar tras recoger datos de esa marca.

### Fixed — subidas reanudables (`audit-hardening`, T-37)

- TikTok y YouTube aplazan el siguiente trozo cuando la pasada de subida agota su tiempo, también si el margen mínimo configurado es cero.

### Changed — publicación en Instagram (`audit-hardening`, T-36)

- Un contenedor de Instagram que termina en error o caduca deja la publicación fallida con un código que indica la causa (`contenedor_error`, `contenedor_caducado`) en vez del genérico `rechazada`, igual que Threads.

### Changed — API v1 y MCP, cambios incompatibles (`audit-hardening`, T-28/T-29)

- `POST /api/v1/posts` pasa a `POST /api/v1/brands/{brand}/posts` y `POST /api/v1/series` a `POST /api/v1/brands/{brand}/series`: la marca va siempre en la ruta.
- La paginación de posts, media, comentarios y diseños (API y MCP) es por cursor (`limit`, `cursor`, `has_more`, `next_cursor`); desaparecen `page`, `before_id` y `total`.
- Un estado que no admite la operación (p. ej. borrar una publicación ya publicada) responde 409; 422 queda para errores de entrada.
- Los límites de ritmo por ruta tienen ahora su propio contador y se configuran en `config/rate_limits.php`.
- Un `PUT` del SmartLink sin `published` ya no lo publica.
- Un único OpenAPI (`docs/api/openapi.yaml`) describe toda la API.

### Added — opciones de publicación y estudio (`audit-hardening`, T-34/T-35)

- **T-34 — Opciones de publicación: portada LinkedIn, lugares IG, `place` FB, editor de `user_tags`.** El compositor deja elegir un lugar para Instagram y Facebook (buscándolo o pegando su id), etiquetar usuarios en una imagen de Instagram pulsando sobre ella y poner portada a los vídeos de LinkedIn.
- **T-35 — Estudio: PPTX, miniaturas por diseño y traducción de subtítulos.** El estudio exporta un diseño a PowerPoint (una diapositiva por página), enseña una miniatura de cada diseño en el listado y traduce los subtítulos con el asistente de IA cuando está activado.

### Added — iniciativa `creative-social-suite` (2026-11-03)

- **T-01 — Inventario y evidencia de referencia** El inventario de funciones de referencia queda actualizado con el estado real de la aplicación: para cada función, si está cubierta, parcial o fuera, la tarea que la cubre y su prueba.
- **T-02 — Contratos y arquitectura UI/API/MCP** Define los contratos versionados del documento y API con propiedad, revisiones y estados de exportación compartidos.
- **T-03 — Auditoría y corrección de métricas** Las métricas de redes sin lector de analítica (LinkedIn y Pinterest) se muestran como no disponibles en lugar de «sin datos» permanente, y un contrato por red garantiza que lo desconocido es nulo, nunca cero.
- **T-04 — Diseños, recursos, kits, carpetas y revisiones** Añade diseños, carpetas, kits, recursos y revisiones por marca con validación tipada y conflicto optimista.
- **T-05 — Motor de edición y documento propio** Añade el motor gráfico, grupos, capas, historial, páginas y catorce plantillas originales con serialización propia.
- **T-06 — Experiencia del estudio y navegación** Incorpora catálogo y editor responsive por marca con guardado automático, recuperación de conflictos y herramientas accesibles.
- **T-07 — Exportación real y uso en publicaciones** Exporta PNG, JPEG, WebP, SVG y PDF reales y reutiliza imágenes validadas en borradores de su marca.
- **T-08 — API pública y herramientas MCP del estudio y analítica** Expone API v1 y nueve herramientas MCP del estudio con permisos, gestión de carpetas, render servidor e historiales paginados.
- **T-09 — Plantillas y automatización de kits por marca** Añade plantillas propias con campos literales, aplicación trazable del kit, redimensionado proporcional y variantes independientes por web, API y MCP.
- **T-10 — Tipografías, archivos, búsqueda y edición avanzada de imágenes** Permite subir tipografías propias por marca y usarlas en textos y kits, y editar imágenes con recorte, máscara, filtros y quitar fondo con un modelo local, con el resultado conservado al exportar.
- **T-11 — Vídeo, audio, timeline y render MP4/GIF** Añade timeline audiovisual, mezcla, subtítulos manuales y exportaciones MP4/GIF con revisiones, trabajos reanudables y uso en borradores de su marca.
- **T-12 — Presentaciones, documentos, pizarras y gráficos** Añade tablas editables, conectores que siguen a las formas y el formato Pizarra al Estudio, con documentos A4, gráficos y presentaciones que se guardan, reabren y exportan a PNG, SVG y PDF.
- **T-13 — Colaboración, comentarios, roles y enlaces** Permite compartir un diseño por email como lector, comentarista o editor, o con un enlace revocable, con comentarios en hilo, historial de versiones y aviso de conflicto con opción de guardar como copia.
- **T-14 — IA creativa y automatizaciones** Nueva pestaña «IA» en el estudio: genera imágenes desde una descripción, rellena una zona, amplía el lienzo y crea variaciones con OpenAI o Google (si el servidor tiene su clave), con estados en cola, en curso, listo y error; los resultados quedan en los recursos de la marca. Con Claude propone titulares y copies, rellena una plantilla desde una lista y sugiere texto alternativo.
- **T-15 — Publicación de sitios y contenido interactivo** Nuevos «Sitios»: cada marca puede construir una web de varias páginas con menú, texto, imágenes, galería, video de YouTube, diseños del estudio, formulario de contacto, preguntas frecuentes y encuestas, con el tema de su kit de marca. Se previsualiza en móvil, tablet y escritorio, se publica en /s/{enlace} sin tocar lo publicado al editar, y se protege con contraseña o enlaces con token revocables.
- **T-16 — Integración externa oficial de Canva** Nueva integración con Canva por marca: conectas tu cuenta de Canva, ves qué permite tu plan, listas y buscas tus diseños, creas uno con el tamaño de un formato social, lo abres en Canva y, al volver, la app te lleva a ese diseño; puedes exportarlo (PNG, JPG, MP4 o PDF) a la biblioteca, que lo guarda con «Origen: Canva» y un enlace al diseño, y enviar recursos de la biblioteca a Canva. No compra ni publica nada.
- **T-17 — Media/metadatos por destino y preview por red** Cada red de una publicación puede llevar su propia media, en su orden y con su texto alternativo y portada, desde el compositor, la API y el MCP, con una previsualización por red de lo que se publicará.
- **T-18 — Opciones avanzadas y redes adicionales** Se pueden conectar y publicar en LinkedIn (perfil y páginas) y Pinterest (pines en un tablero), con visibilidad de LinkedIn, tablero, título y enlace de Pinterest, ubicación y etiquetas de usuario en Instagram y primer comentario en LinkedIn, desde la web, la API y el MCP.
- **T-19 — Aprobaciones, publicación manual, recurrencia y lotes** Las publicaciones pueden pedir aprobación (aprobar o rechazar con comentario, por el propietario o por aprobadores invitados), tener destinos de publicación manual con aviso y marcado, repetirse en series diaria, semanal o mensual, gestionarse en lote con resultado por elemento y reintentarse sin duplicar, desde la web, la API y el MCP.
- **T-20 — Inbox, competidores y SmartLinks ampliados** El inbox lee y responde comentarios de Threads, Bluesky y YouTube además de Instagram y Facebook, con filtros, etiquetas, asignación, cierre, lotes y respuestas guardadas; los competidores se comparan por rango con ranking, publicaciones destacadas y CSV; y los SmartLinks admiten imagen, video de YouTube, separador, iconos sociales, formulario de email, posts recientes, visibilidad programada y clics por bloque.
- **T-21 — Ads e informes coherentes con la marca** Ads usa siempre la cuenta, la caché y los filtros de la marca elegida; los informes tienen un constructor con bloques ordenables (KPIs por red, evolución, publicaciones destacadas, competidores, Ads y notas), plantillas por marca, vista previa, PDF descargable y envío programado semanal o mensual por email.
- **T-22 — QA integral y revisión independiente** Pest, tests de frontend y E2E en escritorio y dos móviles con accesibilidad, más una auditoría global independiente de código y documentación con sus hallazgos corregidos (baja de informes, fallos de series, N+1 de aprobaciones y permiso de colaboradores).
- **T-23 — Documentación, despliegue y entrega git** Documentación al día con el código: módulos nuevos del estudio, IA, Canva, media por red, workflow y sitios; MCP con 57 herramientas y 15 abilities; OpenAPI de todo `/api/v1`; despliegue con seis colas y las variables nuevas.

### Added — iniciativa `metricool-parity-3` (2026-10-26)

- **T-01 — Migración, modelo y factoría de `InboxCommentNote`** Los comentarios del inbox admiten notas internas que se conservan al resincronizar.
- **T-02 — `InboxNoteService`, request, controlador y rutas de notas** Se pueden añadir y borrar notas internas en los comentarios del inbox (hasta 2.000 caracteres).
- **T-03 — UI del inbox: hilo de notas, alta, borrado, insignia «con nota» y filtro** El inbox muestra un hilo de notas internas bajo cada comentario, con insignia «con nota» y filtro «Solo con nota».
- **T-04 — MCP: notas en `list_comments` y herramienta `add_comment_note`** Los asistentes MCP ven las notas internas en list_comments y pueden añadir una con add_comment_note.
- **T-05 — Pest de integración CA-17: la nota sobrevive al resync del inbox** La nota interna de un comentario del inbox no se pierde ni se duplica al resincronizar.
- **T-06 — E2E del inbox con notas y axe** Cobertura E2E del flujo de notas del inbox (alta, insignia, filtro y borrado) con accesibilidad y móvil.
- **T-07 — Documentación y revisión de robustez de C-04d** Documentadas las notas internas del inbox para usuarios y para asistentes MCP.
- **T-08 — Migración, modelo y factoría de `CalendarView`** Base de datos de las vistas guardadas del calendario: nombre, filtros y vista por defecto.
- **T-09 — `CalendarViewService`, request, controlador y rutas CRUD** Se pueden guardar, renombrar, borrar y fijar por defecto vistas del calendario con marca, red, estado y vista.
- **T-10 — UI del calendario: selector de vistas, guardar, renombrar, borrar y vista por defecto** El calendario tiene un menú «Vistas»: guarda los filtros actuales, aplica una vista, la renombra, la borra o la fija por defecto.
- **T-11 — MCP: `list_calendar_views` y parámetro `view` en `get_calendar`** Los asistentes MCP pueden listar las vistas guardadas del calendario y pedir get_calendar con view=<id>.
- **T-12 — Pest de integración CA-11 (vistas guardadas)** Cobertura de extremo a extremo de las vistas guardadas del calendario en web y MCP.
- **T-13 — E2E de vistas guardadas con axe** Cobertura E2E del flujo de vistas guardadas del calendario (guardar, aplicar, renombrar, borrar y por defecto) con accesibilidad y móvil.
- **T-14 — Documentación y revisión de robustez de C-03a** Documentadas las vistas guardadas del calendario para usuarios y para asistentes MCP.
- **T-15 — Contrato segregado: `OAuthConnector`, `CredentialConnector` y `credential_secret`** Preparado el contrato de conexión para redes con contraseña de aplicación: el secreto se guarda cifrado y nunca se muestra.
- **T-16 — Catálogo de redes en `Network` y `shell.networks`** Las redes tienen un catálogo único (nombre, color, proveedor y forma de conexión) que alimenta rutas, IA, MCP y la interfaz.
- **T-17 — Listas del frontend leen el catálogo y el icono de Bluesky** Calendario, panel, portada y pestañas de red leen las redes del catálogo y ya hay icono de Bluesky.
- **T-18 — Test de superficies de red y conteo de reglas de media** Una red nueva ya no puede salir a medias: un test de integridad exige tipos, métricas, zona, icono, color y etiqueta.
- **T-19 — `BlueskyClient` y `BlueskySession` (sesión, refresco y bloqueo)** Las cuentas de Bluesky mantienen la sesión viva: se renueva sola y, si caduca, se recrea con la app password guardada cifrada.
- **T-20 — Ruta, controlador y formulario de credenciales en Conexiones** En Conexiones se puede conectar Bluesky con el handle y una app password, con errores claros y sin guardar la contraseña a la vista.
- **T-21 — Tipos, reglas de media y conteo de grafemas de Bluesky** Bluesky admite publicaciones de hasta 300 caracteres (grafemas, con 4 imágenes) y vídeos MP4; un vídeo por encima del tope se rechaza al guardar.
- **T-22 — Recompresión de imágenes (> tope) con GD** Las imágenes de más de 2 MB se recomprimen en una copia para Bluesky (la original no se toca) y, si no se pueden reducir, se avisa al guardar.
- **T-23 — `BlueskyPublisher`: texto, `Facets` e imágenes** Se puede publicar en Bluesky texto con enlaces, hashtags y menciones, y hasta 4 imágenes (las grandes se recomprimen).
- **T-24 — Vídeo de Bluesky: `uploadVideo`, `getJobStatus` y límites** Bluesky publica vídeos: comprueba el email verificado y el cupo diario, sube el MP4 y espera a que Bluesky lo procese.
- **T-25 — Idempotencia por `rkey` TID, `findPublished` y errores traducidos** Un reintento tras un corte de red ya no duplica la publicación en Bluesky: se comprueba si el registro existe antes de volver a crearlo.
- **T-26 — `BlueskyInsights` y métricas (`POST_COUNT`)** Las cuentas de Bluesky muestran seguidores y publicaciones, y cada post sus me gusta, comentarios y compartidos; las visualizaciones figuran como no disponibles.
- **T-27 — Pest de integración de Bluesky (CA-01..CA-06) y regresión de las otras redes** Pruebas de extremo a extremo de Bluesky (conexión, texto, imágenes, vídeo, reintentos y métricas) sin romper Meta, Google ni TikTok.
- **T-28 — E2E de Bluesky: conexión y superficies con axe** Comprobado en el navegador que Bluesky se puede conectar, y que aparece en calendario, panel y compositor de forma accesible y sin desbordes.
- **T-29 — Documentación y revisión de robustez de Bluesky** Documentado cómo funciona Bluesky: conexión y sesión, tipos y límites (300 grafemas, 2 MB, 50 MB), idempotencia y métricas.
- **T-31 — `AggregateAnalytics`: suma por métrica con `null`, tabla por marca y por red** «Todas las marcas» suma la analítica de las marcas del usuario por métrica, con «no disponible» si ninguna tiene dato.
- **T-32 — Página «Todas las marcas» y selector en el dashboard** Nueva página «Todas las marcas» con totales, gráfica por red y tabla por marca, accesible desde el resumen cuando hay más de una marca.
- **T-33 — MCP: `get_stats` sin marca** La herramienta MCP get_stats, sin indicar marca, devuelve los totales de todas tus marcas con una fila por marca, igual que la web.
- **T-34 — Pest de integración CA-12** Cubierta de extremo a extremo la analítica «Todas las marcas»: misma suma en la web y en el MCP.
- **T-35 — E2E de «Todas las marcas» con axe** Probada en el navegador la página «Todas las marcas» (totales, tabla, gráfica, periodo y accesibilidad) en escritorio y móvil.
- **T-36 — Documentación y revisión de robustez de C-03b** Documentada la analítica «Todas las marcas» (web y MCP): días UTC, acumulado, «no disponible» y caché.
- **T-37 — Extraer `CsvWriter` de `ReportService::csv()` sin cambiar su salida** Sin cambios visibles: el CSV de los informes sale igual, ahora con un escritor compartido que neutraliza fórmulas (=, +, -, @).
- **T-38 — CSV de la analítica (marca y todas)** Se puede descargar en CSV la analítica de una marca o de todas (UTF-8 con BOM, separador «;», sin dato = celda vacía).
- **T-39 — CSV de publicaciones desde la vista Lista (filtros, vista guardada, métricas y tope)** La vista Lista tiene «Exportar CSV»: descarga las publicaciones del filtro (o de la vista guardada) con las métricas del último dato y avisa si pasan de 5.000 filas.
- **T-40 — Pest de integración CA-13** Cubierto de extremo a extremo que el CSV de la lista tiene las mismas publicaciones que se ven con el filtro y que los textos con = salen neutralizados.
- **T-41 — E2E de la descarga de CSV** Probada en el navegador la descarga del CSV de la lista: BOM, separador «;», solo las publicaciones del filtro y fórmulas neutralizadas.
- **T-42 — Documentación y revisión de robustez de C-03c** Documentada la exportación a CSV (columnas, tope de 5.000 filas, fórmulas neutralizadas y Excel) en los módulos y la guía de usuario.
- **T-43 — `HashtagStats`: extracción, cruce con *snapshots*, ranking y caché** Nuevo servicio que sugiere hashtags a partir de tu propio historial: solo los usados al menos 2 veces, ordenados por cuánto mejoran las interacciones sobre tu media, sin usar IA.
- **T-44 — Endpoint y chips de hashtags en el compositor** El compositor tiene un botón «Hashtags» con tus mejores etiquetas históricas: un clic las inserta en el cursor y avisa si superas el máximo de la red.
- **T-45 — MCP: `suggest_hashtags`** Nueva herramienta MCP suggest_hashtags: devuelve los hashtags de tu histórico con más rendimiento para una marca (y red opcional), sin usar IA.
- **T-46 — Pest de integración CA-14** Cubierto con pruebas de integración que las sugerencias de hashtags salen igual en la web, el compositor y el MCP, ordenadas por rendimiento.
- **T-47 — E2E de hashtags con axe** Al insertar un hashtag sugerido se coloca con un espacio a cada lado, y el menú de hashtags se ve completo en el móvil.
- **T-48 — Documentación y revisión de robustez de C-04a** Documentadas las sugerencias de hashtags: salen de tu propio historial (mínimo 2 usos, máximo por red), sin IA, en el compositor y por MCP.
- **T-49 — `AiAssistant::proposeSchedule()`: prompt, salida JSON, redacción y validación** El asistente de IA puede traducir una frase como «el viernes a las 18 en Instagram y Bluesky» a una fecha y unas redes, que tú confirmas antes de aplicarlas.
- **T-50 — Endpoint y UI de «Escribe cuándo» en `ScheduleSection`** En el compositor, «Escribe cuándo» entiende frases como «el viernes a las 18 en Instagram y Bluesky», muestra la propuesta y solo la aplica cuando pulsas Aplicar.
- **T-51 — Pest con respuestas simuladas (CA-16): tabla de frases y zonas** Probado con 11 frases y 3 zonas horarias (Madrid, México y Tokio) que la fecha propuesta se interpreta en la zona de la marca y no en UTC.
- **T-52 — E2E de programar en lenguaje natural con axe** Comprobado de extremo a extremo, en escritorio y móvil, que «Escribe cuándo» muestra la propuesta y no cambia nada hasta que pulsas Aplicar.
- **T-53 — Documentación y revisión de robustez de C-04c** Documentado «Escribe cuándo»: qué se envía a Anthropic, que solo propone una fecha, el límite diario compartido y la defensa frente a instrucciones escondidas en la frase.
- **T-54 — Verificar los ⚠️ de la Threads API y fijar los límites** Verificados con la documentación oficial de Meta los límites de Threads: 500 caracteres (emojis por bytes), carrusel de 2 a 20, 250 publicaciones al día y las métricas disponibles.
- **T-55 — `ThreadsConnector`, `ThreadsClient` y `GraphErrors`** Se puede conectar una cuenta de Threads por OAuth: el token dura 60 días y se renueva solo antes de caducar. Si falta THREADS_APP_ID o THREADS_ENABLED=false, la red no aparece.
- **T-56 — Tipos, reglas de media y conteo de Threads** Threads tiene sus cuatro tipos (texto, imagen, vídeo y carrusel) con sus límites: 500 caracteres contando los emojis por bytes, imagen de 8 MB, vídeo de 5 minutos y carrusel de 2 a 20.
- **T-57 — `ThreadsPublisher`: contenedores, carrusel, sondeo y publicación** Las publicaciones de Threads (texto, imagen, vídeo y carrusel de hasta 20) se crean, se esperan hasta que Threads las procesa y se publican; si falla, el motivo sale en español.
- **T-58 — Idempotencia y cuota de publicación de Threads** Threads respeta su límite de 250 publicaciones al día (la publicación espera en vez de fallar) y un reintento tras un corte de red no duplica el post.
- **T-59 — `ThreadsInsights`: post, cuenta y rango** Las estadísticas de Threads llegan al panel: visitas al perfil, me gusta, respuestas, compartidos, clics en enlaces y seguidores, y por publicación vistas e interacciones.
- **T-60 — Superficies de Threads: icono, pestañas, MCP, IA e informe** Threads aparece en el compositor, el calendario, el panel, los informes y el asistente MCP con su icono; si se apaga o no está configurada, desaparece de todos esos sitios.
- **T-61 — Pest de integración de Threads (CA-07..CA-09)** Probado de punta a punta el flujo de Threads (conectar, programar, publicar texto, imagen, vídeo y carrusel, cuota y métricas) sin tocar la red real.
- **T-62 — E2E de Threads: superficies con axe (CA-10)** Comprobado en el navegador (escritorio y móvil) que Threads se ve bien junto a Bluesky: Conexiones, calendario con su filtro, panel con visitas al perfil y compositor con el límite de 500.
- **T-63 — Documentación y revisión de robustez de Threads** Documentado cómo funciona Threads: conexión y renovación del token de 60 días, tipos y límites verificados, cuota de 250 al día, idempotencia, métricas y el interruptor para apagarlo.
- **T-65 — `GiphyClient` y *proxy* (búsqueda, tendencias, caché, límite y errores)** La búsqueda de GIFs de Giphy pasa por el servidor (la clave no se expone), con caché, tope de llamadas por hora y mensajes claros.
- **T-66 — `GifPicker.vue`: búsqueda, cuadrícula, teclado, atribución y estados** El compositor tiene un botón GIF (solo con la clave de Giphy) que abre un buscador accesible con «Powered by GIPHY» y añade el GIF elegido como vídeo.
- **T-67 — Importar el MP4 elegido con `ImportRemoteMedia` y lista permitida de hosts** El GIF elegido se descarga en segundo plano como MP4 solo desde los servidores de Giphy, pasando por las mismas protecciones que las importaciones por URL.
- **T-68 — Compatibilidad por red de los GIF (duración mínima y avisos)** Los GIF de menos de 3 segundos se rechazan en Reels de Instagram y Facebook y en TikTok con el mínimo exigido; Bluesky y Threads los aceptan como vídeo.
- **T-69 — Pest de integración CA-15** Probado de punta a punta que buscar «gato» en el buscador de GIFs y elegir uno importa su MP4 como media de la publicación.
- **T-70 — E2E del buscador de GIFs con axe** El buscador de GIFs queda probado en escritorio y móvil, con accesibilidad (axe) y Giphy simulado.
- **T-71 — Documentación y revisión de robustez de C-04b** La guía y la documentación explican el buscador de GIFs, los GIF cortos en Reels y TikTok y la atribución a Giphy.
- **T-72 — Paridad MCP: Bluesky y Threads en `list_accounts` y `create_post`** El servidor MCP describe las seis redes (Instagram, Facebook, YouTube, TikTok, Bluesky y Threads) y valida Bluesky y Threads con las mismas reglas que el compositor; sigue en 25 herramientas.
- **T-73 — Guía para el usuario: app password de Bluesky** Nueva guía para crear la app password de Bluesky, conectarla, publicar vídeo (email verificado y cupo diario) y revocarla.
- **T-74 — Guía para el usuario: app de Meta para Threads (ID, secreto y tester)** Nueva guía para crear la app de Meta de Threads: caso de uso, ID y secreto propios de Threads, URI de redirección, tester y qué hacer si Meta pidiera revisión.
- **T-75 — Guía para el usuario: clave de Giphy y atribución** Nueva guía para activar el buscador de GIFs: crear la clave de Giphy, límites, atribución «Powered by GIPHY» obligatoria y advertencias sobre los términos de uso.
- **T-76 — Documentación y despliegue: variables de `.env`, colas y recuento de herramientas** Documentadas las variables nuevas de despliegue (Bluesky, Threads, Giphy, ffmpeg), las colas y las cifras reales del README (25 herramientas, tests y documentos).
- **T-77 — Regresión final: Pest completo, Playwright en los 3 proyectos y Pint** Regresión completa en verde antes de la PR: Pest, Playwright en escritorio y móvil, y Pint.

### Added — iniciativa `metricool-parity-2` (2026-10-24)

- **T-01 — Migración, modelo y factoría de `SavedText`** Nueva tabla de textos guardados por usuario, con marca opcional («Todas las marcas»). (`database/migrations/*_create_saved_texts_table.php`, `app/Models/SavedText.php`, `database/factories/SavedTextFactory.php`)
- **T-02 — `SavedTextService`, request, controlador, política y rutas CRUD** Se pueden crear, editar y borrar textos guardados; los de otro usuario devuelven 403. (`app/Services/SavedTextService.php`, `app/Http/Controllers/SavedTextController.php`, `app/Http/Requests/SavedTextRequest.php`)
- **T-03 — Página de ajustes «Textos guardados» con entrada de navegación** Nueva página «Textos guardados» (menú de usuario) para crear, buscar, filtrar por marca, editar y borrar tus textos. (`resources/js/Pages/SavedTexts/Index.vue`, `resources/js/Layouts/AuthenticatedLayout.vue`, `tests/Feature/Ui/SavedTextsPageTest.php`)
- **T-04 — Menú «Textos guardados» en el compositor e inserción en el cursor** El compositor tiene un menú «Textos guardados» que inserta tus fragmentos y hashtags en el cursor.
- **T-05 — E2E de textos guardados con axe y sin desbordamiento** Textos guardados cubiertos con pruebas de navegador en escritorio y móvil, con accesibilidad y sin desbordamiento. (`tests/e2e/saved-texts.spec.ts`, `tests/e2e/helpers.ts`)
- **T-06 — Documentación y revisión de C-01a** La guía de usuario explica cómo crear, filtrar e insertar textos guardados en el compositor. (`docs/usuario/guia-de-usuario.md`, `docs/modulos/publicacion.md`, `docs/README.md`)
- **T-07 — Scope `youtube.force-ssl` y detección de reconexión** YouTube pide el permiso de comentarios al conectar y avisa de que hay que reconectar el canal si se conectó antes. (`config/social.php`, `app/Connectors/Google/YouTubePublisher.php`, `tests/Feature/Connections/YouTubeCommentScopeTest.php`)
- **T-08 — Migración aditiva del estado del comentario en `post_targets` y enum `FirstCommentStatus`** Los destinos guardan el primer comentario y su estado, sin afectar al estado de la publicación. (`database/migrations/*_add_first_comment_to_post_targets.php`, `app/Models/PostTarget.php`, `app/Enums/FirstCommentStatus.php`)
- **T-09 — Contrato `FirstCommenter` y `comment()`/`findOwnComment()` en Instagram y Facebook** Instagram y Facebook pueden dejar un comentario propio y detectar si ya existe, para no duplicarlo.
- **T-10 — `comment()` y `findOwnComment()` en YouTube con cuota** YouTube puede dejar el primer comentario en el vídeo publicado, con control de cuota y aviso de vídeos que no admiten comentarios. (`app/Connectors/Google/YouTubePublisher.php`, `app/Connectors/Google/YouTubeQuota.php`, `tests/Feature/Connectors/FirstCommenterYouTubeTest.php`)
- **T-11 — Job `PostFirstComment`, enganche en `published()` y recuperación** El primer comentario se publica solo tras publicar el post, sin duplicarse, y si falla no afecta a la publicación.
- **T-12 — `PostRequest`, `PostService::plan()`/`fill()` y máximos en `media_specs`** Cada destino de Instagram, Facebook y YouTube admite un primer comentario con el máximo de su red; TikTok y las Stories no. (`app/Http/Requests/PostRequest.php`, `app/Services/PostService.php`, `config/media_specs.php`)
- **T-13 — `FirstCommentService`: editar, reintentar y aviso in-app** Si el primer comentario falla puedes editar su texto y reintentarlo desde la web, y recibes un aviso en la aplicación del fallo.
- **T-14 — UI del primer comentario: campo por destino, contador, estado, editar y Reintentar** El compositor permite escribir un primer comentario por destino (Instagram, Facebook y YouTube), con contador, estado, edición y Reintentar si falla.
- **T-15 — Paridad MCP del primer comentario (`PostPayload`, `create_post`, `update_post`, `get_post`)** El MCP admite el primer comentario por destino al crear y editar publicaciones, y get_post devuelve el comentario y su estado. (`app/Mcp/Tools/PostPayload.php`, `app/Mcp/Tools/GetPost.php`, `app/Mcp/Tools/CreatePost.php`)
- **T-16 — Pest de integración del primer comentario con `Http::fake`** Cobertura de extremo a extremo del primer comentario en Instagram, Facebook y YouTube con redes simuladas. (`tests/Feature/FirstComment/FirstCommentFlowTest.php`)
- **T-17 — E2E y documentación del primer comentario** La guía de usuario y la documentación del módulo explican el primer comentario: estados, edición, reintento y la reconexión de YouTube. (`tests/e2e/first-comment.spec.ts`, `tests/e2e/helpers.ts`, `docs/modulos/publicacion.md`)
- **T-18 — Revisión de robustez del primer comentario** Un primer comentario que se cuelga repetidamente deja de reintentarse y queda fallido con aviso, sin crear comentarios duplicados. (`tests/Feature/FirstComment/FirstCommentFlowTest.php`, `app/Jobs/PostFirstComment.php`, `docs/roadmap/2026-10-24-metricool-parity-2/tasks.md`)
- **T-19 — `InstagramGrid`: lectura paginada de `/{ig}/media`** La cuadrícula de Instagram puede leer lo ya publicado de la cuenta (imagen, vídeo y primera pieza del carrusel) sin permisos nuevos. (`app/Connectors/Meta/Instagram/InstagramGrid.php`, `tests/Feature/Instagram/InstagramGridReaderTest.php`)
- **T-20 — `GridService`: mezcla con lo programado, orden, caché y selector de cuenta** La cuadrícula ordena las publicaciones programadas arriba (la más tardía primero) y las ya publicadas debajo; las Stories no aparecen y las lecturas de Instagram se reutilizan 10 minutos. (`app/Services/GridService.php`, `tests/Feature/Instagram/GridServiceTest.php`)
- **T-21 — Ruta, controlador y `Pages/Instagram/Grid.vue` con navegación y miniatura de vídeo** Nueva página «Cuadrícula» en Planificación: muestra las tres columnas del perfil de Instagram con lo programado arriba y lo publicado debajo, selector de cuenta y avisos de error y de posts fijados. (`routes/web.php`, `app/Http/Controllers/InstagramGridController.php`, `resources/js/Pages/Instagram/Grid.vue`)
- **T-22 — E2E de la cuadrícula con axe y sin desbordamiento** La cuadrícula de Instagram queda cubierta por una prueba de extremo a extremo en escritorio y móvil (375 y 360 px), sin desbordamiento y con accesibilidad comprobada. (`tests/e2e/instagram-grid.spec.ts`, `tests/e2e/helpers.ts`)
- **T-23 — Documentación y revisión de C-02** La guía de usuario y la documentación técnica explican la cuadrícula de Instagram, sus límites (miniaturas que caducan, fijados, recorte, actualización cada 10 minutos) y su consumo de Graph. (`docs/modulos/calendario.md`, `docs/usuario/guia-de-usuario.md`, `docs/README.md`)
- **T-24 — Migración, modelo `Campaign`, `UserScope` y regla «misma marca»** Nueva tabla de campañas por marca y campo de campaña en los posts; un post solo admite campañas de su marca. (`database/migrations/*_create_campaigns_table.php`, `database/migrations/*_add_campaign_id_to_posts.php`, `app/Models/Campaign.php`)
- **T-25 — `CampaignService`, controlador y validación** Se pueden crear, editar, archivar y borrar campañas de una marca; las de otro usuario devuelven 403. (`app/Services/CampaignService.php`, `app/Http/Controllers/CampaignController.php`, `app/Http/Requests/CampaignRequest.php`)
- **T-26 — Página de campañas: lista, alta, edición, archivo y color** Nueva página Campañas, en Planificación, para crear, editar, archivar, restaurar y borrar las campañas de la marca, con su color y fechas. (`resources/js/Pages/Campaigns/Index.vue`, `resources/js/navigation.js`, `app/Http/Controllers/CampaignController.php`)
- **T-27 — Selector de campaña en el compositor, `PostRequest` y `PostService::fill()`** El compositor permite elegir la campaña de la publicación (o crearla al momento); solo se admiten campañas de la marca y las copias desde la biblioteca la conservan.
- **T-28 — Paridad MCP de campañas: `campaign_id` y `list_campaigns`** El MCP admite campaign_id al crear y editar publicaciones, get_post devuelve la campaña y hay una herramienta nueva list_campaigns (20 herramientas, caben en la primera página).
- **T-29 — `CampaignAnalytics`: extraer la consulta del último snapshot y agregar** Se calculan las métricas agregadas de una campaña (suma del último dato de cada publicación, por red y día); lo que no tiene datos se muestra como sin datos, no como 0. (`app/Services/CampaignAnalytics.php`, `app/Services/AnalyticsService.php`, `tests/Feature/Campaigns/CampaignAnalyticsTest.php`)
- **T-30 — Panel `Pages/Campaigns/Show.vue`: KPIs, tabla por red, gráfica y posts** Nuevo panel de campaña con las métricas agregadas, el desglose por red, la evolución diaria y las publicaciones; indica el alcance acumulado y el congelado de métricas a 30 días. (`resources/js/Pages/Campaigns/Show.vue`, `app/Http/Controllers/CampaignController.php`, `app/Services/CampaignService.php`)
- **T-31 — E2E de campañas con axe y sin desbordamiento** Pruebas de extremo a extremo de la gestión de campañas, el selector del compositor y el panel, con accesibilidad y sin desbordamiento a 375 y 360 px. (`tests/e2e/campaigns.spec.ts`, `tests/e2e/helpers.ts`)
- **T-32 — Documentación y revisión de C-03** La guía de usuario y la documentación técnica explican las campañas, el alcance acumulado, el límite de 30 días de las métricas y las herramientas MCP. (`docs/modulos/analitica.md`, `docs/modulos/mcp.md`, `docs/usuario/guia-de-usuario.md`)
- **T-33 — `UrlGuard`: guardia SSRF con DNS, IPs, redirecciones y puertos** Las importaciones por URL rechazan direcciones internas, puertos distintos de 80/443, credenciales y redirecciones hacia la red privada. (`app/Services/Media/UrlGuard.php`, `app/Services/Media/UnsafeUrlException.php`, `app/Services/Media/ValidatedUrl.php`)
- **T-34 — Migración `source`/`source_ref`/`import_state` y configuración de la cola `media`** Las importaciones remotas tendrán su propia cola «media» con presupuesto de 80 s por pasada, y cada archivo registra su origen. (`database/migrations/*_add_source_to_media_assets.php`, `app/Models/MediaAsset.php`, `config/media.php`)
- **T-35 — `RemoteMediaImporter` y job `ImportRemoteMedia` por tramos con `Range`** Se pueden importar imágenes y vídeos desde una URL pública: se descargan en segundo plano por tramos y quedan como media lista, o inválida con el motivo.
- **T-36 — Endpoint de importación por URL con `throttle`, límite por usuario y limpieza de `.part`** Se puede importar media pegando una URL: se rechazan las direcciones internas, hay un máximo de 3 importaciones a la vez y la limpieza horaria borra las descargas abandonadas. (`app/Http/Controllers/MediaController.php`, `routes/web.php`, `app/Console/Commands/PruneMedia.php`)
- **T-37 — UI «Desde URL» en `MediaSection` con sondeo y errores** En el compositor aparece un campo «Desde URL» que importa imágenes y vídeos con barra de progreso y muestra en español el motivo si falla. (`resources/js/Components/Composer/MediaSection.vue`, `tests/Feature/Ui/MediaImportUiTest.php`, `resources/js/Composables/useComposer.js`)
- **T-38 — MCP `import_media_from_url`** Los agentes conectados por MCP pueden importar media desde una URL pública con la herramienta import_media_from_url, con las mismas protecciones que la web.
- **T-39 — E2E de importación por URL con axe** Cubierto por pruebas automáticas: pegar una dirección interna en «Desde URL» muestra el error en español y no importa nada, en escritorio y móvil. (`tests/e2e/media-import.spec.ts`)
- **T-40 — Despliegue Hestia: cola `media` con su worker y cron** La guía de despliegue en Hestia añade un cuarto cron (ss-media) para importar media, con su cola «media» y cómo procesarla a mano.
- **T-41 — Revisión de seguridad SSRF de la importación** Revisión de seguridad de las importaciones por URL: se corrigieron una posible filtración del token de la URL en errores y la reconstrucción de la URL validada. (`tests/Unit/UrlGuardTest.php`, `tests/Feature/Media/ImportUrlEndpointTest.php`, `tests/Feature/Media/ImportRemoteMediaTest.php`)
- **T-42 — `DriveFileSource` y endpoint de importación desde Drive** Se pueden importar ficheros de Google Drive: el servidor descarga con tu acceso, sin guardarlo, y pide volver a elegir el fichero si caduca.
- **T-43 — `useDrivePicker.js` con Google Identity Services y Picker** El compositor sabe pedir el acceso a Google Drive y abrir el selector de ficheros (solo si el administrador lo ha configurado).
- **T-44 — UI «Google Drive» en `MediaSection` (oculta sin configurar)** En el compositor aparece el botón «Google Drive» (solo si está configurado) para importar un fichero de Drive con el mismo progreso que «Desde URL». (`resources/js/Components/Composer/MediaSection.vue`)
- **T-45 — Pest de Drive con `Http::fake`** Cobertura de pruebas del flujo de Drive: descarga por tramos, token caducado, fichero demasiado grande y token cifrado en la cola. (`tests/Feature/Media/ImportDriveFlowTest.php`)
- **T-46 — E2E de Drive: botón oculto sin clave** Pruebas de navegador de «Google Drive»: el botón no existe sin configurar y, configurado, importa el fichero elegido, sin desbordamiento ni fallos de accesibilidad. (`tests/e2e/media-import.spec.ts`)
- **T-47 — Revisión de C-04b y smoke real con el usuario** Revisado el tratamiento del token de Drive y preparada la prueba manual con Google real (a cargo del usuario). (`docs/roadmap/2026-10-24-metricool-parity-2/test-plan.md`)
- **T-48 — Guía de configuración externa para el usuario (Google Cloud y YouTube)** Nueva guía para activar «Google Drive» en el compositor (Picker, Drive y clave de API en Google Cloud) y para reconectar YouTube y poder dejar el primer comentario. (`docs/guias/google-cloud-picker-drive.md`, `docs/README.md`, `docs/referencia/configuracion.md`)
- **T-49 — Documentación consolidada de la iniciativa** Documentación al día: cola `media` y cron `ss-media`, variables nuevas, README con las cifras y funciones nuevas, e índice de pruebas manuales de la iniciativa.
- **T-50 — Regresión completa: Pest, Playwright y Pint** Suite completa de Pest, regresión E2E en escritorio y dos tamaños de móvil, y estilo comprobados antes de cerrar la iniciativa.

### Added — iniciativa `mcp-install` (2026-10-22)

- **T-01 — Permisos predefinidos al crear la API key** Al crear una API key, atajos «Solo lectura», «Publicar» y «Todo» para marcar los permisos de un clic. (`app/Mcp/Abilities.php`, `app/Http/Controllers/ApiKeyController.php`, `resources/js/Pages/ApiKeys/Index.vue`)
- **T-02 — Configuración lista para copiar por cliente** La página de API keys explica cómo conectar Claude Code, Claude Desktop, Codex y OpenCode, con la configuración ya rellena y un botón para copiarla. (`resources/js/Pages/ApiKeys/Index.vue`, `resources/js/Pages/ApiKeys/mcpClients.js`, `tests/e2e/*`)
- **T-03 — Botón «Probar conexión»** Botón «Probar conexión» que comprueba la API key recién creada contra el servidor MCP y explica el error si falla. (`resources/js/Pages/ApiKeys/Index.vue`, `resources/js/Pages/ApiKeys/mcpClients.js`, `tests/e2e/*`)

### Added — iniciativa `account-2fa-passkeys` (2026-10-22)

- **T-01 — Dependencias, migración de 2FA y modelo User** Preparada la base de datos y el modelo de usuario para el doble factor; el login actual no cambia. (`composer.json`, `composer.lock`, `database/migrations/2026_11_04_090000_add_two_factor_columns_to_users_table.php`)
- **T-02 — TotpService: secreto, QR SVG, verificación ±1 con antirreplay y códigos con hash** Ya se pueden generar secretos y códigos QR de doble factor, validar los códigos de la app y usar códigos de recuperación de un solo uso. (`app/Services/TwoFactor/TotpService.php`, `tests/Unit/TotpServiceTest.php`, `app/Models/User.php`)
- **T-03 — Login partido y reto 2FA (`/two-factor-challenge`)** Si tienes el doble factor activado, tras escribir tu contraseña se te pide el código de la app (o uno de recuperación) antes de entrar; 5 fallos bloquean un minuto.
- **T-04 — Gestión del 2FA desde el perfil: activar, confirmar, desactivar y regenerar códigos** Desde tu perfil puedes activar el doble factor con tu app de autenticación, desactivarlo y generar códigos de recuperación nuevos. (`app/Http/Controllers/Profile/TwoFactorController.php`, `app/Http/Requests/Profile/TwoFactorConfirmRequest.php`, `routes/auth.php`)
- **T-05 — Comando `user:two-factor-reset`, reset de contraseña con 2FA y MCP intacto** Soporte puede desactivar el doble factor de un usuario que perdió el móvil con un comando; el reset de contraseña y las claves del MCP no se ven afectados. (`app/Console/Commands/UserTwoFactorReset.php`, `tests/Feature/Auth/TwoFactorResetCommandTest.php`, `tests/Feature/Auth/PasswordResetTest.php`)
- **T-06 — UI del 2FA: reto, Login y tarjeta «Seguridad» con TwoFactorForm** Nueva pantalla de verificación en dos pasos al entrar, y en tu perfil una sección de doble factor con QR, clave copiable y códigos de recuperación que puedes copiar o descargar.
- **T-07 — Revisión de seguridad de C-01** El doble factor pasó una revisión de seguridad independiente; se reforzó el límite de intentos del código y la protección del secreto durante la activación. (`docs/roadmap/2026-10-22-account-2fa-passkeys/tasks.md`, `tests/Feature/Auth/TwoFactorAuditLeakTest.php`)
- **T-08 — Dependencias de passkeys, esquema y configuración WebAuthn** Preparada la base técnica de las passkeys: dependencias, tabla en la base de datos y configuración del dominio por entorno; el login actual no cambia.
- **T-09 — PasskeyGateway y auditoría por eventos** Las altas, entradas y bajas de passkeys quedan en el registro de auditoría de la cuenta, sin guardar nada de la credencial. (`app/Services/Passkeys/PasskeyGateway.php`, `app/Providers/AppServiceProvider.php`, `app/Listeners/AuditPasskeyEvents.php`)
- **T-10 — Gestión de passkeys del perfil: opciones, alta, renombrado y borrado** Ya se pueden añadir, renombrar y borrar passkeys desde el perfil (con la contraseña confirmada); no se pueden tocar las de otra cuenta. (`app/Http/Controllers/Profile/PasskeyController.php`, `app/Http/Requests/Profile/PasskeyNameRequest.php`, `routes/auth.php`)
- **T-11 — Login con passkey: opciones y verificación como `guest`** Ya se puede entrar con una passkey desde el inicio de sesión, sin contraseña ni código de doble factor; los intentos están limitados a 10 por minuto. (`app/Http/Controllers/Auth/PasskeyLoginController.php`, `routes/auth.php`, `app/Providers/AppServiceProvider.php`)
- **T-12 — Tests de la ceremonia WebAuthn con vector grabado** Las passkeys se prueban de extremo a extremo con una grabación real de un autenticador, no solo con simulaciones. (`tests/Feature/Auth/PasskeyCeremonyTest.php`, `tests/Fixtures/passkeys/`, `tests/e2e/record-passkey-vector.ts`)
- **T-13 — UI de passkeys: PasskeysForm, botón en Login y avisos de contexto** Desde el perfil se gestionan las passkeys (añadir, renombrar, eliminar) y en la pantalla de acceso aparece «Entrar con passkey»; si el navegador o la conexión no son seguros se avisa y la contraseña sigue funcionando.
- **T-14 — Revisión de seguridad de C-02** Las passkeys pasaron una revisión de seguridad independiente: avisos por correo de passkeys nuevas, errores honestos y sin delatar qué cuentas existen. (`docs/roadmap/2026-10-22-account-2fa-passkeys/tasks.md`, `tests/Feature/Auth/PasskeyAuditLeakTest.php`)
- **T-15 — Infraestructura E2E sobre localhost:8080** Las pruebas automáticas de extremo a extremo corren ahora sobre localhost con usuarios de prueba propios, listas para comprobar el doble factor y las passkeys.
- **T-16 — E2E del 2FA: activar, reto, recuperación, bloqueo y desactivar** Las pruebas automáticas recorren ya activar el doble factor, entrar con el reto, usar un código de recuperación, el bloqueo tras cinco fallos y desactivarlo. (`tests/e2e/security.spec.ts`, `tests/e2e/helpers.ts`)
- **T-17 — E2E de passkeys con el autenticador virtual de Chromium** Las pruebas automáticas comprueban ya el alta, el renombrado y el borrado de passkeys, la entrada sin contraseña ni código y el aviso cuando el navegador no admite passkeys. (`tests/e2e/security.spec.ts`, `tests/e2e/helpers.ts`)
- **T-18 — axe y desbordamiento en Login, reto y Perfil → Seguridad** Las pruebas de accesibilidad cubren ahora el acceso con passkey, el reto del doble factor y todos los estados de Perfil → Seguridad, también en móvil de 375 y 360 px. (`tests/e2e/a11y.spec.ts`, `tests/e2e/helpers.ts`, `tests/e2e/pages.spec.ts`)
- **T-19 — Documentación de usuario y operación, comprobación de sodium y cierre del ADR** Nueva guía para activar el doble factor, guardar los códigos de recuperación y usar passkeys, con qué hacer si pierdes el móvil, y guía de operación para el servidor.
- **T-20 — Revisión final, regresión completa y cierre del plan** Las cuentas pueden activar el doble factor con app de autenticación (y códigos de recuperación) y entrar sin contraseña con passkeys; todo cubierto por la batería E2E en escritorio y móvil. (`docs/roadmap/2026-10-22-account-2fa-passkeys/tasks.md`, `docs/roadmap/2026-10-22-account-2fa-passkeys/improvement-plan.md`, `docs/roadmap/README.md`)

