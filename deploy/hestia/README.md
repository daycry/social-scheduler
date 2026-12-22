# Despliegue en HestiaCP

Runbook para publicar Social Scheduler en el VPS con HestiaCP. Todo lo versionable esta en `deploy/`.
Los pasos marcados **[VPS]** requieren acceso SSH/root y se ejecutan a mano una unica vez (M-04).

## 1. Prerrequisitos [VPS]

- HestiaCP con Nginx + PHP-FPM 8.5 y MariaDB >= 10.6 / MySQL >= 8.0.
  Comprobar: `mysql --version` y `php -v`. Sin `SKIP LOCKED` (MariaDB < 10.6 / MySQL < 8.0) la cola `database` no admite varios workers.
- Extensiones PHP: `mbstring intl pdo_mysql bcmath gd curl xml zip`, y en el PHP de consola `pcntl` fuera de `disable_functions` (lo necesita `queue:work`; ver 5.1).
- Composer 2 y Node 22: `deploy.sh` compila los assets (`npm ci && npm run build`) y no da el deploy por bueno sin `public/build/manifest.json` (sin el, todas las paginas Inertia darian 500). Con `SKIP_BUILD=1` se omite la compilacion si el build llega por otro medio, pero el manifest sigue siendo obligatorio.
- Git y acceso de lectura al repositorio (deploy key).
- **Node instalado con nvm** (habitual en Hestia, sin Node del sistema): el cron y systemd no cargan el `PATH` de nvm, así que fija en `.env` la ruta completa, `STUDIO_NODE_BINARY=/home/<USUARIO>/.nvm/versions/node/<VERSIÓN>/bin/node` (la da `command -v node` en una sesión con nvm cargado), y despliega con `source ~/.nvm/nvm.sh` antes de `deploy.sh`. Tras actualizar Node con nvm, actualiza también esa ruta.
- **Runtime del Estudio** (render, quitar fondo, MP4/GIF), una vez como root y después como el usuario del dominio:

  ```bash
  # root: entorno virtual de Python y librerías de sistema de Chromium
  apt-get install -y python3.12-venv
  cd /home/<USUARIO>/web/<DOMINIO>/app
  PATH=/home/<USUARIO>/.nvm/versions/node/<VERSIÓN>/bin:$PATH npx playwright install-deps chromium
  # usuario del dominio: modelo de quitar fondos (~170 MiB, verificado por SHA-256)
  python3 scripts/studio/setup-runtime.py --download-model
  python3 scripts/studio/setup-runtime.py --check     # {"runtime_ready": true, "background_model_ready": true}
  ```

  Si `--download-model` falla con `ensurepip is not available`, falta `python3.12-venv`: instálalo y borra `storage/framework/studio-python` antes de repetir. `app:health` muestra `native OK … modelo` cuando todo está listo.
  Antes del mantenimiento, el paso `[chromium]` instala Chromium con la versión de Playwright del árbol preparado y comprueba que puede abrir y cerrar un navegador headless. Con `SKIP_BUILD=1` comprueba el árbol en servicio. El proceso de despliegue y el worker del Estudio necesitan acceso a la misma caché de navegadores. Un fallo de descarga o de lanzamiento detiene el despliegue antes del mantenimiento. Las bibliotecas de sistema deben estar disponibles en el servidor. La descarga tiene un límite de cinco minutos. La sonda usa el ejecutable indicado por `STUDIO_CHROMIUM_PATH` en el `.env` de la aplicación cuando está configurado. El preflight comprueba `node`, `npx`, `timeout` y `flock`.

  Para limpiar `~/.cache/ms-playwright`, usa la cuenta del worker y espera a que terminen las exportaciones activas. Ejecuta `./node_modules/.bin/playwright install --dry-run chromium` desde la raíz en servicio y desde el directorio de dependencias del rollback (`storage/logs/.deploy/previous`). Guarda los directorios de instalación indicados por **ambas** revisiones, incluidos Chromium, headless shell y FFmpeg. Compara los nombres con `ls -1 ~/.cache/ms-playwright` y elimina individualmente solo las revisiones antiguas que ninguna de las dos utiliza. Si hay otros consumidores de esa caché, conserva también sus revisiones. Si se configuró `PLAYWRIGHT_BROWSERS_PATH`, la comparación corresponde a esa ruta.

- `ffprobe` (paquete `ffmpeg`) en el PATH del usuario de PHP-FPM y de los workers: se usa para leer duracion, fps y codec de los videos subidos (`FFPROBE_BINARY` si esta en otra ruta). Sin el, los videos se rechazan al subirlos.
- `ffmpeg` (el mismo paquete) en el PATH de los workers (`FFMPEG_BINARY` si esta en otra ruta): reduce las fotos de movil para Bluesky (2 MB) con poca memoria (~30 MB de PHP para 24 MP). Sin el se usa GD, que con `memory_limit=256M` no puede con fotos de mas de ~14 MP y la publicacion falla con un mensaje claro. No hace falta `ext-exif`.
- Media: **disco local** (`MEDIA_DISK=local`, por defecto en `.env.production.example`; ver `docs/modulos/despliegue.md` → Almacenamiento de media) o R2. Solo con R2: CORS del bucket (subida directa del navegador, T-17): permitir `PUT` desde el dominio de la app, cabeceras `Content-Type` y exponer `ETag` (lo necesita el multipart). Sin esto la subida falla en el navegador aunque las URLs prefirmadas sean correctas.

## 2. Dominio, BD y TLS [VPS]

```bash
# Dominio con plantilla Nginx + PHP-FPM (el docroot se fija en 2.1 tras clonar)
v-add-web-domain <USUARIO> <DOMINIO>
v-add-letsencrypt-domain <USUARIO> <DOMINIO>        # TLS Let's Encrypt
v-change-web-domain-tpl <USUARIO> <DOMINIO> laravel  # plantilla Laravel de 2.1
v-change-web-domain-proxy-tpl <USUARIO> <DOMINIO> default
v-add-database <USUARIO> scheduler scheduler <PASSWORD>   # crea <USUARIO>_scheduler
v-add-web-domain-redirect <USUARIO> <DOMINIO> https://<DOMINIO> 301   # opcional: forzar HTTPS
```

### 2.1 Plantilla Laravel

La raíz del checkout es `/home/<USUARIO>/web/<DOMINIO>/app`. Artisan y el despliegue se ejecutan desde ese directorio. La plantilla Nginx `laravel.tpl` y su variante HTTPS `laravel.stpl` deben usar las variables de docroot de Hestia (`%docroot%` y `%sdocroot%`, respectivamente). Si falta la plantilla Laravel, copia el par `default.tpl` y `default.stpl` de `/usr/local/hestia/data/templates/web/nginx/php-fpm/` con los nombres `laravel.tpl` y `laravel.stpl` y añade `try_files $uri $uri/ /index.php?$query_string;` a `location /` en ambas. [Plantillas web de Hestia](https://hestiacp.com/docs/server-administration/web-templates)

Tras clonar en `app/` (paso 4), ejecuta como root con el usuario y dominio reales:

```bash
/usr/local/hestia/bin/v-change-web-domain-docroot "<USUARIO>" "<DOMINIO>" "<DOMINIO>" ../app/public
```

Hestia resuelve `../app/public` desde `public_html` del mismo dominio y reconstruye su configuración. Si el pool PHP-FPM aplica `open_basedir`, incluye la raíz `/home/<USUARIO>/web/<DOMINIO>/app/` en las rutas permitidas de una plantilla de backend específica del dominio para que `index.php` pueda cargar `vendor/` y escribir en `storage/`. Conserva las demás rutas permitidas y selecciona la plantilla con `v-change-web-domain-backend-tpl`. [Comando de docroot de Hestia](https://github.com/hestiacp/hestiacp/blob/main/bin/v-change-web-domain-docroot)

**M-06, pendiente de verificar en el VPS.** Comprueba con `nginx -T` que la raíz de los bloques del dominio apunta a `app/public/` y que FastCGI ejecuta el `index.php` de ese directorio. Comprueba el `open_basedir` efectivo del pool, una petición HTTPS a `/up` y la ruta que contiene `artisan` antes de programar el cron. En un VPS existente, verifica esas rutas antes de adaptar los ejemplos a su checkout real.

## 3. Ajustes de Nginx / PHP-FPM versionados [VPS]

- `nginx-overrides.conf`: `client_max_body_size`, cabeceras de seguridad y transferencias firmadas sin registro de acceso. Es para la plantilla de Hestia con Nginx delante de Apache, la de este despliegue. `nginx-http-map.conf` va aparte, a `/etc/nginx/conf.d/` (nivel http): evita duplicar las cabeceras que ya envía PHP.
- PHP-FPM (pool del dominio, `/etc/php/8.5/fpm/pool.d/<DOMINIO>.conf`): `upload_max_filesize = 512M`, `post_max_size = 512M`, `memory_limit = 256M`, `max_execution_time = 300` (con media local los vídeos pasan por PHP; con R2 bastan 64M y 120). Hestia permite fijarlos desde el panel (Editar dominio -> PHP) o con `v-change-web-domain-backend-tpl`.
- Tras cambiar el pool: `systemctl reload php8.5-fpm`.

### Tamaño del cuerpo por ubicación

PHP lee el cuerpo de una petición antes de saber quién la envía. El límite de Nginx es el único que frena a quien manda cuerpos grandes sin identificarse, así que es pequeño por defecto y grande solo donde hace falta:

| Ubicación | Límite | Qué recibe |
|---|---|---|
| Todo lo demás | 10m | Formularios y JSON. Lo mayor es una tipografía (8 MiB), un documento del editor (2 MiB) y el CSV de publicaciones (1 MiB) |
| `PUT media/{asset}/upload`, `PUT api/v1/media/{asset}/upload`, `PUT api/v1/brands/{brand}/design-audio/{media}/upload` | 512m | Fotos, vídeos y audio con `MEDIA_DISK=local`. Con R2 no se usan |
| `brands/{brand}/studio/datasets…` y `api/v1/brands/{brand}/datasets…` | 54m | JSON de hasta 53 MiB o el fichero que se importa |
| `/mcp` | 160m | Ficheros en base64 dentro de las herramientas |
| `/security/csp-report` | 16k | Informes del navegador |

Las ubicaciones grandes van a Apache. Las transferencias firmadas (`api/v1/transfers/{asset}/{owner}/file` y `/upload`, 512m) van directas a PHP-FPM, porque Apache anotaría la URL con su firma en el registro de acceso.

Instalación como root, desde la raíz del checkout. Con otra plantilla de Hestia hay que adaptar los `proxy_pass`:

```bash
C=/home/<USUARIO>/conf/web/<DOMINIO>
RAIZ=/home/<USUARIO>/web/<DOMINIO>/public_html/public      # la carpeta public/ del checkout
APACHE=$(grep -m1 -oE 'proxy_pass +https://[^;]+' "$C/nginx.ssl.conf" | awk '{print $2}')
SOCKET=unix:$(grep -hoE '^listen = .*' /etc/php/8.5/fpm/pool.d/<DOMINIO>.conf | cut -d' ' -f3)
cp deploy/hestia/nginx-http-map.conf /etc/nginx/conf.d/social-scheduler-map.conf
sed -e "s#<APACHE>#$APACHE#" -e "s#<BACKEND_PHP>#$SOCKET#" -e "s#<RAIZ>#$RAIZ#" \
  deploy/hestia/nginx-overrides.conf > "$C/nginx.ssl.conf_social-scheduler"
nginx -t && systemctl reload nginx
```

Los marcadores de los comentarios también se sustituyen y no afecta. Para deshacerlo, borra los dos ficheros y recarga Nginx. Repite la instalación si cambia la versión de PHP del dominio: el socket lleva el número.

Comprobación, sin sesión ni clave (deben dar 413 las dos de `login` y otro código las demás):

```bash
head -c 11000000 /dev/zero > /tmp/11mb
for ruta in login mcp media/x/upload brands/x/studio/datasets; do
  curl -s -o /dev/null -w "%{http_code} $ruta\n" -X PUT --data-binary @/tmp/11mb https://<DOMINIO>/$ruta
  curl -s -o /dev/null -w "%{http_code} $ruta (sin Content-Length)\n" -X PUT -H "Transfer-Encoding: chunked" --data-binary @/tmp/11mb https://<DOMINIO>/$ruta
done
```

## 4. Primera instalacion [VPS]

```bash
su - <USUARIO>
cd ~/web/<DOMINIO>
git clone <REPO> app && cd app
cp .env.production.example .env        # rellenar APP_URL, DB_*, HEALTHCHECK_TOKEN (openssl rand -hex 32), MAIL_*; R2_* solo si MEDIA_DISK=r2
chmod 600 .env                          # contiene secretos: solo legible por el usuario del dominio
composer install --no-dev --optimize-autoloader
php artisan key:generate
php artisan migrate --force
```

## 5. Cron del scheduler y workers de cola [VPS]

El scheduler (`schedule:run`, cada minuto) solo **encola** el trabajo; los **workers** (`queue:work`) lo ejecutan. Hacen falta los dos: sin workers no salen las publicaciones ni se cargan las métricas.

### 5.1 Opción A: desde el panel de Hestia (cron), la de este despliegue

En **Hestia → usuario → CRON → Añadir tarea**, configura cinco tareas e instala la unidad systemd de `studio` (ver 5.1-bis). `<USUARIO>` y `<DOMINIO>` son los del dominio y los cron se ejecutan desde `app/`. Usa la ruta completa de PHP que te dé `which php` en tu sesión.

**Crea las tareas siempre desde el panel (o con `v-add-cron-job` como root), nunca con `crontab -e`.** Hestia guarda su propia lista y regenera el crontab del usuario cada vez que se añade o edita una tarea (o con `v-rebuild-cron-jobs`): lo añadido a mano desaparece sin aviso. Tras crearlas, `crontab -l | grep -c queue:work` debe dar el número de workers esperado, sin duplicados.

**Antes de crear los workers: `pcntl` en el PHP de consola.** `queue:work` usa `pcntl_signal` para cortar un job colgado (`--timeout`) y pararse limpio. Hestia lo deja en `disable_functions`, y el worker falla con `Call to undefined function Illuminate\Queue\pcntl_signal()`. Se habilita **solo en el PHP de consola** (`cli`), no en el de la web (PHP-FPM), como root:

```bash
php --ini | grep "Loaded Configuration"                          # p. ej. /etc/php/8.5/cli/php.ini
sed -i -E '/^disable_functions/ s/pcntl_[a-z_]+,?//g' /etc/php/8.5/cli/php.ini
php -r 'var_dump(function_exists("pcntl_signal"));'              # bool(true)
```

Repite el `sed` si una actualización de PHP o de Hestia restaura el `php.ini`.

| # | Para qué | Minuto | Hora | Día | Mes | Día sem. |
|---|---|---|---|---|---|---|
| 1 | **Scheduler**: encola lo que toca (publicaciones vencidas, métricas, comentarios, autolistas, limpiezas) | `*` | `*` | `*` | `*` | `*` |
| 2 | **Worker de publicación**: colas `publish` y `poll` | `*` | `*` | `*` | `*` | `*` |
| 3 | **Worker de métricas e informes**: colas `metrics` y `reports` | `*/5` | `*` | `*` | `*` | `*` |
| 4 | **Worker de importación de media**: cola `media` (descargas desde URL o Drive) | `*` | `*` | `*` | `*` | `*` |
| 5 | **Worker de IA, imágenes y render estático del Estudio**: cola `studio-render` | `*` | `*` | `*` | `*` | `*` |

Comandos (uno por tarea, en una sola línea):

```text
# 1. Scheduler
cd /home/<USUARIO>/web/<DOMINIO>/app && /usr/bin/php artisan schedule:run >> /home/<USUARIO>/tmp/ss-schedule.log 2>&1

# 2. Worker de publicación
cd /home/<USUARIO>/web/<DOMINIO>/app && flock -n /home/<USUARIO>/tmp/ss-publish.lock /usr/bin/php artisan queue:work database --queue=publish,poll --stop-when-empty --max-time=55 --timeout=120 --tries=3 >> /home/<USUARIO>/tmp/ss-publish.log 2>&1

# 3. Worker de métricas e informes
cd /home/<USUARIO>/web/<DOMINIO>/app && flock -n /home/<USUARIO>/tmp/ss-metrics.lock /usr/bin/php artisan queue:work database --queue=metrics,reports --stop-when-empty --max-time=280 --timeout=120 --tries=3 >> /home/<USUARIO>/tmp/ss-metrics.log 2>&1

# 4. Worker de importación de media (URL y Drive)
cd /home/<USUARIO>/web/<DOMINIO>/app && flock -n /home/<USUARIO>/tmp/ss-media.lock /usr/bin/php artisan queue:work database --queue=media --stop-when-empty --max-time=280 --timeout=120 --tries=3 >> /home/<USUARIO>/tmp/ss-media.log 2>&1

# 5. Worker de IA, imágenes y render estático del Estudio
cd /home/<USUARIO>/web/<DOMINIO>/app && flock -n /home/<USUARIO>/tmp/ss-studio-render.lock /usr/bin/php artisan queue:work database --queue=studio-render --stop-when-empty --max-time=280 --timeout=120 --tries=3 >> /home/<USUARIO>/tmp/ss-studio-render.log 2>&1
```

Qué hace cada opción:

| Opción | Por qué |
|---|---|
| `flock -n <lock>` | Si el worker anterior sigue trabajando, el nuevo no arranca: nunca hay dos a la vez sobre la misma cola. `~/tmp` existe en Hestia y es privado del usuario |
| `--stop-when-empty` | El worker termina al vaciar la cola, en vez de quedarse vivo |
| `--max-time=55` / `280` | Se corta antes del siguiente arranque del cron (1 min / 5 min). El de `media` va cada minuto con `280` y el `flock` evita el solape |
| `--timeout=120 --tries=3` | Igual que los workers de systemd: un job colgado se corta a los 120 s y se reintenta hasta 3 veces |

### 5.1-bis Worker de la cola `studio` (MP4/GIF y miniaturas)

La unidad `scheduler-studio` es necesaria con la configuración por defecto para MP4/GIF, miniaturas y la sonda que `app:queue-probe` encola cada 15 minutos. Instálala como root junto a los cron anteriores. El supervisor audiovisual requiere cgroupv2, `Delegate=yes` y `MemoryMax=3G`.

```bash
sudo cp deploy/systemd/scheduler-studio.service /etc/systemd/system/
# Ajustar User=, Group=, WorkingDirectory=, ReadWritePaths= y PHP_BIN a los reales del dominio (ver deploy/systemd/README.md)
sudo systemctl daemon-reload && sudo systemctl enable --now scheduler-studio
```

La unidad ejecuta `php artisan queue:work database --queue=studio --sleep=1 --tries=1 --timeout=120 --max-time=3600 --max-jobs=500`. Para reiniciarla en cada despliegue usa `WORKER_UNITS="scheduler-studio" bash deploy/hestia/deploy.sh`.

Si omites la unidad, quita `studio` de `QUEUE_NAMES` y fija `STUDIO_THUMBNAILS=false`. Así dejan de encolarse sondas y miniaturas para `studio`. Las exportaciones MP4/GIF que se soliciten quedarán en cola, y los trabajos de `studio` que ya estén pendientes seguirán sin procesarse y podrán generar avisos de salud.

El cron 2 atiende `publish,poll`, el 3 atiende `metrics,reports`, el 4 atiende `media` y el 5 atiende `studio-render`. La unidad `scheduler-studio` atiende `studio`.

Las colas `uploads` (pasadas de una subida de vídeo por partes), `notifications` (correos y push) y `background` (tokens, webhooks, bandeja de comentarios y autolistas) **no necesitan tarea ni unidad propia**: las atiende el scheduler, que lanza cada minuto dos workers cortos en segundo plano (`queue:work database --queue=uploads` y `--queue=notifications,background`, en `routes/console.php`). Los nombres de todas las colas están en `queue.map` (`config/queue.php`).

### 5.1-ter Worker de la cola `exports` (exportación de datos en ZIP)

La exportación completa de datos (T-84) usa la cola `exports`, con jobs de hasta `EXPORTS_TIMEOUT` (3600 s). Dos formas de atenderla:

```bash
# systemd (recomendado): unidad dedicada, un job a la vez
sudo cp deploy/systemd/scheduler-exports.service /etc/systemd/system/
sudo systemctl daemon-reload && sudo systemctl enable --now scheduler-exports
```

```cron
# Cron de Hestia (alternativa): cada 5 minutos, un solo worker gracias a flock
*/5 * * * * cd /home/<USUARIO>/web/<DOMINIO>/app && flock -n /home/<USUARIO>/tmp/ss-exports.lock /usr/bin/php artisan queue:work exports --queue=exports --stop-when-empty --max-time=3600 --timeout=3600 --tries=1 >> /home/<USUARIO>/tmp/ss-exports.log 2>&1
```

El worker usa la **conexión propia `exports`** (`config/queue.php`: misma tabla `jobs`, `retry_after` `EXPORTS_QUEUE_RETRY_AFTER` = 3700 s, nunca menor que `EXPORTS_TIMEOUT` + 60). El `$timeout` del job manda sobre el `--timeout` del worker, que debe ser igual o mayor. **No subas `DB_QUEUE_RETRY_AFTER`**: sigue en 180 s para `publish`/`poll`, así que un worker caído no retrasa una publicación. `deploy.sh` reinicia `scheduler-exports` con `--no-block` para que el despliegue no espere a que acabe una exportación en curso.

Latencia máxima: una publicación sale con hasta 1 minuto de retraso y las métricas o informes, con hasta 5. Para uso personal es suficiente.

Antes de desplegar el cambio de cola, activa el cron 5 o la unidad `scheduler-worker@studio-render` y añade `studio-render` a `QUEUE_NAMES` si lo defines en `.env`. Mantén activos los workers anteriores para consumir los trabajos ya encolados en `media` o `studio`. `deploy.sh` ejecuta `queue:restart` y el próximo arranque carga el código nuevo. Usa `WORKER_UNITS` para las unidades systemd que tengas instaladas.

### 5.2 Opción B: systemd (procesos siempre vivos)

Requiere root y sustituye a las tareas 2 a 5. Mantén el scheduler y la unidad `scheduler-studio` según 5.1-bis. Usa solo uno de los dos métodos para `studio-render` para evitar procesos de imagen simultáneos. Ver `deploy/systemd/README.md`. Si el checkout está en otra ruta, ajusta `WorkingDirectory` y `ReadWritePaths` a la raíz real de la aplicación.

### 5.3 Comprobar que los workers procesan

Como el usuario del dominio, en la carpeta de la app, un par de minutos después de crear las tareas:

```bash
php8.5 artisan schedule:list               # tareas programadas y su próxima ejecución
php8.5 artisan app:health                  # «scheduler» OK (el cron corre) y la cola sin atrasos
php8.5 artisan app:queue-probe --wait=360  # encola un job en cada cola y espera a que se procese (metrics tarda hasta 5 min con cron)
php8.5 artisan queue:failed | head         # sin fallos
php8.5 artisan tinker --execute='echo DB::table("jobs")->selectRaw("queue, count(*) n")->groupBy("queue")->get();'   # pendientes por cola
```

Pendientes que no bajan en una cola = su worker no está corriendo (revisa la tarea de cron o la unidad systemd).

Si la analítica sale «no disponible» tras conectar una cuenta, ver `docs/modulos/despliegue.md` → «Analítica no disponible tras conectar una cuenta».


### 5.4 Si algo no se ejecuta

Consulta los logs en `~/tmp` del usuario (`ss-schedule.log`, `ss-publish.log`, `ss-metrics.log`, `ss-media.log` y `ss-studio-render.log`).

| Síntoma | Causa | Solución |
|---|---|---|
| `app:health` indica `sin latido` o muestra un latido atrasado | El chequeo falla si el latido falta o tiene más de 180 s. La clave de caché expira a los 600 s. | Ejecuta `tail -n 50 ~/tmp/ss-schedule.log` y comprueba que `health-heartbeat` se ejecuta cada minuto. Un `schedule:run` manual refresca el latido durante unos tres minutos. |
| `~/tmp/ss-schedule.log` no existe | El cron no ejecuta la tarea | Como root: `systemctl status cron`, `crontab -u <USUARIO> -l`, `journalctl -u cron --since "-10 min"`; si no aparece, `v-rebuild-cron-jobs <USUARIO>` y `systemctl restart cron`. Comprueba que la tarea no está suspendida (`v-list-cron-jobs <USUARIO>`) |
| Error de PHP o versión incorrecta en el log | El cron usa otro PHP | Ruta completa del binario (`which php` en tu sesión) en las cinco tareas |
| `Call to undefined function … pcntl_signal()` | `pcntl` desactivado en el PHP de consola | Ver «Antes de crear los workers» arriba |
| Publicaciones que salen con minutos de retraso y `dispatch-due-posts` no aparece cada minuto en el log | Bloqueo de solapamiento enganchado (p. ej. tras lanzar `schedule:run` a mano a la vez que el cron) | `php artisan schedule:clear-cache` y no lanzar `schedule:run` a mano con el cron activo |
| La cola tiene pendientes que no bajan | El worker de esa cola no corre | `tail ~/tmp/ss-publish.log`, `ss-metrics.log`, `ss-media.log` o `ss-studio-render.log` (para `studio`: `journalctl -u scheduler-studio`); procesarla a mano con `php artisan queue:work database --queue=<cola> --stop-when-empty --tries=3 --timeout=120` |

## 5 bis. Primer usuario [VPS]

El registro público está cerrado (`REGISTRATION_ENABLED=false`): las cuentas se crean por consola, una vez desplegada la app y aplicadas las migraciones.

```bash
# Como el usuario de Hestia, en la carpeta de la app. La contraseña se pide por teclado:
# no se ve ni queda en el historial de la shell.
php8.5 artisan migrate:status | tail -3        # todas en «Ran»
read -s -p 'Contraseña: ' SS_PASS; echo
SS_PASS="$SS_PASS" php8.5 artisan tinker --execute='
$u = new App\Models\User();
$u->name = "<NOMBRE>";
$u->email = "<EMAIL>";
$u->password = getenv("SS_PASS");        // el modelo la guarda con hash (cast `hashed`)
$u->email_verified_at = now();           // sin esto la app pide verificar el email antes de entrar
$u->save();
echo "Usuario creado con id {$u->id}\n";'
unset SS_PASS

# Comprobación
php8.5 artisan tinker --execute='echo App\Models\User::where("email","<EMAIL>")->value("id");'
```

Después de entrar por primera vez:

- Crea la marca y vuelve a conectar Facebook, Instagram, YouTube y TikTok desde el dominio de producción: las conexiones de otro entorno (local, ngrok) no sirven.
- Si quieres, activa el doble factor y crea las passkeys en **Perfil → Seguridad** (las passkeys van atadas al dominio).
- «Continuar con Google» entra en esta cuenta si el email de Google coincide y está verificado (se vincula solo la primera vez).
- Las API keys del MCP de otro entorno no valen: conecta los clientes por OAuth contra `https://<DOMINIO>/mcp` o crea una key nueva en **API keys**.

Para cambiar la contraseña más tarde, desde **Perfil**. Si se pierde, repite el bloque anterior con `$u = App\Models\User::where("email", "...")->firstOrFail();` en lugar de `new App\Models\User()` (y sin `name`/`email`). Para desactivar el doble factor de un usuario que perdió el móvil: `php8.5 artisan user:two-factor-reset <email>`.

## 5 ter. Correo saliente [VPS]

La app entrega el correo (avisos de reconexión, fallos de publicación, verificación de email, resúmenes) al Exim local de Hestia, y Exim lo reenvía por un **relay SMTP** de un proveedor transaccional (Brevo, Mailgun, SES…). Sin relay, muchos VPS no pueden entregar: el proveedor de red bloquea la salida a los puertos de correo.

### 1. La app → Exim

```dotenv
MAIL_MAILER=smtp
MAIL_HOST=<HOSTNAME_DEL_SERVIDOR>     # el nombre del certificado de Exim, NO localhost
MAIL_PORT=25
MAIL_USERNAME=…                       # usuario SMTP de Hestia, si Exim exige autenticación
MAIL_PASSWORD=…
MAIL_FROM_ADDRESS="no-reply@<DOMINIO_REMITENTE>"
```

- Exim ofrece STARTTLS con el certificado del **hostname del servidor**, no de `localhost`. Con `MAIL_HOST=localhost` todo envío falla con `Peer certificate subjectAltName did not match expected name 'localhost'`. Comprueba el nombre con `openssl s_client -connect 127.0.0.1:25 -starttls smtp </dev/null 2>/dev/null | openssl x509 -noout -subject` y que resuelve a `127.0.0.1` dentro del propio servidor (`getent hosts <HOSTNAME_DEL_SERVIDOR>`; Hestia lo añade a `/etc/hosts`).
- `MAIL_FROM_ADDRESS` debe usar un dominio autenticado en el proveedor (paso 3).
- Tras cambiar el `.env`: `php8.5 artisan config:cache && php8.5 artisan queue:restart`.

### 2. Puertos de salida

Antes de elegir puerto, comprueba cuáles salen del servidor:

```bash
for p in 25 465 587 2525; do printf "%s: " $p; curl -4 -s -o /dev/null --max-time 6 -w "ok\n" telnet://<HOST_DEL_RELAY>:$p </dev/null || echo bloqueado; done
```

Es habitual que 25, 465 y 587 estén bloqueados en la red del proveedor (no en el firewall del VPS: `iptables -S OUTPUT` acepta todo y el firewall de red del panel del proveedor está vacío). Brevo, Mailgun y otros admiten el **2525** precisamente para este caso.

### 3. Dominio remitente en el proveedor

- Autentica en el proveedor el dominio de `MAIL_FROM_ADDRESS` y crea los registros que indique: TXT de verificación, **DKIM** (en Cloudflare, los CNAME de DKIM van **sin proxy**, nube gris) y **DMARC**. Empieza con `p=none` (solo informes): si el dominio también envía desde otro servicio (buzones del registrador, por ejemplo) aún sin DKIM propio, una política estricta rechazaría ese correo.
- Los registros del proveedor no tocan los `MX`: el correo entrante del dominio sigue donde estaba.
- Si el proveedor tiene **lista de IP autorizadas** activada para SMTP (Brevo: Ajustes → Seguridad → IP autorizadas), añade la **IPv4 pública del servidor** (`curl -4 -s https://api.ipify.org`). El relay suele resolver solo a IPv4, así que autorizar la IPv6 no basta.
- Usa una **clave SMTP** (Brevo: `xsmtpsib-…`, en SMTP y API → SMTP), no una clave de API (`xkeysib-…`) ni la contraseña de la cuenta. El usuario es el *login SMTP* que muestra esa página, no el email de la cuenta.

### 4. Relay global en Hestia

En el panel, como administrador: **Configuración del servidor → Configurar → Mail Server → Global SMTP Relay**, con host, puerto (el que salga en el paso 2), usuario y clave SMTP. Hestia lo escribe en `/etc/exim4/smtp_relay.conf` y lo aplica a todo el correo del servidor.

- Al abrir el formulario, el campo **Password aparece vacío** aunque haya una clave guardada: si cambias otro campo, vuelve a pegar la clave antes de guardar.
- Entra al panel por su portada y navega por los menús: un enlace directo a `/edit/server/` responde «Potential CSRF use detected».

### 5. Verificación (root)

```bash
exim -qff; sleep 20                                   # reintenta ya la cola
grep -E "<DESTINATARIO>|smtp_relay" /var/log/exim4/mainlog | tail -n 8
exim -bpc                                             # mensajes que siguen en cola
```

| En el log | Significa | Qué hacer |
|---|---|---|
| `=> … R=send_via_smtp_relay … C="250 … queued"` | Entregado al relay | Nada; si no llega, mira spam y los registros del proveedor |
| `SMTP timeout after initial connection` / `Connection timed out` | Puerto bloqueado en la red | Cambia al puerto que salga (paso 2) |
| `535 5.7.8 Authentication failed` | Usuario o clave SMTP incorrectos, o IP no autorizada | Revisa el paso 3 y vuelve a pegar la clave en Hestia |
| `retry time not reached for any host` | Exim espera tras varios fallos | `exim -qff` fuerza el reintento al corregir la causa |
| `Message is frozen` | Mensaje antiguo que Exim dejó de intentar | `exim -M <id>` lo fuerza; `exim -Mrm <id>` lo borra |

Los avisos que fallaron en la app mientras el correo no salía quedan en `failed_jobs`: reintenta los recientes con `php8.5 artisan queue:retry <id>` y descarta los viejos con `queue:forget <id>` (o `queue:flush` para todos). Desde la app, `Mail::mailer()->getSymfonyTransport()->start()` en un `tinker` comprueba la conexión, STARTTLS y el login con Exim sin enviar nada.

## 6. Despliegue repetible (un comando)

```bash
bash deploy/hestia/deploy.sh --dry-run   # lista los pasos sin ejecutar nada
BACKUP_PASSFILE=$HOME/.backup-passphrase bash deploy/hestia/deploy.sh   # despliega
WORKER_UNITS="scheduler-worker@publish scheduler-worker@poll scheduler-worker@media scheduler-studio" BACKUP_PASSFILE=... bash deploy/hestia/deploy.sh   # ademas reinicia los workers systemd
bash deploy/hestia/deploy.sh rollback    # vuelve a la revision anterior (ensayable con --dry-run)
```

Orden (la app solo esta en mantenimiento entre `down` y `up`):
`fetch` -> **comprobar CI** (`gh`: el check `tests` del commit a desplegar debe estar en verde) -> **compilar en una carpeta aparte**
(`git archive` + `composer install --no-scripts` + `npm ci && npm run build`; gate: `manifest.json`) -> **instalar y abrir Chromium** con el Playwright recién preparado ->
mantenimiento -> `queue:restart` y espera a los trabajos en curso (máximo `DRAIN_TIMEOUT`, 130 s) -> **volcado de la BD**
(`deploy/backup/backup.sh --db-only`, cifrado) -> `git merge --ff-only` y cambio de `vendor`, `public/build` y `node_modules` (`mv`, segundos) -> `package:discover` ->
`migrate` -> caches -> `queue:restart` -> `up` -> reinicio de `WORKER_UNITS` -> smoke (`manifest.json` + `app:health --skip-scheduler`).

- **CI en verde:** el script se niega a desplegar un commit sin el check `tests` en verde (`CI_CHECK` lo cambia). `--force-unverified` lo salta de forma explicita (urgencias, o sin `gh` en el servidor; `gh auth login` una vez).
- **Copia previa:** exige `BACKUP_PASSFILE` (ver [`deploy/backup/README.md`](../backup/README.md)); `SKIP_BACKUP=1` solo para un primer despliegue sin datos.
- Si algo falla **antes** de cambiar el codigo (CI, build, volcado), la app no cambia y se vuelve a levantar. Si alguien la había dejado en mantenimiento antes de desplegar (por ejemplo, `restore.sh`), sigue parada. Si falla **despues** (también al apartar `vendor`, `public/build` o `node_modules`), se queda en mantenimiento y el script indica cómo volver, en este orden: restaurar el volcado previo si se aplicó alguna migración incompatible, y después `rollback`. El punto de vuelta se escribe antes de tocar el código, así que cualquier fallo posterior se puede deshacer.
- **Trabajos en curso:** el mantenimiento no detiene el trabajo que un worker ya está ejecutando. El script avisa a los workers y espera a que terminen antes de cambiar `vendor`. Pasado el límite sigue con un aviso; no espera a una exportación completa de datos (hasta 1 h).
- **Un solo despliegue a la vez y con registro:** `flock` impide dos despliegues o rollbacks simultáneos (sale con código 3). Toda la salida queda en `storage/logs/deploy.log`. Si se corta la sesión SSH, el despliegue sigue hasta el final y lo escribe todo en ese registro: míralo antes de repetirlo. Con Ctrl+C se detiene y deja la app como corresponda al paso en que estaba.
- **Vuelta atras (`deploy.sh rollback`):** mantenimiento escribiendo `storage/framework/down` directamente (no arranca Laravel: funciona aunque la version rota no arranque) -> espera a los trabajos en curso -> `git reset --keep <revision anterior>` (guardada en `storage/logs/.deploy/last-deploy`) -> restaura el `vendor`, `public/build` y `node_modules` anteriores (`storage/logs/.deploy/previous`) -> caches de configuracion, rutas, vistas y eventos (la cache de la aplicacion no se vacia) -> `queue:restart` -> `up`. **La BD no se revierte sola**: si el despliegue anadio migraciones incompatibles, restaura **antes** el volcado previo (`restore.sh --db … --force` vacía la BD, importa y deja la app en mantenimiento; se pierde lo escrito desde el despliegue) y luego ejecuta `rollback`, que la levanta; o escribe una migracion correctiva. Si el rollback falla a medias, la app sigue en mantenimiento, también si después falla un despliegue: corrige el paso y repítelo. Solo hay una version anterior guardada: tras un despliegue **completado** ya no se puede volver al anterior a ese. Si un despliegue falla y lo reejecutas, el punto de vuelta original (`prev_rev`, volcado, vendor, build y node_modules previos) se conserva: `last-deploy` marca `status=incomplete` hasta que el despliegue o el rollback terminan bien, y el rollback vuelve a la version de antes del primer intento.
- Si vuelves a una versión anterior al gestor de recursos sin deshacer sus migraciones, las escrituras de esa versión pueden dejar desactualizados los índices de diseños, revisiones y exportaciones. Al desplegar de nuevo la versión que los mantiene, ejecuta `php artisan studio:reindex-resources` en mantenimiento, antes de reabrir el servicio y reanudar los workers. Puedes repetir el comando si se interrumpe.
- **Rollback a una versión anterior a T-108:** con la aplicación en mantenimiento, revierte primero `2026_11_17_185100_separate_media_and_design_ai_abilities.php` mientras siga disponible en el código desplegado. El [procedimiento de permisos](../../docs/modulos/despliegue.md#despliegue-sin-parada-larga) explica cómo revertir esa migración en el último lote antes de ejecutar el rollback de código.
- **Rollback a una versión anterior a la Fase 6 de Estudio.** Con la aplicación en mantenimiento y el código de la Fase 6 todavía desplegado, comprueba que `2026_12_03_180300_rebase_studio_group_coordinates.php` es la última migración aplicada del despliegue. Ejecuta `php artisan migrate:rollback --step=1` **antes de** `bash deploy/hestia/deploy.sh rollback`. Comprueba en la salida que Artisan revirtió esa migración. El `down()` devuelve los grupos al sistema de coordenadas centrado y crea otra revisión para los documentos que cambian. Las máscaras eliminadas de las líneas solo se recuperan del respaldo previo.
- **`bootstrap/cache`:** el build usa `composer --no-scripts` (se salta `clearCompiled`), asi que antes de `package:discover` (en el despliegue y en el rollback) se borra `bootstrap/cache/*.php`; si no, un provider quitado o anadido haria reventar el descubrimiento.
- Alternativa si el modo in situ resulta insuficiente: releases con symlink atomico (`releases/<sha>` + `current`), no implementada.
- Un job fallido historico **no** rompe el despliegue: `app:health` solo falla si algo esta caido (BD, cola, disco); los fallidos recientes salen como AVISO.
- `PHP_BIN` (por defecto `php8.5`, el PHP-FPM del dominio) fija el PHP CLI y debe coincidir con `Environment=PHP_BIN=` de la unidad systemd.

### 6.1 Notas de operación

**Recuperación del corte UUID.** Las migraciones `2026_12_04_100000_use_public_uuids_in_notifications.php` y `2026_12_04_120000_use_public_uuids_in_studio_documents.php` ejecutan sus escrituras en transacciones independientes. Si falla la segunda, la primera puede figurar como aplicada aunque el despliegue siga incompleto.

1. Mantén la aplicación en mantenimiento y los workers detenidos mientras diagnosticas el fallo. Revisa `php artisan migrate:status` con el código nuevo y conserva la copia previa indicada por `storage/logs/.deploy/last-deploy`.
2. Para completar el despliegue, corrige el fallo y relanza el mismo despliegue con el código nuevo. Estudio descarta referencias huérfanas de procedencia, salidas y logotipos, y registra tabla, identificador y número de apariciones. Si se perdió una fuente explícita conserva la familia del texto y deja que el editor elija la fuente alternativa. Una imagen, vídeo o pista de audio necesita su `asset_id` para validarse y una vinculación de gráfico necesita su tabla. Si falta uno de esos registros, restaura el recurso o repara el documento con el editor de la versión anterior tras restaurar el respaldo.
3. Para volver a la versión anterior, restaura primero el volcado previo siguiendo [la guía de restauración](../backup/README.md). La copia incluye la tabla `migrations`. Luego ejecuta `bash deploy/hestia/deploy.sh rollback` para restaurar el código y reabrir el servicio. Las referencias descartadas y las respuestas de idempotencia caducadas solo se recuperan desde ese volcado.

- **Sin `gh` en el servidor:** comprueba la CI desde tu equipo (`gh pr checks <PR>` o `gh api repos/<OWNER>/<REPO>/commits/<SHA>/check-runs`) y despliega con `--force-unverified`. El check obligatorio es `tests`; los jobs E2E pueden fallar sin bloquear el despliegue.
- **Sin `sudo` para el usuario del dominio:** `WORKER_UNITS` ejecuta `sudo systemctl restart` y fallaría. No hace falta: `queue:restart` hace que cada worker termine tras su job actual y las unidades con `Restart=always` (como `scheduler-studio`) vuelven a arrancar solas con el código nuevo. Compruébalo con `systemctl show scheduler-studio -p ActiveEnterTimestamp -p NRestarts`.
- **Node con nvm:** carga nvm en la misma orden, `source ~/.nvm/nvm.sh; PHP_BIN=php8.5 BACKUP_PASSFILE=$HOME/.backup-passphrase bash deploy/hestia/deploy.sh`.
- **Frase de cifrado del volcado:** la primera vez, `umask 077; openssl rand -base64 48 > ~/.backup-passphrase` y guárdala en un gestor de secretos. Sin ella el volcado previo no se puede abrir.
- **Salto grande desde un checkout antiguo:** `deploy.sh` se ejecuta desde el checkout **actual**, y una versión vieja puede no tener el script nuevo ni `deploy/backup/`. Extrae las herramientas de la revisión objetivo y lánzalas desde fuera:

  ```bash
  git fetch --prune origin
  mkdir -p ~/tmp/ss-deploy && git archive origin/main deploy | tar -x -C ~/tmp/ss-deploy
  APP_DIR=$PWD BACKUP_PASSFILE=$HOME/.backup-passphrase bash ~/tmp/ss-deploy/deploy/backup/backup.sh --db-only
  source ~/.nvm/nvm.sh; APP_DIR=$PWD PHP_BIN=php8.5 SKIP_BACKUP=1 bash ~/tmp/ss-deploy/deploy/hestia/deploy.sh --force-unverified
  ```

  Revisa después el `.env` contra el `.env.production.example` nuevo (claves que faltan: `comm -23 <(git show origin/main:.env.production.example | grep -oE '^[A-Z0-9_]+=' | sort -u) <(grep -oE '^[A-Z0-9_]+=' .env | sort -u)`), amplía `QUEUE_NAMES` con las colas nuevas y crea los workers que falten (sección 5; `uploads`, `notifications` y `background` las atiende el scheduler) antes de dar el despliegue por terminado.
- **Comprobación final:** `php8.5 artisan app:queue-probe --wait=360` (todas las colas «procesado»; `exports` puede tardar hasta 5 min con cron) y `php8.5 artisan app:health` sin avisos.

## 7. Verificacion manual (M-04) [VPS]

```bash
curl -sI https://<DOMINIO>/up | head -1        # HTTP/2 200
php artisan schedule:list                      # cron activo
php artisan app:health                         # BD, cola, disco
```

## 8. TikTok: media publica y subida [VPS]

- **Fotos/carrusel (PULL_FROM_URL), solo con R2.** Con disco local no hay URL fija sin firma: deja `TIKTOK_VERIFIED_DOMAIN` vacío y la app no ofrece fotos de TikTok (los vídeos sí funcionan). TikTok descarga las imagenes de una URL del dominio verificado (`TIKTOK_VERIFIED_DOMAIN`), sin firma: ese dominio tiene que ser el dominio publico del bucket R2 (`R2_URL`) y **toda la media del bucket queda accesible por URL** (claves ULID impredecibles y bucket sin listado, pero no privado; CWE-552). Mitigacion recomendada: crear un bucket publico aparte solo para TikTok (o una regla WAF/Transform de Cloudflare que limite el dominio publico a un prefijo), apuntar `TIKTOK_VERIFIED_DOMAIN` ahi y fijar una regla de ciclo de vida de R2 que borre ese prefijo a las 24 h. El codigo no copia ni borra ficheros: decision deliberada (sin esa restriccion en el dominio, un prefijo aparte no oculta nada).
- **Video (FILE_UPLOAD).** La `upload_url` de TikTok vale 1 hora. Si caduca a mitad, la subida se reinicia una vez con un `init` nuevo; si vuelve a caducar, el destino falla con «reprograma». Ajustes: `TIKTOK_UPLOAD_URL_TTL`, `TIKTOK_UPLOAD_RESTARTS`, `TIKTOK_UPLOAD_MAX_MINUTES`.
- **Borrador sin confirmar.** Pasados `TIKTOK_INBOX_GRACE_MINUTES` desde la subida completa se da por enviado a la bandeja con la nota «revisa tus borradores»; no se sigue sondeando despues (si TikTok lo marcara `FAILED` mas tarde, el usuario lo ve en la app).

## Estado de verificacion

| Elemento | Estado |
|---|---|
| `deploy.sh --dry-run`, orden de pasos y rollback en seco | verificado en local (`DeployScriptTest`); despliegue real verificado en el VPS (2026-12-03), rollback real pendiente |
| Dominio/TLS/BD/cron/Nginx en Hestia | verificado en el VPS (2026-12-03): cron de Hestia con los workers de la sección 5 y `scheduler-studio` en systemd |
| Runtime del Estudio (Chromium, modelo de quitar fondos) | verificado en el VPS (2026-12-03): `app:health` → `native OK` |
| Correo saliente por relay (sección 5 ter) | verificado en el VPS (2026-12-03): entrega al relay con `250 queued` |
