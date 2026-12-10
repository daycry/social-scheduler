# Plan de pruebas — Auditoría 2026-12: refactor, procesos y Estudio

| | |
|---|---|
| **Estado** | borrador |
| **Plan** | [`improvement-plan.md`](improvement-plan.md) |
| **URL local** | http://localhost:8080 (`npm run test:e2e`: Playwright levanta su propio servidor con `APP_ENV=e2e`). Manuales: el entorno del usuario con sus cuentas reales |

> Los E2E corren en los proyectos Chromium `desktop`, `mobile` (375) y `mobile-360`, con los usuarios `e2e-sec-<proyecto>@example.test` y los helpers de `tests/e2e/helpers.ts`. Una sola ejecución de Playwright a la vez y nunca mezclada con builds.
>
> Lo que no tiene pantalla (retención, colas, tokens, render, MCP, CI) se fija con Pest, los tests de Node y `tests/studio_runtime`, no aquí. Cada tarea lo indica en su campo **Cubre (tests)**.

## Automáticos (E2E — los ejecuta `qa` con Playwright)

### E2E-01 — Papelera y eliminación definitiva de diseños
- **Objetivo**: archivar, restaurar y eliminar definitivamente un diseño y una exportación.
- **Precondiciones**: app en `http://localhost:8080`; usuario `e2e-sec-*` con una marca `e2e-` y un diseño con una exportación lista.
- **Pasos**:
  1. Archivar el diseño desde la biblioteca.
  2. Abrir la papelera y eliminarlo definitivamente, confirmando.
  3. Borrar una exportación suelta de otro diseño.
- **Aserciones**:
  - [ ] El diseño desaparece de la papelera y su URL responde 404.
  - [ ] La exportación borrada no aparece en el historial.
  - [ ] Sin desbordamiento a 375 y 360 px y axe limpio.
- **Capturas esperadas**: papelera con el diálogo de confirmación.
- **Cubre tareas**: T-11

### E2E-02 — Panel de recursos: desvincular y paginar
- **Objetivo**: desvincular un recurso sin uso y cargar más recursos.
- **Precondiciones**: app en `http://localhost:8080`; marca con más de una página de recursos y uno usado en un diseño.
- **Pasos**:
  1. Abrir el editor y el panel «Recursos».
  2. Cargar más recursos.
  3. Desvincular uno sin uso e intentar desvincular uno en uso.
- **Aserciones**:
  - [ ] El recurso sin uso desaparece.
  - [ ] El recurso en uso muestra el motivo y no se desvincula.
  - [ ] Exportar no añade recursos nuevos al panel.
- **Capturas esperadas**: panel de recursos con el aviso de recurso en uso.
- **Cubre tareas**: T-10

### E2E-03 — WhatsApp: conectar, componer y publicar a mano
- **Objetivo**: recorrer el flujo manual completo de un canal de WhatsApp.
- **Precondiciones**: app en `http://localhost:8080`; `WHATSAPP_ENABLED=true`; marca `e2e-` sin cuentas de WhatsApp.
- **Pasos**:
  1. Conectar un canal con nombre y enlace.
  2. Componer una publicación con imagen para ese canal y programarla.
  3. Abrir la página manual y marcarla como publicada.
- **Aserciones**:
  - [ ] El destino se guarda como manual y el calendario lo muestra como pendiente manual.
  - [ ] La página manual ofrece copiar, descargar y abrir el canal.
  - [ ] Tras marcarla, el estado es «publicada».
- **Capturas esperadas**: conexión del canal; página manual.
- **Cubre tareas**: T-23, T-24, T-04

### E2E-04 — Plantillas: galería, campos e instanciado
- **Objetivo**: crear un diseño desde una plantilla con campos de texto e imagen.
- **Precondiciones**: app en `http://localhost:8080`; catálogo de sistema sincronizado y una imagen en la biblioteca.
- **Pasos**:
  1. Abrir la galería y filtrar por categoría y formato.
  2. Elegir una plantilla con foto.
  3. Rellenar titular e imagen y crear el diseño.
- **Aserciones**:
  - [ ] El diseño se abre con el texto y la imagen sustituidos y la máscara respetada.
  - [ ] Un campo opcional vacío usa su valor por defecto.
  - [ ] Sin desbordamiento a 375 y 360 px y axe limpio.
- **Capturas esperadas**: galería filtrada; diálogo de campos; diseño creado.
- **Cubre tareas**: T-40, T-42, T-43, T-46

### E2E-05 — Plantillas: guardar como plantilla y añadir página desde el editor
- **Objetivo**: guardar un diseño como plantilla de marca y reutilizarlo dentro de otro diseño.
- **Precondiciones**: app en `http://localhost:8080`; un diseño con un texto y una imagen.
- **Pasos**:
  1. Marcar el texto como campo con etiqueta.
  2. Guardar como plantilla de marca con categoría.
  3. En otro diseño, abrir la pestaña «Plantillas» y añadir una página desde ella.
- **Aserciones**:
  - [ ] La plantilla aparece en la galería con su miniatura y categoría.
  - [ ] La página añadida se adapta al tamaño del diseño.
- **Capturas esperadas**: formulario de plantilla; pestaña «Plantillas» del editor.
- **Cubre tareas**: T-44, T-43

### E2E-06 — Tema de marca tras editar
- **Objetivo**: comprobar que aplicar el kit vuelve a tematizar un diseño editado.
- **Precondiciones**: app en `http://localhost:8080`; marca con kit y un diseño creado desde una plantilla de sistema.
- **Pasos**:
  1. Reordenar y duplicar capas en el diseño.
  2. Cambiar la paleta del kit de la marca.
  3. Aplicar el kit al diseño.
- **Aserciones**:
  - [ ] Los elementos con rol toman los colores nuevos, incluidos los derivados.
  - [ ] Un elemento recoloreado a mano conserva su color.
- **Capturas esperadas**: antes y después de aplicar el kit.
- **Cubre tareas**: T-41

### E2E-07 — Editor: guías, alinear y distribuir
- **Objetivo**: colocar elementos con imán y con la barra de alineación.
- **Precondiciones**: app en `http://localhost:8080`; un diseño con tres rectángulos.
- **Pasos**:
  1. Arrastrar un rectángulo cerca del centro de la página.
  2. Seleccionar los tres y alinear a la izquierda.
  3. Distribuir en vertical y deshacer.
- **Aserciones**:
  - [ ] El rectángulo queda centrado y se ve la guía mientras se arrastra.
  - [ ] Los tres comparten el borde izquierdo y quedan equidistantes.
  - [ ] Deshacer revierte cada operación en un paso.
- **Capturas esperadas**: guía visible; barra de alineación.
- **Cubre tareas**: T-49, T-50, T-47

### E2E-08 — Editor: formas, iconos y estilos de texto
- **Objetivo**: insertar una forma, un icono y un titular de marca.
- **Precondiciones**: app en `http://localhost:8080`; marca con kit que tenga fuentes.
- **Pasos**:
  1. Buscar «flecha» en el panel de elementos e insertar una.
  2. Insertar un icono.
  3. Añadir un titular.
- **Aserciones**:
  - [ ] Forma e icono se insertan como capas editables.
  - [ ] El titular usa la fuente de marca.
  - [ ] El panel es operable con teclado.
- **Capturas esperadas**: panel de elementos con la búsqueda.
- **Cubre tareas**: T-51, T-52, T-48

### E2E-09 — Creación en lote
- **Objetivo**: generar diseños y borradores desde una tabla.
- **Precondiciones**: app en `http://localhost:8080`; una plantilla con dos campos y una tabla de datos con cinco filas, una de ellas inválida.
- **Pasos**:
  1. Abrir el asistente de lote, elegir plantilla y tabla.
  2. Revisar el emparejado propuesto y la vista previa.
  3. Generar y, al terminar, crear borradores con cadencia diaria.
- **Aserciones**:
  - [ ] Se crean cuatro diseños en una carpeta y la fila inválida aparece con su motivo.
  - [ ] Repetir la tanda no duplica diseños.
  - [ ] Los borradores aparecen en el planificador con fecha propuesta y sin programar.
- **Capturas esperadas**: paso de emparejado; progreso; planificador.
- **Cubre tareas**: T-53, T-54, T-55

### E2E-10 — Biblioteca del Estudio y Canva con las piezas comunes
- **Objetivo**: comprobar menús, filtros, avisos y estados vacíos comunes.
- **Precondiciones**: app en `http://localhost:8080`; marca con diseños y sin conexión de Canva.
- **Pasos**:
  1. Abrir el menú de un diseño y cerrarlo con Escape y con clic fuera.
  2. Recorrer los filtros con teclado.
  3. Abrir Canva sin conexión.
- **Aserciones**:
  - [ ] Solo hay un menú abierto a la vez.
  - [ ] Los filtros exponen `aria-pressed`.
  - [ ] Canva muestra el estado vacío y los avisos comunes.
  - [ ] Axe limpio en los tres tamaños.
- **Capturas esperadas**: menú abierto; Canva vacío.
- **Cubre tareas**: T-69, T-67, T-68

### E2E-11 — Calendario a 375 px
- **Objetivo**: usar las tres vistas del calendario en móvil.
- **Precondiciones**: app en `http://localhost:8080`; marca con veinte publicaciones en el mes.
- **Pasos**:
  1. Abrir el calendario en semana, mes y lista.
  2. Abrir una publicación desde cada vista.
- **Aserciones**:
  - [ ] La tarjeta muestra las mismas insignias en las tres vistas.
  - [ ] La vista de mes no desborda a 375 ni a 360 px.
- **Capturas esperadas**: mes a 375 px.
- **Cubre tareas**: T-71

### E2E-12 — Selector de media único
- **Objetivo**: elegir una imagen antigua desde Sitios y SmartLinks.
- **Precondiciones**: app en `http://localhost:8080`; biblioteca con más de 120 imágenes.
- **Pasos**:
  1. En un sitio, abrir el selector y buscar una imagen antigua.
  2. Repetir en un SmartLink.
- **Aserciones**:
  - [ ] El selector muestra miniaturas, busca y pagina.
  - [ ] La imagen elegida se guarda en ambos casos.
- **Capturas esperadas**: selector con resultados.
- **Cubre tareas**: T-72, T-75

## Manuales (M — los realiza una persona)

### M-01 — Compartir en un canal de WhatsApp desde el móvil
- **Qué revisar**: Con un canal propio, pulsar «Compartir» en la página manual desde Android e iOS con texto e imagen.
- **Por qué no se automatiza**: Depende de la aplicación de WhatsApp y de cada sistema.
- **Criterio de aceptación**:
  - [ ] Queda anotado si la hoja de compartir permite elegir el canal.
  - [ ] El texto y la imagen llegan íntegros.
- **Cubre tareas**: T-22, T-24

### M-02 — Uso de disco del Estudio en producción
- **Qué revisar**: Medir `studio-exports/` antes de desplegar la fase 2, tras la primera pasada de limpieza y una semana después.
- **Por qué no se automatiza**: Solo se puede medir en el VPS.
- **Criterio de aceptación**:
  - [ ] El tamaño baja tras la primera pasada.
  - [ ] Se mantiene estable una semana con uso normal.
- **Cubre tareas**: T-09, T-11, T-12

### M-03 — Hoja de contactos de las plantillas con foto
- **Qué revisar**: Revisar a ojo la hoja de contactos de las seis familias con el kit de aipocalipsis.
- **Por qué no se automatiza**: Es un juicio de calidad visual.
- **Criterio de aceptación**:
  - [ ] El usuario da el visto bueno a cada familia.
  - [ ] Lo rechazado vuelve a la tarea con su motivo.
- **Cubre tareas**: T-46

### M-04 — Tanda real en lote de aipocalipsis
- **Qué revisar**: Generar por MCP una tanda de tarjetas de frases desde una tabla y revisar los borradores.
- **Por qué no se automatiza**: Usa la marca y las cuentas reales.
- **Criterio de aceptación**:
  - [ ] Los diseños y los borradores existen y sus ids se comunican al usuario.
  - [ ] Nada se publica sin confirmación.
- **Cubre tareas**: T-56

### M-05 — Reconexión de los clientes MCP
- **Qué revisar**: Tras el renombrado de herramientas, reconectar Claude Code, Claude Desktop, Codex y OpenCode.
- **Por qué no se automatiza**: Depende de la caché de cada cliente.
- **Criterio de aceptación**:
  - [ ] Los cuatro listan las herramientas nuevas.
  - [ ] `patch_design` cambia un texto en un diseño real.
- **Cubre tareas**: T-64, T-63

### M-06 — Despliegue con runtime y rollback real
- **Qué revisar**: Hacer un despliegue con el smoke nuevo y ensayar un rollback con un commit inocuo.
- **Por qué no se automatiza**: Requiere el VPS de producción.
- **Criterio de aceptación**:
  - [ ] El log del despliegue muestra el render de prueba.
  - [ ] El rollback deja la versión anterior sirviendo.
- **Cubre tareas**: T-05, T-87

### M-07 — Smokes reales de publicación
- **Qué revisar**: Publicar un vídeo largo en LinkedIn (cuando haya página) y dejar YouTube dos horas sin uso antes de sincronizar el inbox.
- **Por qué no se automatiza**: Exige cuentas y redes reales.
- **Criterio de aceptación**:
  - [ ] El vídeo se sube en varias pasadas.
  - [ ] YouTube no pide reconexión.
- **Cubre tareas**: T-16, T-15

## Cobertura (tarea → escenarios)

| Tarea | Escenarios |
|---|---|
| T-04 | E2E-03 |
| T-05 | M-06 |
| T-09 | M-02 |
| T-10 | E2E-02 |
| T-11 | E2E-01, M-02 |
| T-12 | M-02 |
| T-15 | M-07 |
| T-16 | M-07 |
| T-22 | M-01 |
| T-23 | E2E-03 |
| T-24 | E2E-03, M-01 |
| T-40 | E2E-04 |
| T-41 | E2E-06 |
| T-42 | E2E-04 |
| T-43 | E2E-04, E2E-05 |
| T-44 | E2E-05 |
| T-46 | E2E-04, M-03 |
| T-47 | E2E-07 |
| T-48 | E2E-08 |
| T-49 | E2E-07 |
| T-50 | E2E-07 |
| T-51 | E2E-08 |
| T-52 | E2E-08 |
| T-53 | E2E-09 |
| T-54 | E2E-09 |
| T-55 | E2E-09 |
| T-56 | M-04 |
| T-63 | M-05 |
| T-64 | M-05 |
| T-67 | E2E-10 |
| T-68 | E2E-10 |
| T-69 | E2E-10 |
| T-71 | E2E-11 |
| T-72 | E2E-12 |
| T-75 | E2E-12 |
| T-87 | M-06 |

El resto de tareas no tiene pantalla nueva y se cubre con las suites indicadas en el ledger.
