#!/usr/bin/env bash
# Falla si el informe tiene algun test omitido o ningun test: los nativos del nocturno se omiten solos si su opt-in no llega.
#
#   bash scripts/ci/none-skipped.sh junit <informe.xml>      # Pest o PHPUnit con --log-junit
#   bash scripts/ci/none-skipped.sh unittest <salida.log>    # python -m unittest
set -euo pipefail

format="$1" report="$2"
case "$format" in
    junit) ran='<testcase' skipped='<skipped|skipped="[1-9]' ;;
    unittest) ran='^Ran [1-9]' skipped='skipped=' ;;
    *) echo "Formato desconocido: $format" >&2; exit 2 ;;
esac
[ -r "$report" ] || { echo "::error::Falta el informe $report" >&2; exit 1; }
grep -Eq "$ran" "$report" || { echo "::error::$report no contiene ningun test ejecutado" >&2; exit 1; }
if grep -E "$skipped" "$report" | cut -c1-300 >&2; then
    echo "::error::Hay tests nativos omitidos en $report" >&2
    exit 1
fi
