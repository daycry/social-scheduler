# Estudio: auditoría de solo lectura (2026-12-21)

Versión auditada: `97a3802f`. «Demostrado» = script desechable ejecutado sobre el código real. «Leído» = se deduce del código, sin ejecutarlo. No se han lanzado la aplicación, las suites ni el editor en un navegador.

## 1. Plantillas

### Qué funciona (comprobado)
- 42 plantillas × 10 kits al **crear**: 0 textos desbordados, fuera de zona segura, solapados o con contraste insuficiente. La comprobación solo cubre textos, no figuras.
- Web (JS) y MCP (PHP): 0 diferencias en 6 kits × 42 plantillas. `templates.generated.json` está al día.

### Hallazgos

#### N-ST-01 · ALTA · Cambiar de kit y pulsar «Aplicar identidad de marca» puede dejar textos invisibles o desbordados
- **Dónde:** `app/Services/Studio/StudioAutomation.php:246-335`; el tema por roles se descarta en `StudioService.php:257` (`reference()`); botón en `resources/js/Pages/Studio/Editor.vue:652`.
- **Escenario (demostrado):** diseño creado con un kit, se cambia el kit y se reaplica. La sustitución empareja color nº 1 con color nº 1, sin saber cuál es fondo o texto y sin revisar contraste ni ancho de la fuente nueva. Fallos de texto en las 42 plantillas: oscuro→claro 46 (versus: «MONTE» a 1,11:1); claro→oscuro 16 (las cuatro neón, todo el texto a 1,00:1); de un kit azul marino a uno verde con Montserrat 17 (versus-historia, oferta-historia y evento-historia: textos invisibles, desbordados o solapados; en ese kit las fuentes estaban escritas en minúsculas, lo que puede influir en los desbordes). Con otro cambio (estándar→azul), 0.
- **Afecta también** a «Usar plantilla» y variantes con la casilla del kit marcada: usan la misma función (leído).
- **Arreglo:** guardar los roles anclados al id del elemento y reaplicar con `StudioTemplateTheme`; en diseños sin roles, recalcular contraste y ancho tras sustituir. **Esfuerzo:** M.

#### N-ST-02 · ALTA · Si el diseño se creó antes de configurar el kit, «Aplicar identidad» casi no hace nada y dice que sí
- **Dónde:** `StudioService.php:67` y `:324` (la referencia pasa a ser la paleta morada por defecto, que no está en el documento); mensaje en `resources/js/Studio/composables/useEditorDesignOperations.js:120`.
- **Escenario (demostrado):** marca sin kit → crear desde plantilla → configurar kit → aplicar. 16 de 42 plantillas no cambian nada; en las demás solo cambian los blancos (222 de 589 capas). Aparece «Identidad de marca aplicada».
- **Arreglo:** guardar como referencia el kit propio de la plantilla (`template.kit`) y avisar cuando no cambie nada. **Esfuerzo:** S-M.

#### N-ST-03 · ALTA · Con un kit de primer color oscuro y sin neutro oscuro, desaparecen figuras
- **Dónde:** `resources/js/Studio/template-catalog/palette.js:69-73` y `app/Services/Studio/StudioTemplatePalette.php:30-33`. El primer color oscuro activa el modo oscuro, pero sin neutro oscuro el papel cae al crema por defecto y la tinta queda blanca.
- **Escenario (demostrado):** kits de un solo color azul marino o negro, y verde oscuro + crema claro. En este último, papel y tinta son el mismo color. 26 figuras quedan casi invisibles (blanco sobre crema, 1,11:1) en 16 plantillas: diagonal de versus, «Barra · Octubre» y ficha «312» de resultados, filetes de editorial y suizo, progreso de educativo, indicador de dato. Los textos se salvan porque se recalculan. Las páginas de cierre pensadas en oscuro salen blancas.
- **Arreglo:** decidir claro/oscuro según el papel realmente elegido, usar el color oscuro de marca como papel o como tinta, y añadir figuras a la prueba de calidad. Cambiar JS y PHP a la vez. **Esfuerzo:** S.

#### N-ST-04 · MEDIA · Guardar solo un logo o la marca de agua tiñe el catálogo de morado
- **Dónde:** `StudioService.php:324`, `:366`, `:380`, `:396`.
- **Escenario (leído):** una marca sin kit guarda solo un logo. `persistKit` fusiona con los valores por defecto y los persiste: paleta `#7c3aed/#111827/#ffffff` y Arial. Desde entonces `systemTemplateKit` los toma por colores elegidos.
- **Arreglo:** persistir solo lo enviado; los valores por defecto, solo para mostrar. Revisar las filas ya creadas. **Esfuerzo:** S.

#### N-ST-05 · MEDIA · La fuente de marca se ignora sin aviso en muchos titulares
- **Dónde:** `resources/js/Studio/template-catalog/theme.js:31-51`, `composition.js:28-52`.
- **Escenario (demostrado):** titulares que usan la fuente del kit, de 42: Arial 0, Unbounded 7, Caveat 15, Inter 18, Montserrat 18, Space Grotesk 19, DM Sans 21, Anton 37. Con Montserrat en ambos papeles, 31 plantillas mezclan familias (editorial-feed: Montserrat, Fraunces e Inter).
- **Causa:** ancho estimado con mucho margen; si no cabe, se descarta la fuente en vez de reducir el cuerpo.
- **Arreglo:** medir el ancho real, reducir el cuerpo hasta un mínimo y avisar si aun así no cabe. **Esfuerzo:** M.

#### N-ST-06 · MEDIA · Figuras que se confunden con el fondo en suizo y educativo
- **Dónde:** `palette.js` (`pop` cae a `accent`), `template-catalog/swiss.js:40`, `:92`, `:103`; `campaigns.js:221`.
- **Escenario:** con un solo color vivo utilizable, los filetes de suizo-feed, suizo-historia y suizo-agenda quedan a 1,00:1 (demostrado). La tarjeta blanca «Fondo del consejo» de educativo desaparece sobre papel blanco (visto en el render con kit estándar).
- **Arreglo:** elegir `pop` y tarjetas por contraste con el fondo donde van. **Esfuerzo:** S.

#### N-ST-07 · MEDIA · Campos con tilde, eñe, espacios o en tablas no funcionan
- **Dónde:** `StudioAutomation.php:16`, `:24`, `:160`, `:180`; ayuda en `Editor.vue:1259-1260`, que no menciona límites.
- **Escenario (demostrado):** `{{título}} {{año}} {{ nombre }} {{precio}}` más `{{precio2}}` en una tabla: solo se detecta `precio`. Los demás no se piden y salen literales en el diseño.
- **Arreglo:** aceptar letras Unicode y espacios exteriores, recorrer celdas de tabla y avisar de llaves no reconocidas. **Esfuerzo:** S.

#### N-ST-08 · MEDIA · Las plantillas de sistema no tienen campos y la API REST no las ofrece
- **Dónde:** `templates.generated.json` (ningún `{{campo}}`), `app/Http/Controllers/Studio/StudioApiController.php:44-47`, `app/Mcp/Tools/CreateDesign.php`.
- **Escenario:** por MCP se crea con `template`, pero cambiar los textos exige reenviar el documento entero. Por REST no se puede listar ni usar una plantilla de sistema.
- **Arreglo:** campos en el catálogo y una vía común de listado e instanciación. **Esfuerzo:** M.

#### N-ST-09 · MEDIA · Defectos de composición visibles incluso con la paleta propia
Vistos en renders; juicio visual, no regla automática.
- oferta-historia: interletraje negativo (`campaigns.js:66`, `:72`), se pisan letras de «Arte en casa» y el «18».
- dato-cuadrado: se solapan el 6 y el 8; la cifra no se alinea con el margen.
- lista-feed: CTA a unos 10-15 px de la tercera tarjeta; número pegado a la barra.
- antes-despues-cuadrado: rótulos pegados arriba de su caja; fotos con margen 50 y texto con 84.
- resena-historia: el avatar toca la cita.
- oferta y antes-despues: el CTA cae a negro puro porque el acento no llega a 4,5:1.
- **Arreglo:** ajuste plantilla a plantilla con hoja de contacto. **Esfuerzo:** M.

#### N-ST-10 · BAJA · Uso confuso de las plantillas propias
- **Dónde:** `resources/js/Pages/Studio/Index.vue:386-391`, `:472`; `Components/Studio/VariantsDialog.vue`, `TemplateInstanceDialog.vue`; `Editor.vue:255`.
- Pulsar la miniatura edita la propia plantilla, no crea un diseño. Tampoco hay control para que deje de ser plantilla. «Duplicar» crea otra plantilla.
- Los campos empiezan vacíos y se envían vacíos: el texto desaparece sin aviso. Las peticiones JSON del Estudio conservan `''` (`bootstrap/app.php:41-48`).
- «Usar plantilla» no deja elegir tamaño, aunque el servidor lo admite (`StudioAutomation.php:67`).
- **Arreglo:** miniatura → «Usar plantilla», «Editar» aparte, campos sin rellenar señalados, selector de tamaño. **Esfuerzo:** S.

#### N-ST-11 · BAJA · Tablas, gráficos y conectores no reciben la identidad
- **Dónde:** `StudioAutomation.php:306-319` (leído): solo relleno, trazo, sombra, fuente de texto y logos.
- **Arreglo:** recorrer también los estilos de tabla y gráfico. **Esfuerzo:** S-M.

#### N-ST-12 · BAJA · Detalles del catálogo
- La búsqueda ignora la descripción (`Index.vue:91`).
- La caché de vistas previas guarda 42 entradas y hay más páginas que plantillas (`resources/js/Studio/previews.js:4`, `:33`), así que se redibujan.
- La lista de fotos de plantilla está copiada en `StudioDocument.php:224`, `document.js:354` y `canvas.js:342`.
- **Esfuerzo:** S.

## 2. Otros hallazgos nuevos

#### N-ST-13 · MEDIA · Un vídeo que falla sin nombre deja la carga colgada
- **Dónde:** `resources/js/Studio/canvas.js:386`: usa `photo`, que no existe en `videoElement`.
- **Escenario (demostrado con la función real y un vídeo simulado):** con `name` rechaza bien; sin `name` lanza `ReferenceError` y la promesa no termina. El servidor no envía `name` (`StudioRenderResources.php:92`), así que en un render el fallo acabaría en tiempo agotado en vez de nombrar el recurso (esto último, leído).
- **Arreglo:** quitar `photo` de esa línea y probar el caso. **Esfuerzo:** S.

#### N-ST-14 · BAJA · Aviso de obsolescencia en PHP 8.5
- **Dónde:** `StudioTemplatePalette.php:29`. Con un kit sin neutros, «Using null as an array offset is deprecated» (demostrado con 8.5.13).
- **Arreglo:** comprobar lista vacía antes de `array_key_last`. **Esfuerzo:** S.

## 3. Vigencia de la auditoría del 2026-12-04

| ID | Estado | Prueba actual |
|---|---|---|
| A-01 | VIGENTE | `StudioTemplates.php:53-60` lee el JSON; `StudioApiController.php:44-47` no admite plantilla |
| A-02 | PARCIAL | Hay fotos reemplazables (`canvas.js:432`, `:769`), pero no campo de imagen en `{{campos}}` |
| A-03 | VIGENTE | `StudioService.php:257`; daño demostrado en N-ST-01 y N-ST-02 |
| A-04 | VIGENTE | El catálogo sigue en `resources/js/Studio/templates.js` y se compila |
| A-05 | VIGENTE | `Editor.vue:626` solo ofrece «Guardar como plantilla» |
| A-06 | VIGENTE | Sin guías ni imán en `canvas.js` |
| A-07 | PARCIAL | Alinear a la página ya existía (`Inspector.vue:668-674`, `canvas.js:955`); falta distribuir y alinear entre objetos |
| A-08 | VIGENTE | `Editor.vue:788`: cinco formas (rectángulo, elipse, triángulo, línea, trazado), sin iconos |
| A-09 | VIGENTE | `document.js:62` (Arial 64), usado por `canvas.js:748-750` |
| A-10 | VIGENTE | `canvas.js`, 1073 líneas |
| A-11 | VIGENTE | `Editor.vue`, 1395 líneas |
| A-12 | VIGENTE | `StudioAutomation.php:76-97`, sin tablas de datos |
| SB-01 | VIGENTE | `DesignExport.php` (`pruneScope`) solo poda fallidas o canceladas sin fichero |
| SB-02 | RESUELTO | Guardar en Recursos es explícito (`StudioExports.php:174`); se puede desvincular (`ResourceLibrary.php:147`); el editor solo recibe los recursos del documento (`StudioAssets.php:108`) |
| SB-03 | VIGENTE | `StudioRenderResources.php:92`, `:119`; `render.mjs:23` |
| SB-04 | VIGENTE | `static-renderer.mjs:17`; `StudioThumbnails.php:28` |
| SB-05 | VIGENTE | `StudioService.php:124-173`, `:470`; `StudioController.php:163-165` devuelve el documento entero (leído, consultas no medidas) |
| SB-06 | VIGENTE | `StudioDocument.php:40` y `document.js:299` siguen siendo reglas paralelas; no se repitieron las seis divergencias |
| SB-07 | PARCIAL | `StudioTimeline.php:47` sigue descartando el nombre limpio, pero el PPTX lo limpia al escribir (`StudioPptxExporter.php`, `esc`) |
| SB-08 | VIGENTE | Igual que A-01 |
| SB-09 | VIGENTE | Igual que A-03 |
| SB-10 | VIGENTE | `StudioTemplates.php:40-49`; sin daño hoy: el catálogo no tiene grupos |
| SB-11 | VIGENTE | `routes/studio.php:45-47` sin `throttle`; tope y deduplicación solo en `StudioBatchExport` |
| SB-12 | VIGENTE | `StudioService.php:206`; no hay `forceDelete` de diseños |
| SB-13 | VIGENTE | `StudioRenderer.php:111`, `StudioThumbnails.php:98`; sin limpieza de carpetas estáticas huérfanas |
| SB-14 | RESUELTO | `GetDesign.php` delega en `StudioEditor::api` |
| SB-15 | VIGENTE | `routes/studio.php:45` registra y `studio-api.php:52` renderiza con la misma ruta; el lote solo está en web |
| SB-16 | PARCIAL | Hay listado de plantillas propias y enum de las de sistema; faltan edición parcial, lote y borrado; `apply-kit` sigue en `ManageDesign.php:32` |
| SB-17 | VIGENTE | `StudioAssets.php:183`, `StudioFonts.php:282-301` |
| SB-18 | VIGENTE | `StudioAvRecovery.php:50`, `:70`, `:95`, `:107`, `:169` |
| SB-19 | VIGENTE | A 21 de diciembre quedan cuatro migraciones con fecha futura (22, 23, 23 y 24); `StudioDocumentMigration.php:25`, `:104` |
| SB-20 | VIGENTE | Conexión fija en `ProcessStudioAvPhase.php:20` y `RenderStudioPreview.php:39` |
| SB-21 | VIGENTE | `audiovisual-plan.js:67`; `av-video.mjs` abre un Chromium por tramo |
| SB-22 | VIGENTE | `StudioPreview.php:117`, `:130`, `StudioPreviewRenderer.php:161` (espera de 25 s y base64) |
| SB-23 | PARCIAL | El kit ya se lee una vez (`StudioEditor.php:65-66`); las fuentes del documento se calculan dos veces (`:68` y `StudioService.php:253`) y se valida hasta tres (`StudioAutomation.php:49`, `:82`; `StudioService.php:64`) |
| SB-24 | VIGENTE | 68 ficheros PHP en `app/Services/Studio`; 409 distinto en `StudioAutomation.php:47` |

## 4. Orden propuesto
1. N-ST-03, N-ST-04, N-ST-13 (S). 2. N-ST-01 y N-ST-02 juntos: comparten causa (A-03/SB-09). 3. N-ST-05, N-ST-06, N-ST-09 con hoja de contacto. 4. N-ST-07, N-ST-10. 5. N-ST-08 con A-01.

## 5. Sin comprobar
- Comportamiento en un navegador con la aplicación en marcha; exportación comparada píxel a píxel con el editor.
- Código muerto: `exportCanvas` y `serializePage` de `canvas.js` solo aparecen en pruebas en una búsqueda por texto; sin confirmar.
