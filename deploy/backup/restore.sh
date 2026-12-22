#!/usr/bin/env bash
# Restaura un respaldo hecho con backup.sh (A-03). PELIGROSO: sobrescribe la BD y/o storage/app.
#
#   bash deploy/backup/restore.sh --db db-AAAAMMDDTHHMMSSZ.sql.gz.enc [--media media-....tar.gz.enc] [--yes]
#   bash deploy/backup/restore.sh --media media-....tar.gz.enc [--media-target DIR]
#
# Variables: APP_DIR, ENV_FILE, BACKUP_PASSFILE (la misma frase que cifro el respaldo), MYSQL_BIN (por defecto: mysql), PHP_BIN (php8.5).
# Por seguridad la BD de destino debe estar VACIA; con --force se borran antes TODAS sus tablas y vistas. Sin --yes pide escribir "restaurar".
# Si la BD de destino es la de la app ($APP_DIR/.env), la pone en mantenimiento antes de tocarla y LA DEJA ASI: al acabar dice como levantarla.
# Para probar sin tocar produccion: ENV_FILE con una BD de pruebas y --media-target en una carpeta temporal.
set -euo pipefail
umask 077

DB=""; MEDIA=""; MEDIA_TARGET=""; YES=0; FORCE=0
while [ "$#" -gt 0 ]; do
    case "$1" in
        --db) DB="${2:?falta el fichero}"; shift 2 ;;
        --media) MEDIA="${2:?falta el fichero}"; shift 2 ;;
        --media-target) MEDIA_TARGET="${2:?falta la carpeta}"; shift 2 ;;
        --yes) YES=1; shift ;;
        --force) FORCE=1; shift ;;
        -h|--help) sed -n '2,10p' "$0"; exit 0 ;;
        *) echo "Argumento desconocido: $1" >&2; exit 2 ;;
    esac
done
if [ -z "$DB" ] && [ -z "$MEDIA" ]; then echo "Indica --db y/o --media." >&2; exit 2; fi

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_DIR="${APP_DIR:-$(cd "$SCRIPT_DIR/../.." && pwd)}"
ENV_FILE="${ENV_FILE:-$APP_DIR/.env}"
MYSQL_BIN="${MYSQL_BIN:-mysql}"
PHP_BIN="${PHP_BIN:-php8.5}"
DOWN_FILE="$APP_DIR/storage/framework/down"
MEDIA_TARGET="${MEDIA_TARGET:-$APP_DIR/storage/app}"

if [ -z "${BACKUP_PASSFILE:-}" ] || [ ! -r "$BACKUP_PASSFILE" ]; then
    echo "!! BACKUP_PASSFILE debe apuntar a la frase de cifrado." >&2; exit 2
fi
if [ -n "$DB" ] && [ ! -r "$DB" ]; then echo "!! No se puede leer $DB" >&2; exit 2; fi
if [ -n "$MEDIA" ] && [ ! -r "$MEDIA" ]; then echo "!! No se puede leer $MEDIA" >&2; exit 2; fi
[ -r "$ENV_FILE" ] || { echo "!! No se puede leer $ENV_FILE" >&2; exit 2; }
command -v "$PHP_BIN" >/dev/null 2>&1 || { echo "!! Falta el binario: $PHP_BIN" >&2; exit 2; }

# Git Bash en Windows: openssl nativo no entiende rutas /c/...
PASS_PATH="$BACKUP_PASSFILE"
command -v cygpath >/dev/null 2>&1 && PASS_PATH="$(cygpath -m "$BACKUP_PASSFILE")"

# env_get CLAVE [fichero]
env_get() {
    local value
    value="$(grep -E "^$1=" "${2:-$ENV_FILE}" | tail -n1 | cut -d= -f2- | tr -d '\r' || true)"
    value="${value%\"}"; value="${value#\"}"; value="${value%\'}"; value="${value#\'}"
    printf '%s' "$value"
}
# Igual que en backup.sh: dentro de comillas dobles de un fichero de opciones de MySQL se escapan \ y ".
cnf_escape() {
    local v="${1//\\/\\\\}"
    printf '%s' "${v//\"/\\\"}"
}

# host:puerto/base de un .env. `localhost` y 127.0.0.1 son el mismo servidor.
db_target() {
    local host port
    host="$(env_get DB_HOST "$1")"; port="$(env_get DB_PORT "$1")"
    case "$host" in ''|localhost|::1) host="127.0.0.1" ;; esac
    printf '%s:%s/%s' "$host" "${port:-3306}" "$(env_get DB_DATABASE "$1")"
}
is_app_db() { [ -r "$APP_DIR/.env" ] && [ "$(db_target "$ENV_FILE")" = "$(db_target "$APP_DIR/.env")" ]; }

# Para la app sin arrancar Laravel, como deploy.sh (tras un despliegue fallido puede no arrancar): mismo fichero que `artisan down`.
APP_STOPPED=0
stop_app() {
    APP_STOPPED=1
    echo "-> la BD de destino es la de la app: mantenimiento y aviso a los workers"
    if [ ! -f "$DOWN_FILE" ]; then
        mkdir -p "$(dirname "$DOWN_FILE")"
        printf '%s\n' '{"except":[],"redirect":null,"retry":30,"refresh":15,"secret":null,"status":503,"template":null}' > "$DOWN_FILE"
    fi
    (cd "$APP_DIR" && "$PHP_BIN" artisan queue:restart) || echo "!! No se pudo avisar a los workers (queue:restart): paralos a mano si siguen con un trabajo." >&2
}

# Verifica el HMAC-SHA256 del fichero cifrado ANTES de descifrar (PBKDF2 de 600000 iteraciones). Sin .hmac no se restaura nada.
verify_file() {
    local file="$1" expected actual
    if [ ! -r "$file.hmac" ]; then
        echo "!! $file no tiene .hmac: no se puede comprobar su integridad. No se restaura." >&2
        exit 1
    fi
    expected="$(tr -d '\r\n ' < "$file.hmac")"
    actual="$("$PHP_BIN" "$SCRIPT_DIR/hmac.php" "$file" < "$BACKUP_PASSFILE" | tr -d '\r\n')"
    if [ "$expected" != "$actual" ]; then
        echo "!! El HMAC de $file no coincide: fichero alterado, corrupto o frase equivocada. No se restaura." >&2
        exit 1
    fi
}
decrypt() {
    openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -pass "file:$PASS_PATH"
}

echo "Se va a restaurar:"
if [ -n "$DB" ]; then echo "  BD    : $(env_get DB_DATABASE) en $(env_get DB_HOST) <- $DB"; fi
if [ -n "$MEDIA" ]; then echo "  media : $MEDIA_TARGET <- $MEDIA"; fi
if [ "$YES" -ne 1 ]; then
    read -r -p "Escribe 'restaurar' para continuar: " answer
    [ "$answer" = "restaurar" ] || { echo "Cancelado."; exit 1; }
fi

WORK="$(mktemp -d)"
finish() {
    local code=$?
    rm -rf "$WORK"
    if [ "$code" -ne 0 ] && [ "$APP_STOPPED" -eq 1 ]; then
        echo "!! La restauracion no termino y la BD puede estar a medias: la app sigue en MANTENIMIENTO. Corrige el fallo y repitela con --force." >&2
    fi
}
trap finish EXIT

# Todo se verifica antes de tocar nada.
[ -z "$DB" ] || verify_file "$DB"
[ -z "$MEDIA" ] || verify_file "$MEDIA"

if [ -n "$DB" ]; then
    {
        echo "[client]"
        echo "user=\"$(cnf_escape "$(env_get DB_USERNAME)")\""
        echo "password=\"$(cnf_escape "$(env_get DB_PASSWORD)")\""
        echo "host=\"$(cnf_escape "$(env_get DB_HOST)")\""
        echo "port=\"$(cnf_escape "$(env_get DB_PORT)")\""
    } > "$WORK/my.cnf"
    mysql_run() { "$MYSQL_BIN" --defaults-extra-file="$WORK/my.cnf" "$@"; }
    tables="$(mysql_run -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()" "$(env_get DB_DATABASE)")"
    if [ "${tables:-0}" != "0" ] && [ "$FORCE" -ne 1 ]; then
        echo "!! La BD de destino no esta vacia ($tables tablas). Vaciala o usa --force." >&2
        exit 1
    fi
    if is_app_db; then stop_app; fi
    if [ "${tables:-0}" != "0" ]; then
        # El volcado solo recrea las tablas que contiene: las que creo un despliegue fallido quedarian y `migrate` fallaria al repetirlo.
        echo "-> vaciando la BD ($tables tablas)"
        mysql_run -N -e "SELECT CONCAT('DROP ', IF(table_type = 'VIEW', 'VIEW', 'TABLE'), ' IF EXISTS \`', REPLACE(table_name, '\`', '\`\`'), '\`;') FROM information_schema.tables WHERE table_schema = DATABASE()" "$(env_get DB_DATABASE)" > "$WORK/drops.sql"
        { echo "SET FOREIGN_KEY_CHECKS=0;"; cat "$WORK/drops.sql"; } | mysql_run "$(env_get DB_DATABASE)"
    fi
    echo "-> restaurando la BD"
    decrypt < "$DB" | gunzip -c | mysql_run "$(env_get DB_DATABASE)"
fi

if [ -n "$MEDIA" ]; then
    echo "-> restaurando la media en $MEDIA_TARGET"
    mkdir -p "$MEDIA_TARGET"
    decrypt < "$MEDIA" | gunzip -c | tar -C "$MEDIA_TARGET" -xf -
fi

if [ "$APP_STOPPED" -eq 1 ]; then
    echo "== Restauracion completada. La app sigue en MANTENIMIENTO. Para levantarla, desde $APP_DIR: =="
    echo "   - si deshaces un despliegue:  bash deploy/hestia/deploy.sh rollback"
    echo "   - si el codigo es el bueno:   $PHP_BIN artisan migrate --force && $PHP_BIN artisan app:health --skip-scheduler && $PHP_BIN artisan queue:restart && $PHP_BIN artisan up"
else
    echo "== Restauracion completada. Ejecuta: $PHP_BIN artisan migrate --force && $PHP_BIN artisan app:health =="
fi
