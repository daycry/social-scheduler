# Plan de gestión de recursos de marca

## Objetivo y alcance

Configurar la identidad visual de una marca y reutilizar sus archivos al crear o editar publicaciones. La entrega actual comprende las fases 1 y 2, con implementación y pruebas en local. El despliegue requiere aprobación del usuario. Antes de empezar, revisar el diff de trabajo y conservar los cambios existentes del Estudio y de documentación.

## Fase 1. Logotipo y marca de agua desde Identidad

En cada apartado de Identidad, ofrecer «Subir imagen» y «Elegir de Recursos». Aprovechar el flujo de subida, la vinculación a la marca y la validación del kit existentes. Mantener el límite de 30 logotipos y las preferencias de la marca de agua. Mostrar una vista previa que responda a los cambios de posición, tamaño, margen y opacidad. Conservar «Guardar identidad» como acción para aplicar la configuración.

**Criterios de aceptación**

- [ ] En una marca vacía se pueden subir dos imágenes distintas, asignarlas y guardar la identidad desde la misma pantalla.
- [ ] En una marca con archivos previos se pueden elegir un logo y una marca de agua sin volver a subirlos. El caso observado en Marble Party Race utiliza `logo.png` y `watermark-1920x1080.png`. Reproducirlo con una marca local de prueba.
- [ ] Tras recargar, las imágenes y los ajustes coinciden con lo guardado. La prueba de exportación existente sigue aplicando la marca seleccionada.

Punto de entrada: [BrandIdentityPanel.vue](../../../resources/js/Pages/Brands/BrandIdentityPanel.vue). Prueba de referencia: [marca de agua y exportación](../../../tests/e2e/studio-watermark-batch.spec.ts).

## Fase 2. Un punto de entrada para añadir archivos a una publicación

Reunir la subida desde el dispositivo, la selección de Recursos y las importaciones disponibles bajo «Añadir archivos». Mantener las condiciones actuales de disponibilidad de cada proveedor. Mostrar cuándo el archivo está adjunto al borrador y cuándo se puede reutilizar en la marca. Revisar tanto la creación como la edición.

**Criterios de aceptación**

- [ ] Una imagen subida desde una publicación se puede seleccionar desde Recursos al editar una segunda publicación de la misma marca.
- [ ] Si la subida termina pero falla la vinculación a Recursos, el archivo permanece en el borrador. Reintentar recupera el vínculo sin retransmitir el archivo ni duplicar el adjunto.
- [ ] Elegir una imagen existente conserva el orden de los adjuntos. La selección respeta la marca activa y sus permisos.
- [ ] Los recorridos de ambas fases funcionan en escritorio y móvil. Registrar pruebas ejecutadas, resultados y pendientes al finalizar cada fase.

Revisar juntos la [barra del compositor](../../../resources/js/Components/Composer/EditorToolbar.vue), la [sección multimedia](../../../resources/js/Components/Composer/MediaSection.vue), el [selector de biblioteca](../../../resources/js/Components/Composer/MediaLibraryPicker.vue) y la [gestión de vínculos y reintentos](../../../resources/js/Composables/useStudioAssetLinks.js).

### Decisiones de la revisión de fase 2 (10 de diciembre de 2026)

La restricción por marca se aplica al compositor web al crear, actualizar y validar en vivo. Sus selectores solo listan recursos de la marca activa. En edición, el UUID de la publicación permite conservar sus archivos históricos, incluidas las portadas. Para un adjunto exclusivo de otra marca, la respuesta de edición indica `linkable: false` y la interfaz oculta «Añadir a Recursos».

Conservan el contrato de medios del mismo propietario la API v1, MCP, las plantillas, las autolistas, el reciclado, el duplicado, la creación de publicaciones desde una exportación del Estudio (`StudioController.php:306`) y la creación y actualización de series web (`PostWorkflowController.php:112,119`).

El compositor necesita su propio POST de vinculación. Los archivos que llegan por dispositivo, URL, Drive o GIF se vinculan automáticamente y ese POST rechaza los exclusivos de otra marca. El POST del Estudio representa una decisión explícita de compartir un archivo propio entre marcas. Ambos usan `StudioAssets::attach` para bloquear el medio y crear o recuperar el vínculo. «Duplicar en otra marca» conserva los adjuntos del borrador y, en la misma transacción, comparte en Recursos de la marca destino solo los que admite el Estudio.

## Propuestas posteriores

3. Biblioteca paginada por marca, filtros, desvinculación y guardado explícito de exportaciones. El [plan del gestor de Recursos](../2026-12-10-gestor-de-recursos/improvement-plan.md) absorbe esta propuesta junto con [T-10 de la auditoría del Estudio](../2026-12-04-audit-studio-refactor/tasks.md#t-10--recursos-del-estudio-sin-autoadjuntar-desvincular-y-paginar).
4. Recuperación de publicaciones fallidas por red con indicación de la acción necesaria y reintento por destino.
5. Creación de «Resultados del mes» con datos reales de Analítica y tratamiento explícito de periodos incomparables.
