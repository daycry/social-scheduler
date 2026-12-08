# Auditoría de código, procesos y Estudio (2026-12-04)

> Auditoría de solo lectura sobre `main` (aed125b9). No se ejecutó Pest, Playwright ni builds. Cada hallazgo cita `ruta:línea`; lo que no se pudo comprobar leyendo el código va marcado «sin verificar». Los tiempos de CI salen de `gh run list`.
>
> **Plan:** [`improvement-plan.md`](improvement-plan.md) · **Ledger:** [`tasks.md`](tasks.md) · **Spec:** [`spec.md`](spec.md)

Tamaño auditado: 75.000 líneas de PHP en `app/` (17.000 del Estudio), 47.000 de JS/Vue (18.600 del Estudio), 18 scripts de render, 3 workflows de CI y el despliegue de Hestia.

## Resumen

| Bloque | Hallazgos | Lo más grave |
|---|---|---|
| A. Producto: Estudio y plantillas | 12 | Dos sistemas de plantillas que no se hablan; plantillas sin fotos ni campos de imagen; el editor no tiene guías, alineación ni biblioteca de elementos |
| B. Backend y render del Estudio | 24 | Las exportaciones listas y sus intermedios nunca se borran del disco del VPS |
| C. Frontend | 20 | Tres clientes HTTP, cinco carcasas de diálogo; el typecheck solo cubre el 18 % |
| D. Procesos | 20 | El E2E nocturno lleva 5 de 5 noches en rojo sin avisar; la CI prueba PHP 8.4 y producción corre 8.5 |
| E. Backend general | 23 | Una publicación manual caduca a las 24 h y ya no se puede marcar como hecha; un token caducado pide reconexión sin intentar renovarlo |
| F. WhatsApp | 1 | No hay API oficial para publicar en canales |

## A. Producto: Estudio y plantillas

Estado actual, verificado en el código:

- **Catálogo de sistema:** 12 familias × 3 formatos + 4 piezas apaisadas = 40 plantillas. Se definen como funciones JS (`resources/js/Studio/template-catalog/*.js`, unas 1.400 líneas) y se compilan a `templates.generated.json` (342 KB) para PHP y MCP. Solo contienen formas y texto.
- **Plantillas de usuario:** un diseño con `is_template = true` (`app/Models/Studio/Design.php:34`), con campos `{{clave}}` solo dentro de elementos de texto (`app/Services/Studio/StudioAutomation.php:20-37`).
- **Editor:** panel izquierdo con texto, gráfico, tabla, conector, cuatro formas y dibujo libre (`resources/js/Pages/Studio/Editor.vue:747-830`). Atajos: deshacer, copiar, pegar, duplicar y mover con flechas (`resources/js/lib/shortcuts.js:22-36`).

| ID | Hallazgo | Evidencia | Propuesta |
|---|---|---|---|
| A-01 | Dos sistemas de plantillas disjuntos. Las de sistema no pasan por la base de datos ni por la API REST; las de usuario no tienen categoría, descripción, formato ni miniatura propia | `app/Services/Studio/StudioTemplates.php:53-60`, `app/Http/Controllers/Studio/StudioApiController.php:43-46`, `StudioService.php:48-50` | Un único modelo de plantilla con ámbito (sistema, usuario, marca), metadatos y esquema de campos. Ver SB-08 |
| A-02 | Ninguna plantilla lleva foto ni hueco de imagen. Los campos son solo de texto | `templates.generated.json` (sin elementos `image`); `StudioAutomation.php:20-37` | Campo de tipo imagen: un elemento `image` marcado como hueco que se rellena al instanciar, con recorte por máscara |
| A-03 | El tema por roles (tinta, acento, papel, destaque) se pierde al crear el diseño. Cambiar el kit de marca después solo sustituye colores idénticos por posición | `StudioService.php:229-232` descarta `bindings` y `darkPaper` | Persistir los roles anclados al id del elemento. Ver SB-09 |
| A-04 | Añadir una plantilla de sistema exige programar, compilar y desplegar | `resources/js/Studio/templates.js:16-49` | Con A-01, un diseño normal se puede publicar como plantilla de sistema desde la app |
| A-05 | Las plantillas solo se eligen al crear un diseño. Dentro del editor no hay galería para añadir una página desde plantilla ni para aplicar otra | `Editor.vue` (solo «Guardar como plantilla», `:618`) | Pestaña «Plantillas» en el panel izquierdo del editor |
| A-06 | No hay guías inteligentes ni imán al mover o redimensionar | `grep snap resources/js/Studio/canvas.js` solo devuelve `snapshot` | Fabric 7.4.0 ya trae la extensión en `node_modules/fabric/dist-extensions/aligning_guidelines` |
| A-07 | No hay alinear ni distribuir objetos; el inspector solo alinea texto y tablas | `resources/js/Components/Studio/Inspector.vue` | Barra de alineación (6 alineaciones, 2 distribuciones) sobre la selección y respecto a la página |
| A-08 | Biblioteca de elementos mínima: cuatro formas. Estrella, polígono y corazón existen como máscara, pero no como forma que se pueda añadir. No hay iconos | `Editor.vue:781-792`, `resources/js/Studio/masks.js:3-25` | Catálogo de formas como trazados (flechas, bocadillos, sellos, cintas) y un juego de iconos con licencia libre |
| A-09 | No hay estilos de texto de marca (titular, subtítulo, cuerpo). Cada texto nuevo nace en Arial 64 | `resources/js/Studio/document.js:63` | Tres botones de texto que toman fuentes y pesos del kit |
| A-10 | `createStudioCanvas` es un cierre único de 512 líneas y 34 KB que mezcla selección, portapapeles, conectores, vídeo, dibujo y zoom | `resources/js/Studio/canvas.js:516-1027` | Partirlo en módulos por responsabilidad antes de añadir A-06 y A-07 |
| A-11 | `Editor.vue` tiene 1.436 líneas, 880 de plantilla, con tres paneles y siete diálogos en línea | `resources/js/Pages/Studio/Editor.vue:554-1436` | Un componente por panel (`ElementsPanel`, `AssetsPanel`, `PagePanel`) y los diálogos fuera |
| A-12 | No existe la creación en lote desde datos. `variants` cambia tamaños, no contenido, y las tablas de datos solo alimentan gráficos | `StudioAutomation.php:76-97`; ninguna mención a `dataset` en `StudioAutomation` ni `StudioBatchExport` | Plantilla + tabla de datos → un diseño por fila → borradores programados. Es la mejora propuesta de más valor |

## B. Backend y render del Estudio

### Fallos y riesgos

| ID | Hallazgo | Evidencia | Esf. |
|---|---|---|---|
| SB-01 | Una exportación `ready` no se limpia nunca: ni la fila, ni el fichero local, ni los intermedios del vídeo (PCM, WAV por tramo, segmentos). La poda solo cubre `failed` y `cancelled` sin fichero | `app/Models/Studio/DesignExport.php:25-28`, `config/retention.php:16`, `app/Services/Studio/StudioAvRecovery.php:79-86` | M |
| SB-02 | Cada exportación se adjunta sola como recurso de la marca. No hay forma de desvincularlo y bloquea su borrado en la biblioteca. La lista entera viaja en cada apertura del editor y en `get_design` | `StudioRenderer.php:141-144`, `StudioAvAcceptance.php:123`, `app/Models/MediaAsset.php:132-136`, `StudioAssets.php:31-37` | M |
| SB-07 | Los documentos con línea de tiempo no reciben la limpieza de nombres de página: el resultado del validador se descarta. El nombre llega al XML del PPTX | `app/Services/Studio/StudioTimeline.php:47`, `StudioPptxExporter.php:106` | S |
| SB-11 | Las exportaciones no tienen tope de activas ni deduplicación fuera del lote, y las rutas web de render no llevan `throttle`. Comparten cola con la IA | `StudioRenderer.php:42-98`, `routes/studio.php:44-46` | S |
| SB-12 | Un diseño archivado no se puede eliminar; conserva documento, revisiones, exports y miniatura para siempre | `StudioService.php:185-188`; sin `forceDelete` de diseños | M |
| SB-13 | Tras un corte del worker quedan carpetas de trabajo huérfanas sin barrendero. Las miniaturas trabajan dentro de `studio-exports/` usando el id del diseño como si fuera de export | `StudioRenderer.php:107`, `StudioThumbnails.php:96-98`, `scripts/studio/render-input.mjs:14` | S |
| SB-18 | La recuperación de vídeo traga cinco excepciones sin dejar log | `StudioAvRecovery.php:50-52, 70-72, 95-97, 107-109, 169-171` | S |

### Diseño y duplicación

| ID | Hallazgo | Evidencia | Esf. |
|---|---|---|---|
| SB-06 | Las reglas del documento se mantienen a mano en PHP y en JS, con seis divergencias comprobadas: PHP valida sin normalizar y JS rellena valores por defecto; campos obligatorios distintos; el límite de 2 MiB se mide sobre cosas distintas; rutas de error diferentes | `StudioDocument.php:39-106` frente a `resources/js/Studio/document.js:299-430`; también línea de tiempo, gráficos, máscaras, subtítulos, fotogramas y tema | L |
| SB-08 | Dos sistemas de plantillas (detalle en A-01) | — | L |
| SB-09 | El tema semántico se pierde (detalle en A-03) | `StudioService.php:229-232`, `StudioAutomation.php:248-252` | M |
| SB-10 | Tres implementaciones de «ids nuevos»; la de plantillas no recorre grupos ni reenlaza conectores | `StudioTemplates.php:41-48`, `StudioAutomation.php:187-210`, `document.js:84-93` | S |
| SB-14 | `get_design` de MCP es una copia línea a línea de `StudioEditor::api` | `app/Mcp/Tools/GetDesign.php:42-71`, `StudioEditor.php:105-127` | S |
| SB-15 | Dos controladores gemelos para diseños (web y API) con doce métodos idénticos y semánticas cruzadas: `POST …/exports` significa cosas distintas en cada lado y el lote solo existe en web | `StudioController.php`, `StudioApiController.php`, `routes/studio.php:44-46`, `routes/studio-api.php:52` | M |
| SB-16 | MCP obliga a enviar y recibir el documento entero; no hay edición parcial, lote, listado de plantillas ni borrado. Nombres de acción incoherentes (`apply-kit` frente a `update_share`) | `UpdateDesign.php:16`, `StudioPayload.php:20-43`, `ManageDesign.php:33` | M-L |
| SB-19 | Hay 14 migraciones con fecha futura (hasta el 24 de diciembre). El orden de una instalación limpia difiere del de producción y obliga a comprobar `hasColumn` | `database/migrations/2026_12_05…2026_12_24`, `StudioDocumentMigration.php:24, 86-87` | M |
| SB-20 | Los nombres de cola del Estudio están en cuatro sitios y dos trabajos fijan la conexión `database` en código | `RenderStudioDesign.php:21`, `RenderStudioThumbnail.php:25`, `ProcessStudioAvPhase.php:20`, `config/studio.php:10,13` | S |
| SB-24 | 69 clases en un espacio de nombres plano; el conflicto 409 no es uniforme | `app/Services/Studio/`, `StudioAutomation.php:47` | M |

### Rendimiento

| ID | Hallazgo | Evidencia | Esf. |
|---|---|---|---|
| SB-03 | El render estático pasa los recursos en base64 por la entrada estándar (hasta 90 MB) y recoge la salida en base64. El pico de memoria ronda el triple del contenido. El render de vídeo ya lo resolvió con ficheros | `StudioRenderResources.php:78-123`, `StudioRenderer.php:197-201`, `scripts/studio/render.mjs:8-23` | M-L |
| SB-04 | Cada miniatura, vista previa o export arranca un Node y un Chromium. Una visita al listado puede lanzar 12 | `scripts/studio/static-renderer.mjs:17`, `StudioThumbnails.php:28, 67-70` | M |
| SB-05 | Cada autoguardado lee cuatro veces la fila con el documento, lo escribe dos veces y lo devuelve entero en la respuesta | `Design.php:74-82`, `StudioService.php:107, 120, 214, 446, 453`, `StudioController.php:169` | S + L |
| SB-17 | Imágenes, vídeos y fuentes inmutables se sirven con `no-store`; la fuente se lee y se resume con SHA-256 en cada petición | `StudioAssets.php:98`, `StudioFonts.php:281-302` | S |
| SB-21 | El vídeo arranca un Chromium y carga todo el proyecto por cada tramo de 2 s: unos 30 arranques por minuto de vídeo | `resources/js/Studio/audiovisual-plan.js:67-68`, `scripts/studio/av-video.mjs:21-38` | M |
| SB-22 | La vista previa espera hasta 25 s dentro de la petición y guarda hasta 5,6 MB en base64 en la caché de base de datos | `StudioPreview.php:117, 130, 171-180` | S-M |
| SB-23 | Abrir el editor pide el kit y las fuentes dos veces; las automatizaciones validan el mismo documento hasta tres veces | `StudioEditor.php:43-44, 78-79`, `StudioAutomation.php:49, 82`, `StudioService.php:61` | S-M |

### Bien resuelto en el Estudio (no tocar)

- Concurrencia de guardado y poda de revisiones (`StudioService::update`, `DesignRevision::prunable`).
- Aislamiento del renderizador: origen sintético, CSP, lista blanca de rutas, hash y tamaño de fuentes.
- Idempotencia de los trabajos de cola.
- Catálogos compartidos por JSON (`format-presets.json`, `font-library.json`). Es el patrón que SB-06 extiende.
- Máquina de estados del vídeo: compleja pero coherente y con diez ficheros de test.
- Listado de diseños sin la columna `document` y con cursor estable.

## C. Frontend

| ID | Hallazgo | Evidencia | Esf. |
|---|---|---|---|
| FE-01 | Tres clientes HTTP (`requestJson`, `studioRequest`, `workflowRequest`), seis `fetch` crudos y el bloque `busy/error/try/catch` copiado unas 25 veces | `resources/js/lib/http.js:102`, `Studio/api.js:21`, `Composables/useWorkflow.js:20`, `Pages/Studio/Index.vue:124-200`, `Pages/Canva/Index.vue:65-178` | M |
| FE-02 | Formulario CRUD en línea duplicado en Objetivos, Webhooks, Textos guardados y Campañas, con comportamientos distintos: dos de ellos pisan lo escrito sin preguntar | `Pages/Goals/Index.vue:20-178`, `Pages/Webhooks/Index.vue:25-130` | M |
| FE-03 | Calendario: la tarjeta de publicación está copiada en semana, mes y lista, y cada celda filtra todos los ítems (unas 84.000 comparaciones por render con 500 ítems) | `Pages/Calendar/Index.vue:83, 323-389, 428-490, 530-610` | M |
| FE-04 | La biblioteca del Estudio y Canva no usan las piezas comunes: menú con `<details>`, chips sin `aria-pressed`, campos y avisos propios, sondeo manual | `Pages/Studio/Index.vue:332-463`, `Pages/Canva/Index.vue:276-289, 447, 506, 665` | M |
| FE-05 | Un motor de diálogo y cinco carcasas. El único diálogo con título y cierre vive en `Components/Studio/` | `Components/Studio/StudioDialog.vue:7-24`, `Components/Composer/ActionBar.vue:153` | M |
| FE-06 | Ocho desplegables hechos a mano; cuatro no cierran al hacer clic fuera | `Components/Calendar/ViewsMenu.vue`, `Components/Composer/SavedTextsMenu.vue:42-54` | M |
| FE-07 | El typecheck cubre una lista blanca de 37 ficheros (18 %). ESLint y Prettier solo ven `.vue`, y el `<script>` no se formatea | `tsconfig.frontend.json`, `package.json:15-17`, `.prettierrc` | L |
| FE-08 | La biblioteca del Estudio recibe `kit` y `assets` y no los usa; se recalculan en cada recarga parcial | `app/Services/Studio/StudioEditor.php:32-50`, `StudioController.php:65` | S |
| FE-09 | El compositor es un único trozo de 182 KB; los diálogos pesados se importan en estático | `public/build/assets/Compose-*.js`, `Pages/Posts/Compose.vue:2-15`, `Pages/Studio/Index.vue:17-18` | S |
| FE-10 | `Sites/Edit.vue`: diez editores de bloque en 670 líneas de plantilla; la carcasa de bloque está duplicada con SmartLinks | `Pages/Sites/Edit.vue:353-720`, `Pages/SmartLinks/Index.vue:286-330` | L |
| FE-11 | Cinco formas de elegir un archivo de la biblioteca; en Sitios y SmartLinks solo se ven los últimos 100 o 50, por nombre y sin miniatura | `SiteController.php:82`, `SmartLinkController.php:41`, `Composables/composer/useComposerMedia.js:79-90` | M |
| FE-12 | Inter se carga desde Google Fonts aunque ya está empaquetada; la CSP se abre solo por eso | `resources/views/app.blade.php:30-32`, `app/Http/Middleware/SecurityHeaders.php:60-61` | S |
| FE-13 | `@routes` vuelca las 513 rutas con nombre en cada HTML, incluidas login y páginas públicas | `resources/views/app.blade.php:40`; no existe `config/ziggy.php` | S |
| FE-14 | Formato de números y fechas disperso: cuatro textos distintos para el valor nulo y varias pantallas con la zona del navegador en vez de la de la marca | `Pages/Ads/Index.vue:18-19`, `Pages/Goals/Index.vue:46-52` | M |
| FE-15 | Cuatro patrones de paginación y cinco «Cargar más» propios | `Pages/Inbox/Index.vue:492-511`, `Components/Sites/SiteContactInbox.vue:66-86` | S-M |
| FE-16 | `useComposer.js` sigue siendo una función de 572 líneas, fuera del typecheck y del lint | `Composables/useComposer.js:15-567` | L |
| FE-17 | `Posts/Plan.vue` lleva 90 líneas de confirmación idempotente mezcladas con la interfaz | `Pages/Posts/Plan.vue:118-207` | M |
| FE-18 | Tres mecanismos de sondeo; dos no se pausan con la pestaña oculta | `Composables/useCalendarPublishNow.js:38-49`, `Pages/Studio/Index.vue:70-81` | S |
| FE-19 | Once tablas con ocho estilos de cabecera; el título de página escrito a mano en 35 páginas | `Pages/Activity/Index.vue:119`, `Pages/Ads/Index.vue:120` | M |
| FE-20 | Nueve ayudantes puros en `Composables/`; Tailwind no mira los `.js`; la entrada global importa el catálogo de fuentes del Estudio en todas las páginas | `tailwind.config.js`, `resources/js/app.js:3` | S-M |

Dos avisos que condicionan el plan:

- Las tareas T-64, T-65, T-66 y T-107 de `audit-hardening` figuran cerradas, pero el código conserva lo que describen FE-03, FE-04, FE-10 y FE-16.
- 56 de los 128 tests de `tests/frontend` leen ficheros fuente con `readFileSync`. Mover código entre ficheros puede romperlos aunque el comportamiento no cambie.

Bien resuelto (no tocar): Fabric y pdf-lib solo se cargan en el editor; `lib/http.js` como base del cliente único; `BaseDialog` con `useConfirm`; los 65 tokens de color con modo oscuro; `FormField` con `lib/form-errors.js`; `navigation.js` como fuente única del menú; `usePolling.js`.

## D. Procesos

Tiempos reales de CI: un PR tarda 10,4 min de media y la ejecución en `main` otros 9,1. Con 12 PR al día son unas 4 h diarias. De las últimas 100 ejecuciones, 22 acabaron en rojo: 7 por `composer audit`, 6 por Pest, 5 por infraestructura (apt y Chromium), 3 por tests de navegador y 2 por formato.

| ID | Hallazgo | Evidencia | Esf. |
|---|---|---|---|
| PR-01 | El E2E nocturno lleva 5 de 5 noches en rojo y nada avisa. Esconde dos regresiones reales del corte a UUID; los fallos pasaron de 17 a 29 | `gh run list --workflow nightly.yml`; `.github/workflows/ci-failure-notify.yml:7`; `tests/e2e/pages.spec.ts:404, 430` | M |
| PR-02 | Pest en serie ocupa 407 s de los 9 min del camino crítico. `paratest` ya está instalado; lo bloquean una función global compartida y el estado de los tests de vídeo | `composer.json` (script `test`), `docs/guias/testing.md:47`, `tests/Feature/Workflow/ApprovalTest.php` | M |
| PR-03 | El runtime del Estudio (Chromium, Python) no forma parte de `deploy.sh` ni del smoke, y `app:health` da Chromium por bueno con cualquier carpeta. Ya causó dos averías en producción | `deploy/hestia/deploy.sh`, `app/Support/HealthCheck.php:274-279` | M |
| PR-04 | La CI prueba PHP 8.4, producción corre 8.5 y local 8.3 | `.github/workflows/ci.yml:41, 106, 151, 193`, `deploy/hestia/deploy.sh:42` | S |
| PR-05 | `composer audit` dentro del check obligatorio es la primera causa de rojos y bloquea PR ajenos y el despliegue. No hay Dependabot | 7 de 22 rojos; `.github/` solo contiene `workflows/` | S |
| PR-06 | El smoke posdespliegue es solo de consola y no deja log. La salud no avisa sola | `deploy.sh:83-86`, `deploy/hestia/README.md:344, 349` | S-M |
| PR-07 | Un PR de un fichero de documentación paga la CI completa dos veces (20 min) | `ci.yml:10-13`; PR #49, #46 | S |
| PR-08 | El paso de Chromium y el nocturno siguen dependiendo del mirror de apt | `ci.yml:175`, `nightly.yml:46-62` | S |
| PR-09 | El MySQL del job `php` arranca (29 s) y no se usa; las migraciones nunca corren contra MySQL en CI | `ci.yml:27-36`, `phpunit.xml:29-30` | S |
| PR-10 | El typecheck en lista blanca dejó pasar un fallo que llegó a producción (PR #26) | `tsconfig.frontend.json` | M-L |
| PR-11 | No hay verificación local única: ni hooks, ni comando, ni instrucción en `CLAUDE.md`. `composer test` agota la memoria | `CLAUDE.md`, `CONTINUE-HERE.md:53` | S |
| PR-12 | ESLint y Prettier no cubren 113 `.js`, los 18 scripts de render ni los tests | `package.json:15-17`, `eslint.config.cjs` | M |
| PR-13 | No hay análisis estático de PHP sobre 75.000 líneas | `composer.lock` sin PHPStan ni Larastan | M |
| PR-14 | Las reglas de ignore viven en `.git/info/exclude` y no cubren lo que genera el hook del journal: 24 ficheros sin seguimiento en cada `git status`, con citas literales de la conversación, en un repositorio público | `.git/info/exclude` | S |
| PR-15 | `docs/roadmap` es el 70 % de los ficheros y 226 MB. 84 ficheros (49,7 MB) están versionados pese a estar en `.gitignore` | `git ls-files docs/roadmap` | M |
| PR-16 | La documentación de despliegue está duplicada y se contradice (rutas de PHP 8.4 y 8.5, estado del VPS, `sudo`) | `docs/modulos/despliegue.md`, `deploy/hestia/README.md:60, 301, 331, 364` | M |
| PR-17 | El rollback no se ha ensayado en real y las copias están en el mismo disco | `deploy/hestia/README.md:364`, `CONTINUE-HERE.md` | S-M |
| PR-18 | Sin tags ni versiones: no se sabe qué entró en cada despliegue. El changelog es una sola sección de 67 KB | `git tag` vacío | S |
| PR-19 | Cifras e índices de la documentación desfasados; `RAG-INDEX.md` omite 19 documentos | `README.md:7, 39`, `docs/guias/testing.md:46` | S |
| PR-20 | Repositorio público con datos operativos en `CONTINUE-HERE.md`; 39 ramas fusionadas sin borrar | `gh repo view` | S |

Bien resuelto (no tocar): `deploy.sh` (compila aparte, exige CI verde, vuelca antes de migrar, rollback); la protección de `main`; el arnés E2E con servidor y SQLite por worker; `Http::preventStrayRequests()` global; los secretos nunca han estado en la historia.

## E. Backend general

Contrastado con las secciones C y E de la auditoría del 2026-11-11: C-01, C-02, C-03, C-05, C-07, C-09, C-13 y C-14 están resueltos y no se repiten.

### Fallos y riesgos

| ID | Hallazgo | Evidencia | Esf. |
|---|---|---|---|
| BE-01 | Un destino manual se da por «vencido» a las 24 h y ya no se puede marcar como publicado: la consulta de vencidos no excluye los manuales | `app/Services/PublishRecovery.php:103-119`, `app/Services/ManualPublishService.php:179-181` | S |
| BE-02 | Un token caducado marca la cuenta como «requiere reconexión» sin intentar renovarlo. El de Google dura 1 h; dos pasadas fallidas del refresco dejan YouTube pidiendo reconexión con el refresh token aún válido | `app/Jobs/RefreshSocialAccount.php:73`, `app/Connectors/Google/YouTubeClient.php:89-91`, `RefreshTokens.php:39-40` | M |
| BE-03 | El vídeo de LinkedIn (hasta 500 MB) se sube entero en un solo trabajo de 110 s, sin presupuesto ni reanudación | `app/Connectors/LinkedIn/LinkedInPublisher.php:270-311`, `PublishPostTarget.php:47` | M |
| BE-04 | Los códigos de error son cadenas sueltas y la lista de «ambiguos» solo conoce el 5xx de Meta. Editar el texto tras un 5xx de otra red puede publicar sin comprobar si ya salió (posible duplicado; no reproducido) | `app/Services/Posts/PostTransitions.php:37, 43, 188-193` | M |
| BE-05 | Los errores inesperados solo registran la clase: 28 logs sin mensaje ni traza. Cualquier `QueryException` se trata como carrera | `app/Jobs/PublishPostTarget.php:146-150`, `AutolistService.php:458-463`, `SeriesService.php:194-195, 270` | S-M |
| BE-07 | El scheduler ejecuta la poda de media y la recuperación del Estudio en primer plano antes de publicar; una excepción en una serie corta la generación del resto | `routes/console.php:35, 38, 45, 82`, `SeriesService.php:363-371` | S |
| BE-08 | Trabajos que hacen `release()` con `$tries` fijo acaban en `failed_jobs`; una cuota 429 gasta la única alerta de la hora | `app/Jobs/Concerns/GuardsInsightsErrors.php:40-48`, `AppServiceProvider.php:202-216` | S |
| BE-09 | Tablas sin retención: `webhook_events`, `webhook_deliveries`, `inbox_comments`, `competitor_posts`, instantáneas de métricas y otras cinco | `database/migrations/2026_11_18_092100_*.php:11-36`, `app/Support/Retention.php:19` | S-M |
| BE-15 | Estado operativo duradero en la caché: la sesión de subida de YouTube y los cupos diarios. El rollback ejecuta `cache:clear` | `YouTubeResumableUpload.php:53, 83, 94-97`, `AiAssistant.php:693-722`, `deploy/hestia/deploy.sh:92` | M |

### Duplicación y diseño

| ID | Hallazgo | Evidencia | Esf. |
|---|---|---|---|
| BE-06 | La cola `poll` mezcla subidas de 85 s, refresco de tokens, webhooks, push y correos. Los nombres de cola están en nueve claves de configuración | `Notifications/PasskeyAdded.php:32`, `ManualPublishReminder.php:31`, `PublishRecovery.php:181-192` | M |
| BE-10 | Clientes HTTP de conectores duplicados (LinkedIn y Pinterest son gemelos); la validación del host de subida está escrita seis veces | `LinkedInClient.php:32-140`, `PinterestClient.php:28-146`, `GraphClient.php:70-74` | M |
| BE-11 | Canje y refresco OAuth2 repetido en cinco conectores, ya con divergencias | `GoogleConnector.php:106-189`, `TikTokConnector.php:119-235` | S-M |
| BE-12 | TikTok no tiene cliente: tres capas HTTP y un publisher de 612 líneas | `TikTokPublisher.php:207-590` | M |
| BE-13 | Meta y Google con dos capas HTTP y tablas de error que divergen | `MetaConnector.php:43, 311-434`, `GraphErrors.php:12, 18` | M |
| BE-14 | Las opciones por red y las capacidades del compositor no tienen contrato; el mapa de capacidades está duplicado y difiere entre web y API | `PostPlanner.php:115-181`, `AccountPresenter.php:19-48`, `PostController.php:248-282` | M |
| BE-16 | La traducción de errores de dominio está escrita tres veces (web, API, MCP) con respuestas distintas | 45 `catch (PostValidationException)`; `Api/ApiController.php:62-94`, `Mcp/Tools/SchedulerTool.php:89-127` | M |
| BE-17 | Tres estilos de validación; los filtros del inbox ya divergen (la etiqueta admite 40, 50 o 60 caracteres según la entrada) | `InboxController.php:53, 183`, `Api/InboxApiController.php:33`, `TriageComments.php:51` | M |
| BE-18 | MCP: dos convenciones de nombre, herramientas solapadas, listados sin cursor y `get_report` que exige permiso de escritura | `app/Mcp/Tools/` (65 herramientas) | M |
| BE-19 | `InboxService` (595 líneas) con seis responsabilidades y un SELECT por comentario al sincronizar | `InboxService.php:228-232` | M |
| BE-20 | `AiAssistant` (732 líneas): transporte, cuota y cuatro casos de uso | `app/Services/AiAssistant.php` | M |
| BE-21 | `AutolistService` (666) y `MediaUploadService` (571) mezclan CRUD, generación, importación y limpieza | — | M |
| BE-22 | Leer la media del disco, repetido en seis publishers con mensajes y códigos distintos | `TelegramPublisher.php:71-78`, `MastodonPublisher.php:176-183` | S |
| BE-23 | Doce policies con el mismo `owns()`; `RouteLimits` solo lo usa un test; cinco `assertOwns` privados | `app/Policies/*.php`, `app/Support/RouteLimits.php` | S |

Bien resuelto (no tocar): la máquina de estados de publicación (`PostTransitions`, `PublishOutcomes`); `ConnectorRegistry` y los contratos por capacidad; el refresco programado de tokens; el núcleo de posts compartido por web, API y MCP; los presupuestos de paso; el aislamiento por usuario y el outbox de webhooks.

No revisado a fondo: `ReportService`, `Export/FullExport`, `SmartLinkService`, `CompetitorService` y los comandos de consola uno a uno.

## F. WhatsApp: publicar en un canal como en Telegram

**Conclusión: hoy no se puede automatizar por una vía oficial.**

- La WhatsApp Business Platform (Cloud API) envía y recibe mensajes desde un número de empresa. Sus API documentadas son mensajes, plantillas de marketing, gestión, llamadas y grupos. No hay ningún endpoint para publicar en un canal.
- La ayuda de WhatsApp indica que las actualizaciones de un canal se envían desde la pestaña Novedades de la aplicación.
- Lo único oficial sobre canales es la Meta Content Library API, de solo lectura y pensada para investigación.
- Los servicios que sí ofrecen publicar en canales (Whapi.Cloud y similares) usan una sesión de WhatsApp Web no oficial. Incumplen las condiciones de WhatsApp y exponen el número a un bloqueo. No se recomienda.

Diferencia con Telegram: Telegram tiene una Bot API pública y un bot administrador puede publicar en el canal (`app/Connectors/Telegram/TelegramPublisher.php`). WhatsApp no tiene equivalente.

**Lo que sí se puede hacer con lo que ya existe.** La app ya tiene publicación manual (`app/Services/ManualPublishService.php`): a la hora programada avisa, muestra el texto para copiar y la media para descargar, y el usuario marca la publicación como hecha. WhatsApp encaja como una red «solo manual»:

1. Se conecta guardando el nombre y el enlace del canal, sin credenciales.
2. Se programa como cualquier otra red, con sus límites de texto y media.
3. A la hora llega el aviso (también por push al móvil) con un botón «Compartir» que usa la hoja de compartir del sistema con el texto y el archivo.
4. El usuario elige el canal en WhatsApp y marca la publicación como hecha.

Queda por comprobar en un móvil real si la hoja de compartir permite elegir un canal como destino; si no, el flujo es copiar, descargar y abrir el enlace del canal.

Fuentes: [About the WhatsApp Business Platform](https://developers.facebook.com/documentation/business-messaging/whatsapp/about-the-platform) · [About channels on the WhatsApp Business app](https://faq.whatsapp.com/809740894165112) · [WhatsApp channel updates, Meta Content Library API](https://developers.facebook.com/docs/content-library-and-api/content-library-api/guides/wa-channel-update) · [Whapi.Cloud: Automate WhatsApp Channels via API](https://whapi.cloud/how-to-automate-whatsapp-channels-api)
