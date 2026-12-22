#!/usr/bin/env bash
# Despliegue repetible de Social Scheduler en HestiaCP (un solo comando), con parada corta (A-10).
#
#   bash deploy/hestia/deploy.sh                    # despliega
#   bash deploy/hestia/deploy.sh --dry-run          # lista los pasos sin ejecutar nada
#   bash deploy/hestia/deploy.sh --force-unverified # despliega aunque el commit no tenga la CI verde (o no haya gh)
#   bash deploy/hestia/deploy.sh rollback [--dry-run]  # vuelve a la revision, vendor y build anteriores
#
# Variables (todas opcionales):
#   APP_DIR          raiz de la app (por defecto: dos niveles por encima de este script)
#   BRANCH           rama a desplegar (por defecto: main)
#   PHP_BIN          binario PHP CLI (por defecto: php8.5, el del PHP-FPM del dominio). Debe coincidir con PHP_BIN de la unidad systemd
#   COMPOSER / NPM   comandos composer y npm (por defecto: composer, npm)
#   CI_CHECK         check de GitHub que debe estar en verde (por defecto: tests, el job de .github/workflows/ci.yml)
#   BACKUP_PASSFILE  frase de cifrado del volcado previo a migrate (obligatoria salvo SKIP_BACKUP=1; ver deploy/backup/README.md)
#   SKIP_BACKUP      1 = no hacer el volcado previo (solo en un primer despliegue sin datos)
#   SKIP_BUILD       1 = no compilar assets (solo si public/build/manifest.json llega por otro medio)
#   DRAIN_TIMEOUT    segundos maximos de espera a los trabajos en curso antes de cambiar el codigo (por defecto: 130)
#   WORKER_UNITS     unidades systemd a reiniciar tras queue:restart (p. ej. scheduler-worker@media scheduler-studio)
#
# Orden: fetch -> comprobar CI -> COMPILAR en una carpeta aparte (la app sigue sirviendo el codigo actual) ->
# mantenimiento -> esperar a los trabajos en curso -> volcado de la BD -> codigo nuevo y cambio de vendor/build/node_modules (mv,
# segundos) -> migrate -> caches -> up. Solo la ventana down -> up es mantenimiento. Si algo falla antes de cambiar el codigo se vuelve
# a levantar; si falla despues se queda en mantenimiento y se indica `deploy.sh rollback`.
# La salida queda tambien en storage/logs/deploy.log. Un corte de SSH no detiene el despliegue: termina solo y el registro dice como.
set -eEuo pipefail

DRY_RUN=0
FORCE_UNVERIFIED=0
MODE=deploy
for arg in "$@"; do
    case "$arg" in
        --dry-run) DRY_RUN=1 ;;
        --force-unverified) FORCE_UNVERIFIED=1 ;;
        rollback) MODE=rollback ;;
        -h|--help) sed -n '2,26p' "$0"; exit 0 ;;
        *) echo "Argumento desconocido: $arg" >&2; exit 2 ;;
    esac
done

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_DIR="${APP_DIR:-$(cd "$SCRIPT_DIR/../.." && pwd)}"
BRANCH="${BRANCH:-main}"
PHP_BIN="${PHP_BIN:-php8.5}"
COMPOSER="${COMPOSER:-composer}"
NPM="${NPM:-npm}"
CI_CHECK="${CI_CHECK:-tests}"
SKIP_BACKUP="${SKIP_BACKUP:-0}"
SKIP_BUILD="${SKIP_BUILD:-0}"
DRAIN_TIMEOUT="${DRAIN_TIMEOUT:-130}"
MANIFEST="public/build/manifest.json"
# storage/logs ya esta ignorado por git: aqui viven la compilacion en curso y la version anterior (mismo disco: mv instantaneo).
STATE_DIR="$APP_DIR/storage/logs/.deploy"
STAGE_DIR="$STATE_DIR/stage"
PREV_DIR="$STATE_DIR/previous"
STATE_FILE="$STATE_DIR/last-deploy"
LOG_FILE="$APP_DIR/storage/logs/deploy.log"
DOWN_FILE="$APP_DIR/storage/framework/down"
# Composer corre con el mismo PHP que la app (su shebang usaria el php por defecto del sistema).
COMPOSER_RUN="$PHP_BIN \"\$(command -v $COMPOSER)\""
TARGET_REV="origin/$BRANCH"
DUMP_DIR="${BACKUP_DIR:-$APP_DIR/storage/backups}"
CODE_CHANGED=0
DOWN=0
WAS_DOWN=0

# ---------------------------------------------------------------- pasos (cada uno: "etiqueta|orden")
# check_ci, build_stage, maintenance_on, drain_jobs, change_code, swap_build y rollback_code son funciones de este script (abajo).
if [ "$MODE" = "deploy" ]; then
    STEPS=(
        "fetch|git fetch --prune origin"
        "ci|check_ci"
        "build|build_stage"
        "chromium|verify_chromium"
        "down|maintenance_on"
        "drain|drain_jobs"
    )
    if [ "$SKIP_BACKUP" != "1" ]; then
        STEPS+=("dump|bash deploy/backup/backup.sh --db-only")
    fi
    STEPS+=(
        "code|change_code"
        "swap|swap_build"
        "discover|rm -f bootstrap/cache/*.php && $PHP_BIN artisan package:discover --ansi"
        "migrate|$PHP_BIN artisan migrate --force"
        "cache|$PHP_BIN artisan config:cache && $PHP_BIN artisan route:cache && $PHP_BIN artisan view:cache && $PHP_BIN artisan event:cache"
        "link|$PHP_BIN artisan storage:link"
        "queue|$PHP_BIN artisan queue:restart"
        "up|maintenance_off"
        "done|mark_deploy complete"
    )
    SMOKE=(
        "test -f $MANIFEST"
        "$PHP_BIN artisan app:health --skip-scheduler"
    )
else
    STEPS=(
        "down|maintenance_on"
        "drain|drain_jobs"
        "code|rollback_code"
        "discover|rm -f bootstrap/cache/*.php && $PHP_BIN artisan package:discover --ansi"
        "cache|$PHP_BIN artisan optimize:clear && $PHP_BIN artisan config:cache && $PHP_BIN artisan route:cache && $PHP_BIN artisan view:cache && $PHP_BIN artisan event:cache"
        "queue|$PHP_BIN artisan queue:restart"
        "up|maintenance_off"
        "done|mark_deploy rolledback"
    )
    SMOKE=("$PHP_BIN artisan app:health --skip-scheduler")
fi

print_steps() {
    local i=1 step
    for step in "${STEPS[@]}"; do
        printf '  %2d. [%s] %s\n' "$i" "${step%%|*}" "${step#*|}"
        i=$((i + 1))
    done
    if [ -n "${WORKER_UNITS:-}" ]; then
        printf '  %2d. [workers] sudo systemctl restart %s\n' "$i" "$WORKER_UNITS"
        i=$((i + 1))
    fi
    for step in "${SMOKE[@]}"; do
        printf '  %2d. [smoke] %s\n' "$i" "$step"
        i=$((i + 1))
    done
}

echo "== Social Scheduler $MODE (rama: $BRANCH, dir: $APP_DIR) =="

if [ "$DRY_RUN" -eq 1 ]; then
    echo "[dry-run] Pasos que se ejecutarian:"
    print_steps
    if [ "$MODE" = "deploy" ]; then
        echo "[dry-run] La app solo esta en mantenimiento entre [down] y [up]; compilar ([build]) y comprobar la CI ([ci]) van antes."
    fi
    echo "[dry-run] Nada se ha modificado."
    exit 0
fi

cd "$APP_DIR"

# Todo lo que se ve por pantalla queda tambien en el registro. tee ignora las senales: debe escribir hasta la ultima linea. Con -p sigue
# escribiendo el registro aunque se cierre la pantalla (corte de SSH); sin el, moriria y el despliegue detras por SIGPIPE.
mkdir -p "$STATE_DIR"
exec > >(trap '' HUP INT TERM; exec tee -p -a "$LOG_FILE") 2>&1
LOG_PID=$!
trap 'exec >&- 2>&-; wait "$LOG_PID" || true' EXIT
echo "== $MODE $(date -u +%Y-%m-%dT%H:%M:%SZ) (pid $$) =="

# ---------------------------------------------------------------- funciones de los pasos
# El commit a desplegar debe tener el check `$CI_CHECK` en verde (A-10: antes se desplegaba main sin mirar la CI).
check_ci() {
    local state
    if [ "$FORCE_UNVERIFIED" -eq 1 ]; then
        echo "!! --force-unverified: se despliega $TARGET_REV sin comprobar la CI." >&2
        return 0
    fi
    state="$(gh api "repos/{owner}/{repo}/commits/$TARGET_REV/check-runs?per_page=100" \
        --jq "[.check_runs[] | select(.name == \"$CI_CHECK\") | (.conclusion // \"pendiente\")] | if length == 0 then \"sin-check\" else .[0] end")" \
        || { echo "!! No se pudo consultar la CI con gh (usa --force-unverified si es deliberado)." >&2; return 1; }
    if [ "$state" != "success" ]; then
        echo "!! El commit $TARGET_REV no tiene la CI en verde (check '$CI_CHECK': $state). Se cancela el despliegue." >&2
        echo "!! Si es una urgencia deliberada: bash deploy/hestia/deploy.sh --force-unverified" >&2
        return 1
    fi
    echo "   CI en verde para $TARGET_REV"
}

# Compila el commit objetivo en una carpeta aparte, con la app todavia sirviendo el codigo actual.
build_stage() {
    local stage="$STAGE_DIR/tree"
    rm -rf "$STAGE_DIR"
    mkdir -p "$stage"
    git archive "$TARGET_REV" | tar -x -C "$stage"
    # Solo para que el build encuentre la configuracion; es un enlace, no una copia del secreto.
    ln -s "$APP_DIR/.env" "$stage/.env"
    (
        cd "$stage"
        # --no-scripts: package:discover se ejecuta tras el cambio, ya con el codigo definitivo.
        eval "$COMPOSER_RUN install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-scripts"
        if [ "$SKIP_BUILD" != "1" ]; then
            $NPM ci
            $NPM run build
        fi
    )
    rm -f "$stage/.env"
    if [ "$SKIP_BUILD" = "1" ]; then
        test -f "$APP_DIR/$MANIFEST"
    else
        test -f "$stage/$MANIFEST"
    fi
}

# El worker del Estudio usa playwright y el navegador de la misma revisión del lock.
verify_chromium() (
    if [ "$SKIP_BUILD" != "1" ]; then cd "$STAGE_DIR/tree"; else cd "$APP_DIR"; fi
    # Conserva también el navegador de la versión en servicio durante la preparación y el rollback.
    PLAYWRIGHT_SKIP_BROWSER_GC=1 timeout 300 npx playwright install chromium
    node -e "
        const { parseEnv } = require('node:util');
        const { readFileSync } = require('node:fs');
        const { chromium } = require('playwright');
        const executablePath = parseEnv(readFileSync(process.argv[1], 'utf8')).STUDIO_CHROMIUM_PATH || process.env.STUDIO_CHROMIUM_PATH;
        chromium.launch({ executablePath }).then(browser => browser.close()).catch(error => { console.error(error); process.exitCode = 1; });
    " "$APP_DIR/.env"
)

# Modo mantenimiento SIN arrancar Laravel: ni el rollback ni el reintento de un despliegue a medias pueden depender de que la version
# actual arranque. Mismo fichero y formato que escribe `artisan down` (storage/framework/down).
# Si ya estaba (p. ej. tras `restore.sh`), se respeta su contenido y un fallo sin cambios la deja parada.
maintenance_on() {
    DOWN=1
    [ "$WAS_DOWN" -eq 0 ] || return 0
    mkdir -p "$(dirname "$DOWN_FILE")"
    printf '%s\n' '{"except":[],"redirect":null,"retry":30,"refresh":15,"secret":null,"status":503,"template":null}' > "$DOWN_FILE"
}
maintenance_off() {
    rm -f "$DOWN_FILE"
    DOWN=0
}

# Trabajos que un worker esta ejecutando ahora. Las reservas mas viejas que `retry_after` no cuentan: son de un worker que murio o de una
# exportacion completa de datos (hasta 1 h), a la que no merece la pena esperar con la app parada.
count_running_jobs() {
    "$PHP_BIN" -r '
        require "vendor/autoload.php";
        $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $queue = config("queue.connections.database");
        echo Illuminate\Support\Facades\DB::connection($queue["connection"])->table($queue["table"])
            ->where("reserved_at", ">", time() - $queue["retry_after"])->count();
    '
}

# El mantenimiento impide coger trabajos nuevos, pero no detiene el que ya se ejecuta: sin esperar, una publicacion en curso se queda sin
# `vendor` a mitad. Es una espera de cortesia: si se agota o no se puede contar, se avisa y se sigue.
drain_jobs() {
    local waited=0 busy
    "$PHP_BIN" artisan queue:restart || echo "!! No se pudo avisar a los workers (queue:restart)." >&2
    while true; do
        busy="$(count_running_jobs)" || busy=""
        case "$busy" in
            0) return 0 ;;
            ''|*[!0-9]*) echo "!! No se pudo comprobar si hay trabajos en curso: se sigue sin esperar." >&2; return 0 ;;
        esac
        if [ "$waited" -ge "$DRAIN_TIMEOUT" ]; then
            echo "!! Pasados $DRAIN_TIMEOUT s siguen en curso $busy trabajos: se sigue sin esperar mas (podrian fallar y reintentarse)." >&2
            return 0
        fi
        sleep 2
        waited=$((waited + 2))
    done
}

# Estado del ultimo despliegue (clave=valor). status: incomplete (despliegue o rollback en curso o fallido), complete, rolledback.
state_get() { sed -n "s/^$1=//p" "$STATE_FILE" 2>/dev/null | tail -n1 || true; }
mark_deploy() {
    local tmp="$STATE_FILE.tmp"
    { grep -v '^status=' "$STATE_FILE" || true; echo "status=$1"; } > "$tmp"
    mv "$tmp" "$STATE_FILE"
    rm -rf "$PREV_DIR.old" "$STATE_FILE.old"
}

# Escribe de donde venimos (para `rollback`) ANTES de tocar el codigo: a partir de aqui cualquier fallo se puede deshacer.
# Si el despliegue anterior quedo INCOMPLETO (fallo y reintento), el punto de vuelta original (revision, volcado y lo ya apartado en
# $PREV_DIR) se conserva tal cual: lo que hay ahora es del intento fallido.
record_deploy() {
    local dump=""
    if [ "$(state_get status)" = "incomplete" ]; then
        PREV_REV="$(state_get prev_rev)"
        dump="$(state_get dump)"
        echo "   despliegue anterior incompleto: se conserva el punto de vuelta original ($PREV_REV)"
    elif [ "$SKIP_BACKUP" != "1" ]; then
        dump="$(sed -n 's/^db=//p' "$DUMP_DIR/last-db-backup" 2>/dev/null | tail -n1 || true)"
    fi
    {
        echo "prev_rev=$PREV_REV"
        echo "new_rev=$TARGET_REV"
        echo "date=$(date -u +%Y-%m-%dT%H:%M:%SZ)"
        echo "dump=$dump"
        echo "status=incomplete"
    } > "$STATE_FILE.tmp"
    if [ "$(state_get status)" != "incomplete" ]; then
        rm -rf "$PREV_DIR.old" "$STATE_FILE.old"
        [ ! -f "$STATE_FILE" ] || cp "$STATE_FILE" "$STATE_FILE.old"
        [ ! -d "$PREV_DIR" ] || mv "$PREV_DIR" "$PREV_DIR.old"
    fi
    mkdir -p "$PREV_DIR"
    mv "$STATE_FILE.tmp" "$STATE_FILE"
}

# Deshace record_deploy: el punto de vuelta vuelve a ser el del despliegue anterior.
forget_deploy() {
    rm -rf "$PREV_DIR" "$STATE_FILE"
    [ ! -f "$STATE_FILE.old" ] || mv "$STATE_FILE.old" "$STATE_FILE"
    [ ! -d "$PREV_DIR.old" ] || mv "$PREV_DIR.old" "$PREV_DIR"
}

# Codigo nuevo. Si git se niega sin haber tocado nada (cambios locales, historia divergente) la app sigue siendo la de antes y se puede levantar.
change_code() {
    local resumed="$CODE_CHANGED" head status
    head="$(git rev-parse HEAD)"
    status="$(git status --porcelain)"
    record_deploy
    CODE_CHANGED=1
    git checkout "$BRANCH" && git merge --ff-only "$TARGET_REV" && return 0
    if [ "$resumed" -eq 0 ] && [ "$(git rev-parse HEAD)" = "$head" ] && [ "$(git status --porcelain)" = "$status" ]; then
        forget_deploy
        CODE_CHANGED=0
    fi
    return 1
}

# Aparta en $PREV_DIR lo que esta en servicio. Si ya se aparto en un intento anterior, lo que hay ahora es de ese intento y no lo pisa.
set_aside() {
    if [ -d "$1" ] && [ ! -e "$PREV_DIR/$2" ]; then mv "$1" "$PREV_DIR/$2"; fi
}

# Aparta el vendor, el build y node_modules actuales y pone los compilados.
swap_build() {
    set_aside vendor vendor
    rm -rf vendor
    mv "$STAGE_DIR/tree/vendor" vendor
    if [ "$SKIP_BUILD" != "1" ]; then
        set_aside public/build build
        rm -rf public/build
        mv "$STAGE_DIR/tree/public/build" public/build
        # El render del Estudio (scripts/studio/*.mjs) carga playwright y fabric de aqui en tiempo de ejecucion:
        # sin cambiarlo, el Playwright del lock no casa con el Chromium instalado y todo export estatico falla.
        set_aside node_modules node_modules
        rm -rf node_modules
        mv "$STAGE_DIR/tree/node_modules" node_modules
    fi
    rm -rf "$STAGE_DIR"
}

# Vuelve a la revision anterior y recupera el vendor, el build y node_modules que acabamos de retirar.
rollback_code() {
    local prev_rev
    prev_rev="$(state_get prev_rev)"
    CODE_CHANGED=1
    # Hasta el ultimo paso el rollback esta a medias: un despliegue posterior que falle no debe levantar la app.
    mark_deploy incomplete
    echo "   volviendo a $prev_rev (git reset --keep: no pisa cambios locales)"
    git reset --keep "$prev_rev"
    if [ -d "$PREV_DIR/vendor" ]; then rm -rf vendor; mv "$PREV_DIR/vendor" vendor; fi
    if [ -d "$PREV_DIR/build" ]; then rm -rf public/build; mv "$PREV_DIR/build" public/build; fi
    if [ -d "$PREV_DIR/node_modules" ]; then rm -rf node_modules; mv "$PREV_DIR/node_modules" node_modules; fi
    echo "   La BD NO se revierte sola. Si el despliegue anadio migraciones incompatibles y aun no has restaurado el volcado previo," >&2
    echo "   restauralo y repite este rollback:" >&2
    restore_hint
}

# Orden para restaurar el volcado previo al despliegue.
restore_hint() {
    local dump
    dump="$(state_get dump)"
    if [ -n "$dump" ]; then
        echo "     bash deploy/backup/restore.sh --db \"$DUMP_DIR/$dump\" --force   (pierde lo escrito desde el despliegue)" >&2
    else
        echo "     No hay volcado previo de este despliegue: usa un respaldo completo o una migracion correctiva." >&2
    fi
}

# ---------------------------------------------------------------- preflight (antes de tocar nada)
preflight() {
    local missing=0 bin
    for bin in git tar flock "$PHP_BIN" "$COMPOSER"; do
        command -v "$bin" >/dev/null 2>&1 || { echo "!! Falta el binario: $bin" >&2; missing=1; }
    done
    if [ "$MODE" = "deploy" ]; then
        for bin in node npx timeout; do
            command -v "$bin" >/dev/null 2>&1 || { echo "!! Falta el binario: $bin" >&2; missing=1; }
        done
        if [ "$SKIP_BUILD" != "1" ]; then
            command -v "$NPM" >/dev/null 2>&1 || { echo "!! Falta el binario: $NPM (o usa SKIP_BUILD=1)" >&2; missing=1; }
        else
            echo "!! SKIP_BUILD=1: solo se comprueba que exista $MANIFEST, no que corresponda a este commit." >&2
        fi
        if [ "$FORCE_UNVERIFIED" -ne 1 ]; then
            command -v gh >/dev/null 2>&1 || { echo "!! Falta gh para comprobar la CI (o usa --force-unverified)." >&2; missing=1; }
        fi
        if [ "$SKIP_BACKUP" != "1" ]; then
            [ -n "${BACKUP_PASSFILE:-}" ] && [ -r "${BACKUP_PASSFILE:-}" ] \
                || { echo "!! BACKUP_PASSFILE no apunta a un fichero legible: sin copia previa no se migra (SKIP_BACKUP=1 para omitirla)." >&2; missing=1; }
        else
            echo "!! SKIP_BACKUP=1: no habra volcado previo a migrate." >&2
        fi
    elif [ -z "$(state_get prev_rev)" ]; then
        echo "!! No hay $STATE_FILE con la revision anterior: no hay despliegue previo que deshacer." >&2
        missing=1
    fi
    case "$DRAIN_TIMEOUT" in ''|*[!0-9]*) echo "!! DRAIN_TIMEOUT debe ser un numero de segundos." >&2; missing=1 ;; esac
    [ "$missing" -eq 0 ] || exit 2
}
preflight

# Un solo despliegue o rollback a la vez: comparten la carpeta de compilacion y el punto de vuelta. El bloqueo se suelta al salir.
exec 9> "$STATE_DIR/lock"
flock -n 9 || { echo "!! Hay otro despliegue en marcha en $APP_DIR: espera a que termine (mira $LOG_FILE)." >&2; exit 3; }

PREV_REV="$(git rev-parse HEAD)"
if [ -f "$DOWN_FILE" ]; then WAS_DOWN=1; fi
# Un despliegue anterior quedo a medias: el codigo ya cambio, asi que si esta ejecucion falla no se puede levantar la app.
if [ "$(state_get status)" = "incomplete" ]; then
    CODE_CHANGED=1
    if [ -f "$DOWN_FILE" ]; then DOWN=1; fi
fi

on_failure() {
    local code="$1"
    trap - ERR
    trap '' INT TERM
    echo "!! $MODE fallido (exit $code) en: ${CURRENT_STEP:-?}" >&2
    if [ "$DOWN" -eq 1 ] && [ "$CODE_CHANGED" -eq 0 ] && [ "$WAS_DOWN" -eq 1 ]; then
        echo "!! El codigo no llego a cambiar. La app ya estaba en MANTENIMIENTO y se deja asi." >&2
    elif [ "$DOWN" -eq 1 ] && [ "$CODE_CHANGED" -eq 0 ]; then
        echo "!! El codigo no llego a cambiar: se vuelve a levantar la app." >&2
        maintenance_off
    elif [ "$DOWN" -eq 1 ] && [ "$MODE" = "deploy" ]; then
        echo "!! La app queda en MANTENIMIENTO (codigo nuevo con vendor/esquema posiblemente a medias)." >&2
        echo "!! Corrige y reejecuta el deploy, o vuelve atras EN ESTE ORDEN:" >&2
        echo "!!  1. Si se aplico alguna migracion incompatible (migrate:status; el rollback NO las revierte), restaura el volcado previo:" >&2
        restore_hint
        echo "!!  2. Recupera el codigo anterior y levanta la app: bash deploy/hestia/deploy.sh rollback" >&2
    elif [ "$DOWN" -eq 1 ]; then
        echo "!! El rollback no termino: la app sigue en MANTENIMIENTO. Revisa el paso fallido y repite el rollback." >&2
    fi
    if [ "$CODE_CHANGED" -eq 1 ]; then
        # Los workers deben cargar siempre el codigo vigente.
        "$PHP_BIN" artisan queue:restart >/dev/null 2>&1 || true
    fi
    exit "$code"
}
trap 'on_failure $?' ERR
trap 'echo "!! Interrumpido." >&2; on_failure 130' INT
trap 'echo "!! Interrumpido." >&2; on_failure 143' TERM
# Un corte de SSH no debe dejar la app a medias: el despliegue sigue hasta el final y queda en el registro.
trap '' HUP

for step in "${STEPS[@]}"; do
    tag="${step%%|*}"
    cmd="${step#*|}"
    CURRENT_STEP="[$tag] $cmd"
    echo "-> $CURRENT_STEP"
    case "$tag" in
        fetch) eval "$cmd"; TARGET_REV="$(git rev-parse "origin/$BRANCH")" ;;
        *) eval "$cmd" ;;
    esac
done

if [ -n "${WORKER_UNITS:-}" ]; then
    CURRENT_STEP="systemctl restart"
    # `scheduler-exports` espera hasta TimeoutStopSec=3700 s a que acabe una exportacion en curso: se reinicia con --no-block para que el
    # despliegue no se quede esperando (systemd la relanza cuando termina el job; `queue:restart` ya le avisa).
    SYNC_UNITS=""
    NOBLOCK_UNITS=""
    for unit in $WORKER_UNITS; do
        case "$unit" in
            scheduler-exports*) NOBLOCK_UNITS="$NOBLOCK_UNITS $unit" ;;
            *) SYNC_UNITS="$SYNC_UNITS $unit" ;;
        esac
    done
    if [ -n "$SYNC_UNITS" ]; then
        echo "-> sudo systemctl restart$SYNC_UNITS"
        # shellcheck disable=SC2086
        sudo systemctl restart $SYNC_UNITS || echo "!! No se pudieron reiniciar los workers: revisalos a mano." >&2
    fi
    if [ -n "$NOBLOCK_UNITS" ]; then
        echo "-> sudo systemctl restart --no-block$NOBLOCK_UNITS"
        # shellcheck disable=SC2086
        sudo systemctl restart --no-block $NOBLOCK_UNITS || echo "!! No se pudo reiniciar el worker de exportaciones: revisalo a mano." >&2
    fi
fi

# Smoke tras reiniciar workers: un fallo aqui falla el despliegue, pero ya no deja nada a medias.
SMOKE_FAILED=0
for step in "${SMOKE[@]}"; do
    echo "-> [smoke] $step"
    if ! eval "$step"; then
        echo "!! Smoke fallido: $step" >&2
        SMOKE_FAILED=1
    fi
done

if [ "$SMOKE_FAILED" -ne 0 ]; then
    echo "== $MODE aplicado pero el smoke ha fallado (app arriba, workers reiniciados): revisar =="
    exit 1
fi

echo "== $MODE completado =="
