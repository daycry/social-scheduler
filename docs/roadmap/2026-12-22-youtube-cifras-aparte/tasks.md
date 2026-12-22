---
verificacion: obligatoria
---

# Cifras de YouTube aparte

> Ledger canónico del [plan](./improvement-plan.md).

## Resumen de progreso

| Fase | Completadas | Total | Estado |
|---|---|---|---|
| Fase 1 — Cálculos y pantallas | 4 | 4 | completado |
| Fase 2 — Cierre | 1 | 1 | completado |

## Fase 1 — Cálculos y pantallas

### T-01 — Totales sin YouTube y canales por separado

- **Estado**: completado
- **Verificación**: `tests/Feature/WebOnly/StandaloneFiguresTest.php` y `tests/Feature/Analytics`.

**Criterios de aceptación**

- [x] Los totales de la web son los del MCP y la API.
- [x] Cada canal sale con sus propias cifras; dos canales no se suman.
- [x] La página de YouTube es de un canal y permite elegir otro.
- [x] En el resumen, las consultas no crecen con las cuentas ni con los snapshots.

### T-02 — Informes, CSV y correo semanal

- **Estado**: completado
- **Verificación**: `tests/Feature/WebOnly/StandaloneFiguresTest.php`: contenido del PDF, de los CSV y del correo.

**Criterios de aceptación**

- [x] Los totales dicen que no incluyen YouTube y cada canal tiene su apartado con el aviso.
- [x] Una marca que solo tiene YouTube no muestra totales vacíos.

### T-03 — Campañas, reciclado, etiquetas, objetivos y competidores

- **Estado**: completado
- **Verificación**: `tests/Feature/WebOnly/StandaloneFiguresTest.php`.

**Criterios de aceptación**

- [x] Ninguno suma ni promedia YouTube con otras redes.
- [x] Los competidores de YouTube no llevan puestos en la pantalla ni en el CSV.

### T-04 — Pantallas, aviso y documentación

- **Estado**: completado
- **Verificación**: `tests/e2e/standalone-figures.spec.ts` en escritorio y móvil, con comprobación de accesibilidad.

**Criterios de aceptación**

- [x] El aviso acompaña las cifras calculadas en la web.
- [x] La privacidad, las guías y los módulos describen el resultado.

## Fase 2 — Cierre

### T-05 — Revisión, suite completa y despliegue

- **Estado**: completado
- **Verificación**: revisión con ocho hallazgos importantes y seis menores, corregidos con pruebas en `StandaloneFiguresTest`; Pest, Node (1417) y E2E afectados en local.

**Criterios de aceptación**

- [x] Revisión independiente hecha y sus hallazgos corregidos.
- [x] Suite completa y CI en verde ([PR 84](https://github.com/daycry/social-scheduler/pull/84)).
- [x] Desplegado en producción el 2026-12-22 con el visto bueno del usuario: los totales de la web son los de la API y cada canal conserva sus cifras.
