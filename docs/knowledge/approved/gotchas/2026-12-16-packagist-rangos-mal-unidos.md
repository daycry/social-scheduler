---
category: GOTCHA
content_origin: agent
estado: aprobado
evidencia: validated_case
fuentes:
  - composer.json (config.audit.ignore)
  - docs/guias/dependencias.md
id: metricool.GOT-010
proposed_by: orchestrator
tags:
  - area:dependencias
  - area:seguridad
version: 1
---
# `composer audit`: Packagist puede publicar rangos de avisos mal unidos

Packagist publicó los avisos PKSA-4hy6-m98j-dz9f (CVE-2026-114508) y PKSA-8qx3-n5y5-vvnd (CVE-2025-27515) con rangos unidos por un `|` suelto, como `>=12.45.0|<13.27.0`, que abarcan todas las versiones de laravel/framework. Ninguna versión pasa la auditoría, ni la corregida.

Antes de ignorar un aviso, comprobar el rango oficial con `gh api "/advisories?cve_id=<CVE>"`. Si la versión instalada está fuera del rango real, ignorarlo en `config.audit.ignore` con el motivo y la fecha, y documentarlo en `docs/guias/dependencias.md`. En cada actualización de dependencias se quita la excepción, se repite `composer audit --locked --format=json` y se borra si Packagist ya corrigió el rango.
