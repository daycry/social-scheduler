#!/usr/bin/env bash
# Falla si el resultado tiene mas tests omitidos de los previstos (0 por defecto) o ningun test ejecutado: un test se omite solo si
# le falta una herramienta o su opt-in, y eso no se veria en un resultado verde.
#
#   bash scripts/ci/max-skipped.sh pest <salida.log> [tope]        # resumen de Pest en consola (tambien en paralelo)
#   bash scripts/ci/max-skipped.sh junit <informe.xml> [tope]      # Pest o PHPUnit con --log-junit
#   bash scripts/ci/max-skipped.sh unittest <salida.log> [tope]    # python -m unittest
set -euo pipefail

format="$1" report="$2" limit="${3:-0}"
[ -r "$report" ] || { echo "::error::Falta el informe $report" >&2; exit 1; }
case "$format" in
    pest)
        summary=$(sed 's/\x1b\[[0-9;]*m//g' "$report" | grep 'Tests: ' | tail -n 1 || true)
        ran=$(grep -oE '[0-9]+ passed' <<<"$summary" || true)
        skipped=$(sed -n 's/.* \([0-9]*\) skipped.*/\1/p' <<<"$summary")
        ;;
    junit)
        ran=$(grep -m 1 '<testcase' "$report" || true)
        skipped=$({ grep -o '<skipped' "$report" || true; } | wc -l)
        ;;
    unittest)
        ran=$(grep -E '^Ran [1-9]' "$report" || true)
        skipped=$(sed -n 's/.*(skipped=\([0-9]*\).*/\1/p' "$report" | tail -n 1)
        ;;
    *) echo "Formato desconocido: $format" >&2; exit 2 ;;
esac
[ -n "$ran" ] || { echo "::error::$report no contiene ningun test ejecutado" >&2; exit 1; }
if [ "${skipped:-0}" -gt "$limit" ]; then
    grep -B 1 '<skipped\|(skipped=' "$report" | cut -c1-300 >&2 || true
    echo "::error::$report tiene $((skipped)) tests omitidos y se esperaban como mucho $limit" >&2
    exit 1
fi
