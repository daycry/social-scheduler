#!/usr/bin/env bash
# Dice si entre dos commits solo cambia documentación: imprime `true` o `false`. Lo usa el job `changes` de ci.yml para no lanzar la suite.
# Uso: scripts/ci/docs-only.sh <base> <head>
#
# Documentación es un .md o una imagen de docs/ que ningún test nombra: un cambio en una guía o en el contrato que lee un test pasa por la suite.
# Un fichero movido cuenta por sus dos rutas. Si no se pueden comparar los commits, el script falla (y con él, el check requerido).
set -euo pipefail

git rev-parse --verify --quiet "$1^{commit}" >/dev/null && git rev-parse --verify --quiet "$2^{commit}" >/dev/null \
    || { echo "No se pueden comparar $1 y $2." >&2; exit 1; }

changed=0
while IFS= read -r -d '' file; do
    changed=1
    case "$file" in
        docs/*.md|docs/*.png|docs/*.jpg|docs/*.svg|docs/*.webp) ;;
        *) echo false; exit 0 ;;
    esac
    if git grep -qF -- "$file" "$2" -- tests; then echo false; exit 0; fi
done < <(git diff --no-renames --name-only -z "$1" "$2")

if [ "$changed" -eq 1 ]; then echo true; else echo false; fi
