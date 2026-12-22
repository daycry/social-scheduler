---
verificacion: obligatoria
---

# YouTube, solo desde la web

> Ledger canónico del [plan](./improvement-plan.md).

## Resumen de progreso

| Fase | Completadas | Total | Estado |
|---|---|---|---|
| Fase 1 — Regla y accesos externos | 3 | 3 | completado |
| Fase 2 — Salidas automáticas | 3 | 3 | completado |
| Fase 3 — Textos y cierre | 2 | 2 | completado |

## Fase 1 — Regla y accesos externos

### T-01 — Una regla y una clasificación completa

- **Estado**: completado
- **Verificación**: `tests/Feature/WebOnly/CoverageTest.php` y `tests/Unit/Networks/NetworkCatalogTest.php`.

**Criterios de aceptación**

- [x] La red reservada a la web se declara solo en `Network::isWebOnly()`.
- [x] Las 69 herramientas del MCP, todas las rutas `api.*` y las rutas de la web sin sesión están clasificadas; una nueva sin clasificar hace fallar la prueba.

### T-02 — Lecturas sin YouTube

- **Estado**: completado
- **Verificación**: `tests/Feature/WebOnly/ReadsTest.php`, `ChannelsTest.php` y `PublicTest.php`.

**Criterios de aceptación**

- [x] Ninguna lectura del MCP o de la API contiene los datos centinela de YouTube.
- [x] Los totales, el estado de las publicaciones mixtas y las páginas se calculan sin YouTube.
- [x] El calendario .ics conserva la programación y no lleva nada de lo que responda YouTube.
- [x] Las cifras y los informes avisan con `web_only_networks` si la marca tiene YouTube.
- [x] La web conserva los datos y las acciones.

### T-03 — Rechazos

- **Estado**: completado
- **Verificación**: `tests/Feature/WebOnly/ReadsTest.php`: compara la base de datos entera antes y después de todos los rechazos.

**Criterios de aceptación**

- [x] Nombrar o cambiar YouTube desde fuera responde 403 y no cambia ni encola nada. Queda auditado en el MCP y en la API, también en el Estudio.
- [x] Los lotes rechazan cada elemento con su motivo y aplican el resto.
- [x] Un recurso ajeno responde 404, sin mencionar YouTube.
- [x] Al editar, programar o publicar, la comprobación se repite con los destinos bloqueados.
- [x] La clave de idempotencia de un lote no comparte respuesta entre la web y un cliente externo.

## Fase 2 — Salidas automáticas

### T-04 — Informes

- **Estado**: completado
- **Verificación**: `tests/Feature/WebOnly/ChannelsTest.php`: contenido del CSV, informes antiguos y migración de ida y vuelta en SQLite.

**Criterios de aceptación**

- [x] El informe pedido desde fuera no incluye YouTube y el de la web sí.
- [x] La lista de la web marca con «Sin YouTube» los informes pedidos desde fuera.
- [x] Un informe de la web con YouTube, o sin fuentes registradas en una marca que lo ha tenido, responde 403.

### T-05 — Webhooks

- **Estado**: completado
- **Verificación**: `tests/Feature/WebOnly/ChannelsTest.php`.

**Criterios de aceptación**

- [x] Las publicaciones y los comentarios de YouTube no generan eventos.
- [x] Una entrega guardada de YouTube se cancela sin enviarse.

### T-06 — Resumen semanal

- **Estado**: completado
- **Verificación**: `tests/Feature/WebOnly/ChannelsTest.php`: cuerpo exacto enviado al proveedor simulado.

**Criterios de aceptación**

- [x] Al proveedor de IA no viajan cifras de YouTube ni las marcas que solo tienen YouTube.
- [x] Sin marcas que resumir no se llama al proveedor. El correo indica lo que el párrafo no cuenta.

## Fase 3 — Textos y cierre

### T-07 — Documentación y textos

- **Estado**: completado
- **Verificación**: `tests/Feature/Legal/LegalPagesTest.php`, OpenAPI interpretado sin errores y comprobaciones de frontend.

**Criterios de aceptación**

- [x] La privacidad lo dice en español y en inglés, y nombra los correos, avisos y páginas públicas donde aparecen los datos.
- [x] Las instrucciones del MCP, OpenAPI, las guías, los módulos y los avisos de la web describen el resultado.

### T-08 — Revisión y suite completa

- **Estado**: completado
- **Verificación**: revisión independiente con sus correcciones en `tests/Feature/WebOnly`; suite completa sobre la versión final (6570 pruebas de PHP pasadas, 9 omitidas; 1417 de interfaz).

**Criterios de aceptación**

- [x] Con la regla desactivada fallan las pruebas nuevas; con ella, pasan.
- [x] Revisión independiente hecha y sus hallazgos corregidos.
- [x] PR abierta y CI en verde ([PR 82](https://github.com/daycry/social-scheduler/pull/82)).
- [x] Desplegado en producción el 2026-12-22: las cifras externas son las de la web menos YouTube y el MCP responde 403 al pedirlo.
