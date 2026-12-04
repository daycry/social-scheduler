# Punto de reanudación — 2026-12-04

- `main` está desplegado en producción (`social-scheduler.daycry.ovh`) hasta el PR #45. No hay ramas ni PR abiertos.
- Iniciativas cerradas y desplegadas:
  - [studio-canva-parity](docs/roadmap/2026-12-03-studio-canva-parity/tasks.md): 26/26.
  - [public-uuid](docs/roadmap/2026-12-03-public-uuid/tasks.md): 14/14. Corte limpio a UUID v7 en web, API, MCP, webhooks y documentos. Un id entero responde 404 o 422. `PublicUuidRouteConstraintsTest` exige `whereUuid` en cada ruta nueva.
- **Clientes MCP:** tras el corte, los clientes con esquemas en caché (ids `integer`) deben reconectar el conector y reiniciar la sesión para cargar los esquemas UUID.
- **IA de imágenes:** OpenAI está activo. `STUDIO_AI_GOOGLE_KEY` está comentada en el `.env`, porque la capa gratuita de Gemini permite 0 imágenes al día. Google ya pide JPEG (PR #45). Basta con descomentar la clave si se activa la facturación.
- **Tras editar el `.env` del VPS** hay que ejecutar `php8.5 artisan config:cache && php8.5 artisan queue:restart`. Sin `config:cache` el cambio no se aplica.

## Redes sociales

| Red | Estado | Qué falta |
|---|---|---|
| Facebook, Instagram | Conectadas (aipocalipsis y Marble party race) | — |
| Threads | Conectada (aipocalipsis_oficial). Caso de uso Threads añadido a la app de Meta, con su propio ID y secreto en `THREADS_APP_*` | — |
| TikTok | Conectada con la key de **Sandbox**. La app de Production se envió a auditoría el 2026-12-04 («In review»), con vídeo de demo y URL verificada | Al aprobarse: `TIKTOK_CLIENT_KEY`/`SECRET` de Production en el `.env`, recargar la configuración, reconectar y activar Direct Post |
| Pinterest | Perfil de empresa «Aipocalipsis» (@aipocalipsis_oficial). La app «Social Scheduler Aipocalipsis» está en «Acceso a Trial pendiente» | Al aprobarse: redirect `/connections/pinterest/callback`, `PINTEREST_APP_ID`/`SECRET` en el `.env`, crear un tablero y conectar |
| YouTube | La app de Google existe | Pulsar «+ Conectar» |
| LinkedIn | Aplazada | Hace falta una página de empresa para crear la app |
| Bluesky, Mastodon, Telegram | Sin cuentas | Se conectan con credenciales por cuenta, sin app (ver `docs/guias/`) |

- La verificación de URL de TikTok es el fichero `public/tiktokOChmvbk1zpaJP12LAlzUuXmkdFeIiGeJ.txt` en el VPS. No está en git y no se debe borrar.
- Sin auditoría, TikTok solo acepta Direct Post en **cuentas privadas** (`unaudited_client_can_only_post_to_private_accounts`). Para volver a ver la pantalla de permisos OAuth hay que quitar el acceso desde la app móvil de TikTok: la app no revoca el token al desconectar.
- Tras la resolución de TikTok, conviene borrar el vídeo de prueba privado de marblepartyrace.

## Copias de seguridad

- `backup.sh` corre cada día a las 03:10 desde un cron de Hestia (creado en el panel, no con `crontab -e`). Es cifrada, conserva 14 días en `storage/backups` y escribe el log en `~/tmp/ss-backup.log`. `app:backup-verify` la vigila.
- Hestia hace además su propia copia del usuario cada día a las 05:10, en `/backup`, y guarda solo la última.
- **Pendiente:** las dos están en el mismo disco del VPS. Falta un destino remoto (Hestia → Server settings → Backups, o `BACKUP_DEST`). La frase de cifrado está en el gestor de contraseñas del usuario.

## Opcional sin configurar

- Textos con IA (`ANTHROPIC_API_KEY`), Canva Connect, Giphy y Google Drive Picker.
- Mejoras menores detectadas:
  - Al desconectar TikTok no se revoca el permiso en TikTok, y al reconectar no se fuerza la pantalla de autorización (`disable_auto_auth=1`).
  - La ficha de una publicación de TikTok dice «se enviará como borrador» aunque Direct Post esté activo.

---

## Resumen anterior (2026-11-28)

# Punto de reanudación — 2026-11-28

- Proyecto: `C:\laragon\www\metricool`, rama existente `feature/audit-hardening`.
- Ledger actual: `docs/roadmap/2026-11-11-audit-hardening/tasks.md` (manda sobre los resúmenes).
- **108/108 tareas cerradas.** El usuario autorizó revisores independientes de Codex para este cierre. Pest pasó con 5.014 aprobadas y 9 omitidas. Playwright procesó 939 casos y la repetición serial de 26 pruebas recuperó los 7 fallos iniciales. El [informe de QA](docs/roadmap/2026-11-11-audit-hardening/testing/qa-final/report.md) enlaza ambas ejecuciones.
- Las pruebas que requieren proveedores, cuentas, dispositivos o acceso de operación se detallan en la [ficha de decisiones](docs/roadmap/2026-11-11-audit-hardening/DECISIONES.md). M-12 sigue pendiente para T-56 y T-60. El despliegue debe incluir la nueva migración de cuota compartida `2026_11_28_180000_create_studio_ai_deleted_brand_usage_table.php`.
- El [seguimiento del 2026-11-28](docs/roadmap/2026-11-11-audit-hardening/testing/local-followup/report.md) recoge el ensayo de restauración MySQL, la prueba nativa de PPTX y las operaciones pendientes. GitHub confirmó que `main` exige una PR actualizada y el check `tests` en verde. El despliegue en el VPS sigue pendiente.
- La copia aislada `C:\laragon\www\metricool-audit-5b` conserva `storage/logs/audit-final-e2e-root.txt` y `audit-final-supplement-root.txt`, con las rutas de los informes JSON. `studio-captions` necesita `pdftoppm` (Poppler) en el PATH del proceso.
- En el VPS hay que activar el worker `exports` de T-84. Las migraciones de T-88 a T-96 (`2026_11_27_130100_add_delivery_and_onboarding_preferences_to_users`, `2026_11_27_130200_add_subscriber_limit_notice_to_smart_link_blocks`, `2026_11_27_090000_add_rss_source_to_autolists`, `2026_11_27_100000_create_short_links_tables`, `2026_11_27_110000_add_calendar_feed_to_users`, `2026_11_27_120000_add_watermark_to_studio_brand_kits`, `2026_11_27_130000_add_recycling_to_posts_table`) están pendientes en la MySQL de desarrollo. Hacer copia de seguridad antes de `migrate`.
- No usar bucles `until grep …; do sleep` para esperar a Pest: ejecutarlo en segundo plano y esperar el aviso (dos bucles quedaron colgados 17 h el 2026-11-26).
- La copia aislada no tiene `.env`: para Pest en `.cache/t8x-physical` hace falta `APP_KEY` efímera por proceso y `storage/framework/{views,cache/data,sessions}`.
- Pest completo en local: `php artisan config:clear; php -d memory_limit=1G vendor/bin/pest --compact` (con `artisan test` el proceso hijo hereda el 512M del php.ini y se agota hacia el test 4500). Pasarlo antes de cerrar cada tarea: el CI de T-84 cayó por dos tests estáticos que el Pest focal no cubre.
- Una sola ejecución Playwright a la vez; nunca modificar su copia física mientras ejecuta. Sin Docker/proveedores reales, `.env` privado, producción ni usuario 28. Commit y push a `feature/audit-hardening` al cerrar cada tarea (pedido por el usuario el 2026-11-20); merges del usuario. Conservar cambios existentes del workspace.

---

## Resumen histórico anterior (2026-11-10)

# Continuar la suite social y creativa

Actualizado: 2026-11-10. El [ledger canónico](docs/roadmap/2026-11-03-creative-social-suite/tasks.md) manda sobre este resumen.

## Estado

- **23/23 tareas implementadas** en la rama `feature/creative-social-suite`, con PR abierta contra `main`. La PR no se mergea sin el usuario.
- Verificación final sobre el código congelado (2026-11-10):
  - Pest: 3572 passed, 9 skipped.
  - E2E: 772 passed, 2 skipped, 0 failed en desktop, 375 y 360, con axe.
  - `qa-gate` VERDE.
  - Evidencias en `docs/roadmap/2026-11-03-creative-social-suite/testing/t22/`.
- Auditoría global con Claude Code CLI de la aplicación y la documentación: hallazgos corregidos y verificados (secciones de T-22 y T-23 del ledger).
- Todo lo que depende de proveedores reales se ha probado **solo con simulaciones**.

## Pendiente del usuario

1. **Smokes reales**: la lista CS-M-01..08 está en [pendientes manuales](docs/referencia/pendientes-manuales.md).
   - LinkedIn y Pinterest: apps, scopes y tablero.
   - Opciones de Instagram: ubicación y etiquetas.
   - IA del estudio: claves de OpenAI y Google.
   - Canva: registrar la app con redirect `/canva/callback` y return `/canva/return`, y probar con una cuenta Free y otra Pro.
   - Inbox de Threads, YouTube y Bluesky.
2. **Despliegue**: seis colas, con el worker `studio` (cgroupv2) y el worker `media`. Además Chromium/Playwright, Python con el modelo de fondos y las variables nuevas. Ver [despliegue](docs/modulos/despliegue.md) y [configuración](docs/referencia/configuracion.md).
3. **Decisiones abiertas**: X, Google Business Profile y Twitch (ver `reference-inventory.md`).
4. **Revisar y mergear la PR**. También siguen abiertas las PRs anteriores #15, #16, #18 y #19.

## Límites conocidos (documentados)

- **Canva**: no se verifica la firma JWKS del JWT de retorno; el PDF se entrega solo como enlace temporal de 24 h; Brand Templates y Autofill están desactivados con su motivo.
- **IA del estudio**: modelos por defecto `gpt-image-2.5-sunburst` (OpenAI cerró `gpt-image-1` el 2026-10-23) y `gemini-nano-banana-2.1`. Un timeout ambiguo no se reintenta.
- **Series**: las fechas que pasan mientras una serie falla no se recuperan; el error queda visible y se notifica.
