# Auditoría completa y refactor · 21 de diciembre de 2026

Revisión de todo el código: Recursos, plantillas y editor del Estudio, publicación y conectores, interfaz general, seguridad, despliegue, copias y CI. Parte de `6976aa3f`.

Se encontraron **132 hallazgos nuevos** (18 altos, 57 medios y 57 bajos), numerados `N-XX-nn`. Se revisaron también los hallazgos de la auditoría del 4 de diciembre (`FE-`, `SB-`, `BE-`, `PR-`).

- [Recursos](informes/recursos.md) · [Estudio y plantillas](informes/estudio.md) · [Interfaz](informes/frontend.md) · [Publicación y backend](informes/backend.md) · [Despliegue, copias y CI](informes/procesos.md)
- [Plan](improvement-plan.md) · [Ledger](tasks.md) · [Característica nueva: creación en lote](spec-creacion-en-lote.md)

El informe de seguridad no se publica entero porque el repositorio es público. Aquí están el resumen de cada fallo y su corrección.

## Lo que más afectaba

- **Se podía publicar dos veces.** Un reintento tras un fallo de red duplicaba en Facebook, YouTube y Mastodon.
- **Una autolista podía dejar de publicar sin avisar** al quitar los elementos ya usados.
- **«Aplicar identidad de marca» estropeaba diseños**: textos invisibles, figuras que desaparecían o ningún cambio con mensaje de éxito.
- **Borrar un recurso rompía** SmartLinks, sitios, plantillas y avatares sin aviso, y lo ya publicado no se podía borrar nunca.
- **Un despliegue o una restauración a medias** podía levantar la aplicación con código y dependencias que no encajaban.
- **El panel de aprobación y la bandeja** mostraban un estado que no era el real, y un borrador de respuesta pasaba de un comentario a otro.

## Método

1. Seis auditorías por área, con cada fallo probado en la app, con un test o leyendo el código. El informe indica cuál de las tres.
2. Corrección en ramas separadas, con la prueba en rojo antes del arreglo.
3. Revisión independiente de cada rama. Encontró defectos en todas, algunos creados por los propios arreglos, y se corrigieron antes de unirlas.

## Resultado de cada hallazgo

Las pruebas en `código` son ficheros de `tests/`. Los nombres en minúscula son de `tests/frontend/`.

### Seguridad

| Id | Gravedad | Hallazgo | Resultado | Prueba |
|---|---|---|---|---|
| N-SG-01 | media | Las invitaciones se conceden a cuentas con el email sin verificar | corregido | `Security/VerifiedEmailTest` |
| N-SG-02 | media | Cambiar o restablecer la contraseña no cierra otras sesiones ni revoca claves | corregido | `Auth/PasswordChangeSessionsTest` |
| N-SG-03 | media | Un editor invitado conserva el acceso tras la revocación si antes hizo una copia | corregido | `Studio/StudioCollaborationTest` |
| N-SG-04 | media | Las exportaciones sueltas del Estudio no tienen tope de trabajos activos | corregido | `Studio/StudioExportLimitTest` |
| N-SG-05 | baja | La comprobación de contraseña con sesión abierta no tiene límite de intentos | corregido | `Auth/PasswordCheckLimitTest` |
| N-SG-06 | baja | La recuperación de contraseña revela qué emails tienen cuenta y no tiene límite por IP | corregido | `Auth/GuestAuthPrivacyTest` |
| N-SG-07 | baja | Crear una API key o autorizar un cliente MCP no pide confirmar la contraseña | corregido | `Auth/SensitiveAccessConfirmationTest`, `form-and-tabs-accessibility.test.mjs` |
| N-SG-08 | baja | Subida de tipografías sin límite propio ni cuota | corregido | `Studio/StudioFontLimitsTest` |
| N-SG-09 | baja | Con `posts:write` se liberan publicaciones pendientes de aprobación de una serie | corregido | `Workflow/SeriesApprovalInheritanceTest` |
| N-SG-10 | baja | Quedan ids enteros en tres respuestas | corregido | `Activity/ActivityLogTest`, `Parity/CompetitorRangeTest`, `Studio/StudioRendererTest` |
| N-SG-11 | baja | Acciones MCP sin el límite específico que tienen en web y API | corregido | `Studio/StudioCollaborationTest`, `Parity/InboxTest` |
| N-SG-12 | baja | `POST /media` (web) no tiene throttle y su equivalente de API sí | corregido | `Api/RateLimitsTest` |
| N-SG-13 | baja | `publish_now` por API esquiva el límite de publicación inmediata | corregido | `Posts/PublishNowEndpointTest` |
| N-SG-14 | baja | El cuerpo de `POST /mcp` se lee entero en memoria antes de autenticar | corregido | `Security/UnreadBodyTest` |
| N-SG-15 | baja | La subida local escribe todo el flujo antes de comparar con el tamaño declarado | corregido | `Media/BrandResourcesTest` |

### Publicación

| Id | Gravedad | Hallazgo | Resultado | Prueba |
|---|---|---|---|---|
| N-BE-01 | alta | Facebook publica dos veces si falla la comprobación del reintento | corregido | `Publishing/FacebookSinDuplicadosTest` |
| N-BE-02 | alta | Una autolista deja de publicar, sin aviso, al quitar los elementos ya usados | corregido | `Parity/AutolistTest`, `form-and-tabs-accessibility.test.mjs` |
| N-BE-03 | media | Un error posterior borra la duda sobre un envío anterior y «Reintentar» duplica | corregido | `Publishing/FacebookSinDuplicadosTest` |
| N-BE-04 | media | YouTube puede subir el vídeo dos veces si la búsqueda previa falla o no termina | corregido | `Connectors/Google/Publish/YouTubePublishTest` |
| N-BE-05 | media | Vídeo o reel de Facebook sin texto: el reintento lo publica otra vez | corregido | `Publishing/FacebookSinDuplicadosTest` |
| N-BE-06 | media | Mastodon: «Reintentar» cambia la clave de idempotencia y duplica | corregido | `Connectors/Mastodon/MastodonConnectorTest` |
| N-BE-07 | media | Desplazar un lote por días cambia la hora local al cruzar el cambio de hora | corregido | `Workflow/BatchRetryTest` |
| N-BE-08 | media | Una autolista gasta contenido en franjas omitidas y no avisa al usuario | corregido | `Parity/AutolistTest`, `form-and-tabs-accessibility.test.mjs` |
| N-BE-09 | media | Cancelar o editar una serie silencia cualquier fallo | corregido | `Workflow/SeriesTest` |
| N-BE-10 | media | El informe con bloque de anuncios llama a Meta dentro de una transacción con bloqueos | corregido | `Reports/ReportBuilderTest` |
| N-BE-11 | media | Un fichero ausente hace fallar la exportación completa | corregido | `Export/FullExportTest` |
| N-BE-12 | baja | Un bloque con `visible_from` de hace más de un año se reenvía tal cual → no se puede guardar ningún cambio del micrositio hasta borrar esa fecha | corregido | `Parity/SmartLinkBlocksTest` |
| N-BE-13 | baja | `catch (QueryException)` trata cualquier error de BD como duplicado → suscriptor perdido sin registro, o franja dada por existente | corregido | `Parity/SmartLinkBlocksTest` |
| N-BE-14 | baja | La respuesta se publicó pero hubo timeout → «Inténtalo de nuevo» lleva a una respuesta pública duplicada | corregido | `Parity/InboxTest` |
| N-BE-15 | baja | `ConnectorException` al leer una publicación → se salta sin registro; un permiso perdido parece una bandeja vacía | corregido | `Parity/InboxTest` |
| N-BE-16 | baja | `topPosts` expone el `id` numérico en web, API y MCP (la constitución exige UUID) | corregido | `Parity/CompetitorRangeTest`, `Database/PublicUuidSchemaTest` |
| N-BE-17 | baja | Fechas posteriores a hoy (2026-12-21) → incumple la constitución; una migración nueva con fecha real se ordena antes que ellas | corregido | `Database/MigrationDatesTest` |
| N-BE-18 | baja | Código y claves sin uso en producción | corregido en parte | suites afectadas |
| N-BE-19 | baja | `SOCIAL_ANALYTICS_REFRESH_HOURS` no hace nada: el cron está fijo en `15 */6` → cambiarla no surte efecto | corregido | `Infra/SchedulerOrderTest` |

### Recursos

| Id | Gravedad | Hallazgo | Resultado | Prueba |
|---|---|---|---|---|
| N-RE-01 | alta | Borrar un recurso rompe SmartLinks, sitios, plantillas y avatares sin avisar | corregido | `ResourceProtectionTest` |
| N-RE-02 | alta | «Sin clasificar» se llena con cada exportación y no se puede vaciar | corregido | `ResourceProtectionTest`, `resource-manager` |
| N-RE-03 | alta | Buscar o filtrar en el gestor solo mira la carpeta abierta | corregido | `ResourceSearchScopeTest` |
| N-RE-04 | alta | En los selectores, con un filtro activo las carpetas no hacen nada | corregido | `ResourceSearchScopeTest` |
| N-RE-05 | alta | Miniaturas de PNG transparentes con fondo negro | corregido | `MediaThumbnailsTest` |
| N-RE-06 | alta | El panel Recursos del editor muestra columnas de 44 px | corregido | sin prueba propia; revisado en la app |
| N-RE-07 | alta | Lo usado en una publicación ya publicada no se puede quitar ni borrar nunca | corregido | `ResourceProtectionTest` |
| N-RE-08 | media | Tras subir aparece «Imagen no disponible» y no se corrige sola | corregido | `MediaThumbnailsTest` |
| N-RE-09 | media | Los .mov no se reproducen en el detalle aunque el navegador puede | corregido | `resource-manager` |
| N-RE-10 | media | Salir de Recursos cancela las subidas sin preguntar | corregido | `resource-review`, `brand-resources.spec` |
| N-RE-11 | media | Arrastrar una selección mueve un solo archivo | corregido | `resource-manager` |
| N-RE-12 | media | El selector del compositor obliga a abrirlo una vez por archivo | corregido | `composer-media-library` |
| N-RE-13 | media | «Dónde se usa» no enlaza ni distingue publicaciones | corregido | `ResourceProtectionTest` |
| N-RE-14 | media | El detalle no permite descargar, mover, renombrar ni borrar | corregido | `ResourceProtectionTest`, `resource-review` |
| N-RE-15 | media | SmartLinks, Sitios, avatar y Canva usan listas propias, no Recursos | corregido | `Media/ChosenResourcesTest`, `resource-field`, `sites.spec`, `smartlinks-blocks.spec` |
| N-RE-16 | media | Los errores salen en gris, lejos del botón, y se pierde lo escrito | corregido | `resource-manager` |
| N-RE-17 | media | La lista de subidas no se limpia ni tiene «Reintentar todo» | corregido | `resource-manager` |
| N-RE-18 | media | Recargar o volver atrás devuelve a la raíz sin filtros | corregido | `resource-review`, `brand-resources.spec` |
| N-RE-19 | media | Un archivo bloqueado por una publicación en la papelera da un motivo engañoso | corregido | `ResourceProtectionTest` |
| N-RE-20 | media | La raíz dice «Esta carpeta está vacía» aunque tenga subcarpetas | corregido | `ResourceProtectionTest` |
| N-RE-21 | media | En móvil no se puede desplazar la lista tocando el nombre del archivo | corregido | sin prueba propia; revisado en la app |
| N-RE-22 | media | No se importa desde URL, Drive o GIF en Recursos, y MCP importa sin marca | corregido | `Media/ImportToResourcesTest`, `resource-imports`, `media-import.spec` |
| N-RE-23 | media | No se puede compartir un archivo entre marcas desde la interfaz | corregido | `Media/ResourceSharingTest`, `resource-sharing`, `brand-resources.spec` |
| N-RE-24 | media | Vídeos admitidos hasta 4 GB con un límite documentado de 512 MB | corregido | `ResourceReviewTest` |
| N-RE-25 | baja | La cuota no cuenta los ficheros de `studio-exports` | corregido | `Studio/StudioExportRetentionTest`, `Studio/StudioBatchExportTest`, `studio-export-expired` |
| N-RE-26 | baja | Tipos no admitidos: selector sin filtro y mensaje incompleto | corregido | `ImportDriveTest`, `MediaImportUiTest` |
| N-RE-27 | baja | Mensajes en inglés, sin tildes o sin concordancia | corregido | `ResourceSearchScopeTest` |
| N-RE-28 | baja | Tamaños en bytes y duraciones en segundos con decimales | corregido | `media-format` |
| N-RE-29 | baja | «Recientes» ordena distinto en el gestor y en el compositor | corregido | `ResourceSearchScopeTest` |
| N-RE-30 | baja | El selector dice que no hay imágenes cuando quedan páginas | corregido | sin prueba propia; revisado en la app |
| N-RE-31 | baja | Dos lotes seguidos de 50 chocan con el límite por minuto | corregido | `ResourceDiscoveryTest`, `resource-manager` |
| N-RE-32 | baja | Detalles de arrastre, y árbol obsoleto tras un 409 | corregido | `resource-manager`, `resource-review` |
| N-RE-33 | baja | `resource_backfilled` sigue en el código de producción | sin cambios: permite revertir la migración de diciembre |  |

### Plantillas

| Id | Gravedad | Hallazgo | Resultado | Prueba |
|---|---|---|---|---|
| N-ST-01 | alta | Cambiar de kit y pulsar «Aplicar identidad de marca» puede dejar textos invisibles o desbordados | corregido | `StudioKitReapplyTest`, `template-themes.json` (PHP y JS) |
| N-ST-02 | alta | Si el diseño se creó antes de configurar el kit, «Aplicar identidad» casi no hace nada y dice que sí | corregido | `StudioKitReapplyTest`, `studio-kit-notice` |
| N-ST-03 | alta | Con un kit de primer color oscuro y sin neutro oscuro, desaparecen figuras | corregido | `StudioTemplatesCatalogTest`, `studio-template-palettes.json` (PHP y JS) |
| N-ST-04 | media | Guardar solo un logo o la marca de agua tiñe el catálogo de morado | corregido | `StudioTemplatesCatalogTest`, `brand-identity-panel` |
| N-ST-05 | media | La fuente de marca se ignora sin aviso en muchos titulares | corregido | `studio-template-figures`, `studio-template-quality.browser` (7 paletas), `text-fit.json` |
| N-ST-06 | media | Figuras que se confunden con el fondo en suizo y educativo | corregido | `studio-template-figures`, `studio-template-quality.browser` (7 paletas), `text-fit.json` |
| N-ST-07 | media | Campos con tilde, eñe, espacios o en tablas no funcionan | corregido | `StudioTemplateFieldsTest` |
| N-ST-08 | media | Las plantillas de sistema no tienen campos y la API REST no las ofrece | en parte | `StudioTemplateApiTest` |
| N-ST-09 | media | Defectos de composición visibles incluso con la paleta propia | corregido | `studio-template-figures`, `studio-template-quality.browser` (7 paletas), `text-fit.json` |
| N-ST-13 | media | Un vídeo que falla sin nombre deja la carga colgada | corregido | `studio-video-load-error` |
| N-ST-10 | baja | Uso confuso de las plantillas propias | corregido | `studio-templates.spec.ts` |
| N-ST-11 | baja | Tablas, gráficos y conectores no reciben la identidad | corregido | `StudioKitReapplyTest` |
| N-ST-12 | baja | Detalles del catálogo: nombres, categorías y miniaturas | corregido | `studio-previews`, `studio-template-gallery` |
| N-ST-14 | baja | Aviso de obsolescencia en PHP 8.5 | corregido | `StudioTemplatesCatalogTest` |

### Frontend

| Id | Gravedad | Hallazgo | Resultado | Prueba |
|---|---|---|---|---|
| N-FE-01 | alta | `post` es un `computed` y en el script se usa sin `.value` | corregido | `approval-panel` |
| N-FE-02 | alta | Un `watch` sobre `props.link?.blocks` sustituye los bloques del formulario en cada respuesta completa | corregido | `smartlinks-page` |
| N-FE-03 | alta | Hay un estado «abierto» por comentario pero un solo `form.text` | corregido | `inbox-page` |
| N-FE-04 | alta | Acciones con `router.*` sin `onError`: el servidor devuelve `withErrors`, que va a `page.props.errors`, y ni `FlashBanner` ni la página lo muestran | corregido | `server-errors`, `Ui/ErrorPagesTest` |
| N-FE-05 | media | Las importaciones por URL, Drive o GIF en curso no cuentan como subida (`uploadingMedia` solo lo cambia el cargador de archivos) | corregido | `composer-page` |
| N-FE-06 | media | No hay guarda de salida: con «Hay cambios sin guardar» en pantalla, un clic en el menú o cerrar la pestaña lo pierde todo | corregido | `site-editor`, `smartlinks-page` |
| N-FE-07 | media | «Publicar ahora» en el compositor publica al instante; en el calendario pide confirmación (`PublishNowConfirm`) | corregido | `composer-page` |
| N-FE-08 | media | `switchBrand` solo contempla algunas rutas con `{brand}` | corregido | `brand-switch` |
| N-FE-09 | media | Un 419, 429, 500, 403 o 404 durante una visita de Inertia abre la página por defecto de Laravel, en inglés, dentro de un modal | corregido | `Ui/ErrorPagesTest`, `server-errors` |
| N-FE-10 | media | Si «Publicar ahora» acaba en 500, 419 o corte de red no se ejecutan `onSuccess` ni `onError`, y la tarjeta queda en «Enviando…» hasta recargar | corregido | `calendar-page` |
| N-FE-11 | media | En la lista, el campo de fecha reprograma en `@change` | corregido | `calendar-page` |
| N-FE-12 | media | El nombre accesible incluye el UUID («Publicar ahora la publicación 9f3c…») | corregido | `calendar-page` |
| N-FE-13 | media | «Usar» no tiene estado de envío: un doble clic crea dos borradores | corregido | `server-errors`, `studio-panels` |
| N-FE-14 | media | `selected` no se vacía al filtrar o paginar (`preserveState`) | corregido | `inbox-page` |
| N-FE-15 | media | Textos sin tildes ni eñes en pantalla: «Visualizaciones por publicacion», «La fecha de publicacion debe ser futura.», «mas de un anio», «Anade al menos una franja… | corregido | tests que fijaban los textos |
| N-FE-16 | media | La sección se llama «Recursos» y las plantillas «Plantillas de publicación», pero estos textos dicen «biblioteca», que ya no existe en el menú | corregido | `canva-page`, `calendar-page` |
| N-FE-17 | media | Descarga aparte del trozo común `app.js` (352 KB): revisión pública del Estudio 492 KB (motor de lienzo 335 KB y fuentes 75 KB) para una página de solo lectura; listado… | parcial | `deferred-loading` |
| N-FE-18 | baja | Mezcla fecha local y UTC: con «hasta» 2026-11-10 y 30 días sale 2026-10-11 en vez de 2026-10-12, porque se cruza el cambio de hora. **Confirmado** con Node | corregido | `reports-page` |
| N-FE-19 | baja | «Empieza» usa la fecha UTC (pasada la medianoche en España sale ayer) | corregido | `series-page` |
| N-FE-20 | baja | Si el portapapeles falla no se avisa | corregido | `clipboard`, `studio-panels` |
| N-FE-21 | baja | Elegir la plantilla A y enseguida la B: si A responde después, los campos de A quedan bajo B | corregido | `canva-page` |
| N-FE-22 | baja | El estado vacío depende de lo que se está escribiendo, no del filtro aplicado, e ignora carpeta y plantillas: una carpeta vacía dice «Aquí empieza tu próxima idea» | corregido | `StudioTemplateGalleryTest`, `studio-template-gallery`, `studio-navigation`, `studio-templates.spec.ts`, `pages.spec.ts` (E2E-08, 09, 10) |
| N-FE-23 | baja | Si se sale con una recarga en curso, `onFinish` puede rearmar el temporizador ya desmontada la página | corregido | `StudioTemplateGalleryTest`, `studio-template-gallery`, `studio-navigation`, `studio-templates.spec.ts`, `pages.spec.ts` (E2E-08, 09, 10) |
| N-FE-24 | baja | «Cuenta» no incluye Objetivos, Webhooks, Textos guardados, Exportar ni Estado del sistema: esas páginas no marcan ninguna entrada activa y no salen en la búsqueda Ctrl+K | corregido | `command-palette`; e2e `goals`, `webhooks`, `system-status` |
| N-FE-25 | baja | Selector de marca propio, paneles sin la clase `card`, estado vacío con un `<p>` y «Eliminar» con otro estilo que en el resto | corregido | `brand-settings-pages` |
| N-FE-26 | baja | Estados y redes con el valor interno en minúsculas | corregido | `calendar-page` |
| N-FE-27 | baja | No hay `dragend`: un arrastre cancelado deja la publicación en memoria, y soltar después otra cosa (texto, un archivo) sobre una celda la reprogramaría | corregido | `calendar-page`, `composer-page` |
| N-FE-28 | baja | Sin uso: `hashtagKey` y el color `overlay` | corregido, salvo una parte falsa | suite existente |
| N-FE-29 | baja | Botones repetidos sin decir sobre qué actúan («Quitar», «Usar», «Responder»), flechas de mover activas en los extremos, error de subida sin `role="alert"` | corregido; PresetsPanel descartado | `repeated-controls` |
| N-FE-30 | baja | Textos pegados («supera512KiB») | corregido | `studio-panels`, `format` |
| N-FE-31 | baja | Atrapado de foco `onTab` copiado en `EmojiPicker`, `SavedTextsMenu`, `HashtagSuggestions` y `DateTimePicker`; `insertAtCursor` en `TextEditor` y `FirstCommentField`;… | parcial | `composer-page`, `calendar-page` |
| N-FE-32 | baja | Eliminar una marca pregunta solo «¿Eliminar la marca «X»?», sin decir qué se pierde, y al terminar no confirma nada | corregido | `brands-page`, `BrandIdentityWebTest` |
| N-FE-33 | baja | `text-brand-700` no existe en Tailwind ni en el CSS compilado: el enlace del sitio sale con el color del texto, no con el de los demás enlaces | corregido | `brands-page` |

### Procesos

| Id | Gravedad | Hallazgo | Resultado | Prueba |
|---|---|---|---|---|
| N-PR-01 | alta | Un fallo al apartar `vendor` levanta la aplicación con código nuevo y dependencias viejas | corregido | `Deploy/DeployScriptTest` |
| N-PR-02 | alta | `restore.sh` no escapa la barra invertida de la contraseña | corregido | `Console/BackupVerifyTest` |
| N-PR-03 | media | Los trabajos en curso pierden `vendor` a mitad | corregido | `DeployScriptTest` |
| N-PR-04 | media | Restaurar con `--force` no borra las tablas que creó el despliegue fallido | corregido | `BackupVerifyTest` |
| N-PR-05 | media | Un fichero que cambia durante la copia tira el respaldo completo | corregido | `BackupVerifyTest` |
| N-PR-09 | media | La guía de despliegue omite que el script cambia también `node_modules` y Chromium | corregido | — |
| N-PR-13 | media | Traspaso entre sesiones dentro del repositorio | corregido | — |
| N-PR-16 | media | Un E2E fallará de abril a septiembre de 2027 por el cambio de hora | corregido | `composer.spec.ts` (E2E-04) |
| N-PR-18 | media | Rutas con identificador que ningún test prueba con un recurso ajeno | parcial | `ForeignResourceRoutesTest` |
| N-PR-06 | baja | Dos respaldos simultáneos se estorban | corregido | `BackupVerifyTest` |
| N-PR-07 | baja | `BACKUP_KEEP_DAYS=1` puede borrar la copia recién hecha | corregido | `BackupVerifyTest` |
| N-PR-08 | baja | El despliegue no tiene bloqueo, registro ni captura de cortes | corregido | `DeployScriptTest` |
| N-PR-10 | baja | La guía de pruebas describe pasos que ya no existen | corregido | — |
| N-PR-11 | baja | El README describe R2 y systemd; producción usa disco local y cron | corregido | — |
| N-PR-12 | baja | Sondas de la fase 0 (`spike/`) versionadas y sin uso | corregido | — |
| N-PR-14 | baja | Test de ejemplo que no comprueba nada | corregido | — |
| N-PR-15 | baja | Un E2E no comprueba nada el último día de mes | corregido | `composer.spec.ts` (E2E-04) |
| N-PR-17 | baja | La CI no avisa si aumentan los tests omitidos | corregido | `Infra/CiWorkflowsTest` |
