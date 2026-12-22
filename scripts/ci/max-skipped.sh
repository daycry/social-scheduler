#!/usr/bin/env bash
# Falla si el informe tiene mas tests omitidos de los previstos (0 por defecto) o ningun test ejecutado: un test se omite solo si
# le falta una herramienta o su opt-in, y eso no se veria en un resultado verde.
#
#   bash scripts/ci/max-skipped.sh junit <informe.xml> [tope]      # Pest o PHPUnit con --log-junit
#   bash scripts/ci/max-skipped.sh unittest <salida.log> [tope]    # python -m unittest
set -euo pipefail

format="$1" report="$2" limit="${3:-0}"
case "$format" in junit | unittest) ;; *) echo "Formato desconocido: $format" >&2; exit 2 ;; esac
[ -r "$report" ] || { echo "::error::Falta el informe $report" >&2; exit 1; }
if [ "$format" = junit ]; then
    ran='<testcase'
    skipped=$({ grep -o '<skipped' "$report" || true; } | wc -l)
else
    ran='^Ran [1-9]'
    skipped=$(sed -n 's/.*skipped=\([0-9]*\).*/\1/p' "$report" | tail -n 1)
fi
grep -Eq "$ran" "$report" || { echo "::error::$report no contiene ningun test ejecutado" >&2; exit 1; }
if [ "${skipped:-0}" -gt "$limit" ]; then
    grep -B 1 '<skipped\|(skipped=' "$report" | cut -c1-300 >&2
    echo "::error::$report tiene $((skipped)) tests omitidos y se esperaban como mucho $limit" >&2
    exit 1
fi
