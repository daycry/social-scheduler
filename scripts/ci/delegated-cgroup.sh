#!/usr/bin/env bash
# Ejecuta una orden como el usuario actual dentro de un cgroup v2 propio, delegado y limitado a 3 GiB.
# Uso: scripts/ci/delegated-cgroup.sh orden [argumentos ...]
#
# El render de audio y vídeo del Estudio (scripts/studio/av-runtime.py y av-linux.py) se niega a arrancar sin ese límite. En producción lo da
# deploy/systemd/scheduler-studio.service; un runner hospedado no, así que se crea un servicio transitorio con las mismas propiedades.
# Necesita systemd y sudo sin contraseña. El entorno exportado se copia tal cual y el código de salida es el de la orden.
set -euo pipefail

if [ "$#" -eq 0 ]; then
    echo "Uso: $0 orden [argumentos ...]" >&2
    exit 2
fi

environment=()
while IFS= read -r name; do
    environment+=("--setenv=$name=${!name}")
done < <(compgen -e)

exec sudo systemd-run --pipe --wait --collect --quiet \
    --property=User="$(id -un)" --property=WorkingDirectory="$PWD" \
    --property=Delegate=yes --property=MemoryMax=3G --property=MemorySwapMax=0 --property=OOMPolicy=kill \
    "${environment[@]}" /usr/bin/env "$@"
