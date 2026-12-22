---
verificacion: obligatoria
---

# Librerías a su última versión

> Ledger canónico del [plan](./improvement-plan.md).

## Resumen de progreso

| Fase | Completadas | Total | Estado |
|---|---|---|---|
| Fase 1 — Lote compatible | 1 | 1 | completado |
| Fase 2 — Saltos mayores | 3 | 3 | completado |
| Fase 3 — Cierre | 1 | 1 | completado |

## Fase 1 — Lote compatible

### T-01 — PHP, JavaScript, Python y acciones de CI

- **Estado**: completado
- **Verificación**: suite completa de Pest y Node, tipos, lint, formato, compilación y pruebas del runtime de Python con las versiones nuevas; CI de la PR 85.

**Criterios de aceptación**

- [x] Sin avisos de seguridad y sin excepciones en `composer audit`.
- [x] Los rechazos de passkeys conservan su causa en la auditoría.
- [x] CI en verde.

## Fase 2 — Saltos mayores

### T-02 — Inertia 3

- **Estado**: completado
- **Verificación**: pruebas de Node con Inertia real (1416/1416), Pest (6607, 9 omitidas) y Playwright en la CI de la PR 86.

**Criterios de aceptación**

- [x] Los fallos de servidor, los cortes de red y los sondeos silenciosos se comportan como antes.
- [x] CI en verde.

### T-03 — Tailwind 4

- **Estado**: completado
- **Verificación**: comparación de capturas antes y después en escritorio y móvil, en claro y en oscuro.

**Criterios de aceptación**

- [x] Sin diferencias visuales no buscadas (208 capturas en escritorio y móvil, en claro y en oscuro; cambian a propósito las casillas, que se unifican).
- [x] CI en verde.

### T-04 — Pest 5, Symfony 8 y PHP 8.4

- **Estado**: completado
- **Verificación**: suite completa con PHP 8.5: 6607 pruebas, 9 omitidas. TypeScript 7 se descarta: `vue-tsc` 3.4.4 no arranca con él.

**Criterios de aceptación**

- [x] Mismo número de pruebas que antes del cambio.
- [x] CI en verde.

## Fase 3 — Cierre

### T-05 — Revisión independiente y despliegue

- **Estado**: completado
- **Verificación**: PR 85 a 88 fusionadas y `50e23d37` desplegado el 2026-12-22; `app:health` correcto, cola a cero y Python del Estudio con las versiones nuevas.

**Criterios de aceptación**

- [x] Revisión independiente hecha y sus hallazgos corregidos.
- [x] Desplegado en producción con el visto bueno del usuario.
