# Plan de la auditoría completa · 21 de diciembre de 2026

Hallazgos en [audit.md](audit.md); progreso en [tasks.md](tasks.md), que es el ledger canónico.

## Orden

Cada fase es una rama y una PR propias, encadenadas en este orden para poder revisarlas por separado:

| Fase | Rama | Contenido |
|---|---|---|
| 1 · Auditoría | `audit/2026-12-21-informe` | Informe, plan, ledger y cierre del plan del 4 de diciembre |
| 2 · Procesos | `fix/procesos-auditoria` | Despliegue, copias, nocturno y CI |
| 3 · Seguridad | `fix/seguridad-auditoria` | Cuentas, sesiones, invitados, límites y tamaño de peticiones |
| 4 · Interfaz | `fix/frontend-auditoria` | Errores visibles, trabajo sin guardar, vocabulario y piezas comunes |
| 5 · Publicación | `fix/publicacion-auditoria` | Reintentos sin duplicados, autolistas, series, colas y conectores |
| 6 · Recursos | `fix/recursos-gestor` | Gestor, selector único, protección, importación y caducidad de descargas |
| 7 · Plantillas | `fix/estudio-plantillas` | Identidad de marca, composición, galería y campos |
| 8 · Creación en lote | `feat/studio-lote` | Característica nueva: de una tabla a diseños y borradores con fecha |
| 9 · Refactor posterior | `refactor/estudio-ligero`, `refactor/interfaz-comun` | Disco y rendimiento del Estudio, y piezas comunes de interfaz |

## Criterios

- Prueba en rojo antes de cada arreglo y revisión independiente antes de unir.
- Sin alias ni compatibilidad con lo antiguo: se borra y se actualizan los usos.
- Estudio y parte social usan los mismos componentes y patrones; web, API y MCP, los mismos servicios.
- Suite completa en verde en cada PR: Pint, Pest, typecheck, lint, Prettier, Node, build, E2E afectados y auditorías de dependencias.

## Decisiones

- **Característica nueva:** creación en lote (A-12). Es la que mejor une el Estudio con el calendario y aprovecha plantillas, tablas de datos, Recursos y borradores, que ya existen.
- **Borrar recursos:** lo ya publicado no impide borrar; plantillas de publicación, SmartLinks, sitios e imagen de marca sí.
- **Descargas del Estudio:** caducan a los 30 días (`STUDIO_EXPORT_FILES_DAYS`; 0 = no caducan). Se pueden volver a generar.
- **Vídeo:** 512 MB con disco local y 4 GB con R2.
- **Aplicar identidad de marca:** ante la duda, conserva lo que la persona eligió.
- **`audit` sigue siendo obligatorio** para unir a `main`, como pide la constitución.

## Fuera de esta iniciativa

- Apertura del registro a personas externas con cuotas, aplazada por decisión anterior.
- Respuesta a Google sobre el acceso de MCP, API e IA a YouTube, pendiente de decisión del usuario.
- WhatsApp como red manual, familias nuevas de plantillas, división de las clases y páginas más grandes, y ensayo de vuelta atrás en el VPS. El [plan del 4 de diciembre](../2026-12-04-audit-studio-refactor/tasks.md) se cierra y anota el motivo en cada tarea.
