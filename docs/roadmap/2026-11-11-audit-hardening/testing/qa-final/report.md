# QA de cierre · audit-hardening

Rama `feature/audit-hardening`, base `8164f187`. La ejecución usa una copia física aislada con PHP, SQLite desechable, Chromium y proveedores simulados. Los tamaños de navegador son 1440 × 900, 375 × 812 y 360 × 740. En móvil se ejecutan los escenarios etiquetados `@responsive`.

## Verificaciones

| Comprobación | Resultado |
|---|---|
| Pest completo | 5.014 aprobadas, 9 omitidas por el entorno, 0 fallos y 39.049 aserciones en 6 min 11 s. |
| Node, build y estáticos | 933/933 en 23,2 s con concurrencia de Node limitada a dos procesos. Build Vite/Studio, TypeScript, ESLint, Prettier y Pint focal pasaron. |
| Carga inicial | Editor 627.289 B frente a 1.131.218 B en T-51 (−44,55 %). PDF y nueve diálogos fuera del grafo estático. Ficha general de marca 60.667 B minificados y 23.201 B gzip. [Manifiesto medido](vite-manifest-evidence.json) |
| Playwright E2E-39 y recorridos asociados | Pasada integral de 939 casos en 96 min 32 s con un trabajador. 928 aprobados, 4 omisiones previstas y 7 fallos iniciales. Repetición serial con 26/26 en 3 min 38 s, que recupera los siete fallos y verifica los cinco recorridos suplementarios en los tres tamaños. [Resultados conciliados](playwright-summary.json) · [Gate de la repetición](playwright-supplement-gate.json) |
| API-01 · publicaciones | HTTP 200 con la única publicación propia de la marca. |
| API-02 · recursos | HTTP 200 para la lista de marcas propias y HTTP 404 para la marca sintética de la otra cuenta. |
| API-03 · salud estricta | HTTP 200 en estado sano. Un aviso degrada el estado y da 200 en modo ordinario y 503 con `strict: true`. El scheduler caído da 503. |
| Dependencias | Composer y npm sin avisos sobre los lockfiles auditados. |
| OpenAPI | Valida con 12 avisos existentes sobre la restricción opcional `additionalProperties`. `quota` es opcional y el diff identifica cero cambios incompatibles. [Diff del contrato](openapi-diff.json) |
| Trazabilidad | 118 hallazgos de auditoría y 25 ítems de unificación, sin faltantes ni duplicidades. F-21, F-26 y F-27 incluyen decisión de alcance documentada. |

Los smokes HTTP usaron `curl` contra el router real en loopback, con API key y token de salud sintéticos. El check nativo y el de la versión de LinkedIn se desactivaron en ese proceso para probar el contrato de salud y la señal del scheduler de forma determinista. [Evidencia HTTP](api-evidence.json)

La preparación detectó 17 fallos en Pest, con 4.997 pruebas aprobadas y nueve omitidas. Se corrigió el nombre de la migración de T-104 y se añadió a la copia aislada el entorno Python del proyecto, que incluye el motor tipográfico. La repetición de Node con dos procesos recuperó un fallo intermitente del render nativo. Los recorridos focales detectaron que los títulos del panel de IA saltaban de nivel al entrar desde la cabecera del editor. Se añadió el encabezado de sección y se volvió a comprobar el recorrido con `axe` activo.

E2E-13 comprueba en navegador la pausa de Informes con la página oculta y el tope de 40 consultas. Canva usa el mismo composable con un tope de 30 ciclos y tiene un recorrido de navegador que observa el paso de «En cola» a «Listo». Las pruebas de Node verifican la pausa, la cancelación y el agotamiento del composable compartido.

La revisión de trazabilidad añadió recorridos de navegador para E2E-02, E2E-03, E2E-04, E2E-05 y E2E-18. La pasada general detectó dos selectores que coincidían con el menú y el enlace principal de Identidad, una prueba de marca de agua que aún usaba la ruta anterior en los tres tamaños y un comprobador de carga que esperaba una clave de Vite reservada antes al diálogo compartido. La repetición verificó los ajustes de las pruebas. El séptimo fallo fue `ERR_NO_BUFFER_SPACE` de Chromium en Windows al abrir Claves API a 360 px. La misma prueba pasó en un nuevo proceso. Los 122 archivos del candidato se verificaron por hash al acabar la pasada general. Las incorporaciones posteriores se limitaron a pruebas y sus fixtures.

La comprobación estática de Node pidió acotar un selector de la prueba de autoguardado. Tras ajustarlo, volvieron a pasar las 933 pruebas Node y ese recorrido pasó 3/3 en los tres tamaños. [Gate del recorrido de autoguardado](playwright-autosave-gate.json)

Las cuatro omisiones de Playwright corresponden a dos casos exclusivos de escritorio, repetidos como omisión en 375 px y 360 px. Comprueban el ancho de la cabecera con la paleta de comandos y los enlaces de la barra lateral de escritorio. Ambos casos pasaron en escritorio.

## Revisión y comprobaciones externas

El usuario autorizó revisores independientes de Codex para el cierre. La revisión abarcó conformidad, robustez, seguridad defensiva y rendimiento para T-52, T-56, T-60 y Fase 5b. Los hallazgos y sus correcciones se registran en el [ledger](../../tasks.md). La comprobación de alcance detecta un cambio autorizado en T-52. Se aceptó como criterio una reducción mínima del 40 % sobre el JavaScript estático inicial del editor.

Las pruebas M-01 a M-12 se detallan en el [plan manual](../../test-plan.md#manuales-m--los-realiza-una-persona). El ledger conserva la evidencia de dispositivo de M-07. Las comprobaciones pendientes que requieren acceso de operación, proveedores reales o validación manual se encuentran en la [ficha de decisiones](../../DECISIONES.md). M-12 incluye lector de pantalla y teclado sobre los diálogos, formularios y pestañas de T-56 y T-60.
