#!/bin/bash
# Dev helper (runs on the Mac): push this project to the DigiPi and run the installer.
#   dev/deploy.sh              sync + install
#   dev/deploy.sh --sync-only  sync only
#   dev/deploy.sh --uninstall  sync + uninstall
# Override the target with DIGIPI=pi@host.
set -euo pipefail
DIGIPI="${DIGIPI:-pi@10.10.20.174}"
HERE="$(cd "$(dirname "$0")/.." && pwd)"

# /home/pi lives on the read-only root, so make it writable first
ssh "$DIGIPI" 'findmnt -no OPTIONS / | grep -qw ro && sudo remount >/dev/null || true'
rsync -az --delete --exclude .DS_Store --exclude .git "$HERE/" "$DIGIPI:NozzleMods-src/"
[[ "${1:-}" == "--sync-only" ]] && exit 0
ssh -t "$DIGIPI" "cd ~/NozzleMods-src && NOZZLE_DEV_NO_REBOOT=1 bash install-nozzlemod.sh ${1:-}"
