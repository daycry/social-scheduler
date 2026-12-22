# Workers de cola, healthcheck y plan B

## Workers systemd

`scheduler-worker@.service` es una unidad plantilla: la instancia es la cola que atiende
(`publish`, `poll`, `metrics`, `reports`, `media` y `studio-render`). Las colas `uploads`, `notifications` y `background` las atiende el scheduler (`queue:work database --queue=uploads` y `--queue=notifications,background`, cada minuto): no crees una instancia para ellas. `studio` tiene su propia unidad para MP4, GIF y miniaturas. Parametros: `--max-time=3600 --max-jobs=500` (el worker se recicla
solo para evitar fugas de memoria), `Restart=always`, `RestartSec=5`. La unidad va sandboxeada
(`NoNewPrivileges`, `PrivateTmp`, `ProtectSystem=strict`, `ProtectHome=read-only`): solo escribe en `storage/` y `bootstrap/cache`
(`ReadWritePaths=`). El PHP CLI se fija con `Environment=PHP_BIN=` (mismo valor que `PHP_BIN` en `deploy.sh`).

### Instalacion [VPS]

```bash
sudo cp deploy/systemd/scheduler-worker@.service /etc/systemd/system/
# Ajustar User=, Group=, WorkingDirectory=, ReadWritePaths= a los reales del dominio en Hestia; PHP_BIN vale php8.5 por defecto (cámbialo si el PHP del dominio es otro)
sudo sed -i 's#USUARIO#<usuario hestia>#g; s#DOMINIO#<dominio>#g' /etc/systemd/system/scheduler-worker@.service
sudo systemctl edit --full scheduler-worker@.service   # revisar
systemd-analyze verify /etc/systemd/system/scheduler-worker@.service   # sin errores
sudo systemctl daemon-reload
sudo systemctl enable --now scheduler-worker@publish scheduler-worker@poll scheduler-worker@metrics scheduler-worker@reports scheduler-worker@media scheduler-worker@studio-render
```

Con varios workers sobre la misma cola, exigir MariaDB >= 10.6 / MySQL >= 8.0 (`SKIP LOCKED`);
`php artisan app:health` lo indica. Con una version anterior, un solo worker por cola.

`scheduler-worker@studio-render` procesa IA, imágenes y exportaciones estáticas. Activa el worker antes de desplegar y conserva los workers `media` y `studio` para los trabajos que ya están encolados. Si configuras `STUDIO_RENDER_QUEUE`, usa ese nombre para la instancia y para `QUEUE_NAMES`.

Para exportaciones estáticas con varias páginas, Studio utiliza PHP `ZipArchive` cuando está disponible. Si falta, el empaquetado usa `scripts/studio/archive.py` con el Python configurado por `STUDIO_PYTHON_BINARY` y su biblioteca estándar: no requiere instalar el modelo de imágenes ni sus paquetes. El fallback escribe ZIP64 por bloques, valida archivos del directorio privado y conserva los límites del renderer. Debe poder ejecutarse ese Python desde el proceso PHP; los fallos de empaquetado conservan la exportación en error y no entregan un ZIP parcial. Las pruebas locales no sustituyen la comprobación del VPS a cargo del usuario.

### Operacion

| Accion | Comando |
|---|---|
| Estado | `systemctl status scheduler-worker@publish` |
| Logs | `journalctl -u scheduler-worker@publish -f` |
| Reinicio limpio tras deploy | `php artisan queue:restart` (lo hace `deploy/hestia/deploy.sh`; systemd relanza el worker) |
| Prueba de extremo a extremo | `php artisan app:queue-probe --wait=60` (encola un job por cola y espera a que lo procesen) |
| Jobs fallidos | `php artisan queue:failed` / `queue:retry all` |

## Worker audiovisual de Studio (preparado, sin instalar)

Con la configuración por defecto, `scheduler-studio` es necesario para MP4/GIF, miniaturas y la sonda de `app:queue-probe` cada 15 minutos. La unidad atiende `database/studio` (`queue:work database --queue=studio`). Requiere cgroupv2 con `cgroup.kill` (Linux ≥ 5.14), usuario sin privilegios y delegación de su propio subárbol. `MemoryMax=3G` limita todo el worker, el guardián y los procesos de fase. `MemorySwapMax=0`, `OOMPolicy=kill` y `KillMode=control-group` cierran el árbol completo ante OOM o parada de la unidad.

Si omites la unidad, quita `studio` de `QUEUE_NAMES` y fija `STUDIO_THUMBNAILS=false` para dejar de encolar sondas y miniaturas. Las solicitudes de MP4/GIF quedarán en cola y los trabajos pendientes que no se procesen podrán generar avisos de salud.

`Delegate=yes` permite crear únicamente subgrupos UUID en la raíz de esa unidad. Por ello su `ProtectControlGroups=no` difiere del worker genérico; los permisos kernel de usuario siguen impidiendo tocar los cgroups de otras unidades. El supervisor verifica propietario, límite heredado y disponibilidad de kill antes de abrir Node. La limpieza usa `cgroup.kill` del subgrupo propio, nunca nombres de procesos ni un kill global. Los workers existentes no cambian.

Antes de instalar, ajustar User/Group/rutas/PHP_BIN y disponer de Node nativo, FFmpeg/ffprobe, Chromium de Playwright y los bundles construidos. El timeout del job es 100 s, inferior al worker de 120 s y al retry_after de 180 s. El árbol de trabajo conecta jobs Laravel y handlers web/API/MCP de MP4/GIF e incluye el diálogo audiovisual. La [QA integral local de T-07/T-11](../../docs/roadmap/2026-11-03-creative-social-suite/testing/t11/final-qa3/report.md) está aceptada; esta plantilla sigue sin instalar y no acredita despliegue. El usuario ejecutará las comprobaciones del VPS; las pruebas WSL del supervisor no las sustituyen. No instalar ni iniciar esta unidad por copiar la documentación de desarrollo.

Para validar la plantilla preparada, `systemd-analyze verify deploy/systemd/scheduler-studio.service` comprueba su sintaxis. No ejecuta el worker ni acredita permisos de la instalación real.

Las pruebas de cgroup son de integración y requieren `STUDIO_AV_CGROUP_TEST=1` dentro de una unidad temporal delegada y limitada. Sin esa opción se omiten explícitamente; no cuentan como aceptación Linux. Un ejecutable Python mínimo verifica el contrato del supervisor/exec; no sustituye una exportación real mediante Node/FFmpeg/Chromium. Las pruebas del VPS siguen a cargo del usuario.

## Worker de exportaciones de datos (`scheduler-exports`)

`scheduler-exports.service` atiende la cola `exports` (ZIP completo de datos del usuario, T-84) con un job de hasta 3600 s: `queue:work exports --queue=exports --timeout=3600 --tries=1`, `TimeoutStopSec=3700`. Usa su propia conexión de cola `exports` (`retry_after` 3700 s), así que **no** hay que tocar `DB_QUEUE_RETRY_AFTER`. Instálalo igual que `scheduler-worker@` (copiar, sustituir `USUARIO`/`DOMINIO`/`PHP_BIN`, `daemon-reload`, `enable --now scheduler-exports`) y necesita espacio libre en `storage/` para el ZIP completo; ver [Exportación completa de datos](../../docs/modulos/despliegue.md#exportación-completa-de-datos-t-84). Puedes ponerlo en `WORKER_UNITS`: `deploy.sh` lo reinicia con `--no-block` para no esperar a una exportación en curso.

## Healthcheck

1. **Interno / deploy**: `php artisan app:health` (exit 0 = BD, cola, almacenamiento y latido del scheduler correctos, con avisos si hay jobs fallidos recientes; `--json` para scripts;
   `--skip-scheduler` en el deploy porque el latido tarda hasta 1 minuto en aparecer).
2. **Externo**: `GET https://<dominio>/health` con cabecera `X-Health-Token: <HEALTHCHECK_TOKEN>` (generar con `openssl rand -hex 32`; el endpoint no usa sesion y esta limitado a 30 peticiones/min) -> 200 si todo esta bien o solo degradado (`"status":"degraded"`: p. ej. jobs fallidos en las ultimas 24 h, informado en el JSON), 503 si algo esta caido (BD, cola, disco o scheduler),
   404 si el token falta o es incorrecto (o `HEALTHCHECK_TOKEN` vacio). Configurarlo en UptimeRobot / Healthchecks.io cada 5 minutos.
   `/up` (Laravel) solo prueba que PHP responde.
3. **Latido del scheduler**: el cron `schedule:run` actualiza cada minuto una marca en cache; si tiene mas de 180 s, el check `scheduler` falla.

## Plan B: sin systemd (cron con `--stop-when-empty`)

Es la opción que usa el despliegue actual, configurada desde el panel de Hestia (CRON): comandos exactos y explicación en `deploy/hestia/README.md` → 5.1. Las rutas de abajo asumen la app en `app/`; si está en `public_html`, cámbialas.

Si no se puede usar systemd, crear el directorio de locks del usuario (no usar `/tmp`: ruta predecible y compartida) y anadir al cron de Hestia con `flock` para evitar solapes:

```bash
mkdir -p -m 700 ~/.cache/sched
```

```cron
* * * * * cd /home/USUARIO/web/DOMINIO/app && flock -n $HOME/.cache/sched/publish.lock php artisan queue:work database --queue=publish,poll --stop-when-empty --max-time=55 --timeout=120 --tries=3 >> /dev/null 2>&1
*/5 * * * * cd /home/USUARIO/web/DOMINIO/app && flock -n $HOME/.cache/sched/metrics.lock php artisan queue:work database --queue=metrics,reports --stop-when-empty --max-time=280 --timeout=120 --tries=3 >> /dev/null 2>&1
* * * * * cd /home/USUARIO/web/DOMINIO/app && flock -n $HOME/.cache/sched/media.lock php artisan queue:work database --queue=media --stop-when-empty --max-time=280 --timeout=120 --tries=3 >> /dev/null 2>&1
* * * * * cd /home/USUARIO/web/DOMINIO/app && flock -n $HOME/.cache/sched/studio-render.lock php artisan queue:work database --queue=studio-render --stop-when-empty --max-time=280 --timeout=120 --tries=3 >> /dev/null 2>&1
```

Latencia maxima de publicacion = 1 minuto. Es suficiente para el uso personal, pero preferible usar systemd. En cron, usar la ruta absoluta del PHP deseado en lugar de `php`.

## Estado de verificacion

| Elemento | Estado |
|---|---|
| Config de cola/disco, `app:health`, `app:queue-probe`, `/health` | verificado en local (tests `Infra` + worker real sobre MySQL 8.4) |
| `systemd-analyze verify` y arranque/reinicio del worker | pendiente: requiere el VPS |
| Disco `r2` contra Cloudflare R2 real | pendiente: requiere bucket y credenciales (en tests, mock/fake) |
