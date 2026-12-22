# Creación en lote: de una tabla a borradores con fecha

Origen: A-12 y las tareas T-53 a T-56 del plan [2026-12-04-audit-studio-refactor](../2026-12-04-audit-studio-refactor/tasks.md). Es la característica nueva elegida en esta iniciativa.

## Qué resuelve

Hoy, veinte tarjetas con la misma composición y distinto texto son veinte copias a mano, veinte exportaciones y veinte publicaciones. Con la creación en lote, un diseño y una tabla dan un diseño por fila y, si se pide, un borrador por fila con su imagen, su texto y una fecha propuesta. Ninguna otra pantalla une el Estudio con el calendario.

## Recorrido

Se abre desde **Crear en lote** en Mis diseños, en una plantilla propia y en el editor de un diseño guardado.

1. **Datos.** Pegar celdas de una hoja de cálculo, subir un CSV o elegir una tabla de datos de la marca. La primera fila son los nombres de columna. De 1 a 100 filas.
2. **Qué cambia.** Cada hueco del diseño se empareja con una columna o se deja como está. Los huecos son:
   - los campos `{{campo}}`,
   - las capas de texto sin campos, por su nombre de capa,
   - las capas de imagen: la columna lleva el nombre o el UUID de un archivo de Recursos de la marca.

   Se propone el emparejado por nombre, sin distinguir mayúsculas ni tildes. También se elige la columna que da nombre a cada diseño.
3. **Publicaciones (opcional).** Cuentas de la marca, columna del texto y fechas: una columna de fecha, o un inicio con una cadencia (cada N días a una hora, o los días de la semana marcados).
4. **Revisión.** Vista previa real de las tres primeras filas y la lista de filas con problemas: columna vacía en un hueco obligatorio, imagen que no está en Recursos, fecha no válida o pasada, texto que supera el límite de una red.

Al confirmar, el servidor procesa el lote en cola. La pantalla del lote muestra cada fila con su estado, el motivo si falla, y enlaces al diseño y al borrador. Las filas fallidas se reintentan sin repetir las demás.

## Reglas

- Los diseños de un lote quedan en una carpeta nueva con el nombre del lote.
- Los borradores quedan como **borrador con fecha propuesta**. Nada se programa ni se publica: el usuario los programa desde el calendario o el compositor, con el mismo flujo de aprobación de la marca.
- El lote usa la revisión del diseño vigente al confirmar. Cambiar después el original no altera lo que falta.
- Una fila con error no detiene las demás.
- Repetir la misma petición (`request_key`) devuelve el mismo lote. Reintentar una fila reutiliza lo ya creado.
- Las exportaciones respetan el tope de exportaciones activas por usuario: el lote avanza según se liberan.
- Una imagen nueva cubre el hueco de la anterior sin deformarse, igual que «Reemplazar foto» en el editor.
- Cancelar un lote detiene lo pendiente y conserva lo creado.
- Diseños, tablas, archivos y cuentas ajenos: 404.
- Mismas reglas y servicio en web, API y MCP.

## Fuera de alcance

- Lotes con vídeo: el diseño debe exportarse como imagen. Un diseño con línea de tiempo de vídeo se rechaza con su motivo.
- Gráficos y tablas dentro del diseño alimentados por la fila.
- Programar directamente sin revisión.

## Criterios de aceptación

- [x] Pegar tres filas en un diseño con dos textos y una foto produce tres diseños con su contenido, en una carpeta propia.
- [x] Con cuentas y cadencia semanal, hay tres borradores con la imagen, el texto y la fecha en la zona horaria de la marca, también al cruzar un cambio de hora.
- [x] Una fila con una imagen inexistente queda con error y motivo, y las otras dos terminan.
- [x] Repetir la petición no duplica nada, y reintentar la fila corregida crea solo la suya.
- [x] La revisión enseña tres vistas previas reales antes de crear nada.
- [x] La API y MCP crean un lote con filas en línea o una tabla guardada y consultan su progreso.
- [x] Recorrido completo con teclado y a 390 px, sin desbordamiento.
