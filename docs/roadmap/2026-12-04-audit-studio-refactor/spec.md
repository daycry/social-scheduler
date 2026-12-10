---
spec: audit-studio-refactor
descripcion: Refactor, mejora de procesos y salto de calidad del Estudio (plantillas, editor, render y MCP) a partir de la auditoría del 2026-12-04.
estado: borrador
creado: 2026-12-04
plan: improvement-plan.md
---

# Auditoría 2026-12: refactor, procesos y Estudio

> **Auditoría:** [`audit.md`](audit.md) · **Plan:** [`improvement-plan.md`](improvement-plan.md) · **Ledger:** [`tasks.md`](tasks.md)

## Contexto y objetivo

El usuario pidió el 2026-12-04 una auditoría para ver qué se puede refactorizar, qué procesos mejorar y, sobre todo, cómo mejorar el sistema tipo Canva y sus plantillas, con libertad para proponer mejoras de valor. Durante la auditoría pidió además revisar si WhatsApp puede publicar en un canal como Telegram.

La auditoría ([`audit.md`](audit.md)) recoge unos cien hallazgos con evidencia. Esta spec los convierte en requisitos.

## Requisitos

### R1. Red de seguridad

1. El E2E nocturno vuelve a verde y avisa cuando falla.
2. La CI prueba la versión de PHP de producción.
3. El despliegue instala y comprueba el runtime del Estudio, y el smoke incluye un render real.
4. Se corrige el fallo de nombres de página en documentos con línea de tiempo.

### R2. Disco y ciclo de vida del Estudio

1. Las exportaciones listas y los intermedios de vídeo tienen retención y limpieza.
2. Los recursos del Estudio se pueden desvincular y no crecen con cada exportación.
3. Diseños y exportaciones se pueden eliminar definitivamente.

### R3. Procesos de desarrollo

1. La CI de un PR baja de 10 a unos 5 minutos (Pest en paralelo) y un PR solo de documentación no paga la suite.
2. Lint, formato, typecheck y análisis estático cubren todo el código, no una lista blanca.
3. Existe un comando único de verificación local, documentado para personas y agentes.

### R4. Contrato único del documento

1. Las reglas del documento del Estudio se declaran una sola vez y las interpretan PHP y JS.
2. Un corpus de conformidad compartido demuestra que ambos validadores aceptan y rechazan lo mismo.

### R5. Plantillas

1. Un único modelo de plantilla con ámbito de sistema, de usuario y de marca, con categoría, descripción, formato y miniatura.
2. Campos tipados de texto y de imagen.
3. El tema por roles del kit de marca sobrevive a la edición: cambiar el kit vuelve a tematizar el diseño.
4. Galería de plantillas también dentro del editor.
5. Familias nuevas con fotografía, con el mismo control de calidad que las actuales.
6. Las mismas operaciones en web, API y MCP.

### R6. Editor

1. Guías inteligentes con imán, y alinear y distribuir.
2. Biblioteca de formas e iconos, y estilos de texto de marca.
3. `canvas.js` y `Editor.vue` partidos por responsabilidad antes de añadir lo anterior.

### R7. Creación en lote (mejora propuesta)

Una plantilla más una tabla de datos produce un diseño por fila y, si se pide, un borrador programado por diseño con la cadencia elegida. Disponible en web y MCP.

Caso de uso de referencia: las tarjetas de frases de aipocalipsis. Una tabla con cincuenta frases y una plantilla dan cincuenta piezas listas para revisar y programar.

### R8. Render eficiente

Recursos por fichero en vez de base64, miniaturas por tandas, vista previa sin esperas largas y tramos de vídeo adaptativos.

### R9. MCP y API del Estudio

Edición parcial por id de elemento, `get_design` con lo justo, lote y borrado, nombres coherentes y un solo controlador para web y API.

### R10. Frontend: una sola aplicación

Cliente HTTP, diálogo, desplegable, selector de media, paginación y formato únicos, usados también por el Estudio y Canva.

### R11. Backend general

Los hallazgos de la sección E de la auditoría.

### R12. WhatsApp

No hay API oficial para publicar en canales (ver sección F de la auditoría). Se añade WhatsApp como red de publicación manual asistida, sin servicios no oficiales.

## Fuera de alcance

- Pasarelas no oficiales de WhatsApp.
- Colaboración en tiempo real con cursores en el editor.
- Banco de fotos de terceros (Unsplash, Pexels): depende de claves y condiciones de uso; se puede plantear después.
- Reescribir la historia de git para reducir el tamaño del repositorio.
- Migrar el frontend a TypeScript.

## Restricciones

- Código limpio, sin alias, shims ni compatibilidad hacia atrás: lo viejo se borra y se actualizan los usos.
- Estudio y parte social son una sola aplicación: mismos componentes, navegación y patrones.
- Editor web, API y MCP comparten validadores y servicios.
- TDD con test rojo observado. La CI completa debe quedar en verde en cada PR.
- Cada cambio del contrato MCP se documenta y obliga a reconectar los clientes.
- Todo el diseño de plantillas es original: no se copian plantillas, fotos ni elementos de Canva ni de otros catálogos.

## Decisiones que necesita el usuario

| #                 | Decisión                                                             | Opción recomendada                                                         |
| ----------------- | -------------------------------------------------------------------- | -------------------------------------------------------------------------- |
| D1                | Alcance: todo el plan o por olas                                     | Aprobar la ola A (fases 1 y 2) ya y el resto por olas                      |
| D2                | Retención de los ficheros de exportaciones listas                    | 30 días; la copia de la biblioteca se conserva                             |
| <a id="D3"></a>D3 | Dejar de adjuntar cada exportación como recurso de la marca          | Sí                                                                         |
| D4                | WhatsApp como red manual asistida                                    | Sí, tras la prueba de compartir en un móvil                                |
| D5                | Fotografías de las plantillas nuevas                                 | Generadas con la IA del Estudio y revisadas a mano; sin bancos de terceros |
| D6                | Visibilidad del repositorio y datos operativos en `CONTINUE-HERE.md` | Decidir; el plan no lo cambia sin respuesta                                |
| D7                | Subir el requisito de PHP a 8.5                                      | Sí, tras pasar la CI en 8.5                                                |

## Criterio de cierre

- E2E nocturno en verde tres noches seguidas.
- Uso de disco de `studio-exports/` estable tras una semana de uso en producción.
- CI de un PR de código en 6 minutos o menos.
- Corpus de conformidad del documento en verde en Pest y en Node.
- Una pieza de aipocalipsis creada en producción desde una plantilla con foto y otra tanda creada en lote desde una tabla, con sus ids comunicados al usuario.
