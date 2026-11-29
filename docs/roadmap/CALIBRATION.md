# Calibración del roadmap

Histórico estimado frente a real que usa `evaluator` al estimar. Solo calibran las filas con `tokens/hora` medido; las que llevan `(estimado)` no entran en la mediana.

| fecha | slug | desv. producción % | desv. tokens % | tokens/hora (medido) | causa principal | ajuste sugerido |
|---|---|---|---|---|---|---|
| 2026-11-10 | 2026-11-03-creative-social-suite | n/d (sin evaluación) | n/d (sin evaluación) | **(estimado)** sin evaluación ni usage-meter por tarea: no hay medida que calibrar | Arnés nativo de 900 s abandonado a mitad; rojos E2E por concurrencia; CI rota sin detectar | Evaluación previa obligatoria en iniciativas de más de 20 tareas; usage-meter por tarea; documentación al cerrar cada tarea |
| 2026-11-28 | 2026-11-11-audit-hardening | n/d (ejecución sin imputación consolidada) | n/d (uso total sin consolidar) | **(estimado)** sin muestra comparable | El primer Pest de cierre tomó 6 min 5 s. Detectó el nombre de una migración con fecha futura y que la copia aislada carecía del entorno Python de tipografías. Node tardó 21,2 s con dos procesos. | Comprobar Poppler, el entorno tipográfico y las reglas de fecha antes de reservar la ventana de QA. Usar un solo trabajador de Playwright. [Informe de QA](2026-11-11-audit-hardening/testing/qa-final/report.md) |

> Ratio vigente: sin muestras medidas (mediana de 0 muestras)
