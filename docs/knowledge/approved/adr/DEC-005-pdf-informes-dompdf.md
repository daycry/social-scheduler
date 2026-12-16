---
category: DECISION
content_origin: agent
estado: aprobado
evidencia: human_confirmed_rule
fuentes:
  - Confirmación del usuario en el chat con Claude el 2026-12-16 («Sí, confírmala»): generar los PDF de informes con DomPDF es una decisión vigente
  - composer.json
  - app/Services/Reports/PdfRenderer.php
  - config/reports.php
  - resources/views/reports/brand.blade.php
  - docs/modulos/informes.md
  - docs/knowledge/adr/ADR-002-pdf-dompdf.md (ADR legado de origen, conservado intacto)
id: metricool.DEC-005
proposed_by: knowledge-curator
tags:
  - area:informes
  - area:dependencias
  - iniciativa:2026-10-19-social-scheduler
version: 1
---
# Decisión: PDF de informes con DomPDF (PHP puro) en lugar de Chromium/Browsershot

## Contexto

Los informes por marca y rango (Fase 8, T-38..T-41) se exportan a PDF y CSV. El diseño dejó el driver de PDF sin fijar (`spatie/laravel-pdf` + Browsershot/Chromium, o DomPDF con gráficos rasterizados). El despliegue es un VPS HestiaCP (ver ADR-001 (recertificado como `metricool.DEC-004`)) sin Docker: instalar Chromium + Node/Puppeteer añade cientos de MB de RAM por render y dependencias de sistema frágiles que Hestia no gestiona. Fuente: [`docs/roadmap/2026-10-19-social-scheduler/design.md`](../../roadmap/2026-10-19-social-scheduler/design.md) (fila «PDF/CSV» y pendiente C-05).

## Decisión

Se usa `barryvdh/laravel-dompdf` ^3.1 (dompdf 3.x) como driver por defecto, configurable con `REPORTS_PDF_DRIVER`. El render está detrás de `App\Services\Reports\PdfRenderer`, que es el único punto de enchufe para otro driver (hoy solo `dompdf`). Los gráficos son barras HTML/CSS (sin JS ni imágenes remotas); el periodo largo (> 60 días) se agrega por semana para que quepa en A4. Se mide un pico de ~54 MB y ~0,4 s para el peor caso (366 días, 4 redes). El job corre en la cola `reports` con worker único, lo que acota la memoria total.

Limitaciones asumidas: CSS 2.1 (tablas, sin flex/grid) y fuente embebida DejaVu Sans, que no trae emojis; los emojis se eliminan de los textos del PDF (el CSV los conserva).

## Alternativas descartadas

- **`spatie/laravel-pdf` + Browsershot (Chromium headless)** — máxima fidelidad CSS y gráficos vectoriales, pero exige Chromium + Node/Puppeteer en el VPS, mucha más RAM por render y un binario de sistema que romper en cada actualización.
- **Servicio externo de PDF** — añade un tercero que recibiría datos de las marcas y una dependencia de red.

## Consecuencias

Cero dependencias de sistema nuevas y render predecible en memoria. El diseño del PDF queda limitado a lo que dompdf soporta. Si se necesita más fidelidad, se añade un driver Chromium en `PdfRenderer` sin tocar `ReportService`.

## Vigencia (verificada el 2026-12-16)

Recertificación del ADR-002 legado, que se conserva intacto con su estado original (`propuesta`). El usuario confirmó en el chat con Claude el 2026-12-16 que generar los PDF de informes con DomPDF es una decisión vigente. Esa confirmación cubre la elección de DomPDF, no el diseño por defecto del PDF.

Comprobado contra el código actual: `barryvdh/laravel-dompdf ^3.1` en `composer.json`; `App\Services\Reports\PdfRenderer` renderiza `reports.brand` con `Pdf::loadView` y lanza error si `reports.driver` no es `dompdf`; `config/reports.php` lee `REPORTS_PDF_DRIVER` (por defecto `dompdf`) y la cola `reports` (`REPORTS_QUEUE`); la vista fija la fuente DejaVu Sans y `PdfRenderer::withoutEmoji` elimina los emojis del PDF. No hay otro driver implementado.

Sigue pendiente de validar por el usuario el diseño por defecto del PDF (secciones y branding): la verificación manual M-03 figura como pendiente en el ledger original y no consta su cierre.
