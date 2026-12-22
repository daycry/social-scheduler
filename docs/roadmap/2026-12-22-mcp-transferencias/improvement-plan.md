# Plan: subir y descargar recursos por MCP · 22 de diciembre de 2026

Progreso en [tasks.md](tasks.md), que es el ledger canónico. Rama y PR únicas: `feat/mcp-transferencias`.

## Punto de partida

Un asistente conectado al MCP no tiene su token a mano. El ticket de subida devolvía una dirección que lo exigía, así que no podía enviar el archivo. Tampoco había forma de descargar un recurso.

## Decisiones

- **Enlaces firmados y temporales**, como los de informes y exportaciones: 10 minutos para descargar y 2 horas para subir, ambos configurables.
- **Rutas distintas para subir y descargar.** Laravel no firma el método HTTP: con una sola ruta, un enlace de descarga serviría para subir.
- **Permisos:** descargar exige `media:read`. Pedir el ticket exige `resources:upload` y `media:write`, porque el enlace permite enviar bytes.
- **Vigencia:** quien tenga un enlace puede usarlo hasta que caduque. El de subida solo vale mientras el archivo está pendiente. En disco local se vuelve a comprobar la cuenta al usarlo.
- **Subidas simultáneas:** cada intento escribe y valida su propio temporal. Solo confirma el primero que encuentra el archivo pendiente bajo bloqueo de fila. Guarda primero y mueve al final para reintentar si la base de datos detecta un interbloqueo.
- **Integridad:** cada subida del cliente exige el tamaño exacto. Una subida local incompleta y un cierre `single` prematuro en R2 conservan la reserva para reintentar. Cada archivo admite seis PUT firmados por minuto.

## Fuera de esta iniciativa

- Miniaturas de los GIF.
- Prueba con R2 real: producción usa disco local.
- Como producción usa disco local, queda fuera copiar a otra clave de R2 antes de validar las subidas genéricas `single`, cuya URL prefirmada sigue vigente tras `complete`.
