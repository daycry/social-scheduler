---
verificacion: obligatoria
---

# Subir y descargar recursos por MCP

> Ledger canónico del [plan](./improvement-plan.md).

## Resumen de progreso

| Fase | Completadas | Total | Estado |
|---|---|---|---|
| Fase 1 — Enlaces | 2 | 2 | completado |
| Fase 2 — Integridad y cierre | 2 | 2 | completado |

## Fase 1 — Enlaces

### T-01 — Descargar un recurso

- **Estado**: completado
- **Verificación**: `tests/Feature/Media/MediaTransfersTest.php`: contenido por MCP y REST, firmas, dueño, estados, rangos y nombre del archivo.

**Criterios de aceptación**

- [x] `download_media` y `GET /api/v1/media/{asset}/download-link` devuelven el mismo enlace.
- [x] Un archivo ajeno responde igual que uno que no existe.
- [x] La descarga conserva los bytes y el nombre original, y no se guarda en caché.

### T-02 — Subir un archivo sin token

- **Estado**: completado
- **Verificación**: `tests/Feature/Media/MediaTransfersTest.php` y `tests/Feature/Media/ResourceChannelsTest.php`: recorrido completo por MCP y cada permiso por separado.

**Criterios de aceptación**

- [x] El ticket trae dirección firmada, método, cabeceras y caducidad.
- [x] Pedirlo exige `resources:upload` y `media:write`, y la denegación queda auditada.
- [x] `manage_resources(action=complete)` cierra las subidas de R2.
- [x] Un enlace de descarga no sirve para subir, ni al revés.

## Fase 2 — Integridad y cierre

### T-03 — Subidas simultáneas

- **Estado**: completado
- **Verificación**: `MediaTransfersTest.php`, `MediaUploadTest.php` y `StudioAudioTest.php` cubren la carrera, la limpieza, el reintento de la confirmación y la reanudación del audio por web.

**Criterios de aceptación**

- [x] Una segunda subida no puede cambiar un archivo ya validado, ni por la web ni por la API.
- [x] La limpieza periódica borra los temporales huérfanos.
- [x] Las subidas de cliente exigen el tamaño exacto. Un PUT local corto devuelve 422 y conserva la reserva para reintentar con el mismo enlace. Un objeto corto en R2 queda inválido con el motivo. Los tamaños internos estimados o desconocidos se aceptan.
- [x] Un cierre local prematuro devuelve 409. Un audio recibido por completo puede reanudar el análisis. Una finalización tardía conserva el archivo ya validado.
- [x] Se reintenta la confirmación tras un interbloqueo. El estado se revierte si falla el movimiento del temporal.
- [x] Si falta el objeto `single` en R2/S3, `complete` devuelve 409 y la reserva sigue pendiente.
- [x] El borrado durante el PUT firmado devuelve un 404 público y queda auditado como denegado.
- [x] El PUT firmado tiene un límite compartido por archivo además del límite por IP. Una firma inválida no consume el cupo del archivo.
- [x] La descarga web admite nombres antiguos con separadores. Una firma caducada o alterada devuelve 403 en castellano.

**Evidencia TDD de la segunda revisión**

- RED `MediaTransfersTest.php`: el PUT truncado devolvió 200, el borrado reveló la clase y el id, faltó el 429 por archivo, la descarga web dio 500 y la firma inválida salió en inglés.
- RED `MediaUploadTest.php`: el cierre prematuro local y `single` devolvió 422 terminal, la finalización tardía cambió el estado a inválido, el tamaño interno 0 fue rechazado, el movimiento ocurrió antes de guardar y «database is locked» no se reintentó.
- RED `StudioAudioTest.php`: el cuerpo truncado invalidó la reserva de audio.
- GREEN: 448 pruebas de Media, 336 de MCP, 393 de Studio e identificadores públicos, 66 del validador de medios y permisos, y 40 de frontend. Pint, OpenAPI y `git diff --check` en verde. R2 se simuló. Se excluyeron los casos con sockets locales y quedaron omitidos ocho casos nativos que requieren activación explícita.

### T-04 — Documentación, revisión y despliegue

- **Estado**: completado
- **Verificación**: Revisión independiente, suite completa y comprobaciones estáticas en verde. R2 se probó con simulación.

**Criterios de aceptación**

- [x] Guías, OpenAPI, permisos y ejemplos de configuración describen el resultado.
- [x] La regla de Nginx admite archivos grandes y no registra las firmas.
