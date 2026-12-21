#!/usr/bin/env bash
# Chromium de Playwright y sus librerías del sistema. El navegador solo se descarga si falta en ~/.cache/ms-playwright (con caché en el workflow).
# Los .deb salen de APT_ARCHIVES si antes se ha ejecutado scripts/ci/apt-install.sh, que deja ese directorio en la configuración de apt.
set -euo pipefail

npx playwright install --with-deps chromium

# Como en apt-install.sh: apt escribe como root y actions/cache guarda como el usuario del runner.
if [ -n "${APT_ARCHIVES:-}" ]; then
    sudo chown -R "$(id -u):$(id -g)" "${APT_ARCHIVES/#\~/$HOME}"
fi
